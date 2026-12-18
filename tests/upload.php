<?php

declare(strict_types=1);

/**
 * Upload profiles: read the bytes, bound the size, refuse the rest.
 *
 * Run: php8.6 packages/admin/tests/upload.php
 */

require __DIR__ . '/Harness.php';
require __DIR__ . '/bootstrap.php';

use Wispr\Admin\Upload;

$h = new Harness();
$dir = sys_get_temp_dir() . '/wispr-upload-' . bin2hex(random_bytes(5));
mkdir($dir, 0o700, true);
$written = [];

function fixture(string $dir, string $name, string $bytes, int $error = UPLOAD_ERR_OK, array &$written): array
{
    $path = $dir . '/' . $name;

    if ($error === UPLOAD_ERR_OK) {
        file_put_contents($path, $bytes);
        $written[] = $path;
    }

    return [
        'name' => $name,
        'type' => 'application/octet-stream',
        'tmp_name' => $path,
        'error' => $error,
        'size' => $error === UPLOAD_ERR_OK ? strlen($bytes) : 0,
    ];
}

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII=');
$pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
$text = "Bonjour à tous\nDeuxième ligne.\n";

echo "images\n";
$h->ok('a real PNG is accepted', Upload::check(fixture($dir, 'one.png', $png, UPLOAD_ERR_OK, $written), Upload::IMAGE) === '');
$h->ok('bytes that are not an image are refused', Upload::check(fixture($dir, 'fake.png', 'not an image', UPLOAD_ERR_OK, $written), Upload::IMAGE) === 'type');
$h->ok('an image over the bound is refused', Upload::check(fixture($dir, 'wide.png', $png, UPLOAD_ERR_OK, $written), Upload::IMAGE, 10) === 'size');
$h->ok('the image profile caps at 5 MB by default', Upload::maxBytes(Upload::IMAGE) === 5_242_880);

echo "\nPDF\n";
$h->ok('a PDF with the %PDF- header is accepted', Upload::check(fixture($dir, 'notice.pdf', $pdf, UPLOAD_ERR_OK, $written), Upload::PDF) === '');
$h->ok('HTML renamed to .pdf is refused', Upload::check(fixture($dir, 'notice.pdf', '<html>not a pdf</html>', UPLOAD_ERR_OK, $written), Upload::PDF) === 'type');
$h->ok('a PDF over its bound is refused', Upload::check(fixture($dir, 'notice.pdf', $pdf, UPLOAD_ERR_OK, $written), Upload::PDF, 5) === 'size');
$h->ok('the PDF profile caps at 10 MB by default', Upload::maxBytes(Upload::PDF) === 10_485_760);

echo "\ntext\n";
$h->ok('valid UTF-8 text is accepted', Upload::check(fixture($dir, 'note.txt', $text, UPLOAD_ERR_OK, $written), Upload::TEXT) === '');
$h->ok('invalid UTF-8 is refused', Upload::check(fixture($dir, 'bad.txt', "bad \xC3\x28", UPLOAD_ERR_OK, $written), Upload::TEXT) === 'type');
$h->ok('a NUL byte is refused', Upload::check(fixture($dir, 'nul.txt', "a\0b", UPLOAD_ERR_OK, $written), Upload::TEXT) === 'type');
$h->ok('the text profile caps at 1 MB by default', Upload::maxBytes(Upload::TEXT) === 1_048_576);

echo "\ntransport and misconfiguration\n";
$h->ok('a failed upload is refused', Upload::check(fixture($dir, 'missing.png', '', UPLOAD_ERR_CANT_WRITE, $written), Upload::IMAGE) === 'upload');
$h->ok('an oversized PHP upload says size', Upload::check(fixture($dir, 'big.png', '', UPLOAD_ERR_INI_SIZE, $written), Upload::IMAGE) === 'size');
$h->ok('a missing temporary file is refused', Upload::check(['name' => 'ghost.png', 'error' => UPLOAD_ERR_OK, 'tmp_name' => $dir . '/nope'], Upload::IMAGE) === 'upload');
$h->ok('no profile with no bound accepts any bytes', Upload::check(fixture($dir, 'any.bin', "\x00\x01", UPLOAD_ERR_OK, $written)) === '');
$h->ok('no profile still enforces an explicit bound', Upload::check(fixture($dir, 'any.bin', '12345678', UPLOAD_ERR_OK, $written), '', 4) === 'size');
$h->ok('an unknown profile is a configuration error', (static function (): bool {
    try {
        Upload::check(['name' => 'x', 'error' => UPLOAD_ERR_OK, 'tmp_name' => '/nope'], 'video');
    } catch (InvalidArgumentException) {
        return true;
    }

    return false;
})());
$h->ok('the image accept hint names the five formats', Upload::accept(Upload::IMAGE) === 'image/jpeg,image/png,image/webp,image/gif,image/avif');
$h->ok('human sizes read as MB', Upload::humanBytes(5_242_880) === '5 MB' && Upload::humanBytes(512) === '512 B');

foreach ($written as $path) {
    @unlink($path);
}
@rmdir($dir);

exit($h->report());
