<?php

declare(strict_types=1);

namespace Wispr\Admin;

use Wispr\HttpError;

/**
 * One column of a form.
 *
 * A field is a whitelist entry: the panel only ever writes columns that a
 * resource declared here, so a request cannot reach a column nobody described.
 */
final class Field
{
    /**
     * @param list<string> $rules a subset of: required, email, url, int, money, max:N
     *        (a url defaults to 2048, everything else to 255)
     * @param list<array{value: int|string, label: string}> $options for `select`:
     *        the only values this column may take. The application builds the list
     *        once, from its own tables; the request picks from it, and nothing else.
     *        A select is therefore both a label for a human and a whitelist.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $type = 'text',
        public readonly array $rules = [],
        public readonly array $options = [],
        /**
         * What an empty, optional field becomes. Null is the honest default — there is
         * no value — but a column with NOT NULL needs something to write, and `''` is
         * the empty answer a text column can hold.
         */
        public readonly ?string $default = null,
        /**
         * A list-only column: never offered in the form, never written from a request.
         * Used for computed cells such as a thumbnail, whose value is another column or
         * the whole row.
         */
        public readonly bool $listedOnly = false,
        /**
         * `callable(mixed $value, array $row): string` returning trusted HTML for the
         * LIST cell only. Null keeps the escaped text value. The callable lives in the
         * application's PHP — no request value ever reaches it unescaped.
         */
        public readonly mixed $display = null,
        /**
         * `callable(string $value, array $row): string` rendered under the field, inside
         * the same cell (made full-width). Trusted HTML built by the application: a
         * preview, a hint that depends on the current value. Never fed directly by a
         * request. The current row lets a preview fall back to another column.
         */
        public readonly mixed $after = null,
        /** False keeps an after hint inside the field's own column instead of widening it. */
        public readonly bool $afterWide = true,
        /** For `file`: the HTML accept attribute (a hint for the picker; never trusted). */
        public readonly string $accept = '',
        /**
         * For `file`: callable(int $id, array $file, array|null $row): string. It stores
         * the upload and returns '' on success, or a human message for the form. The
         * field itself is never written from the request text. With `multiple`, it is
         * called once per accepted file (aggregate them in the application's own table).
         */
        public readonly mixed $store = null,
        /** For `file`: accept several files in the same field (`name="field[]"`). */
        public readonly bool $multiple = false,
        /** For `file`: at most this many files are accepted in one request. */
        public readonly int $maxFiles = 1,
        /** For `file`: byte bound; 0 uses the profile default (or no bound without one). */
        public readonly int $maxBytes = 0,
        /** For `file`: built-in byte check — Upload::IMAGE, Upload::PDF, Upload::TEXT, or ''. */
        public readonly string $profile = '',
    ) {
        if ($this->maxFiles < 1) {
            throw new \InvalidArgumentException('maxFiles must be at least 1.');
        }

        if ($this->maxBytes < 0) {
            throw new \InvalidArgumentException('maxBytes cannot be negative.');
        }

        if ($this->profile !== '' && !in_array($this->profile, Upload::PROFILES, true)) {
            throw new \InvalidArgumentException("Unknown upload profile: {$this->profile}");
        }
    }

    public function required(): bool
    {
        return in_array('required', $this->rules, true);
    }

    public function max(): int
    {
        foreach ($this->rules as $rule) {
            if (str_starts_with($rule, 'max:')) {
                return (int) substr($rule, 4);
            }
        }

        // A URL is not a sentence. Shop links are routinely longer than 255 characters
        // — a slug, a ref, a query — and 255 was a guess taken from a VARCHAR no
        // migration in this project ever used (gifts.url is TEXT). The limit that
        // matters is the one the column really has.
        return $this->type === 'url' ? 2048 : 255;
    }

    /**
     * Trim, coerce and refuse in one place, so a controller never validates.
     *
     * @return array{value: mixed, error: string|null}
     */
    public function clean(mixed $raw): array
    {
        $value = is_scalar($raw) ? trim((string) $raw) : '';

        if ($value === '') {
            return $this->required()
                ? ['value' => null, 'error' => $this->label . ' is required.']
                : ['value' => $this->default, 'error' => null];
        }

        if (mb_strlen($value) > $this->max()) {
            return ['value' => null, 'error' => $this->label . ' is longer than ' . $this->max() . ' characters.'];
        }

        foreach ($this->rules as $rule) {
            if ($rule === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                return ['value' => null, 'error' => $this->label . ' is not an email address.'];
            }

            if ($rule === 'url' && filter_var($value, FILTER_VALIDATE_URL) === false) {
                return ['value' => null, 'error' => $this->label . ' is not a URL.'];
            }

            if ($rule === 'int' && preg_match('/^-?\d+$/', $value) !== 1) {
                return ['value' => null, 'error' => $this->label . ' must be a whole number.'];
            }

            // A calendar can only offer real days, but the text input can be typed into:
            // 2026-02-30 never happened and must not reach the column.
            if ($rule === 'date' && !self::isDate($value)) {
                return ['value' => null, 'error' => $this->label . ' must be a date (AAAA-MM-JJ).'];
            }
        }

        if ($this->type === 'select') {
            foreach ($this->options as $option) {
                if ((string) $option['value'] === $value) {
                    // the option's own value, so an int column stays an int
                    return ['value' => $option['value'], 'error' => null];
                }
            }

            // Not in the list means forged: the browser can only send what the
            // select offered, so anything else was typed by hand.
            return ['value' => null, 'error' => $this->label . ' is not one of the listed choices.'];
        }

        return match ($this->type) {
            'int' => ['value' => (int) $value, 'error' => null],
            // Money arrives as "89,00" or "89.00" and is stored in cents.
            'money' => self::money($value),
            'url' => ['value' => $value, 'error' => null],
            default => ['value' => $value, 'error' => null],
        };
    }

    /** A date, and a day that exists in that month of that year. */
    private static function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) !== 1) {
            return false;
        }

        return checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
    }

    /** @return array{value: int|null, error: string|null} */
    private static function money(string $value): array
    {
        $normalised = str_replace([' ', "\u{202f}", ','], ['', '', '.'], $value);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $normalised) !== 1) {
            return ['value' => null, 'error' => 'Amounts look like 89,00.'];
        }

        return ['value' => (int) round((float) $normalised * 100), 'error' => null];
    }

    /** The value to show in a form, from a database row. */
    public function formValue(mixed $stored): string
    {
        if ($stored === null) {
            return '';
        }

        if ($this->type === 'money') {
            $cents = (int) $stored;

            return intdiv($cents, 100) . ',' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
        }

        return (string) $stored;
    }

    /** The value to show in a list. */
    public function displayValue(mixed $stored): string
    {
        if ($stored === null) {
            return '—';
        }

        if ($this->type === 'select') {
            foreach ($this->options as $option) {
                if ((string) $option['value'] === (string) $stored) {
                    return (string) $option['label'];
                }
            }

            // The row points at something the application no longer lists: show
            // the number rather than a lie, and let a human decide.
            return (string) $stored;
        }

        if ($this->type === 'money') {
            $cents = (int) $stored;

            return intdiv($cents, 100) . ',' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT) . ' €';
        }

        if ($this->type === 'bool') {
            return $stored ? 'yes' : 'no';
        }

        $text = (string) $stored;

        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57) . '…' : $text;
    }

    public function assertWritable(): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $this->name)) {
            throw new HttpError(
                500,
                'E_ADMIN_FIELD_INVALID',
                'A field name is not a column name.',
                'Name fields with lowercase letters, digits and underscores: they become SQL columns.',
            );
        }
    }
}
