<?php

namespace EasyAI\LaravelAI\Text;

/**
 * A small JSON-Schema check for AI replies: type (one or a list), properties, required, items, enum,
 * minimum / maximum, minLength / maxLength, minItems / maxItems, additionalProperties: false.
 * Returns a list of problems in plain words; an empty list means the data fits.
 */
class SchemaValidator
{
    /** @return string[] */
    public static function validate(mixed $data, array $schema, string $path = 'reply'): array
    {
        $errors = [];

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            if (!array_filter($types, fn ($t) => self::isType($data, $t))) {
                return ["{$path} must be " . implode(' or ', $types)];
            }
        }
        if (isset($schema['enum']) && !in_array($data, $schema['enum'], true)) {
            $errors[] = "{$path} must be one of: " . implode(', ', array_map(fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE), $schema['enum']));
        }
        if (is_int($data) || is_float($data)) {
            if (isset($schema['minimum']) && $data < $schema['minimum']) {
                $errors[] = "{$path} must be at least {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $data > $schema['maximum']) {
                $errors[] = "{$path} must be at most {$schema['maximum']}";
            }
        }
        if (is_string($data)) {
            if (isset($schema['minLength']) && mb_strlen($data) < $schema['minLength']) {
                $errors[] = "{$path} must have at least {$schema['minLength']} characters";
            }
            if (isset($schema['maxLength']) && mb_strlen($data) > $schema['maxLength']) {
                $errors[] = "{$path} must have at most {$schema['maxLength']} characters";
            }
        }
        if (is_array($data) && array_is_list($data) && isset($schema['items']) && is_array($schema['items'])) {
            if (isset($schema['minItems']) && count($data) < $schema['minItems']) {
                $errors[] = "{$path} must have at least {$schema['minItems']} items";
            }
            if (isset($schema['maxItems']) && count($data) > $schema['maxItems']) {
                $errors[] = "{$path} must have at most {$schema['maxItems']} items";
            }
            foreach ($data as $i => $item) {
                array_push($errors, ...self::validate($item, $schema['items'], "{$path}[{$i}]"));
            }
        }
        if (is_array($data) && (!array_is_list($data) || $data === []) && (isset($schema['properties']) || isset($schema['required']))) {
            foreach ((array) ($schema['required'] ?? []) as $key) {
                if (!array_key_exists($key, $data)) {
                    $errors[] = "{$path}.{$key} is missing";
                }
            }
            foreach ((array) ($schema['properties'] ?? []) as $key => $sub) {
                if (array_key_exists($key, $data) && is_array($sub)) {
                    array_push($errors, ...self::validate($data[$key], $sub, "{$path}.{$key}"));
                }
            }
            if (($schema['additionalProperties'] ?? true) === false) {
                foreach (array_diff(array_keys($data), array_keys((array) ($schema['properties'] ?? []))) as $extra) {
                    $errors[] = "{$path}.{$extra} is not allowed";
                }
            }
        }

        return $errors;
    }

    private static function isType(mixed $v, string $type): bool
    {
        return match ($type) {
            'object'  => is_array($v) && (!array_is_list($v) || $v === []),
            'array'   => is_array($v) && array_is_list($v),
            'string'  => is_string($v),
            'integer' => is_int($v) || (is_float($v) && floor($v) === $v),
            'number'  => is_int($v) || is_float($v),
            'boolean' => is_bool($v),
            'null'    => $v === null,
            default   => true,
        };
    }
}
