<?php

declare(strict_types=1);

namespace Wispr\Admin;

use InvalidArgumentException;

/**
 * Server-side checks for uploads, shared by the panel and the field.
 *
 * A browser's MIME type, file extension and `accept` list are hints: the checks
 * here read the bytes in `tmp_name`, bound the size and refuse the rest. A profile
 * checks the type; it does not store the file and does not re-encode an image —
 * the application's `store()` callback owns where it lives and, for images, the
 * WebP/EXIF pass.
 */
final class Upload
{
    public const IMAGE = 'image';
    public const PDF = 'pdf';
    public const TEXT = 'text';

    /** @var list<string> */
    public const PROFILES = [self::IMAGE, self::PDF, self::TEXT];

    /** Profile defaults, in bytes. A field's maxBytes overrides them. */
    private const LIMITS = [
        self::IMAGE => 5_242_880,
        self::PDF => 10_485_760,
        self::TEXT => 1_048_576,
    ];

    private const IMAGE_TYPES = [
        IMAGETYPE_JPEG,
        IMAGETYPE_PNG,
        IMAGETYPE_WEBP,
        IMAGETYPE_GIF,
    ];

    /** Default HTML `accept` hints; never the validation rule. */
    private const ACCEPTS = [
        self::IMAGE => 'image/jpeg,image/png,image/webp,image/gif,image/avif',
        self::PDF => 'application/pdf,.pdf',
        self::TEXT => 'text/plain,text/markdown,text/csv,application/json,.txt,.md,.csv,.json',
    ];

    /**
     * Validate one uploaded file. Returns '' when accepted, or an error code:
     * `type`, `size` or `upload` (the Panel turns it into a translated sentence).
     *
     * @param array<string, mixed> $file one entry shaped like PHP's $_FILES entry
     */
    public static function check(array $file, string $profile = '', int $maxBytes = 0): string
    {
        if ($profile !== '' && !in_array($profile, self::PROFILES, true)) {
            throw new InvalidArgumentException("Unknown upload profile: {$profile}");
        }

        if ($maxBytes < 0) {
            throw new InvalidArgumentException('maxBytes cannot be negative.');
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error === UPLOAD_ERR_NO_FILE) {
            return '';
        }

        if ($error !== UPLOAD_ERR_OK) {
            return in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'size' : 'upload';
        }

        $tmp = (string) ($file['tmp_name'] ?? '');

        if ($tmp === '' || !is_file($tmp)) {
            return 'upload';
        }

        $bytes = filesize($tmp);

        if ($bytes === false) {
            return 'upload';
        }

        $limit = self::maxBytes($profile, $maxBytes);

        if ($limit > 0 && $bytes > $limit) {
            return 'size';
        }

        if ($profile === '') {
            return '';
        }

        return match ($profile) {
            self::IMAGE => self::checkImage($tmp),
            self::PDF => self::checkPdf($tmp),
            self::TEXT => self::checkText($tmp),
        };
    }

    /** The bound a field enforces: its explicit maxBytes, else the profile default. */
    public static function maxBytes(string $profile, int $maxBytes = 0): int
    {
        if ($maxBytes > 0) {
            return $maxBytes;
        }

        return self::LIMITS[$profile] ?? 0;
    }

    /** The default `accept` hint for a profile, or '' for no profile. */
    public static function accept(string $profile): string
    {
        return self::ACCEPTS[$profile] ?? '';
    }

    /** A short human size, used in server refusals and copy. */
    public static function humanBytes(int $bytes): string
    {
        if ($bytes >= 1_048_576) {
            $mb = $bytes / 1_048_576;

            return number_format($mb, $mb == floor($mb) ? 0 : 1, '.', '') . ' MB';
        }

        if ($bytes >= 1024) {
            return (string) max(1, (int) round($bytes / 1024)) . ' KB';
        }

        return $bytes . ' B';
    }

    private static function checkImage(string $tmp): string
    {
        $info = @getimagesize($tmp);
        $types = self::IMAGE_TYPES;

        if (defined('IMAGETYPE_AVIF')) {
            $types[] = constant('IMAGETYPE_AVIF');
        }

        if (!is_array($info) || !in_array($info[2] ?? null, $types, true)) {
            return 'type';
        }

        if (($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            return 'type';
        }

        if (max($info[0], $info[1]) > 10_000 || $info[0] * $info[1] > 50_000_000) {
            return 'type';
        }

        return '';
    }

    private static function checkPdf(string $tmp): string
    {
        $head = file_get_contents($tmp, false, null, 0, 5);

        return $head === '%PDF-' ? '' : 'type';
    }

    private static function checkText(string $tmp): string
    {
        $bytes = file_get_contents($tmp);

        if ($bytes === false || str_contains($bytes, "\0") || !mb_check_encoding($bytes, 'UTF-8')) {
            return 'type';
        }

        return '';
    }
}
