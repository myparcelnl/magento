<?php

declare(strict_types=1);

use MyParcelNL\Sdk\Model\Capabilities\CapabilitiesRequest;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use MyParcelNL\Magento\Model\Cache\Type\Capabilities as CapabilitiesCache;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefCapabilitiesResponseOptionsInsuranceOptionV2;
use MyParcelNL\Sdk\Client\Generated\CoreApi\ObjectSerializer;
use MyParcelNL\Magento\Service\Capabilities\Client as CapabilitiesClient;
use Magento\Framework\Lock\LockManagerInterface;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesProvider;
use MyParcelNL\Magento\Model\Shipment\Capabilities\InsuranceRange;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Model\Shipment\Capabilities\StoredAnswers;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Proxy\ProxyConfig;
use PHPUnit\Framework\Assert;
use MyParcelNL\Magento\Service\Hash\Fingerprint;

const CAPABILITIES_TEST_API_KEY = 'test-api-key-do-not-log';

/** @return string[] the carriers whose settings merchants have stored, in their old tab order */
function legacyCarriers(): array
{
    return ['postnl', 'dhlforyou', 'dhleuroplus', 'dhlparcelconnect', 'upsstandard', 'dpd', 'gls', 'trunkrs'];
}

/**
 * The `options` object both endpoints return, in cents. Shared so a change to the insurance shape
 * lands in one place.
 */
function capabilityOptions(array $overrides = []): array
{
    return array_replace([
        'requiresSignature'     => ['isRequired' => false, 'isSelectedByDefault' => false],
        'recipientOnlyDelivery' => ['isRequired' => false, 'isSelectedByDefault' => false],
        'insurance'             => [
            'isRequired' => false,
            'min'        => ['amount' => 0, 'currency' => 'EUR'],
            'max'        => ['amount' => 500000, 'currency' => 'EUR'],
            'default'    => ['amount' => 10000, 'currency' => 'EUR'],
        ],
    ], $overrides);
}

/**
 * One `results` entry, shaped like the V2 response: camelCase response keys, `carrier` a bare enum
 * string, option values carrying their own properties.
 */
function capabilityResult(array $overrides = []): array
{
    return array_replace([
        'carrier'       => 'POSTNL',
        'contract'      => ['id' => 1],
        'packageTypes'  => ['PACKAGE', 'MAILBOX', 'DIGITAL_STAMP', 'SMALL_PACKAGE'],
        'deliveryTypes' => ['STANDARD_DELIVERY', 'MORNING_DELIVERY', 'EVENING_DELIVERY', 'PICKUP_DELIVERY'],
        'options'       => capabilityOptions(),
        'collo'         => ['max' => 10],
    ], $overrides);
}

/** One `items` entry from the contract-definitions endpoint. One parser reads it and a `results` entry. */
function contractDefinitionItem(array $overrides = []): array
{
    return array_replace([
        'carrier'          => 'POSTNL',
        'packageTypes'     => ['PACKAGE', 'MAILBOX', 'DIGITAL_STAMP', 'SMALL_PACKAGE'],
        'deliveryTypes'    => ['STANDARD_DELIVERY', 'PICKUP_DELIVERY'],
        'transactionTypes' => ['DELIVERY'],
        'options'          => capabilityOptions(),
        'collo'            => ['max' => 10],
    ], $overrides);
}

/** The whole response envelope, JSON-encoded, ready for a MockHandler Response body. */
function capabilitiesBody(array $results): string
{
    return (string) json_encode(['results' => $results]);
}

/** The contract-definitions envelope. It uses `items`, not `results`: the one shape difference. */
function contractDefinitionsBody(array $items): string
{
    return (string) json_encode(['items' => $items]);
}

/**
 * The stored account settings row Importer writes and both readers decode.
 *
 * $overrides replaces whole top-level keys, so a caller can hand back a row that misses or breaks
 * one of them: the shapes AccountSettings must survive.
 *
 * @param array<string, mixed> $overrides
 */
function accountSettingsRow(array $items, array $overrides = []): string
{
    return (string) json_encode(array_replace([
        'shop'                 => ['id' => 42, 'name' => 'Test Shop'],
        'account'              => ['id' => 7, 'proposition_id' => 1],
        'contract_definitions' => $items,
    ], $overrides));
}

