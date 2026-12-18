<?php

declare(strict_types=1);

/**
 * The panel: what it refuses, and the four things it does.
 *
 * Run: php packages/admin/tests/panel.php
 */

require __DIR__ . '/Harness.php';
require __DIR__ . '/bootstrap.php';

use Wispr\Admin\Field;
use Wispr\Admin\Panel;
use Wispr\Admin\Resource;
use Wispr\Database\Connection;
use Wispr\HttpError;
use Wispr\Request;

$harness = new Harness();

$db = Connection::sqlite(':memory:');
$db->schema()->create('gifts', static function (Wispr\Database\Table $t): void {
    $t->id();
    $t->string('name', 200);
    $t->integer('price_cents');
    $t->integer('owner_id')->nullable();
    $t->timestamp('created_at')->nullable();
});

$db->schema()->create('owned_items', static function (Wispr\Database\Table $t): void {
    $t->id();
    $t->string('name', 200);
    $t->integer('owner_id')->nullable();
    $t->timestamp('created_at')->nullable();
});

$resource = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required', 'max:200']),
        new Field('price_cents', 'Price', 'money'),
    ],
    columns: ['name', 'price_cents'],
);

$panel = (new Panel($db))->add($resource);

$status = static function (callable $fn): ?string {
    try {
        $fn();
    } catch (HttpError $e) {
        return $e->errorCode;
    }

    return null;
};

echo "nobody enters without a gate\n";
$harness->ok('a panel with no gate refuses everyone', $status(static fn () => $panel->authorize(Request::create('GET', '/admin'))) === 'E_ADMIN_UNAUTHORIZED');

$panel->allow(static fn (): bool => false);

$harness->ok('a gate that says no refuses', $status(static fn () => $panel->authorize(Request::create('GET', '/admin'))) === 'E_ADMIN_UNAUTHORIZED');

$panel->allow(static fn (): bool => true);

$harness->ok('a gate that says yes lets through', $status(static fn () => $panel->authorize(Request::create('GET', '/admin'))) === null);

echo "\nthe registry is the whitelist\n";
$harness->ok('an unknown resource is a 404, never a table name', $status(static fn () => $panel->resource('users')) === 'E_ADMIN_UNKNOWN_RESOURCE');

echo "\nvalidation happens before SQL\n";
$invalid = $panel->create($resource, ['name' => '', 'price_cents' => '10,00']);
$harness->ok('a required field is refused', isset($invalid['errors']['name']) && $invalid['id'] === null);
$harness->ok('and nothing was written', $db->table('gifts')->count() === 0);

$created = $panel->create($resource, ['name' => 'A pan', 'price_cents' => '89,50']);
$harness->ok('a valid row is created', $created['errors'] === [] && $created['id'] === 1);
$harness->ok('money is stored in cents', (int) $db->table('gifts')->first()['price_cents'] === 8950);

echo "\nupdate and delete\n";
$updated = $panel->update($resource, 1, ['name' => 'A bigger pan', 'price_cents' => '120']);
$harness->ok('an update changes the row', $updated['errors'] === [] && $db->table('gifts')->first()['name'] === 'A bigger pan');

$panel->delete($resource, 1);
$harness->ok('a delete removes it', $db->table('gifts')->count() === 0);

echo "\ncolumns cannot be invented\n";
$owned = new Resource(
    name: 'owned',
    table: 'owned_items',
    label: 'Owned',
    fields: [
        new Field('name', 'Name', 'text', ['required']),
        new Field('owner_id', 'Owner', 'select', ['required'], [
            ['value' => 4, 'label' => 'Kevin (@kevin)'],
            ['value' => 9, 'label' => 'Gru (@gru)'],
        ]),
    ],
    columns: ['name', 'owner_id'],
);

$accepted = $panel->create($owned, ['name' => 'A pan', 'owner_id' => '9']);
$harness->ok('a select writes a listed value', $accepted['errors'] === [] && $accepted['id'] !== null);

$forged = $panel->create($owned, ['name' => 'A pan', 'owner_id' => '77']);
$harness->ok('and refuses one nobody listed', isset($forged['errors']['owner_id']));

