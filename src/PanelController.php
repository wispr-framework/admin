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

        return Response::html(Views::list(
            $definition,
            $this->panel->rows($definition),
            $this->csrf->token(),
            isset($request->query['saved']) ? (string) $request->query['saved'] : null,
            $this->panel->layoutFor(),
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

        $result = $this->panel->create($definition, $request->post);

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

        $result = $this->panel->update($definition, $id, $request->post);

        if ($result['errors'] !== []) {
            return Response::html(Views::form($definition, $row, $result['errors'], $this->csrf->token(), [], $request->post, $this->panel->layoutFor()), 422);
        }

        return Response::redirect('/admin/' . rawurlencode($definition->name) . '?saved=1');
    }

    #[Post('/admin/{resource}/{id}/delete')]
    public function destroy(Request $request, string $resource, int $id): Response
    {
        $this->panel->authorize($request);
        $this->assertToken($request);
        $definition = $this->panel->resource($resource);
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
        if (!$this->csrf->verify(($request->post)['_token'] ?? null)) {
            throw new HttpError(
                403,
                'E_ADMIN_CSRF',
                'This form expired or did not come from the panel.',
                'Reload the form and submit it again.',
            );
        }
    }
}
