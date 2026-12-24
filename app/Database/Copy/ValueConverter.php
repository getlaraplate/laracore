<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Copy;

/**
 * Adapts a value read from one engine to the column type of the table it is written to.
 *
 * The target column decides, not the source: a source boolean is 0 or 1 on MySQL and Oracle, `true` on PostgreSQL.
 */
final readonly class ValueConverter
{
    private const array BOOLEAN_TYPES = ['bool', 'boolean'];

    private const array JSON_TYPES = ['json', 'jsonb'];

    public function __construct(private string $family) {}

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $target_types  Lower-case column type name by column name.
     * @return array<string, mixed>
     */
    public function convertRow(array $row, array $target_types): array
    {
        foreach ($row as $column => $value) {
            $row[$column] = $this->convert($value, $target_types[$column] ?? '');
        }

        return $row;
    }

    public function convert(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        if (in_array($type, self::BOOLEAN_TYPES, true)) {
            return $this->toBoolean($value);
        }

        if (is_bool($value)) {
            return (int) $value;
        }

        if (is_string($value) && str_starts_with($value, '0000-00-00')) {
            return null;
        }

        if (in_array($type, self::JSON_TYPES, true) && (is_array($value) || is_object($value))) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }

        if ($type === 'vector' && is_array($value)) {
            return '[' . implode(',', array_map(static fn (mixed $component): string => is_scalar($component) ? (string) $component : '', $value)) . ']';
        }

        return $value;
    }

    /**
     * The database family this converter writes to.
     */
    public function family(): string
    {
        return $this->family;
    }

    private function toBoolean(mixed $value): bool|int
    {
        $boolean = is_string($value) ? in_array(mb_strtolower($value), ['1', 'true', 't'], true) : (bool) $value;

        // PostgreSQL has a real boolean; every other family stores 0 and 1.
        return $this->family === 'pgsql' ? $boolean : (int) $boolean;
    }
}