$harness->ok('a bad field name is refused at declaration', $status(static fn () => (new Resource('x', 'gifts', 'X', [new Field('not a column', 'Bad')], ['not a column']))->fieldsByName()) === 'E_ADMIN_FIELD_INVALID');

echo "\nan empty optional field can still be a value\n";

// A NOT NULL text column needs something to write, and `null` is not something. The
// default says what an empty optional field becomes — '' for a link nobody gave.
$db->schema()->create('notes', static function (Wispr\Database\Table $t): void {
    $t->id();
    $t->text('body');
    $t->timestamp('created_at')->nullable();
});

$note = new Resource(
    name: 'notes',
    table: 'notes',
    label: 'Notes',
    fields: [new Field('body', 'Body', 'text', default: '')],
    columns: ['body'],
);

$blank = $panel->create($note, ['body' => '']);
$harness->ok('an empty optional field takes its default', $blank['errors'] === [], implode(', ', $blank['errors']));
$harness->ok('and the row carries an empty string, not null',
    $db->table('notes')->where('id', $blank['id'])->first()['body'] === '');

echo "\nserver-owned defaults fill what the form never sends\n";

// A public identifier has no field in the form: the resource fills it on insert, and a
// callable is called per row so two rows never share the identifier the first one got.
$db->schema()->create('tickets', static function (Wispr\Database\Table $t): void {
    $t->id();
    $t->string('label', 100);
    $t->string('public_id', 26);
    $t->string('state', 12);
    $t->timestamp('created_at')->nullable();
});

$ticket = new Resource(
    name: 'tickets',
    table: 'tickets',
    label: 'Tickets',
    fields: [new Field('label', 'Label', 'text', ['required'])],
    columns: ['label'],
    defaults: ['public_id' => static fn (): string => bin2hex(random_bytes(13)), 'state' => 'open'],
);

$one = $panel->create($ticket, ['label' => 'One']);
$two = $panel->create($ticket, ['label' => 'Two']);
$firstRow = $db->table('tickets')->where('id', $one['id'])->first();
$secondRow = $db->table('tickets')->where('id', $two['id'])->first();
$harness->ok('a default is written with the row', strlen((string) $firstRow['public_id']) === 26 && $firstRow['state'] === 'open');
$harness->ok('a callable default runs per row', $firstRow['public_id'] !== $secondRow['public_id']);
$sent = $panel->create($ticket, ['label' => 'Three', 'public_id' => 'chosen-by-the-form', 'state' => 'closed']);
$thirdRow = $db->table('tickets')->where('id', $sent['id'])->first();
$harness->ok('a column nobody declared a field for is never taken from the request',
    $thirdRow['public_id'] !== 'chosen-by-the-form' && strlen((string) $thirdRow['public_id']) === 26 && $thirdRow['state'] === 'open');

echo "\nthe application can act on a written row\n";

// Copying a picture, indexing a text: the panel knows nothing about what a row means,
// so it offers seams and the application fills them.
$seen = [];
$hooked = (new Panel($db))->add($resource)->allow(static fn (): bool => true)
    ->afterWrite(static function (string $name, int $id, array $values) use (&$seen): void {
        $seen[] = ['write', $name, $id, $values['name'] ?? null];
    })
    ->afterDelete(static function (string $name, int $id, ?array $row) use (&$seen): void {
        $seen[] = ['delete', $name, $id, $row['name'] ?? null];
    });

$made = $hooked->create($resource, ['name' => 'Hooked pan', 'price_cents' => '5,00']);
$harness->ok('afterWrite sees the new row', $seen[0] === ['write', 'gifts', $made['id'], 'Hooked pan']);

$hooked->update($resource, (int) $made['id'], ['name' => 'Hooked pan 2', 'price_cents' => '6,00']);
$harness->ok('and the update', end($seen) === ['write', 'gifts', $made['id'], 'Hooked pan 2']);

$hooked->delete($resource, (int) $made['id']);
$harness->ok('afterDelete hands back the row it removed', end($seen) === ['delete', 'gifts', $made['id'], 'Hooked pan 2']);

echo "\na link is not a sentence\n";

