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

exit($h->report());
