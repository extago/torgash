<?php

namespace App\Core\Support;

use App\Core\Install\Installer;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * For a read whose answer is KEPT — memoised while the application boots,
 * turned into routes or hook listeners — and that falls back to "nothing"
 * when it fails.
 *
 * "Nothing" is right before the shop is installed (no database yet) and
 * while a table is not there yet (a module being installed, the test schema
 * being built). On an installed shop whose database did not answer it is a
 * lie that lasts: a persistent worker that booted through a few seconds'
 * outage served every request after it without a single module — the
 * catalogue and every module's script 404, one request in four, for hours
 * (the live shop, 2026-12-09). So there it is thrown: a boot fails and
 * FrankenPHP starts the worker again, a request fails alone.
 *
 *     try { $rows = ...; } catch (Throwable $e) { ReadFailure::tolerate($e); $rows = []; }
 */
final class ReadFailure
{
    /** Returns when falling back is the truth; rethrows when it would be a kept lie. */
    public static function tolerate(Throwable $e): void
    {
        if (self::missingTable($e) || ! is_file(storage_path(Installer::LOCK))) {
            return;
        }

        throw $e;
    }

    /** Postgres's "relation does not exist" — a table not created yet. */
    public static function missingTable(Throwable $e): bool
    {
        for ($at = $e; $at !== null; $at = $at->getPrevious()) {
            if (($at instanceof QueryException || $at instanceof \PDOException) && (string) $at->getCode() === '42P01') {
                return true;
            }
        }

        return false;
    }
}