// The first version capped every field at 255 characters; a real Amazon address is
// longer than that, and the form refused it with a message about a limit nobody set.
$db->schema()->create('links', static function (Wispr\Database\Table $t): void {
    $t->id();
    $t->text('url');
    $t->timestamp('created_at')->nullable();
});

$link = new Resource(
    name: 'links',
    table: 'links',
    label: 'Links',
    fields: [new Field('url', 'Link', 'url', ['required'])],
    columns: ['url'],
);

$long = 'https://www.amazon.fr/LENCENT-Transmetteur-Bluetooth-Adaptateur/dp/B0BTYCRJSS/ref=sr_1_1_sspa?'
    . str_repeat('crid=2WQ8ZK4M9PLQV&', 12) . 'th=1';
$accepted = $panel->create($link, ['url' => $long]);
$harness->ok('a link longer than 255 characters is written', mb_strlen($long) > 255 && $accepted['errors'] === []);
$harness->ok('and stored whole', ($db->table('links')->where('id', $accepted['id'])->first()['url'] ?? '') === $long);

$absurd = $panel->create($link, ['url' => 'https://example.test/' . str_repeat('a', 2100)]);
$harness->ok('but not one of two thousand', isset($absurd['errors']['url']));

echo "\nthe panel is personal: an owner sees, edits and deletes their own rows\n";

// A signed-in visitor is not an administrator. The scope is applied by one query
// builder, so a new operation cannot forget it.
$personal = new Resource(
    name: 'owned',
    table: 'owned_items',
    label: 'Owned',
    fields: [new Field('name', 'Name', 'text', ['required'])],
    columns: ['name'],
    ownerColumn: 'owner_id',
);

$kin = (new Panel($db))->add($personal)->allow(static fn (): bool => true)->scope(static fn (): int => 4);
$gru = (new Panel($db))->add($personal)->allow(static fn (): bool => true)->scope(static fn (): int => 9);

$kinRow = $kin->create($personal, ['name' => "Kevin's pan", 'owner_id' => '9']);
$gruRow = $gru->create($personal, ['name' => "Gru's pan"]);

$harness->ok('a forged owner in the request is ignored', (int) $db->table('owned_items')->where('id', $kinRow['id'])->first()['owner_id'] === 4);
$harness->ok('the panel writes its own owner', (int) $db->table('owned_items')->where('id', $gruRow['id'])->first()['owner_id'] === 9);
$harness->ok('one owner sees one row', count($kin->rows($personal)) === 1 && $kin->rows($personal)[0]['name'] === "Kevin's pan");
$harness->ok('and counts one row', $kin->count($personal) === 1);
$harness->ok("somebody else's row is not found", $kin->find($personal, (int) $gruRow['id']) === null);
$harness->ok('and an update through it changes nothing', $kin->update($personal, (int) $gruRow['id'], ['name' => 'Stolen'])['errors'] === []
    && $db->table('owned_items')->where('id', $gruRow['id'])->first()['name'] === "Gru's pan");

$kin->delete($personal, (int) $gruRow['id']);
$harness->ok('and a delete leaves it standing', $db->table('owned_items')->where('id', $gruRow['id'])->first() !== null);

$nobody = (new Panel($db))->add($personal)->allow(static fn (): bool => true);
$harness->ok('a personal resource with nobody behind it is refused, not shown', $status(static fn () => $nobody->rows($personal)) === 'E_ADMIN_UNAUTHORIZED');

echo "\na table without created_at is not asked for one\n";
$db->schema()->create('lookups', static function (Wispr\Database\Table $t): void {
    $t->id();
    $t->string('name', 80);
});

$lookup = new Resource(
    name: 'lookups',
    table: 'lookups',
    label: 'Lookups',
    fields: [new Field('name', 'Name', 'text', ['required'])],
    columns: ['name'],
    timestamped: false,
);

$made = $nobody->create($lookup, ['name' => 'Anniversaires']);
$harness->ok('no created_at is invented for it', $made['errors'] === [] && $db->table('lookups')->count() === 1);

