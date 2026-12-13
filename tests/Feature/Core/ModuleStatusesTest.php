<?php

namespace Tests\Feature\Core;

use App\Core\Install\Installer;
use App\Core\Modules\ModuleManager;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

/**
 * A database that does not answer while the modules are read is an error on
 * an installed shop, never "no modules": a persistent worker that booted
 * through an outage kept that empty answer and served 404 for every module's
 * page and script until it retired (the live shop, 2026-12-09).
 */
class ModuleStatusesTest extends TestCase
{
    private string $storage;

    private string $realStorage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->realStorage = $this->app->storagePath();
        $this->storage = sys_get_temp_dir().'/torgash-statuses-'.bin2hex(random_bytes(4));
        @mkdir($this->storage.'/app', 0777, true);
        $this->app->useStoragePath($this->storage);

        // A connection that cannot be reached, as the default, for the read alone.
        config(['database.connections.unreachable' => array_merge(config('database.connections.pgsql'), [
            'host' => '127.0.0.1', 'port' => 1, 'connect_timeout' => 1,
        ])]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('pgsql');
        $this->app->useStoragePath($this->realStorage);
        @unlink($this->storage.'/'.Installer::LOCK);
        @rmdir($this->storage.'/app');
        @rmdir($this->storage);

        parent::tearDown();
    }

    public function test_an_installed_shop_does_not_take_an_unreadable_table_for_no_modules(): void
    {
        file_put_contents($this->storage.'/'.Installer::LOCK, '{}');
        DB::setDefaultConnection('unreachable');

        try {
            (new ModuleManager($this->app))->statuses();
            $this->fail('the read failed and was taken for an empty list');
        } catch (Throwable $e) {
            $this->assertStringNotContainsString('taken for an empty list', $e->getMessage());
        }
    }

    public function test_before_the_install_there_are_simply_no_modules(): void
    {
        DB::setDefaultConnection('unreachable');

        $this->assertSame([], (new ModuleManager($this->app))->statuses());
    }

    public function test_a_table_not_created_yet_is_still_nothing_on_an_installed_shop(): void
    {
        file_put_contents($this->storage.'/'.Installer::LOCK, '{}');

        try {
            DB::transaction(fn () => DB::table('no_such_table_yet')->get());
        } catch (Throwable $e) {
            \App\Core\Support\ReadFailure::tolerate($e);
            $this->assertTrue(\App\Core\Support\ReadFailure::missingTable($e));

            return;
        }

        $this->fail('the table was there');
    }

    public function test_a_shop_whose_database_answers_reads_its_modules(): void
    {
        file_put_contents($this->storage.'/'.Installer::LOCK, '{}');

        $this->assertTrue((new ModuleManager($this->app))->isEnabled('torgash.catalog'));
    }
}
