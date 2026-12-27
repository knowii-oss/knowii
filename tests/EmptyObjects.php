<?php

namespace Tests;

use stdClass;

/**
 * An answer of the API never holds an empty object where the client reads a list, a value or nothing (#1868). An empty object
 * has two sources: an empty list that went through `ApiResponses::success()` instead of `successList()`, and a field of a
 * resource that `when()` leaves out, when the code read the resource with `toArray()` instead of giving the resource itself.
 *
 * TestCase looks at each answer that a test gets from the API, so the rule holds for each route that a test calls.
 */
final class EmptyObjects
{
    /**
     * The maps that can be empty: the client reads an object there
     */
    private const array MAPS = ['social_links'];

    /**
     * Where the payload of an answer holds an empty object: `data`, `data.members.0.can_open`
     *
     * @return list<string>
     */
    public static function in(string $json): array
    {
        $answer = json_decode($json);

        return $answer instanceof stdClass && property_exists($answer, 'data') ? self::below($answer->data, 'data') : [];
    }

    /**
     * @return list<string>
     */
    private static function below(mixed $value, string $path): array
    {
        if ($value instanceof stdClass && (array) $value === []) {
            return [$path];
        }
        if (! is_array($value) && ! $value instanceof stdClass) {
            return [];
        }

        $found = [];
        foreach ((array) $value as $key => $child) {
            if (! in_array($key, self::MAPS, true)) {
                array_push($found, ...self::below($child, "{$path}.{$key}"));
            }
        }

        return $found;
    }
}
