<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EventDraftDatesMigrationTest extends TestCase
{
    public function test_legacy_required_dates_become_nullable_without_rewriting_saved_events_and_retry_is_safe(): void
    {
        $this->withLegacyEvents(function () {
            $before = DB::table('events')->get()->toJson();
            $migration = require database_path('migrations/2026_12_14_130000_allow_undated_event_drafts.php');
            $migration->up();
            $migration->up();
            $this->assertSame($before, DB::table('events')->get()->toJson());
            DB::table('events')->insert(['id' => 2, 'name' => 'Private next leg', 'start_date' => null, 'end_date' => null]);
            $this->assertDatabaseHas('events', ['id' => 2, 'start_date' => null, 'end_date' => null, 'published' => 0, 'signUp' => 0]);
            $this->assertDatabaseCount('events', 2);

            $beforeRollback = DB::table('events')->get()->toJson();
            try {
                $migration->down();
                $this->fail('Rollback must not fabricate dates for undated drafts.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('forward-only', $exception->getMessage());
            }
            $this->assertSame($beforeRollback, DB::table('events')->get()->toJson());
            $columns = collect(Schema::getColumns('events'))->keyBy('name');
            $this->assertTrue($columns['start_date']['nullable']);
            $this->assertTrue($columns['end_date']['nullable']);
        });
    }

    public function test_rollback_never_tightens_an_already_nullable_canonical_schema(): void
    {
        $this->withLegacyEvents(function () {
            Schema::table('events', function (Blueprint $table) {
                $table->date('start_date')->nullable()->change();
                $table->date('end_date')->nullable()->change();
            });
            $before = DB::table('events')->get()->toJson();
            $beforeColumns = Schema::getColumns('events');
            $migration = require database_path('migrations/2026_12_14_130000_allow_undated_event_drafts.php');
            $migration->up();
            try {
                $migration->down();
                $this->fail('Rollback must not impose constraints that did not originally exist.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Original constraints were not recorded', $exception->getMessage());
            }
            $this->assertSame($before, DB::table('events')->get()->toJson());
            $this->assertSame($beforeColumns, Schema::getColumns('events'));
        });
    }

    public function test_rollback_does_not_tighten_legacy_upgraded_schema_even_with_only_dated_events(): void
    {
        $this->withLegacyEvents(function () {
            $migration = require database_path('migrations/2026_12_14_130000_allow_undated_event_drafts.php');
            $migration->up();
            $before = DB::table('events')->get()->toJson();
            $beforeColumns = Schema::getColumns('events');
            try {
                $migration->down();
                $this->fail('Reversal requires a separate reviewed schema change.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('reviewed manual schema change', $exception->getMessage());
            }
            $this->assertSame($before, DB::table('events')->get()->toJson());
            $this->assertSame($beforeColumns, Schema::getColumns('events'));
        });
    }

    private function withLegacyEvents(callable $assertions): void
    {
        $original = DB::getDefaultConnection();
        $connection = 'event_draft_dates_migration';
        config(["database.connections.{$connection}" => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection($connection);
        try {
            Schema::create('events', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->date('start_date');
                $table->date('end_date');
                $table->boolean('published')->default(false);
                $table->boolean('signUp')->default(false);
            });
            DB::table('events')->insert(['id' => 1, 'name' => 'Existing dated leg', 'start_date' => '2026-12-01', 'end_date' => '2026-12-03', 'published' => true, 'signUp' => false]);
            $assertions();
        } finally {
            DB::setDefaultConnection($original);
            DB::purge($connection);
        }
    }
}