echo "\nthe panel can wear the application's shell\n";
$wrapped = (new Panel($db))->add($personal)->layout(static fn (string $title, string $content): string => '<shell>' . $title . '</shell>');
$html = Wispr\Admin\Views::index($wrapped, [], $wrapped->layoutFor());
$harness->ok('a layout replaces the standalone document', str_starts_with($html, '<shell>') && !str_contains($html, '<!doctype html>'));
$harness->ok('with no layout it is still a document of its own', str_contains(Wispr\Admin\Views::index($wrapped, []), '<!doctype html>'));

// The list is the screen people see most, and it was the one left out: its content
// arrived without the shell, so the title sat on the left edge at 25px.
$listed = Wispr\Admin\Views::list($personal, [], 'tok', null, $wrapped->layoutFor());
$harness->ok('the list wears the shell too', str_starts_with($listed, '<shell>'));

echo "\nsome rows refuse to be deleted, and the batch asks first\n";
// A guard is a rule the panel cannot know: the application says which rows are protected,
// and a batch asks about all of them before it deletes the first.
$db->table('gifts')->insert(['name' => 'Pledged pan', 'price_cents' => 100]);
$db->table('gifts')->insert(['name' => 'Free pan', 'price_cents' => 100]);
$pledgedId = (int) $db->table('gifts')->where('name', 'Pledged pan')->first()['id'];
$freeId = (int) $db->table('gifts')->where('name', 'Free pan')->first()['id'];

$guarded = (new Panel($db))->add($resource)->allow(static fn (): bool => true)
    ->beforeDelete(static function (Resource $definition, int $id, ?array $row): void {
        if (($row['name'] ?? '') === 'Pledged pan') {
            throw new HttpError(409, 'E_TEST_PLEDGED', 'That row carries a promise.', 'Withdraw it first.');
        }
    });

$refused = null;

try {
    $guarded->delete($resource, $pledgedId);
} catch (HttpError $e) {
    $refused = $e->errorCode;
}

$harness->ok('a guarded row throws its own code', $refused === 'E_TEST_PLEDGED');
$harness->ok('and it is still there', $db->table('gifts')->where('id', $pledgedId)->first() !== null);

$alsoRefused = null;

try {
    $guarded->assertDeletable($resource, $pledgedId);
} catch (HttpError $e) {
    $alsoRefused = $e->errorCode;
}

$harness->ok('the batch asks before it starts', $alsoRefused === 'E_TEST_PLEDGED');
$harness->ok('a row nobody guards passes the question', $guarded->assertDeletable($resource, $freeId) === null);

$guarded->delete($resource, $freeId);
$harness->ok('and the unguarded one goes', $db->table('gifts')->where('id', $freeId)->first() === null);

/* ---------------------------------------------------------------- files -- */

echo "\nfile fields: stored through the callback, never as text\n";

$seen = null;
$withFile = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required', 'max:200']),
        new Field('price_cents', 'Price', 'money'),
        new Field('image_local', 'Photo', 'file', [], store: static function (int $id, array $file, ?array $row) use (&$seen): string {
            $seen = ['id' => $id, 'name' => $file['name'] ?? '', 'has_row' => $row !== null];

            return '';
        }),
    ],
    columns: ['name', 'price_cents'],
);
$filePanel = (new Panel($db))->add($withFile);
$fileCreated = $filePanel->create($withFile, ['name' => 'Photo pan', 'price_cents' => '5,00'], ['image_local' => ['name' => 'photo.png', 'error' => UPLOAD_ERR_OK]]);
$harness->ok('the store callback receives the new id and upload', $fileCreated['errors'] === [] && $seen === ['id' => $fileCreated['id'], 'name' => 'photo.png', 'has_row' => true]);
$harness->ok('the file name is not written as a column value', $db->table('gifts')->where('id', $fileCreated['id'])->first()['image_local'] ?? null === null);

$refusedFile = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required', 'max:200']),
        new Field('price_cents', 'Price', 'money'),
        new Field('image_local', 'Photo', 'file', [], store: static fn (int $id, array $file, ?array $row): string => 'Image refused.'),
    ],
    columns: ['name'],
);
$before = $db->table('gifts')->count();
$refund = (new Panel($db))->add($refusedFile)->create($refusedFile, ['name' => 'Bad photo', 'price_cents' => '2,00'], ['image_local' => ['name' => 'x.txt', 'error' => UPLOAD_ERR_OK]]);
$harness->ok('a refused upload reports the field error', ($refund['errors']['image_local'] ?? '') === 'Image refused.' && $refund['id'] === null);
$harness->ok('and a refused upload leaves no orphan row', $db->table('gifts')->count() === $before);

