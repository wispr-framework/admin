<?php

declare(strict_types=1);

namespace Wispr\Admin;

use Wispr\Csrf\Csrf;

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
            $rows = $count === null ? '' : '<span class="muted">' . e(self::t($count === 1 ? 'row_one' : 'row_many', ['count' => (string) $count])) . '</span>';

            $items .= '<li><a href="/admin/' . e($resource->name) . '">' . e($resource->label) . '</a>' . $table
                . $rows
                . '<span class="actions"><a href="/admin/' . e($resource->name) . '/new">' . e(self::t('new')) . '</a></span></li>';
        }

        return self::page(
            self::t('admin'),
            self::crumbs([['label' => self::t('admin')]]) . '<h1>' . e(self::t('admin')) . '</h1>'
            . '<p class="lede">' . e(self::t('lede')) . '</p>'
            . '<ul class="resources">' . $items . '</ul>',
            $layout,
        );
    }

    /** @param list<array<string, mixed>> $rows */
    /**
     * The list: a search box, the columns the reader chose, one line per row, and a
     * delete that knows how to take several rows at once.
     *
     * Everything the page needs to stay put — the search, the columns, the bin — is
     * carried in the query string, so a link to "the deleted ones, searched, without the
     * images" is a link like any other.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $visible  the columns to show, in the resource's order
     */
    public static function list(Resource $resource, array $rows, string $token, mixed $saved = null,
        ?callable $layout = null, bool $trashed = false, string $search = '',
        ?array $visible = null, int $protected = 0): string
    {
        $all = $resource->listedFields();
        $shown = [];

        foreach ($all as $field) {
            if ($visible === null || in_array($field->name, $visible, true)) {
                $shown[] = $field;
            }
        }

        if ($shown === []) {
            $shown = $all;
        }

        // The query string every link on this page must keep.
        $keep = array_filter([
            'trash' => $trashed ? '1' : '',
            'q' => $search,
            'cols' => $visible === null ? '' : implode(',', array_map(static fn (Field $f): string => $f->name, $shown)),
        ], static fn (string $value): bool => $value !== '');

        $here = static function (array $changes) use ($keep, $resource): string {
            $query = array_filter(array_merge($keep, $changes), static fn (string $value): bool => $value !== '');

            return '/admin/' . rawurlencode($resource->name) . ($query === [] ? '' : '?' . http_build_query($query));
        };

        $head = '<tr>'
            // The header box ticks the page: a script does the ticking, the button says how
            // many rows it would act on, and without the script both are absent rather
            // than pretending.
            // `tick`, not `pick`: the site styles `.pick` as its own two-column grid, and a
            // class name shared with a table cell turned the cell into a grid box — 16px of
            // nothing between the boxes column and the rest of the row.
            . ($trashed ? '' : '<th class="tick"><input type="checkbox" class="all"'
                . ' aria-label="' . e(self::t('select_all')) . '"></th>')
            . '<th class="id">#</th>';

        foreach ($shown as $field) {
            $head .= '<th>' . e($field->label) . '</th>';
        }

        // A header for the actions column, even when it says nothing: an empty <th> takes
        // the leftover width, and every other header then sits over the wrong column.
        $head .= '<th class="actions"><span class="sronly">' . e(self::t('actions')) . '</span></th></tr>';

        $body = '';

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $body .= '<tr>'
                . ($trashed ? '' : '<td class="tick"><input type="checkbox" name="ids[]" value="' . $id
                    . '" aria-label="' . e(self::t('select_row', ['id' => (string) $id])) . '"></td>')
                . '<td class="id">' . $id . '</td>';

            foreach ($shown as $field) {
                $value = $row[$field->name] ?? null;
                $render = $field->display;
                $cell = is_callable($render) ? (string) $render($value, $row) : e($field->displayValue($value));
                $body .= '<td>' . $cell . '</td>';
            }

            // In the bin a row is not edited, it is put back: the only action that makes
            // sense on something that is not there any more.
            // The whole table is one form, so a per-row action is a submit button with
            // its own `formaction` — a <form> inside a <form> is not a form, the browser
            // silently drops it, and the delete would post the wrong thing.
            $body .= '<td class="actions"><span class="pair">'
                . ($trashed
                    ? '<button type="submit" class="outline" formaction="/admin/' . e($resource->name)
                      . '/' . $id . '/restore">' . e(self::t('restore')) . '</button>'
                    : '<a class="btn outline" href="/admin/' . e($resource->name) . '/' . $id . '">' . e(self::t('edit')) . '</a>'
                      // No onsubmit: a Content-Security-Policy that forbids inline script
                      // makes confirm() a no-op, so the question is asked on a page.
                      . '<button type="submit" class="danger" formaction="/admin/' . e($resource->name)
                      . '/' . $id . '/delete">' . e(self::t('delete')) . '</button>')
                . '</span></td></tr>';
        }

        if ($body === '') {
            $body = '<tr><td colspan="' . (count($shown) + 3) . '" class="muted">'
                . ($search === '' ? e(self::t('empty')) : e(self::t('no_match', ['term' => $search]))) . '</td></tr>';
        }

        $notice = $saved !== null ? '<p class="ok">' . e(self::t($trashed ? 'restored' : 'saved')) . '</p>' : '';

        // A refusal is not a failure to report later: the rows are still there, and the
        // page says why before anything else on it. Brick, and outlined — a refusal is
        // the negative colour of the site, and it is not shouting from a red field.
        if ($protected > 0) {
            $notice = '<div class="notebrick" role="alert">'
                . e(self::t($protected === 1 ? 'kept_one' : 'kept_many', ['count' => (string) $protected]))
                . '</div>';
        }

        // The bin is a door next to the list, not a page of its own.
        $bin = $resource->softDelete
            ? '<p class="back">' . ($trashed
                ? '<a href="' . e($here(['trash' => ''])) . '">&larr; ' . e(self::t('back_to', ['label' => strtolower($resource->label)])) . '</a>'
                : '<a class="bin" href="' . e($here(['trash' => '1'])) . '">' . e(self::t('deleted_label', ['label' => strtolower($resource->label)])) . '</a>')
              . '</p>'
            : '';

        // Search and columns are one form: two forms doing the same GET would erase one
        // another's parameters.
        $mandatory = $resource->mandatoryColumns;

        $toolbar = '<form class="toolbar" method="get" action="/admin/' . e($resource->name) . '">'
            . ($trashed ? '<input type="hidden" name="trash" value="1">' : '');

        if ($resource->searchable !== '') {
            $toolbar .= '<input type="search" name="q" value="' . e($search) . '"'
                . ' placeholder="' . e(self::t('search', ['label' => strtolower($resource->label)])) . '"'
                . ' aria-label="' . e(self::t('search', ['label' => strtolower($resource->label)])) . '">';
        }

        foreach ($all as $field) {
            $locked = in_array($field->name, $mandatory, true);

            $toolbar .= '<label class="col' . ($locked ? ' locked' : '') . '"'
                . ($locked ? ' title="' . e(self::t('always_shown')) . '"' : '') . '>'
                . '<input type="checkbox" name="cols[]" value="' . e($field->name) . '"'
                . (in_array($field->name, array_map(static fn (Field $f): string => $f->name, $shown), true) ? ' checked' : '')
                . ($locked ? ' disabled checked' : '') . '>'
                . e($field->label) . '</label>';
        }

        // A disabled checkbox is not posted: the mandatory columns travel as a hidden
        // field, so the selection that comes back is complete.
        foreach ($mandatory as $column) {
            $toolbar .= '<input type="hidden" name="cols[]" value="' . e($column) . '">';
        }

        $toolbar .= '<button type="submit" class="outline">' . e(self::t('apply')) . '</button></form>';

        // The button belongs to the form that holds the checkboxes: a second form would
        // post an empty selection and delete nothing.
        $bulk = $trashed || $rows === []
            ? ''
            : '<p class="bulkbar"><button type="submit" class="danger">' . e(self::t('delete_selected')) . '</button>'
              . ' <span class="muted">' . e(self::t('bulk_hint')) . '</span></p>';

        return self::page(
            $resource->label,
            self::crumbs([
                ['label' => self::t('admin'), 'href' => '/admin'],
                ['label' => $resource->label . ($trashed ? ' ' . self::t('deleted') : '')],
            ])
            . '<div class="head"><h1>' . e($resource->label) . ($trashed ? ' ' . e(self::t('deleted')) : '') . '</h1>'
            . ($trashed ? '' : '<a class="btn" href="/admin/' . e($resource->name) . '/new">' . e(self::t('new')) . '</a>') . '</div>'
            . $bin
            . $notice
            . $toolbar
            // One form around the table: the checkboxes and the button that acts on them
            // must be in the same place. The per-row delete forms live outside it, in a
            // second table-less form per row — see below.
            . '<form method="post" action="/admin/' . e($resource->name) . '/bulk" class="rows">'
            . '<input type="hidden" name="' . Csrf::FIELD . '" value="' . e($token) . '">'
            . '<input type="hidden" name="action" value="delete">'
            . $bulk
            . '<div class="table-scroll"><table><thead>' . $head . '</thead><tbody>' . $body . '</tbody></table></div>'
            . '</form>'
            . '<p class="muted">' . e(self::t('showing')) . '</p>',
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
            if ($field->listedOnly) {
                continue;
            }

            $stored = $row[$field->name] ?? null;

            // Three sources, in order: what the user just typed, the stored row,
            // then the values a link carried (?url=…). An error must never wipe a
            // form the user has already filled.
            $value = array_key_exists($field->name, $submitted)
                ? (string) $submitted[$field->name]
                : ($row !== null ? $field->formValue($stored) : (string) ($defaults[$field->name] ?? ''));
            $error = $errors[$field->name] ?? null;
            $id = 'f-' . $field->name;

            // Each field is one cell: a label and its input are never separated by a
            // column break, and a form can lay them out in two columns without the
            // template knowing which field is which.
            // Only the long text takes the whole row: a link and a date are short, and
            // three wide fields in a row would turn the two columns back into one.
            $wide = ($field->type === 'textarea' || ($field->after !== null && $field->afterWide)) ? ' wide' : '';
            $fields .= '<div class="fld' . $wide . '">'
                . '<label for="' . e($id) . '">' . e($field->label)
                . ($field->required() ? ' <span class="req">required</span>' : '') . '</label>';

            $fields .= match ($field->type) {
                // A date is typed or clicked: the field comes from wispr/calendar, which
                // owns the grid, the script and the stylesheet.
                'date' => (new \Wispr\Calendar\Field(
                    (string) $field->name,
                    $value,
                    // The panel does not ship a locale: it reads the one the application
                    // set, and falls back to English rather than to a guess.
                    class_exists(\Wispr\I18n\I18n::class) ? \Wispr\I18n\I18n::locale() : 'en',
                ))->html(),
                'textarea' => '<textarea id="' . e($id) . '" name="' . e($field->name) . '" rows="4">' . e($value) . '</textarea>',
                'select' => '<select id="' . e($id) . '" name="' . e($field->name) . '">' . self::options($field, $value) . '</select>',
                'bool' => '<input type="checkbox" id="' . e($id) . '" name="' . e($field->name) . '" value="1"'
                    . ($stored ? ' checked' : '') . '>',
                'file' => self::uploadField($field, $id),
                default => '<input id="' . e($id) . '" name="' . e($field->name) . '" type="text" value="' . e($value) . '">',
            };

            // A URL that points at a picture shows the picture: the point of pasting a
            // link is to check what arrived, and a file name is not a way to check.
            if ($field->type === 'url' && preg_match('#^https?://\S+\.(jpe?g|png|gif|webp|avif)(\?\S*)?$#i', $value) === 1) {
                $fields .= '<img class="preview" src="' . e($value) . '" alt="" loading="lazy" referrerpolicy="no-referrer">';
            }

            if ($error !== null) {
                $fields .= '<p class="error">' . e($error) . '</p>';
            }

            if ($field->after !== null) {
                $fields .= (string) ($field->after)($value, $row ?? []);
            }

            $fields .= '</div>';
        }

        // The calendar brings its own script and stylesheet, once, and only on a form that
        // actually holds a date field.
        $assets = '';
        foreach ($resource->fields as $field) {
            if ($field->type === 'date' && !$field->listedOnly) {
                $assets = \Wispr\Calendar\Field::assets();
                break;
            }
        }

        // The upload enhancer is progressive: without it the real file input is visible.
        foreach ($resource->fields as $field) {
            if ($field->type === 'file' && !$field->listedOnly) {
                $assets .= '<link rel="stylesheet" href="' . self::UPLOAD_STYLESHEET . '">'
                    . '<script src="' . self::UPLOAD_SCRIPT . '" defer></script>';
                break;
            }
        }

        // Delete lives next to the row it deletes: sending somebody back to the list to
        // remove what they are looking at is a detour, and the detour is where mistakes
        // happen. The link asks first; the POST is the only thing that writes.
        $delete = $row === null ? '' : '<a class="btn danger" href="/admin/'
            . e($resource->name) . '/' . (int) $row['id'] . '/delete">' . e(self::t('delete')) . '</a>';

        $multipart = false;

        foreach ($resource->fields as $field) {
            if ($field->type === 'file' && !$field->listedOnly) {
                $multipart = true;
            }
        }

        return self::page(
            ($row === null ? self::t('new') . ' ' : self::t('edit') . ' ') . $resource->singularLabel(),
            self::crumbs([
                ['label' => self::t('admin'), 'href' => '/admin'],
                ['label' => $resource->label, 'href' => '/admin/' . $resource->name],
                ['label' => $row === null ? self::t('new') : self::t('edit') . ' #' . (int) $row['id']],
            ])
            . '<h1>' . ($row === null ? e(self::t('new')) . ' ' : e(self::t('edit')) . ' ') . e($resource->singularLabel()) . '</h1>'
            . $assets
            . '<form method="post" action="' . $action . '" class="panelform"'
            . ($multipart ? ' enctype="multipart/form-data"' : '') . '>'
            . '<input type="hidden" name="' . Csrf::FIELD . '" value="' . e($token) . '">'
            . $fields
            . '<div class="form-actions"><button type="submit">' . e(self::t('save')) . '</button>'
            . ($delete === '' ? '' : ' ' . $delete) . '</div></form>',
            $layout,
        );
    }

    /**
     * "Delete this row?" — a page, not a popup.
     *
     * The row's own labels are shown: an id alone is not a confirmation, it is a leap.
     *
     * @param array<string, mixed> $row
     */
    public static function confirmDelete(Resource $resource, array $row, string $token, ?callable $layout = null): string
    {
        $what = '';

        foreach ($resource->listedFields() as $field) {
            $what .= '<li><b>' . e($field->label) . '</b> ' . e($field->displayValue($row[$field->name] ?? null)) . '</li>';
        }

        return self::page(
            self::t('delete') . ' ' . $resource->singularLabel(),
            '<p class="back"><a href="/admin/' . e($resource->name) . '/' . (int) $row['id'] . '">'
            . e($resource->label) . '</a></p>'
            // The row's own name is on the page below: "Gifts" is a table, not a thing.
            . self::crumbs([
                ['label' => self::t('admin'), 'href' => '/admin'],
                ['label' => $resource->label, 'href' => '/admin/' . $resource->name],
                ['label' => self::t('delete')],
            ])
            . '<h1>' . e(self::t('delete_question')) . '</h1>'
            . '<ul class="resources">' . $what . '</ul>'
            . '<p class="muted">' . e(self::t('cannot_undo')) . '</p>'
            . '<form method="post" action="/admin/' . e($resource->name) . '/' . (int) $row['id'] . '/delete">'
            . '<input type="hidden" name="' . Csrf::FIELD . '" value="' . e($token) . '">'
            . '<button type="submit" class="danger">' . e(self::t('yes_delete')) . '</button>'
            . '</form>'
            . '<p class="back"><a href="/admin/' . e($resource->name) . '">' . e(self::t('keep')) . '</a></p>',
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
        // An application may supply its own empty choice ("Générique", "No event"):
        // then the generic dash is not added a second time.
        $hasEmpty = false;

        foreach ($field->options as $option) {
            if ((string) $option['value'] === '') {
                $hasEmpty = true;
                break;
            }
        }

        $html = ($field->required() || $hasEmpty) ? '' : '<option value="">—</option>';

        foreach ($field->options as $option) {
            $value = (string) $option['value'];
            $attrs = '';

            foreach ($option as $attr => $attrValue) {
                if (is_string($attr) && preg_match('/^data-[a-z0-9-]+$/', $attr) === 1 && is_scalar($attrValue)) {
                    $attrs .= ' ' . $attr . '="' . e((string) $attrValue) . '"';
                }
            }

            $html .= '<option value="' . e($value) . '"' . $attrs . ($value === $current ? ' selected' : '') . '>'
                . e((string) $option['label']) . '</option>';
        }

        return $html;
    }

    public static function missing(Resource $resource, ?callable $layout = null): string
    {
        return self::page(
            self::t('not_found'),
            '<p class="back"><a href="/admin/' . e($resource->name) . '">' . e($resource->label) . '</a></p>'
            . self::crumbs([
                ['label' => self::t('admin'), 'href' => '/admin'],
                ['label' => $resource->label, 'href' => '/admin/' . $resource->name],
                ['label' => self::t('not_found')],
            ])
            . '<h1>' . e(self::t('missing')) . '</h1><p class="muted">' . e(self::t('missing_hint')) . '</p>',
            $layout,
        );
    }

    /**
     * @param callable(string, string): string|null $layout the application's shell —
     *        a panel that looks like another product is a panel people avoid
     */
    /** @var null|callable(string, array<string, string>): string */
    private static $translator = null;

    /**
     * The panel ships English and lets the application replace it: a panel that answers in
     * the language of the page around it is a panel nobody has to translate twice.
     *
     * @param callable(string, array<string, string>): string $translator
     */
    public static function translator(callable $translator): void
    {
        self::$translator = $translator;
    }

    /** @param array<string, string> $vars */
    public static function translate(string $key, array $vars = []): string
    {
        return self::t($key, $vars);
    }

    /** @param array<string, string> $vars */
    private static function t(string $key, array $vars = []): string
    {
        if (self::$translator !== null) {
            return (self::$translator)($key, $vars);
        }

        $text = self::WORDS[$key] ?? $key;

        foreach ($vars as $name => $value) {
            $text = str_replace(':' . $name, $value, $text);
        }

        return $text;
    }

    /**
     * Where the reader is, and how to step back. A row page reached from a search has no
     * way home without it, and the panel is deep enough for that to matter.
     *
     * @param list<array{label: string, href?: string}> $trail
     */
    private static function crumbs(array $trail): string
    {
        $parts = [];

        foreach ($trail as $step) {
            $parts[] = isset($step['href'])
                ? '<a href="' . e($step['href']) . '">' . e($step['label']) . '</a>'
                : '<span aria-current="page">' . e($step['label']) . '</span>';
        }

        return '<nav class="crumbs" aria-label="' . e(self::t('breadcrumb')) . '">'
            . implode('<span class="sep" aria-hidden="true">›</span>', $parts) . '</nav>';
    }


    /** The English the panel answers in when nobody translates it. */
    private const WORDS = [
        'new' => 'New',
        'edit' => 'Edit',
        'delete' => 'Delete',
        'restore' => 'Restore',
        'save' => 'Save',
        'apply' => 'Apply',
        'actions' => 'Actions',
        'admin' => 'Admin',
        'not_found' => 'Not found',
        'search' => 'Search :label',
        'deleted_label' => 'Deleted :label',
        'delete_selected' => 'Delete selected',
        'showing' => 'Showing at most 50 rows.',
        'saved' => 'Saved.',
        'restored' => 'Restored.',
        'select_all' => 'Select every row on this page',
        'bulk_hint' => 'Tick the rows you mean. A gift is set aside, not erased — it comes back from the bin.',
        'delete_question' => 'Delete this row?',
        'cannot_undo' => 'This cannot be undone.',
        'yes_delete' => 'Yes, delete it',
        'keep' => 'Keep it',
        'missing' => 'No such row',
        'missing_hint' => 'It may have been deleted.',
        'empty' => 'No rows yet.',
        'no_match' => 'Nothing matches “:term”.',
        'kept_one' => ':count row kept: it already carries promises, so it is not deleted. Withdraw them first.',
        'kept_many' => ':count rows kept: they already carry promises, so they are not deleted. Withdraw them first.',
        'row_one' => ':count row',
        'row_many' => ':count rows',
        'lede' => 'Choose a section below to add, edit or remove its items.',
        'deleted' => '— deleted',
        'breadcrumb' => 'Breadcrumb',
        'select_row' => 'Select row :id',
        'always_shown' => 'Always shown',
        'back_to' => 'Back to the :label',
        'upload.drop_one' => 'Drop a file here',
        'upload.drop_many' => 'Drop files here',
        'upload.browse' => 'or click to browse',
        'upload.limit' => ':count / :max',
        'upload.full_one' => 'File selected — remove it to choose another',
        'upload.full_many' => 'Limit reached — remove a file to add another',
        'upload.type' => ':name is not an accepted file type.',
        'upload.size' => ':name exceeds :size.',
        'upload.count' => 'At most :max files.',
        'upload.duplicate' => ':name is already selected.',
        'upload.upload' => ':name was not uploaded correctly.',
        'upload.remove' => 'Remove :name',
    ];

    /** The asset paths a page holding a file field must serve. */
    public const UPLOAD_STYLESHEET = '/assets/admin-uploads.css';
    public const UPLOAD_SCRIPT = '/assets/admin-uploads.js';

    /**
     * The file field: a real file input (works without JavaScript) inside an optional
     * drag-and-drop skin. The input remains the value; admin-uploads.js only fills its
     * DataTransfer and draws the selected-file list.
     */
    private static function uploadField(Field $field, string $id): string
    {
        $multiple = $field->multiple;
        $maxFiles = $multiple ? max(1, $field->maxFiles) : 1;
        $maxBytes = Upload::maxBytes($field->profile, $field->maxBytes);
        $accept = $field->accept !== '' ? $field->accept : Upload::accept($field->profile);
        $name = $field->name . ($multiple ? '[]' : '');
        $size = $maxBytes > 0 ? Upload::humanBytes($maxBytes) : '';
        $limit = self::t('upload.limit', ['count' => '0', 'max' => (string) $maxFiles]);
        $suffix = $size === '' ? '' : ' · ' . $size . ' max';

        $messages = ' data-full-title="' . e(self::t($multiple ? 'upload.full_many' : 'upload.full_one')) . '"'
            . ' data-msg-type="' . e(self::t('upload.type', ['name' => ':name'])) . '"'
            . ' data-msg-size="' . e(self::t('upload.size', ['name' => ':name', 'size' => ':size'])) . '"'
            . ' data-msg-count="' . e(self::t('upload.count', ['max' => ':max'])) . '"'
            . ' data-msg-duplicate="' . e(self::t('upload.duplicate', ['name' => ':name'])) . '"'
            . ' data-msg-remove="' . e(self::t('upload.remove', ['name' => ':name'])) . '"';

        $input = '<input class="uploadinput" type="file" id="' . e($id) . '" name="' . e($name) . '"'
            . ($accept === '' ? '' : ' accept="' . e($accept) . '"')
            . ($multiple ? ' multiple' : '')
            . ' data-upload-input>';

        $copy = '<span class="uploadcopy" aria-hidden="true">'
            . '<span class="uploadicon"><svg viewBox="0 0 48 48" role="img" focusable="false">'
            . '<rect x="6" y="10" width="36" height="28" rx="7" class="upload-frame"/>'
            . '<circle cx="16" cy="19" r="3" class="upload-dot"/>'
            . '<path d="M10 34l10-9 7 6 5-4 6 6" class="upload-line"/>'
            . '</svg></span>'
            . '<span class="uploadwords"><strong class="uploadtitle">'
            . e(self::t($multiple ? 'upload.drop_many' : 'upload.drop_one')) . '</strong>'
            . '<span class="uploadbrowse">' . e(self::t('upload.browse')) . '</span></span>'
            . '<span class="uploadcount" data-upload-limit>' . e($limit . $suffix) . '</span>'
            . '</span>';

        return '<div class="uploadwrap" data-upload-wrap data-max-files="' . $maxFiles . '"'
            . ' data-max-bytes="' . $maxBytes . '" data-limit-suffix="' . e($suffix) . '" data-accept="' . e($accept) . '"' . $messages . '>'
            . '<div class="uploadfield" data-upload>' . $copy . $input . '</div>'
            . '<ul class="uploadlist" data-upload-list hidden></ul>'
            . '<p class="uploaderror" data-upload-error role="alert" hidden></p>'
            . '</div>';
    }

    private static function page(string $title, string $content, ?callable $layout = null): string
    {
        // The application's panel name is also the suffix of every other page title;
        // when the page is the panel itself, do not repeat it.
        $documentTitle = $title === self::t('admin') ? $title : $title . ' — ' . self::t('admin');

        if ($layout !== null) {
            return $layout($documentTitle, $content);
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . e($documentTitle) . '</title>'
            . '<link rel="stylesheet" href="/admin.css"></head>'
            . '<body><main>' . $content . '</main></body></html>';
    }
}
