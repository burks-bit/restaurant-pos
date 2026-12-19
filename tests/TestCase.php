<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Snapshot of the real schema. The migrations cannot rebuild it from an
     * empty database (several live columns were added outside migrations),
     * so tests load this instead of running migrate:fresh.
     */
    private const SCHEMA_SNAPSHOT = 'database/schema/testing-schema.sql';

    protected function setUpTraits()
    {
        $this->assertUsingTestDatabase();

        // Prepare once per run (and again if a test broke its transaction).
        // Marking the state as migrated stops RefreshDatabase from calling
        // migrate:fresh, which fails on this project's migrations.
        if (! RefreshDatabaseState::$migrated) {
            $this->loadSchemaSnapshot();
            RefreshDatabaseState::$migrated = true;
        }

        return parent::setUpTraits();
    }

    /**
     * Refuse to run against anything but the dedicated test database, so
     * RefreshDatabase or a test's writes can never reach real data.
     */
    private function assertUsingTestDatabase(): void
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if (! str_ends_with($database, '_phpunit')) {
            throw new RuntimeException(
                "Refusing to run tests against database [{$database}]. "
                . 'Tests must use a database whose name ends in _phpunit (see phpunit.xml).'
            );
        }
    }

    private function loadSchemaSnapshot(): void
    {
        $path = base_path(self::SCHEMA_SNAPSHOT);

        if (! is_file($path)) {
            throw new RuntimeException("Test schema snapshot not found: {$path}");
        }

        Schema::dropAllTables();
        DB::unprepared(file_get_contents($path));

        // Run any migration newer than the snapshot.
        Artisan::call('migrate', ['--force' => true]);
    }
}
