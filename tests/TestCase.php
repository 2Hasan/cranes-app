<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** The day every test runs on. The rosters in the tests are in January 2027, and must stay ahead of it. */
    protected const TODAY = '2026-12-20 10:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(static::TODAY);
    }
}
