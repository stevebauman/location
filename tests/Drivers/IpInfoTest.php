<?php

namespace Stevebauman\Location\Tests\Drivers;

use Illuminate\Support\Fluent;
use Mockery as m;
use Stevebauman\Location\Drivers\IpInfo;
use Stevebauman\Location\Facades\Location;
use Stevebauman\Location\Position;

it('builds HTTPS URLs with and without the optional token', function () {
    $driver = new IpInfo;

    config(['location.ipinfo.token' => null]);
    expect($driver->url('192.0.2.1'))->toBe('https://ipinfo.io/192.0.2.1');

    config(['location.ipinfo.token' => 'example']);
    expect($driver->url('2001:db8::1'))->toBe('https://ipinfo.io/2001:db8::1?token=example');
});

it('it can process fluent response', function () {
    $driver = m::mock(IpInfo::class)->makePartial();

    $attributes = [
        'country' => 'US',
        'region' => 'California',
        'city' => 'Long Beach',
        'postal' => 'M5A',
        'loc' => '50,50',
        'timezone' => 'America/Toronto',
    ];

    $driver
        ->shouldAllowMockingProtectedMethods()
        ->shouldReceive('process')->once()->andReturn(new Fluent($attributes));

    Location::setDriver($driver);

    $position = Location::get();

    expect($position)->toBeInstanceOf(Position::class);

    expect($position->toArray())->toEqual([
        'countryName' => null,
        'currencyCode' => null,
        'countryCode' => 'US',
        'regionCode' => null,
        'regionName' => 'California',
        'cityName' => 'Long Beach',
        'zipCode' => 'M5A',
        'isoCode' => null,
        'postalCode' => 'M5A',
        'latitude' => '50',
        'longitude' => '50',
        'metroCode' => null,
        'areaCode' => null,
        'ip' => '66.102.0.0',
        'timezone' => 'America/Toronto',
        'driver' => get_class($driver),
    ]);
});