/**
 * @param  \GuzzleHttp\Psr7\Response[]|\Throwable[] $responses
 * @return array{client: CapabilitiesClient, history: array, handler: \GuzzleHttp\Handler\MockHandler}
 */
function makeCapabilitiesClient(array $responses = []): array
{
    $history = [];
    $mock    = new MockHandler($responses);

    // Innermost, so the history holds the request as sent, after the client's own middleware.
    $handler = Middleware::history($history)($mock);

    $client = new CapabilitiesClient(createUserAgent(), new GuzzleClient(['handler' => HandlerStack::create($handler)]));

    return [
        'client'  => $client,
        'history' => &$history,
        'handler' => $mock,
    ];
}

/** A raw insurance option value with EUR bounds in cents, as the API reports it. */
function insuranceBounds(int $minCents, int $maxCents, bool $required = false): array
{
    return [
        'isRequired' => $required,
        'min'        => ['amount' => $minCents, 'currency' => 'EUR'],
        'max'        => ['amount' => $maxCents, 'currency' => 'EUR'],
    ];
}

/** The insurance option model the SDK reads from this raw option value. */
function insuranceOption(array $raw): RefCapabilitiesResponseOptionsInsuranceOptionV2
{
    return ObjectSerializer::deserialize($raw, RefCapabilitiesResponseOptionsInsuranceOptionV2::class);
}

/** The range InsuranceRange reads from this raw insurance option value, as the SDK models it. */
function insuranceRangeOf(?array $raw): ?InsuranceRange
{
    return InsuranceRange::fromOptionValue(null === $raw ? null : insuranceOption($raw));
}

function failCapabilitiesBackendIfAsked(object $store, string $call): void
{
    if ($call === $store->throwOn) {
        throw new RuntimeException("cache backend refused the $call");
    }
}

/**
 * A CapabilitiesProvider over an in-memory cache double, so cache hits and misses are observable.
 *
 * @param  \GuzzleHttp\Psr7\Response[]|\Throwable[] $responses
 * @return array{provider: CapabilitiesProvider, history: array, store: object}
 */
function makeCapabilitiesProvider(array $responses = []): array
{
    $client = makeCapabilitiesClient($responses);

    $store = new class {
        public array $entries = [];
        public array $savedTags = [];
        public bool $lockHeld = false;
        public array $lockedNames = [];
        public array $unlockedNames = [];
        /** 'load', 'save', 'lock', 'storeLoad' or 'storeSave': that call throws, as an unreachable or full backend does. */
        public ?string $throwOn = null;
        /** StoredAnswers' rows, keyed "apiKey|requestKey". */
        public array $stored = [];
    };

    $cache = Mockery::mock(CapabilitiesCache::class);
    $cache->shouldReceive('load')->andReturnUsing(static function (string $id) use ($store) {
        failCapabilitiesBackendIfAsked($store, 'load');

        return $store->entries[$id] ?? false;
    });
    $cache->shouldReceive('save')->andReturnUsing(
        static function ($data, string $id, array $tags = [], $lifeTime = null) use ($store): bool {
            failCapabilitiesBackendIfAsked($store, 'save');
            $store->entries[$id]   = (string) $data;
            $store->savedTags[$id] = ['tags' => $tags, 'lifeTime' => $lifeTime];

            return true;
        }
    );

    // Granted unless a test says otherwise: the lock only keeps concurrent requests off one fetch,
    // and a single-threaded test is never the second holder. Set $store->lockHeld to refuse it.
    $lockManager = Mockery::mock(LockManagerInterface::class);
    $lockManager->shouldReceive('lock')->andReturnUsing(static function (string $name) use ($store): bool {
        failCapabilitiesBackendIfAsked($store, 'lock');
        $store->lockedNames[] = $name;

        return ! $store->lockHeld;
    });
    $lockManager->shouldReceive('unlock')->andReturnUsing(static function (string $name) use ($store): bool {
        $store->unlockedNames[] = $name;

        return true;
    });

    $storedAnswers = Mockery::mock(StoredAnswers::class);
    $storedAnswers->shouldReceive('load')->andReturnUsing(static function (string $key, string $requestKey) use ($store): ?array {
        failCapabilitiesBackendIfAsked($store, 'storeLoad');

        return $store->stored["$key|$requestKey"] ?? null;
    });
    $storedAnswers->shouldReceive('save')->andReturnUsing(static function (string $key, string $requestKey, array $results) use ($store): void {
        failCapabilitiesBackendIfAsked($store, 'storeSave');
        $store->stored["$key|$requestKey"] = $results;
    });

    return [
        'provider'   => new CapabilitiesProvider(
            $client['client'],
            $cache,
            new Fingerprint(),
            $lockManager,
            $storedAnswers
        ),
        'history'    => &$client['history'],
        'store'      => $store,
    ];
}

