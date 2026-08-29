<?php

namespace EduLazaro\IndexNow\Tests\Unit;

use EduLazaro\IndexNow\Support\Value;
use EduLazaro\IndexNow\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ValueTest extends TestCase
{
    public function test_two_dates_pointing_at_the_same_moment_are_the_same_value(): void
    {
        $this->assertTrue(Value::matches(
            Carbon::parse('2026-08-01 10:00:00'),
            Carbon::parse('2026-08-01 10:00:00'),
        ));
    }

    public function test_the_instant_is_what_counts_not_the_timezone_it_is_written_in(): void
    {
        $this->assertTrue(Value::matches(
            Carbon::parse('2026-08-01 10:00:00', 'UTC'),
            Carbon::parse('2026-08-01 12:00:00', 'Europe/Madrid'),
        ));
    }

    public function test_two_different_moments_are_different_values(): void
    {
        $this->assertFalse(Value::matches(
            Carbon::parse('2026-08-01 10:00:00'),
            Carbon::parse('2026-08-02 10:00:00'),
        ));
    }

    public function test_two_collections_holding_the_same_items_are_the_same_value(): void
    {
        $this->assertTrue(Value::matches(
            new Collection(['laravel', 'seo']),
            new Collection(['laravel', 'seo']),
        ));
    }

    public function test_two_collections_holding_different_items_are_not(): void
    {
        $this->assertFalse(Value::matches(
            new Collection(['laravel', 'seo']),
            new Collection(['laravel', 'seo', 'indexnow']),
        ));
    }

    public function test_unrelated_classes_are_never_the_same_value(): void
    {
        $this->assertFalse(Value::matches(
            Carbon::parse('2026-08-01 10:00:00'),
            new Collection(['2026-08-01 10:00:00']),
        ));
    }

    public function test_an_object_is_not_the_string_that_looks_like_it(): void
    {
        // Only one side is an object, so the strict comparison still applies.
        // Loosening this would let a condition match something it did not mean.
        $this->assertFalse(Value::matches(
            Carbon::parse('2026-08-01 10:00:00'),
            '2026-08-01 10:00:00',
        ));
    }
}
