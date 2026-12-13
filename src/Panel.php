<?php

declare(strict_types=1);

namespace Wispr\Admin;

use Wispr\Database\Connection;
use Wispr\HttpError;
use Wispr\Request;

/**
 * The panel: a registry of resources, a gate, and four operations.
 *
 * It knows nothing about routing or templates — the controller and the views do
 * that — and it never builds SQL from anything a browser sent. Resource and
 * column names come from the application; values are bound.
 */
final class Panel
{
    /** @var array<string, Resource> */
    private array $resources = [];

    /** @var callable(Request): bool|null */
    private $gate = null;

    /** @var callable(): (int|string|null)|null */
    private $owner = null;

    /** @var callable(string, string): string|null */
    private $layout = null;

    /** @var callable(string, int, array<string, mixed>): void|null */
    private $afterWrite = null;

    /** @var callable(string, int, array<string, mixed>|null): void|null */
    private $afterDelete = null;

    public function __construct(private readonly Connection $db)
    {
    }

    public function add(Resource ...$resources): self
    {
        foreach ($resources as $resource) {
            $this->resources[$resource->name] = $resource;
        }

        return $this;
    }

    /**
     * The application decides who may admin it. No default: a panel without a
     * gate refuses everyone, which is the only safe default.
     *
     * @param callable(Request): bool $gate
     */
    public function allow(callable $gate): self
    {
        $this->gate = $gate;

        return $this;
    }

    /**
     * Make the panel personal: every resource that declares an owner column shows,
     * edits and deletes only the rows whose column matches this id.
     *
     * A signed-in user is not an administrator — that confusion is how one visitor saw
     * another's gifts — so the panel defaults to the rows you own and the application
     * decides, with its gate, whether there is a wider surface.
     *
     * @param callable(): (int|string|null) $owner
     */
    public function scope(callable $owner): self
    {
        $this->owner = $owner;

        return $this;
    }

    /** @param callable(string, string): string $layout wraps the panel in the site's shell */
    public function layout(callable $layout): self
    {
        $this->layout = $layout;

        return $this;
    }

    /**
     * Something to do once a row has been written — copy a picture, index a text.
     *
     * The panel knows nothing about what a row means; the application does. This is the
     * seam where it can act without the panel growing a feature per column.
     *
     * @param callable(string, int, array<string, mixed>): void $after
     */
    public function afterWrite(callable $after): self
    {
        $this->afterWrite = $after;

        return $this;
    }

    /** @param callable(string, int, array<string, mixed>|null): void $after the row as it was */
    public function afterDelete(callable $after): self
    {
        $this->afterDelete = $after;

        return $this;
    }

    /** @return callable(string, string): string|null */
    public function layoutFor(): ?callable
    {
        return $this->layout;
    }

    private function ownerId(): int|string|null
    {
        return $this->owner === null ? null : ($this->owner)();
    }

    /**
     * The builder every read and write starts from: one place that applies the owner
     * filter, so a new operation cannot forget it.
     */
    private function query(Resource $resource): \Wispr\Database\Query
    {
        $query = $this->db->table($resource->table);

        if (!$resource->owned()) {
            return $query;
        }

        $owner = $this->ownerId();

        // A personal resource with nobody behind it is a programming error, not an
        // empty list: saying so is better than showing every row.
        if ($owner === null) {
            throw new HttpError(
                401,
                'E_ADMIN_UNAUTHORIZED',
                'This panel needs a signed-in owner.',
                'Sign in before opening a resource that belongs to somebody.',
            );
        }

        return $query->where((string) $resource->ownerColumn, $owner);
    }

    public function authorize(Request $request): void
    {
        if ($this->gate === null || ($this->gate)($request) !== true) {
            throw new HttpError(
                401,
                'E_ADMIN_UNAUTHORIZED',
                'This panel is not open to you.',
                'Sign in with an account that administers this application.',
            );
        }
    }

    public function resource(string $name): Resource
    {
        if (!isset($this->resources[$name])) {
            throw new HttpError(
                404,
                'E_ADMIN_UNKNOWN_RESOURCE',
                'No such panel.',
                'Open /admin to see the resources this panel exposes.',
            );
        }

        return $this->resources[$name];
    }

    /** @return array<string, Resource> */
    public function resources(): array
    {
        return $this->resources;
    }

    /**
     * Fifty rows, newest first. Deliberately no pagination UI yet: a panel that
     * silently shows the first page of ten thousand rows is a trap.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(Resource $resource): array
    {
        return $this->query($resource)
            ->orderBy($resource->orderBy, $resource->newestFirst ? \SortDirection::Descending : \SortDirection::Ascending)
            ->limit(50)
            ->get();
    }

    /** How many rows the table holds — the one number an index page can honestly show. */
    public function count(Resource $resource): int
    {
        return $this->query($resource)->count();
    }

    /** @return array<string, mixed>|null */
    public function find(Resource $resource, int $id): ?array
    {
        return $this->query($resource)->where('id', $id)->first();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{errors: array<string, string>, id: int|null}
     */
    public function create(Resource $resource, array $input): array
    {
        [$values, $errors] = $this->clean($resource, $input);

        if ($errors !== []) {
            return ['errors' => $errors, 'id' => null];
        }

        // The owner is never taken from the form: a request that could choose it
        // could plant a row in somebody else's list.
        if ($resource->owned()) {
            $values[(string) $resource->ownerColumn] = $this->ownerId();
        }

        if ($resource->timestamped) {
            $values['created_at'] ??= gmdate('Y-m-d H:i:s');
        }

        $id = $this->db->table($resource->table)->insert($values);

        if ($this->afterWrite !== null) {
            ($this->afterWrite)($resource->name, $id, $values);
        }

        return ['errors' => [], 'id' => $id];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{errors: array<string, string>}
     */
    public function update(Resource $resource, int $id, array $input): array
    {
        [$values, $errors] = $this->clean($resource, $input);

        if ($errors !== []) {
            return ['errors' => $errors];
        }

        unset($values['created_at']);

        if ($resource->owned()) {
            unset($values[(string) $resource->ownerColumn]);
        }

        $this->query($resource)->where('id', $id)->update($values);

        if ($this->afterWrite !== null) {
            ($this->afterWrite)($resource->name, $id, $values);
        }

        return ['errors' => []];
    }

    public function delete(Resource $resource, int $id): void
    {
        // Read before the row is gone: the callback is often there to remove what the
        // row pointed at, and the row is the only place that says what it was.
        $row = $this->find($resource, $id);

        $this->query($resource)->where('id', $id)->delete();

        if ($this->afterDelete !== null) {
            ($this->afterDelete)($resource->name, $id, $row);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function clean(Resource $resource, array $input): array
    {
        $values = [];
        $errors = [];

        foreach ($resource->fieldsByName() as $name => $field) {
            $result = $field->clean($input[$name] ?? null);

            if ($result['error'] !== null) {
                $errors[$name] = $result['error'];

                continue;
            }

            $values[$name] = $result['value'];
        }

        return [$values, $errors];
    }
}
