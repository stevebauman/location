<?php

namespace Stevebauman\Location\Tests\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Stevebauman\Location\Commands\Update;
use Stevebauman\Location\Drivers\MaxMind;

beforeEach(function () {
    $local = Storage::fake('maxmind-local');

    config([
        'location.driver' => MaxMind::class,
        'location.fallbacks' => [],
        'location.maxmind.license_key' => 'test',
        'location.maxmind.local.url' => 'https://example.com/download?edition_id=GeoLite2-City&suffix=tar.gz',
        'location.maxmind.local.path' => $local->path('city.mmdb'),
        'location.maxmind.storage.disk' => null,
        'location.maxmind.storage.path' => 'databases/city.mmdb',
    ]);
});

it('checks the release date before downloading another database', function () {
    $archive = file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz');
    $first = ['Last-Modified' => 'Tue, 10 Dec 2024 12:00:00 GMT'];
    $second = ['Last-Modified' => 'Fri, 13 Dec 2024 12:00:00 GMT'];

    Http::fakeSequence(config('location.maxmind.local.url'))
        ->push($archive, 200, $first)
        ->push('', 200, $first)
        ->push('', 200, $second)
        ->push($archive, 200, $second)
        ->push('', 200, $second);

    $this->artisan(Update::class)->assertSuccessful();
    $this->artisan(Update::class)->expectsOutputToContain('already up to date')->assertSuccessful();
    $this->artisan(Update::class)->assertSuccessful();
    $this->artisan(Update::class)->expectsOutputToContain('already up to date')->assertSuccessful();

    expect(Http::recorded()->map(fn ($pair) => $pair[0]->method())->all())
        ->toBe(['GET', 'HEAD', 'HEAD', 'GET', 'HEAD']);
});

it('restores a missing local copy from current shared storage without another MaxMind download', function () {
    $shared = Storage::fake('maxmind');
    config(['location.maxmind.storage.disk' => 'maxmind']);
    $date = ['Last-Modified' => 'Tue, 10 Dec 2024 12:00:00 GMT'];

    Http::fakeSequence()
        ->push(file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz'), 200, $date)
        ->push('', 200, $date);

    $this->artisan(Update::class)->assertSuccessful();

    $local = Storage::fake('another-server');
    config(['location.maxmind.local.path' => $local->path('city.mmdb')]);

    $this->artisan(Update::class)->assertSuccessful();

    expect($local->get('city.mmdb'))->toBe($shared->get('databases/city.mmdb'));
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->method() === 'HEAD');
});

it('bypasses the freshness check when forced', function () {
    $archive = file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz');
    $date = ['Last-Modified' => 'Tue, 10 Dec 2024 12:00:00 GMT'];

    Http::fakeSequence()->push($archive, 200, $date)->push($archive, 200, $date);

    $this->artisan(Update::class)->assertSuccessful();
    $this->artisan(Update::class, ['--force' => true])->assertSuccessful();

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request) => $request->method() === 'HEAD');
});

it('records the release date on the first update after upgrading', function () {
    $local = Storage::disk('maxmind-local');
    $local->put('city.mmdb', file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb'));

    Http::fakeSequence()->push(file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz'), 200, [
        'Last-Modified' => 'Tue, 10 Dec 2024 12:00:00 GMT',
    ]);

    $this->artisan(Update::class)->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->method() === 'GET');
    expect($local->get('city.mmdb.last-modified'))->toBe('1733832000');
});

it('keeps the download URL out of connection errors when checking for updates', function () {
    $local = Storage::disk('maxmind-local');
    $local->put('city.mmdb', file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb'));
    $local->put('city.mmdb.last-modified', '1733832000');

    Http::fake(fn (Request $request) => throw new ConnectionException("Unable to connect to {$request->url()}"));

    expect(fn () => $this->artisan(Update::class)->run())
        ->toThrow(ConnectionException::class, 'Unable to connect to MaxMind to check for database updates.');
});

it('does not download again when MaxMind rate limits the check', function () {
    Http::fakeSequence()
        ->push(file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz'), 200, [
            'Last-Modified' => 'Tue, 10 Dec 2024 12:00:00 GMT',
        ])
        ->push('', 429);

    $this->artisan(Update::class)->assertSuccessful();

    expect(fn () => $this->artisan(Update::class)->run())
        ->toThrow(RuntimeException::class, 'Failed to check for MaxMind database updates');

    Http::assertSentCount(2);
});

it('downloads when the server cannot provide a release date', function (int $status, array $headers) {
    $archive = file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz');
    $local = Storage::disk('maxmind-local');
    $local->put('city.mmdb', file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb'));
    $local->put('city.mmdb.last-modified', '1733832000');

    Http::fakeSequence()
        ->push('', $status, $headers)
        ->push($archive);

    $this->artisan(Update::class)->assertSuccessful();

    expect(Http::recorded()->map(fn ($pair) => $pair[0]->method())->all())->toBe(['HEAD', 'GET']);
    expect($local->get('city.mmdb.last-modified'))->toBe('');
})->with([
    'missing header' => [200, []],
    'invalid date' => [200, ['Last-Modified' => 'invalid']],
    'HEAD not allowed' => [405, []],
    'HEAD not implemented' => [501, []],
]);

it('publishes again if the shared database is missing even with a saved release date', function () {
    $shared = Storage::fake('maxmind');
    config(['location.maxmind.storage.disk' => 'maxmind']);
    $shared->put('databases/city.mmdb.last-modified', '1733832000');

    Http::fakeSequence()->push(file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz'), 200, [
        'Last-Modified' => 'Tue, 10 Dec 2024 12:00:00 GMT',
    ]);

    $this->artisan(Update::class)->assertSuccessful();

    $shared->assertExists('databases/city.mmdb');
    Http::assertSent(fn (Request $request) => $request->method() === 'GET');
});

it('keeps the previous release date after a failed download so the next update retries', function () {
    $local = Storage::disk('maxmind-local');
    $local->put('city.mmdb', file_get_contents(__DIR__.'/../fixtures/GeoLite2-City-Test.mmdb'));
    $local->put('city.mmdb.last-modified', '1733832000');
    $newer = ['Last-Modified' => 'Fri, 13 Dec 2024 12:00:00 GMT'];

    Http::fakeSequence()
        ->push('', 200, $newer)
        ->push('Unavailable', 503, $newer)
        ->push('', 200, $newer)
        ->push(file_get_contents(__DIR__.'/../fixtures/maxmind.tar.gz'), 200, $newer);

    expect(fn () => $this->artisan(Update::class)->run())
        ->toThrow(RuntimeException::class, 'Failed to download MaxMind database');

    expect($local->get('city.mmdb.last-modified'))->toBe('1733832000');

    $this->artisan(Update::class)->assertSuccessful();

    expect(Http::recorded()->map(fn ($pair) => $pair[0]->method())->all())->toBe(['HEAD', 'GET', 'HEAD', 'GET']);
});
