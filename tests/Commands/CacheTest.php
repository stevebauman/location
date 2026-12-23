<?php

namespace Stevebauman\Location\Tests\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use MaxMind\Db\Reader\InvalidDatabaseException;
use Mockery as m;
use RuntimeException;

it('caches the shared database on a new server without contacting MaxMind', function () {
    Http::fake();
    $local = Storage::fake('local');
    $shared = Storage::fake('shared');
    $database = file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb');
    $shared->put('databases/city.mmdb', $database);

    config([
        'location.maxmind.storage.disk' => 'shared',
        'location.maxmind.storage.path' => 'databases/city.mmdb',
        'location.maxmind.local.path' => $local->path('maxmind/city.mmdb'),
    ]);

    expect(Artisan::call('location:cache'))->toBe(Command::SUCCESS);
    expect($local->get('maxmind/city.mmdb'))->toBe($database);

    Http::assertNothingSent();
});

it('checks shared storage before the lookup TTL expires and only copies changed versions', function () {
    Http::fake();
    $local = Storage::fake('local');
    $shared = m::mock(Filesystem::class);
    $shared->shouldReceive('lastModified')->times(3)->with('database.mmdb')->andReturn(1000, 1000, 2000);
    $shared->shouldReceive('readStream')->twice()->with('database.mmdb')->andReturn(
        fopen(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb', 'rb'),
        fopen(__DIR__.'/../fixtures/GeoLite2-Country-Test.mmdb', 'rb')
    );

    Storage::shouldReceive('disk')->with('shared')->andReturn($shared);

    config([
        'location.maxmind.storage.disk' => 'shared',
        'location.maxmind.storage.path' => 'database.mmdb',
        'location.maxmind.storage.ttl' => 3600,
        'location.maxmind.local.path' => $local->path('database.mmdb'),
    ]);

    expect(Artisan::call('location:cache'))->toBe(Command::SUCCESS);
    expect(Artisan::call('location:cache'))->toBe(Command::SUCCESS);
    expect($local->get('database.mmdb'))->toBe(file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb'));

    expect(Artisan::call('location:cache'))->toBe(Command::SUCCESS);
    expect($local->get('database.mmdb'))->toBe(file_get_contents(__DIR__.'/../fixtures/GeoLite2-Country-Test.mmdb'));

    Http::assertNothingSent();
});

it('repairs a corrupt local database even when the shared version is unchanged', function () {
    Http::fake();
    $local = Storage::fake('local');
    $shared = Storage::fake('shared');
    $database = file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb');
    $shared->put('city.mmdb', $database);

    config([
        'location.maxmind.storage.disk' => 'shared',
        'location.maxmind.storage.path' => 'city.mmdb',
        'location.maxmind.local.path' => $local->path('city.mmdb'),
    ]);

    expect(Artisan::call('location:cache'))->toBe(Command::SUCCESS);

    $local->put('city.mmdb', 'corrupt database');

    expect(Artisan::call('location:cache'))->toBe(Command::SUCCESS);
    expect($local->get('city.mmdb'))->toBe($database);

    Http::assertNothingSent();
});

it('fails when the matching local and shared databases are both corrupt', function () {
    Http::fake();
    $local = Storage::fake('local');
    $shared = Storage::fake('shared');
    $shared->put('city.mmdb', 'invalid replacement');
    $local->put('city.mmdb', 'corrupt database');
    $local->put('city.mmdb.version', (string) $shared->lastModified('city.mmdb'));

    config([
        'location.maxmind.storage.disk' => 'shared',
        'location.maxmind.storage.path' => 'city.mmdb',
        'location.maxmind.local.path' => $local->path('city.mmdb'),
    ]);

    expect(fn () => Artisan::call('location:cache'))->toThrow(InvalidDatabaseException::class);
    expect($local->get('city.mmdb'))->toBe('corrupt database');

    Http::assertNothingSent();
});

it('fails when shared storage is not configured', function () {
    Http::fake();
    config(['location.maxmind.storage.disk' => null]);

    expect(Artisan::call('location:cache'))->toBe(Command::FAILURE);
    expect(Artisan::output())->toContain('location.maxmind.storage.disk');

    Http::assertNothingSent();
});

it('fails without contacting MaxMind when the shared database is missing', function () {
    Http::fake();
    $local = Storage::fake('local');
    Storage::fake('shared');

    config([
        'location.maxmind.storage.disk' => 'shared',
        'location.maxmind.storage.path' => 'city.mmdb',
        'location.maxmind.local.path' => $local->path('city.mmdb'),
    ]);

    expect(fn () => Artisan::call('location:cache'))->toThrow(RuntimeException::class);
    $local->assertMissing('city.mmdb');

    Http::assertNothingSent();
});

it('rejects an invalid shared database and keeps the local copy', function () {
    Http::fake();
    $local = Storage::fake('local');
    $shared = Storage::fake('shared');
    $database = file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb');
    $local->put('city.mmdb', $database);
    $shared->put('city.mmdb', 'incomplete database');

    config([
        'location.maxmind.storage.disk' => 'shared',
        'location.maxmind.storage.path' => 'city.mmdb',
        'location.maxmind.local.path' => $local->path('city.mmdb'),
    ]);

    expect(fn () => Artisan::call('location:cache'))->toThrow(InvalidDatabaseException::class);
    expect($local->get('city.mmdb'))->toBe($database);

    Http::assertNothingSent();
});