/** A real CapabilitiesLookup over $provider, for stores whose API key is $apiKey. */
function capabilitiesLookupOver(CapabilitiesProvider $provider, string $apiKey = CAPABILITIES_TEST_API_KEY): CapabilitiesLookup
{
    return new CapabilitiesLookup($provider, createShipmentApiProvider(createConfig(['api/key' => $apiKey])));
}

/**
 * The captured acceptance response InsuranceShapeConformanceTest reads. Written by that file's live
 * case, which is the only supported way to refresh it.
 */
function acceptanceCapabilitiesFixturePath(): string
{
    return __DIR__ . '/../Fixtures/capabilities-acceptance-v2.json';
}

/** The acceptance response, parsed. */
function acceptanceCapabilitiesResults(): array
{
    return json_decode((string) file_get_contents(acceptanceCapabilitiesFixturePath()), true);
}

/**
 * One carrier's option graph from the acceptance response, with its real requires and excludes.
 * PostNL's: age check requires signature and only recipient, receipt code requires insurance and
 * excludes both of those.
 */
function acceptanceOptionsFor(string $v2Carrier, array $overrides = []): array
{
    foreach (acceptanceCapabilitiesResults() as $result) {
        if ($v2Carrier === $result['carrier']) {
            return array_replace_recursive($result['options'], $overrides);
        }
    }

    throw new LogicException("The acceptance fixture has no $v2Carrier result.");
}

/**
 * A real response reduced to the five keys CapabilitySet reads. An allow-list, so a
 * key naming the account it came from cannot reach the committed fixture.
 */
function scrubCapabilitiesResults(array $results): array
{
    return array_values(array_map(
        static fn(array $result): array => array_intersect_key(
            $result,
            array_flip(['carrier', 'packageTypes', 'deliveryTypes', 'collo', 'options'])
        ),
        $results
    ));
}

/**
 * A capabilities client that really calls acceptance. Only InsuranceShapeConformanceTest's live case
 * builds one; every other capabilities test goes through makeCapabilitiesClient()'s MockHandler.
 */
function makeAcceptanceCapabilitiesClient(): CapabilitiesClient
{
    $acceptanceHost = (string) parse_url(ProxyConfig::HOSTS[ProxyConfig::HOST_CORE][ProxyConfig::KEY_ACCEPTANCE_URL], PHP_URL_HOST);

    $stack = HandlerStack::create();
    $stack->push(Middleware::mapRequest(static function ($request) use ($acceptanceHost) {
        return $request->withUri($request->getUri()->withHost($acceptanceHost));
    }));

    return new CapabilitiesClient(createUserAgent(), new GuzzleClient(['handler' => $stack]));
}

/**
 * Assert that each insurance option carries the flat Money properties and that InsuranceRange parses them.
 *
 * The deprecated `insuredAmount` wrapper can appear beside them; InsuranceRange ignores it.
 */
