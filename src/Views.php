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
    /**
     * @param array<string, int> $counts rows per resource name, so the index says
     *        something instead of listing one link
     */
    public static function index(Panel $panel, array $counts = [], ?callable $layout = null): string
    {
        $items = '';

        foreach ($panel->resources() as $resource) {
            // The table name is only worth printing when it says something the
            // label does not: "Gifts gifts" is a stutter, not information.
            $table = strtolower($resource->label) === $resource->table || $resource->name === $resource->table
                ? ''
                : ' <span class="muted">' . e($resource->table) . '</span>';

            $count = $counts[$resource->name] ?? null;
            $rows = $count === null ? '' : '<span class="muted">' . $count . ($count === 1 ? ' row' : ' rows') . '</span>';

            $items .= '<li><a href="/admin/' . e($resource->name) . '">' . e($resource->label) . '</a>' . $table
                . $rows
                . '<span class="actions"><a href="/admin/' . e($resource->name) . '/new">New</a></span></li>';
        }

        return self::page(
            'Admin',
            '<h1>Admin</h1>'
            . '<p class="lede">What this application declares. The panel writes the columns a resource '
            . 'names, and nothing else.</p>'
            . '<ul class="resources">' . $items . '</ul>',
            $layout,
        );
    }

    /** @param list<array<string, mixed>> $rows */
    public static function list(Resource $resource, array $rows, string $token, mixed $saved = null, ?callable $layout = null): string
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
            $layout,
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
        ?callable $layout = null,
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
                'select' => '<select id="' . e($id) . '" name="' . e($field->name) . '">' . self::options($field, $value) . '</select>',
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
            $layout,
        );
    }

    /**
     * The options of a select, with the current value marked.
     *
     * An optional select gets an empty choice: a gift may belong to no event, and
     * a form that forces a choice invents a relation the row never had.
     */
    private static function options(Field $field, string $current): string
    {
        $html = $field->required() ? '' : '<option value="">—</option>';

        foreach ($field->options as $option) {
            $value = (string) $option['value'];

            $html .= '<option value="' . e($value) . '"' . ($value === $current ? ' selected' : '') . '>'
                . e((string) $option['label']) . '</option>';
        }

        return $html;
    }

    public static function missing(Resource $resource, ?callable $layout = null): string
    {
        return self::page(
            'Not found',
            '<p class="back"><a href="/admin/' . e($resource->name) . '">' . e($resource->label) . '</a></p>'
            . '<h1>No such row</h1><p class="muted">It may have been deleted.</p>',
            $layout,
        );
    }

    /**
     * @param callable(string, string): string|null $layout the application's shell —
     *        a panel that looks like another product is a panel people avoid
     */
    private static function page(string $title, string $content, ?callable $layout = null): string
    {
        if ($layout !== null) {
            return $layout($title . ' — Admin', $content);
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . e($title) . ' — Admin</title>'
            . '<link rel="stylesheet" href="/admin.css"></head>'
            . '<body><main>' . $content . '</main></body></html>';
    }
}
