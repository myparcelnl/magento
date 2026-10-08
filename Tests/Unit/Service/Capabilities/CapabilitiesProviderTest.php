<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesProvider;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Sdk\Model\Capabilities\CapabilitiesRequest;

function capabilitiesOk(?array $results = null): GuzzleResponse
{
    return new GuzzleResponse(200, [], capabilitiesBody($results ?? [capabilityResult()]));
}

it('fetches once and serves the cache after that', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $request = CapabilitiesRequest::forCountry('NL');

    $first  = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);
    $second = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    expect($first->carriers())->toBe(['postnl'])
        ->and($second->carriers())->toBe(['postnl'])
        ->and($fixture['history'])->toHaveCount(1);
});

it('misses the cache when any request field changes', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk(), capabilitiesOk(), capabilitiesOk()]);

    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));
    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('BE'));
    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL')
        ->withPackageType(PackageType::toV2Name(PackageType::MAILBOX_NAME)));

    expect($fixture['history'])->toHaveCount(3)
        ->and($fixture['store']->entries)->toHaveCount(3);
});

it('keeps two accounts apart, and never serves one from the other', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $dpdOnly = capabilityResult(['carrier' => 'DPD', 'options' => ['requiresSignature' => []]]);

    $fixture = makeCapabilitiesProvider([capabilitiesOk(), capabilitiesOk([$dpdOnly])]);

    $request = CapabilitiesRequest::forCountry('NL');
    $first   = $fixture['provider']->forApiKey('key-one', $request);
    $second  = $fixture['provider']->forApiKey('key-two', $request);

    expect($first->carriers())->toBe(['postnl'])
        ->and($second->carriers())->toBe(['dpd'])
        ->and($fixture['history'])->toHaveCount(2);
});

it('never writes the api key anywhere, in the cache id or the tags', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    $written = json_encode([array_keys($fixture['store']->entries), $fixture['store']->savedTags]);

    expect($written)->not->toContain(CAPABILITIES_TEST_API_KEY);
});

it('logs a failure with a fingerprint prefix, never the key', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')
        ->once()
        ->with(Mockery::on(static function (string $message): bool {
            return false === strpos($message, CAPABILITIES_TEST_API_KEY)
                   && false !== strpos($message, 'Capabilities lookup failed');
        }));

    $fixture = makeCapabilitiesProvider([new GuzzleResponse(500, [], '')]);

    expect($fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'))->isPermissive())->toBeTrue();
});

it('fails open on a 500, a timeout and an undecodable body', function () {
    mockLoggerFacade()->shouldReceive('warning')->byDefault();

    $faults = [
        new GuzzleResponse(500, [], 'server error'),
        new ConnectException('timed out', new GuzzleRequest('POST', '/')),
        new GuzzleResponse(200, [], 'not json at all'),
    ];

    foreach ($faults as $index => $fault) {
        $fixture = makeCapabilitiesProvider([$fault]);
        $set     = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

        expect($set->isPermissive())->toBeTrue()
            ->and($set->hasOption('postnl', null, ShipmentOption::AGE_CHECK))->toBeTrue();
    }
});

it('serves the cached answer without a new request', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk(), new GuzzleResponse(500, [], '')]);
    $request = CapabilitiesRequest::forCountry('NL');

    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    // A second CapabilitiesProvider over the same cache: no memo, so it must come from the entry.
    $again = makeCapabilitiesProvider([new GuzzleResponse(500, [], '')]);
    $again['store']->entries = $fixture['store']->entries;

    $set = $again['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    expect($set->isPermissive())->toBeFalse()
        ->and($set->carriers())->toBe(['postnl'])
        ->and($again['history'])->toHaveCount(0);
});

it('writes the entry with a three-hour lifetime, so a capabilities change reaches the shop', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    expect(array_values($fixture['store']->savedTags)[0]['lifeTime'])->toBe(3 * 60 * 60);
});

it('logs each kind of unrecognised value once per fetch, and no option, which the SDK leaves out', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('notice')->once()->with(Mockery::pattern('/packageType value\(s\).*HOVERCRAFT/'));
    $logger->shouldReceive('notice')->never()->with(Mockery::pattern('/option value/'));

    $fixture = makeCapabilitiesProvider([capabilitiesOk([
        capabilityResult([
            'packageTypes' => ['PACKAGE', 'HOVERCRAFT'],
            'options'      => ['aBrandNewOption' => []],
        ]),
    ])]);

    $set = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    // Logged, and still usable: the recognised half of the response survives the unknown half.
    expect($set->packageTypesFor('postnl'))->toBe([PackageType::PACKAGE_NAME]);
});

// ---- not hammering a failing endpoint -------------------------------------

it('remembers a failed request briefly, so a reload does not repeat the burst', function () {
    mockLoggerFacade()->shouldReceive('warning');

    $fixture = makeCapabilitiesProvider([new GuzzleResponse(429, [], '')]);
    $request = CapabilitiesRequest::forCountry('NL');

    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    // A failed request saves only its failure marker.
    expect($fixture['store']->savedTags)->toHaveCount(1)
        ->and(array_values($fixture['store']->savedTags)[0]['lifeTime'])->toBe(60);
});