echo "\nmultiple uploads and server-side profiles\n";

$tmp = sys_get_temp_dir() . '/wispr-admin-files-' . bin2hex(random_bytes(4));
mkdir($tmp, 0o700, true);
$textA = $tmp . '/a.txt';
$textB = $tmp . '/b.txt';
$pdfFile = $tmp . '/notice.pdf';
file_put_contents($textA, "Bonjour\n");
file_put_contents($textB, "Deuxième fichier\n");
file_put_contents($pdfFile, "%PDF-1.4\n% test\n");

$stored = [];
$multiResource = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required', 'max:200']),
        new Field('price_cents', 'Price', 'money'),
        new Field('photos', 'Photos', 'file', [], profile: \Wispr\Admin\Upload::TEXT, multiple: true, maxFiles: 2, store: static function (int $id, array $file, ?array $row) use (&$stored): string {
            $stored[] = (string) $file['name'];

            return '';
        }),
    ],
    columns: ['name'],
);
$multiPanel = (new Panel($db))->add($multiResource);
$nested = [
    'name' => ['a.txt', 'b.txt'],
    'type' => ['text/plain', 'text/plain'],
    'tmp_name' => [$textA, $textB],
    'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
    'size' => [filesize($textA), filesize($textB)],
];
$many = $multiPanel->create($multiResource, ['name' => 'Two notes', 'price_cents' => '3,00'], ['photos' => $nested]);
$harness->ok('a multiple upload reaches store once per file', $many['errors'] === [] && $stored === ['a.txt', 'b.txt'], implode(', ', $many['errors']));

$stored = [];
$tooMany = $multiPanel->create($multiResource, ['name' => 'Three notes', 'price_cents' => '3,00'], ['photos' => [
    'name' => ['a.txt', 'b.txt', 'c.txt'],
    'type' => ['text/plain', 'text/plain', 'text/plain'],
    'tmp_name' => [$textA, $textB, $textA],
    'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK, UPLOAD_ERR_OK],
    'size' => [filesize($textA), filesize($textB), filesize($textA)],
]]);
$harness->ok('more files than maxFiles is refused before store', isset($tooMany['errors']['photos']) && str_contains($tooMany['errors']['photos'], '2') && $stored === []);
$harness->ok('and the refused create leaves no row', (int) $db->table('gifts')->where('name', 'Three notes')->count() === 0);

$pdfOnly = new Resource(
    name: 'gifts',
    table: 'gifts',
    label: 'Gifts',
    fields: [
        new Field('name', 'Name', 'text', ['required']),
        new Field('price_cents', 'Price', 'money'),
        new Field('document', 'Document', 'file', [], profile: \Wispr\Admin\Upload::PDF, store: static fn (int $id, array $file, ?array $row): string => ''),
    ],
    columns: ['name'],
);
$pdfPanel = (new Panel($db))->add($pdfOnly);
$badType = $pdfPanel->create($pdfOnly, ['name' => 'Bad doc', 'price_cents' => '1,00'], ['document' => [
    'name' => 'note.pdf', 'type' => 'application/pdf', 'tmp_name' => $textA, 'error' => UPLOAD_ERR_OK, 'size' => filesize($textA),
]]);
$harness->ok('a text file sent to the PDF profile is refused by its bytes', isset($badType['errors']['document']) && str_contains($badType['errors']['document'], 'accepted file type'));
$goodPdf = $pdfPanel->create($pdfOnly, ['name' => 'Good doc', 'price_cents' => '1,00'], ['document' => [
    'name' => 'notice.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdfFile, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdfFile),
]]);
$harness->ok('a real PDF passes the profile', $goodPdf['errors'] === [], implode(', ', $goodPdf['errors']));

foreach (['a.txt', 'b.txt', 'notice.pdf'] as $name) {
    @unlink($tmp . '/' . $name);
}
@rmdir($tmp);

exit($harness->report());