function assertFlatInsuranceShape(array $results): void
{
    expect($results)->not->toBeEmpty();

    $seen = 0;

    foreach ($results as $result) {
        $insurance = $result['options']['insurance'] ?? null;

        if (! is_array($insurance)) {
            continue;
        }

        $seen++;

        $where = sprintf(
            '%s insurance option carries: %s',
            (string) ($result['carrier'] ?? 'unknown carrier'),
            implode(', ', array_keys($insurance))
        );

        Assert::assertTrue(
            isset($insurance['max']['amount']) && is_numeric($insurance['max']['amount']),
            "No flat max Money property. $where"
        );

        foreach (['min', 'default'] as $key) {
            if (array_key_exists($key, $insurance)) {
                Assert::assertTrue(
                    isset($insurance[$key]['amount']) && is_numeric($insurance[$key]['amount']),
                    "Flat $key is not a Money object. $where"
                );
            }
        }

        // The assertion that matters: the wire shape and the parser still agree.
        Assert::assertNotNull(
            insuranceRangeOf($insurance),
            "InsuranceRange read no range from this shape. $where"
        );
    }

    expect($seen)->toBeGreaterThan(0);
}

/**
 * A CapabilitiesLookup over capabilitiesProviderAnswering(). A request the test did not seed fails it:
 * that is the assertion that the code asked only the requests the test seeded.
 *
 * Requests are keyed by module package type name, with '' for the package-type-agnostic lookup, and
 * '<package type>|<option,option>|<delivery type>' for a lookup with an option filter or a delivery
 * type; options in sorted order. Pass a single CapabilitySet to seed every unfiltered request at once,
 * for a test the request distinction is not about.
 *
 * @param CapabilitySet|array<string,CapabilitySet> $answers
 */
function capabilityLookupWith($answers, string $country = 'NL'): CapabilitiesLookup
{
    return capabilitiesLookupOver(capabilitiesProviderAnswering($answers, $country));
}

/**
 * A CapabilitiesProvider that answers only the seeded requests for CAPABILITIES_TEST_API_KEY in
 * $country, without a carrier. Keys as capabilityLookupWith() takes them.
 *
 * @param CapabilitySet|array<string,CapabilitySet> $answers
 */
function capabilitiesProviderAnswering($answers, string $country = 'NL'): CapabilitiesProvider
{
    // One set answers every package type, with or without options.
    $everyRequest = $answers instanceof CapabilitySet ? $answers : null;
    $answers      = $everyRequest ? [] : $answers;
    $byV2Name     = [];

    foreach ($answers as $request => $set) {
        // A key is "<package type>[|<option,option>[|<delivery type>]]", the options sorted.
        [$packageType, $options, $deliveryType] = array_pad(explode('|', (string) $request, 3), 3, '');
        $v2Name         = '' === $packageType ? '' : (string) PackageType::toV2Name($packageType);
        $v2DeliveryType = '' === $deliveryType ? '' : (string) DeliveryType::toV2Name($deliveryType);

        $byV2Name[$v2Name . '|' . $options . '|' . $v2DeliveryType] = $set;
    }

    $provider = Mockery::mock(CapabilitiesProvider::class);
    $provider->shouldReceive('forApiKey')->andReturnUsing(
        static function (string $apiKey, CapabilitiesRequest $request) use ($byV2Name, $everyRequest, $country): CapabilitySet {
            $options = array_keys($request->getOptions() ?? []);
            sort($options);
            $seeded = (string) $request->getPackageType() . '|' . implode(',', $options) . '|' . (string) $request->getDeliveryType();

            if (CAPABILITIES_TEST_API_KEY !== $apiKey || $country !== $request->getCountryCode()
                || null !== $request->getCarrier()
                || (! $everyRequest && ! isset($byV2Name[$seeded]))) {
                throw new LogicException("The test seeded no capabilities answer for {$request->getCountryCode()}, '$seeded'.");
            }

            return $everyRequest ?? $byV2Name[$seeded];
        }
    );

    return $provider;
}

/**
 * A lookup whose provider records every request it is asked.
 *
 * @return array{0: CapabilitiesLookup, 1: ArrayObject<int, CapabilitiesRequest>}
 */
function recordingCapabilitiesLookup(): array
{
    $requests = new ArrayObject();
    $provider = Mockery::mock(CapabilitiesProvider::class);
    $provider->shouldReceive('forApiKey')->andReturnUsing(
        static function (string $apiKey, CapabilitiesRequest $request) use ($requests): CapabilitySet {
            $requests[] = $request;

            return CapabilitySet::fromApiResults([]);
        }
    );

    return [capabilitiesLookupOver($provider), $requests];
}
