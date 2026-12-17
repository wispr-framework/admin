<?php

declare(strict_types=1);

namespace Wispr\Admin;

use Wispr\Csrf\Csrf;
use Wispr\HttpError;
use Wispr\Map\Get;
use Wispr\Map\Post;
use Wispr\Request;
use Wispr\Response;

/**
 * Six routes, one per thing an admin does.
 *
 * The resource name arrives in the URL and is looked up in the registry: an
 * unknown name is a 404, never a table name taken from the request. Field names
 * come from the resource, so no browser input reaches an identifier.
 */
final class PanelController
{
    public function __construct(
        private readonly Panel $panel,
        private readonly Csrf $csrf,
    ) {
    }

    #[Get('/admin')]
    public function index(Request $request): Response
    {
        $this->panel->authorize($request);

        $counts = [];

        foreach ($this->panel->resources() as $resource) {
            $counts[$resource->name] = $this->panel->count($resource);
        }

        return Response::html(Views::index($this->panel, $counts, $this->panel->layoutFor()));
    }

    #[Get('/admin/{resource}')]
    public function list(Request $request, string $resource): Response
    {
        $this->panel->authorize($request);
        $definition = $this->panel->resource($resource);

        // ?trash=1 is the bin: the same list, with what was removed and how to put it back.
        $trashed = (string) ($request->query['trash'] ?? '') === '1' && $definition->softDelete;

        // ?q= narrows the rows; ?cols= hides columns the reader does not need. A column
        // the resource called mandatory is put back whatever the URL says.
        $search = trim((string) ($request->query['q'] ?? ''));
        $columns = self::columns($definition, $request->query['cols'] ?? null);

        return Response::html(Views::list(
            $definition,
            $this->panel->withTrashed($trashed)->search($search)->rows($definition),
            $this->csrf->token(),
            isset($request->query['saved']) ? (string) $request->query['saved'] : null,
            $this->panel->layoutFor(),
            $trashed,
            $search,
            $columns,
            (int) ($request->query['protected'] ?? 0),
        ));
    }

    #[Get('/admin/{resource}/new')]
    public function create(Request $request, string $resource): Response
    {
        $this->panel->authorize($request);
        $definition = $this->panel->resource($resource);

        // A bookmarklet opens /admin/gifts/new?url=…: every declared field may be
        // prefilled from the query string, and nothing else is read.
        $defaults = [];

        foreach ($definition->fields as $field) {
            if (isset($request->query[$field->name]) && is_string($request->query[$field->name])) {
                $defaults[$field->name] = $request->query[$field->name];
            }
        }

        return Response::html(Views::form($definition, null, [], $this->csrf->token(), $defaults, [], $this->panel->layoutFor()));
    }

    #[Post('/admin/{resource}')]
    public function store(Request $request, string $resource): Response
    {
        $this->panel->authorize($request);
        $this->assertToken($request);
        $definition = $this->panel->resource($resource);

        $result = $this->panel->create($definition, $request->post, $request->files);

        if ($result['errors'] !== []) {
            return Response::html(Views::form($definition, null, $result['errors'], $this->csrf->token(), [], $request->post, $this->panel->layoutFor()), 422);
        }

        return Response::redirect('/admin/' . rawurlencode($definition->name) . '?saved=1');
    }

    #[Get('/admin/{resource}/{id}')]
    public function edit(Request $request, string $resource, int $id): Response
    {
        $this->panel->authorize($request);
        $definition = $this->panel->resource($resource);
        $row = $this->panel->find($definition, $id);

        if ($row === null) {
            return Response::html(Views::missing($definition, $this->panel->layoutFor()), 404);
        }

        return Response::html(Views::form($definition, $row, [], $this->csrf->token(), [], [], $this->panel->layoutFor()));
    }

    #[Post('/admin/{resource}/{id}')]
    public function update(Request $request, string $resource, int $id): Response
    {
        $this->panel->authorize($request);
        $this->assertToken($request);
        $definition = $this->panel->resource($resource);
        $row = $this->panel->find($definition, $id);

        if ($row === null) {
            return Response::html(Views::missing($definition, $this->panel->layoutFor()), 404);
        }

        $result = $this->panel->update($definition, $id, $request->post, $request->files);

        if ($result['errors'] !== []) {
            return Response::html(Views::form($definition, $row, $result['errors'], $this->csrf->token(), [], $request->post, $this->panel->layoutFor()), 422);
        }

        return Response::redirect('/admin/' . rawurlencode($definition->name) . '?saved=1');
    }

