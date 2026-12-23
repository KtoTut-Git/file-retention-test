<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs after the app is created and before RefreshDatabase migrates: never wipe a database that is not a
     * dedicated test one. (Overriding beforeRefreshingDatabase() here would not work: the trait method used
     * by the test class takes precedence over this inherited one.)
     */
    protected function setUpTraits()
    {
        if (isset(class_uses_recursive(static::class)[RefreshDatabase::class])) {
            $database = (string) config('database.connections.'.config('database.default').'.database');

            if (! str_ends_with($database, '_testing')) {
                throw new RuntimeException("Refusing to refresh non-test database '{$database}'. Check phpunit.xml.");
            }
        }

        return parent::setUpTraits();
    }
}
