<?php

declare(strict_types=1);

/**
 * The create form: where its values come from, and what must never be lost.
 *
 * Run: php8.6 packages/admin/tests/views.php
 */

use Wispr\Admin\Field;
use Wispr\Admin\Resource;
use Wispr\Admin\Views;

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

exit($h->report());
