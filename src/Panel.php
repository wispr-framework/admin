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
        $query = $this->db->table($resource->table)
            ->orderBy($resource->orderBy, $resource->newestFirst ? \SortDirection::Descending : \SortDirection::Ascending)
            ->limit(50);

        return $query->get();
    }

    /** How many rows the table holds — the one number an index page can honestly show. */
    public function count(Resource $resource): int
    {
        return $this->db->table($resource->table)->count();
    }

    /** @return array<string, mixed>|null */
    public function find(Resource $resource, int $id): ?array
    {
        return $this->db->table($resource->table)->where('id', $id)->first();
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

        $values['created_at'] ??= gmdate('Y-m-d H:i:s');

        return ['errors' => [], 'id' => $this->db->table($resource->table)->insert($values)];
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
        $this->db->table($resource->table)->where('id', $id)->update($values);

        return ['errors' => []];
    }

    public function delete(Resource $resource, int $id): void
    {
        $this->db->table($resource->table)->where('id', $id)->delete();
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
