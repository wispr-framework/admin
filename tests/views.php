<?php

declare(strict_types=1);

/**
 * The create form: where its values come from, and what must never be lost.
 *
 * Run: php8.6 packages/admin/tests/views.php
 */

use Wispr\Admin\Field;
use Wispr\Admin\Panel;
use Wispr\Admin\Resource;
use Wispr\Admin\Views;
use Wispr\Database\Connection;

require __DIR__ . '/Harness.php';
require __DIR__ . '/bootstrap.php';

$h = new Harness();

$resource = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required']),
        new Field('url', 'URL', 'text', ['url']),
        new Field('description', 'Description', 'textarea'),
    ],
    columns: ['name', 'url'],
);

$form = Views::form($resource, null, [], 'token-123', ['url' => 'https://example.com/pan']);
$h->ok('an empty create form is still a form', str_contains($form, '<form'));
$h->ok('a default reaches its input', str_contains($form, 'value="https://example.com/pan"'));
$h->ok('a field without a default stays empty', str_contains($form, 'name="name" type="text" value=""'));

$hostile = Views::form($resource, null, [], 'token-123', ['url' => '"><script>alert(1)</script>']);
$h->ok('a default is escaped', !str_contains($hostile, '<script>') && str_contains($hostile, '&quot;&gt;&lt;script&gt;'));

$failed = Views::form($resource, null, ['name' => 'Required.'], 'token-123', [], [
    'name' => 'Cast-iron pan',
    'url' => 'https://example.com/pan',
]);

$h->ok('a form with errors shows the error', str_contains($failed, 'Required.'));
$h->ok('and keeps what the user typed', str_contains($failed, 'value="Cast-iron pan"'));
$h->ok('for every field, not just the first', str_contains($failed, 'value="https://example.com/pan"'));

$row = ['id' => 7, 'name' => 'Wool scarf', 'url' => 'https://example.com/scarf', 'description' => 'Soft'];
$edit = Views::form($resource, $row, [], 'token-123');
$h->ok('an edit form is filled from the row', str_contains($edit, 'value="Wool scarf"'));
$h->ok('a textarea keeps its content', str_contains($edit, '>Soft</textarea>'));
$h->ok('the action points at the row', str_contains($edit, 'action="/admin/gifts/7"'));

$struct = Views::form($resource, $row, ['name' => 'Too long.'], 'token-123', [], ['name' => 'New name']);
$h->ok('what the user typed wins over the stored row', str_contains($struct, 'value="New name"'));

/* ---------------------------------------------------- a select, not an id -- */

$withSelect = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required']),
        new Field('owner_id', 'Owner', 'select', ['required'], [
            ['value' => 4, 'label' => 'Kevin (@kevin)'],
            ['value' => 9, 'label' => 'Gru (@gru)'],
        ]),
        new Field('event_id', 'Event', 'select', [], [
            ['value' => 2, 'label' => 'Christmas 2026'],
        ]),
    ],
    columns: ['name', 'owner_id'],
);

$selectForm = Views::form($withSelect, ['id' => 3, 'name' => 'Pan', 'owner_id' => 9, 'event_id' => null], [], 'token-123');
$h->ok('a select is rendered as a select', str_contains($selectForm, '<select id="f-owner_id" name="owner_id">'));
$h->ok('with the stored value marked', str_contains($selectForm, '<option value="9" selected>Gru (@gru)</option>'));
preg_match('~<select id="f-owner_id".*?</select>~s', $selectForm, $ownerSelect);
$h->ok('a required select offers no empty choice', ($ownerSelect[0] ?? '') !== '' && !str_contains($ownerSelect[0], '<option value="">'));
$h->ok('an optional one offers it first', str_contains($selectForm, '<select id="f-event_id" name="event_id"><option value="">—</option>'));

$listed = Views::list($withSelect, [['id' => 3, 'name' => 'Pan', 'owner_id' => 9]], 'token-123');
$h->ok('the list shows the label, not the number', str_contains($listed, 'Gru (@gru)') && !str_contains($listed, '>9<'));

$hole = new Field('owner_id', 'Owner', 'select', [], [['value' => 4, 'label' => 'Kevin (@kevin)']]);
$h->ok('a value nobody listed is refused', $hole->clean('77')['error'] !== null);
$h->ok('a listed one is kept as its declared type', $hole->clean('4')['value'] === 4);
$h->ok('an empty optional select stores nothing', $hole->clean('')['value'] === null);

$index = Views::index((new Panel(Connection::sqlite(':memory:')))->add($withSelect), ['gifts' => 11]);
$h->ok('the index counts the rows', str_contains($index, '11 rows'));
$h->ok('and never repeats the label as the table name', !str_contains($index, 'Gifts gifts'));

// Deleting a row from the row itself: the row you look at is the row you may remove.
$edit = Views::form($withSelect, ['id' => 7, 'name' => 'A pan'], [], 'tok');
$h->ok('the edit page offers to delete the row', str_contains($edit, '/admin/' . $withSelect->name . '/7/delete'));
$h->ok('a create page offers no delete', !str_contains(Views::form($withSelect, null, [], 'tok'), '/delete'));
$confirm = Views::confirmDelete($withSelect, ['id' => 7, 'name' => 'A pan'], 'tok');
$h->ok('the confirmation names the row', str_contains($confirm, 'A pan'));
$h->ok('the confirmation posts, it does not link', str_contains($confirm, 'method="post"'));
$h->ok('no popup anywhere: a CSP would eat it', !str_contains(
    Views::list($withSelect, [['id' => 7, 'name' => 'A pan']], 'tok'), 'onsubmit'));