    /**
     * "Are you sure?" — a page, because a panel behind a strict CSP cannot use confirm().
     */
    #[Get('/admin/{resource}/{id}/delete')]
    public function confirmDelete(Request $request, string $resource, int $id): Response
    {
        $this->panel->authorize($request);
        $definition = $this->panel->resource($resource);
        $row = $this->panel->find($definition, $id);

        if ($row === null) {
            return Response::html(Views::missing($definition, $this->panel->layoutFor()), 404);
        }

        return Response::html(Views::confirmDelete($definition, $row, $this->csrf->token(), $this->panel->layoutFor()));
    }

    /** Put a row back: the undo that a soft delete exists for. */
    #[Post('/admin/{resource}/{id}/restore')]
    public function restore(Request $request, string $resource, int $id): Response
    {
        $this->panel->authorize($request);
        $this->assertToken($request);
        $definition = $this->panel->resource($resource);
        $this->panel->restore($definition, $id);

        return Response::redirect('/admin/' . rawurlencode($definition->name) . '?trash=1&saved=1');
    }

    /**
     * The columns this page shows.
     *
     * No `cols` in the URL means "all of them": a first visit must not hide anything.
     * A name the resource does not declare, and a mandatory column, are ignored — the URL
     * is a preference, never a way around the rules.
     *
     * @return list<string>
     */
    private static function columns(\Wispr\Admin\Resource $definition, mixed $requested): array
    {
        $all = array_map(static fn (\Wispr\Admin\Field $field): string => $field->name, $definition->listedFields());

        // The toolbar posts `cols[]`, a hand-written link says `cols=name,price`: both are
        // a selection, and a reader should not have to know which one this page prefers.
        if (is_array($requested)) {
            $requested = implode(',', array_map(static fn (mixed $name): string => (string) $name, $requested));
        }

        if (!is_string($requested) || trim($requested) === '') {
            return $all;
        }

        $wanted = array_filter(array_map('trim', explode(',', $requested)), static fn (string $name): bool => $name !== '');
        $kept = array_values(array_intersect($all, $wanted));

        foreach ($definition->mandatoryColumns as $mandatory) {
            if (in_array($mandatory, $all, true) && !in_array($mandatory, $kept, true)) {
                array_unshift($kept, $mandatory);
            }
        }

        // Everything hidden is a table of nothing: keep the declared columns instead.
        return $kept === [] ? $all : $kept;
    }

    /** One action on several rows: the same delete, repeated, with the same rules. */
    #[Post('/admin/{resource}/bulk')]
    public function bulk(Request $request, string $resource): Response
    {
        $this->panel->authorize($request);
        $this->assertToken($request);
        $definition = $this->panel->resource($resource);

        $action = (string) ($request->post['action'] ?? '');
        $ids = array_values(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, (array) ($request->post['ids'] ?? [])),
            static fn (int $id): bool => $id > 0,
        ));

        if ($action !== 'delete') {
            throw new \Wispr\HttpError(422, 'E_BULK_ACTION', 'That action is not one of the bulk actions.', 'Use Delete, or open the row.');
        }

        // Ask about every row before deleting the first: a batch that refuses halfway
        // has already deleted what came before it.
        try {
            foreach ($ids as $id) {
                $this->panel->assertDeletable($definition, $id);
            }
        } catch (\Wispr\HttpError $refusal) {
            return Response::redirect(
                '/admin/' . rawurlencode($definition->name) . '?protected=' . count($ids),
                303,
            );
        }

        foreach ($ids as $id) {
            $this->panel->delete($definition, $id);
        }

        return Response::redirect(
            '/admin/' . rawurlencode($definition->name) . '?deleted=' . count($ids),
            303,
        );
    }

    #[Post('/admin/{resource}/{id}/delete')]
    public function destroy(Request $request, string $resource, int $id): Response
    {
        $this->panel->authorize($request);
        $this->assertToken($request);
        $definition = $this->panel->resource($resource);

        // A refusal lands back on the list, not on an error page: the reader was there a
        // second ago, and a page that takes the list away makes them walk back to it.
        try {
            $this->panel->assertDeletable($definition, $id);
        } catch (\Wispr\HttpError) {
            return Response::redirect('/admin/' . rawurlencode($definition->name) . '?protected=1', 303);
        }

        $this->panel->delete($definition, $id);

        return Response::redirect('/admin/' . rawurlencode($definition->name) . '?saved=1');
    }

    /**
     * A token is required, not "required when a session cookie happens to be
     * present": Csrf::guard() deliberately lets a cookieless request through,
     * which is right for a public form and wrong for a panel behind Basic auth.
     */
    private function assertToken(Request $request): void
    {
        if (!$this->csrf->verify($this->csrf->posted($request))) {
            throw new HttpError(
                403,
                'E_ADMIN_CSRF',
                'This form expired or did not come from the panel.',
                'Reload the form and submit it again.',
            );
        }
    }
}
