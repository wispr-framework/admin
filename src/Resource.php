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
    ) {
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
