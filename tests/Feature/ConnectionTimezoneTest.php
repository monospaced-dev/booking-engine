<?php

use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/*
 * Laravel sends timestamps to Postgres without an offset, and Postgres reads them in the
 * session's timezone. config/database.php therefore pins the session to UTC. CI's database is
 * already in UTC, so these tests open a connection that defaults to Chicago instead: PGTZ is
 * libpq's session default, which stands in for a server set to another timezone.
 */

/** The app's connection settings, on a fresh connection that defaults to Chicago time. */
function chicagoDefaultConnection(array $without = []): Connection
{
    config(['database.connections.chicago' => Arr::except(config('database.connections.pgsql'), $without)]);
    DB::purge('chicago');

    return DB::connection('chicago');
}

beforeEach(function () {
    $this->pgtz = getenv('PGTZ');
    putenv('PGTZ=America/Chicago');
});
afterEach(function () {
    DB::purge('chicago');
    putenv($this->pgtz === false ? 'PGTZ' : "PGTZ={$this->pgtz}");
});

it('uses UTC even when the database defaults to another timezone', function () {
    // Without the setting the default applies, so the check below means something
    expect(chicagoDefaultConnection(without: ['timezone'])->scalar('SHOW timezone'))->toBe('America/Chicago')
        ->and(chicagoDefaultConnection()->scalar('SHOW timezone'))->toBe('UTC');
});

it('stores an application timestamp as the same instant', function () {
    $time = now()->startOfSecond();
    $stored = chicagoDefaultConnection()->scalar('SELECT extract(epoch FROM ?::timestamptz)::bigint', [$time->format('Y-m-d H:i:s')]);

    expect((int) $stored)->toBe($time->getTimestamp());
});