it('does not call again while a failure is remembered', function () {
    mockLoggerFacade()->shouldReceive('warning')->once();

    // One queued response: a second call would exhaust the handler and fail loudly.
    $fixture = makeCapabilitiesProvider([new GuzzleResponse(429, [], '')]);
    $request = CapabilitiesRequest::forCountry('NL');

    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    // A fresh CapabilitiesProvider over the same cache: no memo, so only the failure entry can stop the call.
    $again = makeCapabilitiesProvider([]);
    $again['store']->entries = $fixture['store']->entries;

    expect($again['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request)->isPermissive())->toBeTrue()
        ->and($again['history'])->toHaveCount(0);
});

it('prefers a previous good answer over a recent failure', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();
    mockLoggerFacade()->shouldReceive('warning')->byDefault();

    $request = CapabilitiesRequest::forCountry('NL');

    // A store holding both a success and a failure entry for the same request.
    $okFixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $okFixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    $failedFixture = makeCapabilitiesProvider([new GuzzleResponse(429, [], '')]);
    $failedFixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    $entries = $okFixture['store']->entries + $failedFixture['store']->entries;
    expect($entries)->toHaveCount(2);

    $both = makeCapabilitiesProvider([]);
    $both['store']->entries = $entries;

    $set = $both['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    expect($set->isPermissive())->toBeFalse()
        ->and($set->carriers())->toBe(['postnl'])
        ->and($both['history'])->toHaveCount(0);
});

/**
 * After a deploy or cache:clean every concurrent request misses the same request at once. Waiting for
 * the holder would queue them all behind one API call, so the rest answer as a failure would.
 */
it('does not call out for a request another request is already fetching', function () {
    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $fixture['store']->lockHeld = true;

    $set = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    expect($fixture['history'])->toHaveCount(0)
        ->and($set->isPermissive())->toBeTrue();
});

it('releases the fetch lock once it has the answer', function () {
    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);

    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    expect($fixture['store']->unlockedNames)->toBe($fixture['store']->lockedNames);
});

it('fails open when the cache or the lock backend throws', function (string $call) {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()->with(Mockery::pattern('/Capabilities lookup failed.*refused the ' . $call . '/'));
    $logger->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $fixture['store']->throwOn = $call;

    expect($fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'))->isPermissive())->toBeTrue()
        // Releases the lock it took, and only that one.
        ->and($fixture['store']->unlockedNames)->toBe($fixture['store']->lockedNames);
})->with(['load', 'lock']);

it('fails open when the stored copy cannot be read', function () {
    $fixture = makeCapabilitiesProvider([]);
    $fixture['store']->lockHeld = true;
    $fixture['store']->throwOn  = 'storeLoad';

    expect($fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'))->isPermissive())->toBeTrue();
});

it('keeps the fetched answer when the cache refuses to save it', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()->with(Mockery::pattern('/refused the save\. Serving the last stored answer/'));
    $logger->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $fixture['store']->throwOn = 'save';

    $set = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    expect($set->isPermissive())->toBeFalse()
        ->and($set->carriers())->toBe(['postnl'])
        ->and($fixture['store']->unlockedNames)->toBe($fixture['store']->lockedNames);
});

it('stores a copy of every answer it fetches', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    expect($fixture['store']->stored)->toHaveCount(1)
        ->and(array_values($fixture['store']->stored)[0])->toBe([capabilityResult()]);
});

it('still answers when the copy cannot be stored', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()->with(Mockery::pattern('/Could not store the capabilities answer/'));
    $logger->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([capabilitiesOk()]);
    $fixture['store']->throwOn = 'storeSave';

    $set = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, CapabilitiesRequest::forCountry('NL'));

    expect($set->carriers())->toBe(['postnl'])
        ->and($fixture['store']->entries)->toHaveCount(1);
});

/**
 * After a cache:clean or a Redis restart only the stored copy is left. Whatever stops the fetch, the
 * request gets its last answer rather than everything.
 */
it('serves the stored answer when the cache is empty and it cannot fetch', function (Closure $cannotFetch, int $apiCalls) {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();
    mockLoggerFacade()->shouldReceive('warning')->byDefault();

    $request = CapabilitiesRequest::forCountry('NL');
    $first   = makeCapabilitiesProvider([capabilitiesOk()]);
    $first['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    $again = makeCapabilitiesProvider([new GuzzleResponse(500, [], '')]);
    $again['store']->stored = $first['store']->stored;
    $cannotFetch($again['store'], $request);

    $set = $again['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    expect($set->isPermissive())->toBeFalse()
        ->and($set->carriers())->toBe(['postnl'])
        ->and($again['history'])->toHaveCount($apiCalls);
})->with([
    'the fetch fails'          => [static function (): void {}, 1],
    'another request fetches'  => [static function (object $store): void {
        $store->lockHeld = true;
    }, 0],
    'a failure is remembered'  => [static function (object $store, CapabilitiesRequest $request): void {
        // A failed fetch of the same request leaves only its failure marker in the cache.
        $failed = makeCapabilitiesProvider([new GuzzleResponse(429, [], '')]);
        $failed['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);
        $store->entries = $failed['store']->entries;
    }, 0],
    'the cache backend is down' => [static function (object $store): void {
        $store->throwOn = 'load';
    }, 0],
]);

it('says in the log which answer a failed fetch served', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $request = CapabilitiesRequest::forCountry('NL');
    $first   = makeCapabilitiesProvider([capabilitiesOk()]);
    $first['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    $again = makeCapabilitiesProvider([new GuzzleResponse(500, [], '')]);
    $again['store']->stored = $first['store']->stored;

    mockLoggerFacade()->shouldReceive('warning')->once()->with(Mockery::pattern('/Serving the last stored answer\.$/'));

    $again['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);
});
