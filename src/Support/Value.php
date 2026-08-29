<?php

namespace EduLazaro\IndexNow\Support;

use BackedEnum;

/**
 * How this package decides that two attribute values are the same.
 *
 * Comparison is strict, so a condition never matches something it did not mean.
 * There are two exceptions, and both are forced by how the values reach us.
 *
 * Booleans, because a `tinyint(1)` column with no `boolean` cast comes back
 * from the database as `1`, while the same attribute assigned in PHP is `true`.
 * Compared strictly, the same record with the same value would match or not
 * depending on whether it was just written or read back, which is not something
 * a condition can be written around.
 *
 * Objects, because `===` on two objects asks whether they are the same instance,
 * not whether they hold the same thing. A cast attribute is hydrated separately
 * for each of the two states of a record, so the two Carbon instances behind an
 * unchanged `datetime` column are never identical and every write would read as
 * a change. Objects are therefore compared by value, which for dates means the
 * instant they point at, whatever timezone each one carries.
 */
final class Value
{
    /**
     * Unwrap what has an obvious underlying value, so a backed enum is compared
     * the same way it is stored.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function normalise(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /**
     * Whether two values are the same for the purpose of a condition.
     *
     * @param mixed $actual
     * @param mixed $expected
     * @return bool
     */
    public static function matches(mixed $actual, mixed $expected): bool
    {
        $actual = self::normalise($actual);
        $expected = self::normalise($expected);

        if (is_bool($actual) || is_bool($expected)) {
            $left = self::asBool($actual);

            // Only when both sides are a boolean written one way or another.
            // Anything else falls through as no match rather than being coerced,
            // so a condition on true never quietly matches a stray string.
            return $left !== null && $left === self::asBool($expected);
        }

        // Same instance is too strong a question: Eloquent hydrates a fresh
        // object for each state of the record, so a `datetime`, `collection`
        // or custom cast would report a change on every single write. Loose
        // comparison on two objects is still class aware, so a Carbon never
        // matches a Collection.
        if (is_object($actual) && is_object($expected)) {
            return $actual == $expected;
        }

        return $actual === $expected;
    }

    /**
     * A value read as a boolean, or null when it is not one. Deliberately
     * narrow: only the shapes a boolean column actually takes across PHP, MySQL
     * and SQLite, never a loose cast of whatever turns up.
     *
     * @param mixed $value
     * @return bool|null
     */
    private static function asBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1') {
            return true;
        }

        if ($value === 0 || $value === '0') {
            return false;
        }

        return null;
    }
}
