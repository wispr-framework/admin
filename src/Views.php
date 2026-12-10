<?php

declare(strict_types=1);

namespace Wispr\Admin;

/**
 * The panel's HTML. Inline on purpose: an admin list is a table and a form, and
 * a template engine would be one more dependency to explain for eight screens.
 * Every value is escaped with e(); the only unescaped strings are the ones this
 * file writes itself.
 */
final class Views
{
    public static function index(Panel $panel): string
    {
        $items = '';

        foreach ($panel->resources() as $resource) {
            $items .= '<li><a href="/admin/' . e($resource->name) . '">' . e($resource->label) . '</a>'
                . '<span class="muted">' . e($resource->table) . '</span></li>';
        }

        return self::page('Admin', '<h1>Admin</h1><ul class="resources">' . $items . '</ul>');
    }

    /** @param list<array<string, mixed>> $rows */
    public static function list(Resource $resource, array $rows, string $token, mixed $saved = null): string
    {
        $head = '<tr><th>#</th>';

        foreach ($resource->listedFields() as $field) {
            $head .= '<th>' . e($field->label) . '</th>';
        }

        $head .= '<th></th></tr>';

        $body = '';

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $body .= '<tr><td class="id">' . $id . '</td>';

            foreach ($resource->listedFields() as $field) {
                $body .= '<td>' . e($field->displayValue($row[$field->name] ?? null)) . '</td>';
            }

            $body .= '<td class="actions">'
                . '<a href="/admin/' . e($resource->name) . '/' . $id . '">Edit</a>'
                . '<form method="post" action="/admin/' . e($resource->name) . '/' . $id . '/delete"'
                . ' onsubmit="return confirm(\'Delete this row?\')">'
                . '<input type="hidden" name="_token" value="' . e($token) . '">'
                . '<button type="submit" class="danger">Delete</button></form>'
                . '</td></tr>';
        }

        if ($body === '') {
            $body = '<tr><td colspan="' . (count($resource->listedFields()) + 2) . '" class="muted">No rows yet.</td></tr>';
        }

        $notice = $saved !== null ? '<p class="ok">Saved.</p>' : '';

        return self::page(
            $resource->label,
            '<p class="back"><a href="/admin">Admin</a></p>'
            . '<div class="head"><h1>' . e($resource->label) . '</h1>'
            . '<a class="btn" href="/admin/' . e($resource->name) . '/new">New</a></div>'
            . $notice
            . '<table><thead>' . $head . '</thead><tbody>' . $body . '</tbody></table>'
            . '<p class="muted">Showing at most 50 rows.</p>',
        );
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<string, string> $errors
     */
    /**
     * @param array<string, mixed> $defaults  values for a create form, before anything is typed
     * @param array<string, mixed> $submitted what the user sent when the form came back with errors
     */
    public static function form(
        Resource $resource,
        ?array $row,
        array $errors,
        string $token,
        array $defaults = [],
        array $submitted = [],
    ): string {
        $action = $row === null
            ? '/admin/' . e($resource->name)
            : '/admin/' . e($resource->name) . '/' . (int) $row['id'];

        $fields = '';

        foreach ($resource->fields as $field) {
            $stored = $row[$field->name] ?? null;

            // Three sources, in order: what the user just typed, the stored row,
            // then the values a link carried (?url=…). An error must never wipe a
            // form the user has already filled.
            $value = array_key_exists($field->name, $submitted)
                ? (string) $submitted[$field->name]
                : ($row !== null ? $field->formValue($stored) : (string) ($defaults[$field->name] ?? ''));
            $error = $errors[$field->name] ?? null;
            $id = 'f-' . $field->name;

            $fields .= '<label for="' . e($id) . '">' . e($field->label)
                . ($field->required() ? ' <span class="req">required</span>' : '') . '</label>';

            $fields .= match ($field->type) {
                'textarea' => '<textarea id="' . e($id) . '" name="' . e($field->name) . '" rows="4">' . e($value) . '</textarea>',
                'bool' => '<input type="checkbox" id="' . e($id) . '" name="' . e($field->name) . '" value="1"'
                    . ($stored ? ' checked' : '') . '>',
                default => '<input id="' . e($id) . '" name="' . e($field->name) . '" type="text" value="' . e($value) . '">',
            };

            if ($error !== null) {
                $fields .= '<p class="error">' . e($error) . '</p>';
            }
        }

        return self::page(
            ($row === null ? 'New ' : 'Edit ') . $resource->label,
            '<p class="back"><a href="/admin/' . e($resource->name) . '">' . e($resource->label) . '</a></p>'
            . '<h1>' . ($row === null ? 'New ' : 'Edit ') . e($resource->label) . '</h1>'
            . '<form method="post" action="' . $action . '">'
            . '<input type="hidden" name="_token" value="' . e($token) . '">'
            . $fields
            . '<button type="submit">Save</button></form>',
        );
    }

    public static function missing(Resource $resource): string
    {
        return self::page(
            'Not found',
            '<p class="back"><a href="/admin/' . e($resource->name) . '">' . e($resource->label) . '</a></p>'
            . '<h1>No such row</h1><p class="muted">It may have been deleted.</p>',
        );
    }

    private static function page(string $title, string $content): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . e($title) . ' — Admin</title>'
            . '<link rel="stylesheet" href="/admin.css"></head>'
            . '<body><main>' . $content . '</main></body></html>';
    }
}
