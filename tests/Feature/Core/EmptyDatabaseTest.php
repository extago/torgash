<?php

namespace Tests\Feature\Core;

use App\Core\PageCache\PageCache;
use App\Core\Settings\SettingsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * A shop is installed into a database with nothing in it. Postgres gives up on
 * a whole transaction after one failed statement, so a question about a table
 * that is not there yet — caught or not — breaks the migration it was asked in.
 * The archive of 0.5.22 could not be installed by anybody for that.
 *
 * The suite's own schema never noticed: it is built by a process that has read
 * the settings before the tables were dropped.
 */
class EmptyDatabaseTest extends TestCase
{
    protected const DATABASE = 'torgash_empty_test';

    public function test_settings_asked_before_their_table_exists_leave_the_transaction_usable(): void
    {
        DB::statement('alter table settings rename to settings_away');
        app(SettingsManager::class)->flush();

        $this->assertFalse(app(PageCache::class)->enabled(), 'the default');
        $this->assertSame(1, DB::selectOne('select 1 as one')->one);

        DB::statement('alter table settings_away rename to settings');
        app(SettingsManager::class)->set('core', PageCache::ENABLED, true);
        $this->assertTrue(app(PageCache::class)->enabled(), 'asked again once the table is there');
    }

    public function test_the_tables_are_created_in_an_empty_database(): void
    {
        $connection = config('database.connections.pgsql');
        config(['database.connections.empty_bootstrap' => ['database' => 'postgres'] + $connection]);
        $server = DB::connection('empty_bootstrap');

        $server->statement('drop database if exists "'.self::DATABASE.'" with (force)');
        $server->statement('create database "'.self::DATABASE.'" template template0 encoding \'UTF8\' '
            ."lc_collate 'und' lc_ctype 'und' locale_provider icu icu_locale 'und'");

        try {
            $run = Process::path(base_path())->timeout(120)
                ->env(['DB_DATABASE' => self::DATABASE])
                ->run([PHP_BINARY, 'artisan', 'migrate', '--force', '--no-interaction']);

            $this->assertTrue($run->successful(), $run->output().$run->errorOutput());
        } finally {
            $server->statement('drop database if exists "'.self::DATABASE.'" with (force)');
            DB::purge('empty_bootstrap');
        }
    }
}
