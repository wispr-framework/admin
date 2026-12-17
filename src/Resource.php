<?php

declare(strict_types=1);

namespace Wispr\Admin;

/**
 * What the panel is allowed to show and write.
 *
 * Declared in PHP, like the map: the panel never introspects the schema and
 * never guesses a column. A table with forty columns shows the four an admin
 * was meant to see.
 */
final class Resource
{
    /**
     * @param list<Field>  $fields    what a form may write
     * @param list<string> $columns   which fields the list shows, in order
     */
    public function __construct(
        public readonly string $name,
        public readonly string $table,
        public readonly string $label,
        public readonly array $fields,
        public readonly array $columns,
        public readonly string $orderBy = 'id',
        public readonly bool $newestFirst = true,
        /**
         * The column that says who a row belongs to, when the panel is scoped to the
         * signed-in owner. Null means the resource is not personal: every row is
         * visible to whoever the gate let in.
         */
        public readonly ?string $ownerColumn = null,
        /**
         * Whether the table carries created_at. The panel fills it on insert for a
         * table that has it; a lookup table that does not would break on a column
         * nobody declared.
         */
        public readonly bool $timestamped = true,
        /**
         * Soft delete: the row keeps existing, with deleted_at set, and leaves every list
         * and every read. A promise on a deleted gift is not an orphan then — it is a
         * promise on something the organiser took back, and putting it back is a click.
         */
        public readonly bool $softDelete = false,
        /**
         * The column a search box matches. One column, not a pile: a panel row is small
         * and searching "pull" should find the pull, not every gift whose description
         * mentions a pull.
         */
        public readonly string $searchable = '',
        /**
         * The columns a list cannot hide. The first one is the row's name; hiding it
         * leaves a table of numbers.
         */
        public readonly array $mandatoryColumns = [],
        /**
         * Columns the form never sends, filled by the server on insert: a public
         * identifier, a default state. A value may be a callable, called per row so two
         * inserts in the same second do not share what the first one got. A field that
         * also carries the column's name wins: a default only fills what is empty.
         *
         * @var array<string, mixed>
         */
        public readonly array $defaults = [],
        /** Empty sort values (an event with no date) come after the others. */
        public readonly bool $orderByNullsLast = false,
        /** One row's name, for "New …" / "Edit …" / "Delete …"; defaults to the plural label. */
        public readonly ?string $singular = null,
    ) {
    }

    /** The name of one row in headings and confirmation pages. */
    public function singularLabel(): string
    {
        return $this->singular ?? $this->label;
    }

    public function owned(): bool
    {
        return $this->ownerColumn !== null;
    }

    public function field(string $name): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /** @return array<string, Field> */
    public function fieldsByName(): array
    {
        $byName = [];

        foreach ($this->fields as $field) {
            if ($field->listedOnly) {
                continue;
            }

            $field->assertWritable();
            $byName[$field->name] = $field;
        }

        return $byName;
    }

    /** @return list<Field> */
    public function listedFields(): array
    {
        $listed = [];

        foreach ($this->columns as $column) {
            $field = $this->field($column);

            if ($field !== null) {
                $listed[] = $field;
            }
        }

        return $listed;
    }
}
