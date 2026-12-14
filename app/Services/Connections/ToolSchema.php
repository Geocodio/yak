<?php

namespace App\Services\Connections;

/**
 * PHP reads an empty JSON object as an empty array and writes it back as `[]`. In a JSON Schema that is invalid, and
 * the agent drops every tool of a server when one schema is invalid.
 */
class ToolSchema
{
    /** The keywords that hold plain values, not schemas, so they stay as they are. */
    private const VALUE_KEYWORDS = ['required', 'enum', 'examples', 'type', 'const', 'default', 'dependentRequired'];

    /** The keywords whose keys are names the server chose, so a key there is never a keyword. */
    private const NAMED_KEYWORDS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<array-key, mixed>|object
     */
    public static function restoreEmptyObjects(array $schema): array|object
    {
        if ($schema === []) {
            return (object) [];
        }

        foreach ($schema as $keyword => $value) {
            if (! is_array($value) || in_array($keyword, self::VALUE_KEYWORDS, true)) {
                continue;
            }

            if ($value === []) {
                $schema[$keyword] = (object) [];
            } elseif (array_is_list($value) || in_array($keyword, self::NAMED_KEYWORDS, true)) {
                $schema[$keyword] = array_map(fn (mixed $child): mixed => is_array($child) ? self::restoreEmptyObjects($child) : $child, $value);
            } else {
                $schema[$keyword] = self::restoreEmptyObjects($value);
            }
        }

        return $schema;
    }
}
