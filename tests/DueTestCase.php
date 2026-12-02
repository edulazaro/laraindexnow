<?php

namespace EduLazaro\IndexNow\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Shared set up for the tests of indexnow:due: a frozen clock, and Larablog
 * off unless a test asks for it.
 */
abstract class DueTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-12-02 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('indexnow.sources.larablog', false);
    }

    /**
     * Freeze the clock for both Carbon flavours, since the package uses the
     * immutable one and the tests may use either.
     *
     * @param string $moment
     * @return void
     */
    protected function at(string $moment): void
    {
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);
    }
}