// A list-only column: trusted HTML for the cell, never a form input, never writable.
$thumbRes = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required']),
        new Field('thumb', 'Photo', 'text', listedOnly: true, display: static fn (mixed $v, array $row): string => '<span class="thumb-sm">' . htmlspecialchars((string) $row['name'], ENT_QUOTES) . '</span>'),
    ],
    columns: ['thumb', 'name'],
);
$thumbList = Views::list($thumbRes, [['id' => 1, 'name' => 'Lamp']], 'tok');
$h->ok('a listed-only cell renders its display HTML', str_contains($thumbList, '<span class="thumb-sm">Lamp</span>'));
$h->ok('and is absent from the form', !str_contains(Views::form($thumbRes, null, [], 'tok'), 'name="thumb"'));
$h->ok('and is never writable', !array_key_exists('thumb', $thumbRes->fieldsByName()));

// A file field: the form must be multipart, offer a file picker with accept, and
// never write the stored file name into a text input.
$fileRes = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required']),
        new Field('image_local', 'Photo', 'file', [], accept: 'image/png,image/webp'),
    ],
    columns: ['name'],
);
$fileForm = Views::form($fileRes, ['id' => 3, 'name' => 'Lamp', 'image_local' => '01ID-abcdef012345.webp'], [], 'tok');
$h->ok('a form with a file field is multipart', str_contains($fileForm, 'enctype="multipart/form-data"'));
$h->ok('the file input carries its accept list', str_contains($fileForm, 'type="file"') && str_contains($fileForm, 'accept="image/png,image/webp"'));
$h->ok('a normal form stays urlencoded', !str_contains(Views::form($resource, null, [], 'tok'), 'multipart/form-data'));
$h->ok('a stored file name is not a text value', !str_contains($fileForm, 'value="01ID-abcdef012345.webp"') && !str_contains($fileForm, 'type="text" value="01ID'));
$deleteInForm = Views::form($fileRes, ['id' => 3, 'name' => 'Lamp'], [], 'tok');
$h->ok('the Save and Delete actions share one footer line inside the form',
    str_contains($deleteInForm, '<div class="form-actions"><button type="submit">Save</button>')
    && str_contains($deleteInForm, '/delete">Delete</a></div></form>'));
$h->ok('a create form has no Delete in its footer',
    !str_contains(Views::form($fileRes, null, [], 'tok'), '/delete'));
$h->ok('a file field carries the progressive upload wrapper and its assets',
    str_contains($fileForm, 'data-upload-wrap') && str_contains($fileForm, 'data-upload-input')
    && str_contains($fileForm, 'admin-uploads.css') && str_contains($fileForm, 'admin-uploads.js')
    && str_contains($fileForm, 'data-max-files="1"') && !str_contains($fileForm, 'multiple'));

$multiUploadRes = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required']),
        new Field('photos', 'Photos', 'file', [], profile: \Wispr\Admin\Upload::IMAGE, multiple: true, maxFiles: 4),
    ],
    columns: ['name'],
);
$multiForm = Views::form($multiUploadRes, null, [], 'tok');
$h->ok('a multiple file field posts an array and offers multiple',
    str_contains($multiForm, 'name="photos[]"') && str_contains($multiForm, ' multiple')
    && str_contains($multiForm, 'data-max-files="4"'));
$h->ok('the profile supplies the accept hint and byte bound',
    str_contains($multiForm, 'accept="image/jpeg,image/png,image/webp,image/gif,image/avif"')
    && str_contains($multiForm, 'data-max-bytes="5242880"'));
$h->ok('upload assets are emitted once even with two file fields',
    substr_count($multiForm, 'admin-uploads.js') === 1 && substr_count($multiForm, 'admin-uploads.css') === 1);
$h->ok('the upload copy uses the field singular/multiple wording',
    str_contains($multiForm, 'Files') || str_contains(strtolower($multiForm), 'drop files'));

// A translator drives every visible word of the panel, including the headings and
// suffixes that used to be English-only.
Wispr\Admin\Views::translator(static function (string $key, array $vars = []): string {
    $words = [
        'admin' => 'Gestion',
        'new' => 'Nouveau',
        'edit' => 'Modifier',
        'delete' => 'Supprimer',
        'row_one' => ':count ligne',
        'row_many' => ':count lignes',
        'lede' => 'Ce que cette application déclare.',
        'breadcrumb' => 'Fil d’Ariane',
    ];
    $text = $words[$key] ?? $key;

    foreach ($vars as $name => $value) {
        $text = str_replace(':' . $name, (string) $value, $text);
    }

    return $text;
});
$translatedForm = Views::form($fileRes, null, [], 'tok');
$h->ok('the form heading and crumbs use the translator', str_contains($translatedForm, 'Nouveau Gifts') && str_contains($translatedForm, 'Gestion'));
$pdo = Connection::sqlite(':memory:');
$pdo->pdo()->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
$panelForIndex = (new Panel($pdo))->add(new Resource(name: 't', table: 't', label: 'Choses', fields: [new Field('name', 'Nom')], columns: ['name']));
$translatedIndex = Views::index($panelForIndex, ['t' => 2]);
$h->ok('the index heading, lede and row count are translated',
    str_contains($translatedIndex, '<h1>Gestion</h1>') && str_contains($translatedIndex, 'Ce que cette application déclare.')
    && str_contains($translatedIndex, '2 lignes') && str_contains($translatedIndex, 'Fil d’Ariane'));
Wispr\Admin\Views::translator(static fn (string $key, array $vars = []): string => $key);

exit($h->report());
