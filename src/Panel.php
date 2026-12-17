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
    /** @var null|callable(Resource, int, ?array): void */
    private $beforeDelete = null;

    /** True while the caller asked for the bin rather than the rows. */
    private bool $trashed = false;

    /** What the search box asked for, applied to every read of this instance. */
    private string $search = '';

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
    /**
     * A rule that can refuse one deletion — the row that carries promises, the row another
     * row points at. Thrown as an HttpError, it is the page the reader sees.
     *
     * @param callable(Resource, int, ?array): void $before
     */
    public function beforeDelete(callable $before): self
    {
        $this->beforeDelete = $before;

        return $this;
    }

    /**
     * The same rule, asked before a batch: a bulk delete that would stop halfway has
     * already deleted what came before it, so the panel asks about every row first.
     */
    public function assertDeletable(Resource $resource, int $id): void
    {
        $row = $this->withTrashed(false)->find($resource, $id);

        if ($row !== null && $this->beforeDelete !== null) {
            ($this->beforeDelete)($resource, $id, $row);
        }
    }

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

        // A soft-deleted row is not part of the resource any more: it does not list, it
        // does not open, and a second delete finds nothing.
        //
        // The bin is the other half of the same rule: it holds the rows that *have* a
        // deletion date. Showing everything there — which is what "with trashed" did —
        // made the bin a second copy of the list, with rows nobody had removed.
        if ($resource->softDelete) {
            $query = $this->trashed
                ? $query->whereNotNull('deleted_at')
                : $query->where('deleted_at', null);
        }

        if ($this->search !== '' && $resource->searchable !== '') {
            $query = $query->whereLike($resource->searchable, $this->search);
        }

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
            ->orderBy(
                $resource->orderBy,
                $resource->newestFirst ? \SortDirection::Descending : \SortDirection::Ascending,
                $resource->orderByNullsLast,
            )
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
    public function create(Resource $resource, array $input, array $files = []): array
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

        // Server-owned defaults: a public identifier has no field in the form, and an
        // insert that forgot it would leave a row no URL could reach.
        foreach ($resource->defaults as $column => $default) {
            if (!array_key_exists($column, $values) || $values[$column] === null || $values[$column] === '') {
                $values[$column] = is_callable($default) ? $default() : $default;
            }
        }

        $id = $this->db->table($resource->table)->insert($values);
        $uploadErrors = $this->storeFiles($resource, $id, $files);

        if ($uploadErrors !== []) {
            // A file refused its form: no orphan row is left behind for a retry to
            // duplicate, and the message is shown on the field itself.
            $this->db->table($resource->table)->where('id', $id)->delete();

            return ['errors' => $uploadErrors, 'id' => null];
        }

        if ($this->afterWrite !== null) {
            ($this->afterWrite)($resource->name, $id, $values);
        }

        return ['errors' => [], 'id' => $id];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{errors: array<string, string>}
     */
    public function update(Resource $resource, int $id, array $input, array $files = []): array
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

        // Files go in after the text values: an upload may deliberately clear a text
        // column (a photo wins over a pasted URL), and running last lets it win.
        $uploadErrors = $this->storeFiles($resource, $id, $files);

        if ($uploadErrors !== []) {
            return ['errors' => $uploadErrors];
        }

        if ($this->afterWrite !== null) {
            ($this->afterWrite)($resource->name, $id, $values);
        }

        return ['errors' => []];
    }

    /** Narrow the rows to what a search box asked for; an empty term is not a filter. */
    public function search(string $term): self
    {
        $this->search = trim($term);

        return $this;
    }

    /**
     * Show the bin instead of the rows, for one call.
     *
     * A panel needs both: the rows it manages, and the rows somebody removed by mistake.
     */
    public function withTrashed(bool $on = true): self
    {
        $this->trashed = $on;

        return $this;
    }

    /**
     * Delete a row — really, or in the way its resource asked for.
     *
     * Soft: the row stays, `deleted_at` is written, and nothing that points at it breaks.
     * Hard: the row goes, and the callback removes what it dragged along (a file, a list
     * of promises).
     */
    public function delete(Resource $resource, int $id): void
    {
        // Read before the row is gone: the callback is often there to remove what the
        // row pointed at, and the row is the only place that says what it was.
        $row = $this->withTrashed(false)->find($resource, $id);

        if ($row === null) {
            return;
        }

        if ($this->beforeDelete !== null) {
            ($this->beforeDelete)($resource, $id, $row);
        }

        if ($resource->softDelete) {
            $this->db->table($resource->table)->where('id', $id)
                ->update(['deleted_at' => gmdate('Y-m-d H:i:s')]);

            return;
        }

        $this->query($resource)->where('id', $id)->delete();

        if ($this->afterDelete !== null) {
            ($this->afterDelete)($resource->name, $id, $row);
        }
    }

    /** Put a soft-deleted row back where it was. */
    public function restore(Resource $resource, int $id): void
    {
        if (!$resource->softDelete) {
            return;
        }

        $this->db->table($resource->table)->where('id', $id)->update(['deleted_at' => null]);
    }

    /**
     * Let each file field store its upload and collect the human refusals.
     *
     * @param array<string, mixed> $files
     * @return array<string, string>
     */
    private function storeFiles(Resource $resource, int $id, array $files): array
    {
        $errors = [];
        $row = $this->find($resource, $id);
        $row = $row === null ? null : $row;

        foreach ($resource->fieldsByName() as $name => $field) {
            if ($field->type !== 'file' || $field->store === null) {
                continue;
            }

            $file = $files[$name] ?? null;

            if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $error = (string) ($field->store)($id, $file, $row);

            if ($error !== '') {
                $errors[$name] = $error;
            }
        }

        return $errors;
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
            // A file is handled from the uploaded payload, never from posted text and
            // never written as a column value by the cleaner.
            if ($field->type === 'file') {
                continue;
            }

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
