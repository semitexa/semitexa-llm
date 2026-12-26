<?php

declare(strict_types=1);

namespace Semitexa\Llm\Application\Service\Http;

/**
 * A tool as callers declare it, for the APIs that take a JSON Schema.
 *
 * Declarations are written once, in the dialect of Gemini the module grew up
 * with: `parameters` with upper-case OpenAPI types (OBJECT, STRING…). Claude and
 * the OpenAI API want lower-case ones, so they are translated here rather than
 * asking every caller to write two schemas.
 */
final class ToolSchema
{
    /**
     * @param array<array-key, mixed> $declaration
     * @return array{name: mixed, description: string, schema: array<array-key, mixed>}
     */
    public static function of(array $declaration): array
    {
        $schema = is_array($declaration['parameters'] ?? null) ? self::translated($declaration['parameters']) : [];
        // The root must be an object schema, even for a tool that takes nothing.
        $schema['type'] = 'object';
        $schema['properties'] ??= new \stdClass();

        return [
            'name' => $declaration['name'] ?? '',
            'description' => is_string($declaration['description'] ?? null) ? $declaration['description'] : '',
            'schema' => $schema,
        ];
    }

    /**
     * Gemini/OpenAPI schema → JSON Schema: lower-case types, `nullable` as a
     * union with null, and empty `properties` kept an object on the wire.
     *
     * @param array<array-key, mixed> $schema
     * @return array<array-key, mixed>
     */
    private static function translated(array $schema): array
    {
        $out = [];
        foreach ($schema as $key => $value) {
            switch ($key) {
                case 'type':
                    $out['type'] = is_string($value) ? strtolower($value) : $value;
                    break;
                case 'properties':
                    $props = [];
                    foreach (is_array($value) ? $value : [] as $name => $sub) {
                        $props[$name] = is_array($sub) ? self::translated($sub) : $sub;
                    }
                    $out['properties'] = $props === [] ? new \stdClass() : $props;
                    break;
                case 'items':
                    $out['items'] = is_array($value) ? self::translated($value) : $value;
                    break;
                case 'anyOf':
                case 'oneOf':
                case 'allOf':
                    $out[$key] = array_map(static fn (mixed $one): mixed => is_array($one) ? self::translated($one) : $one, is_array($value) ? $value : []);
                    break;
                case 'nullable':
                case 'propertyOrdering':
                    break; // folded into `type` below / Gemini-only
                default:
                    $out[$key] = $value;
            }
        }

        if (($schema['nullable'] ?? false) === true && isset($out['type']) && is_string($out['type'])) {
            $out['type'] = [$out['type'], 'null'];
        }

        return $out;
    }
}
