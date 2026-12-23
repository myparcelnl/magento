<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Magento\Framework\App\Config\ScopeConfigInterface;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Sdk\Model\Capabilities\CapabilitiesRequest;

// A new carrier, package type, delivery type and option, through the real Client, over cache and stored-answer doubles.

function unknownValuesResult(): array
{
    return capabilityResult([
        'carrier'       => 'HOOPLA',
        'packageTypes'  => ['PACKAGE', 'HOVERCRATE'],
        'deliveryTypes' => ['STANDARD_DELIVERY', 'DRONE_DELIVERY'],
        'options'       => capabilityOptions([
            'requiresSignature' => ['isRequired' => false, 'requires' => ['teleport'], 'excludes' => []],
            'teleport'          => ['isRequired' => true],
        ]),
    ]);
}

it('caches and stores an answer with values the SDK does not know, and reads it back', function () {
    mockLoggerFacade()->shouldReceive('notice')->byDefault();

    $fixture = makeCapabilitiesProvider([new GuzzleResponse(200, [], capabilitiesBody([unknownValuesResult()]))]);
    $request = CapabilitiesRequest::forCountry('NL');

    $fresh = $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    // A fresh provider over the same cache entries has no memo, so it reads the cache entry.
    $again                   = makeCapabilitiesProvider();
    $again['store']->entries = $fixture['store']->entries;
    $cached                  = $again['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    $cacheEntries = array_values(array_filter($fixture['store']->entries, static function (string $entry): bool {
        return '1' !== $entry;
    }));

    expect($fixture['history'])->toHaveCount(1)
        ->and($again['history'])->toBeEmpty()
        // The raw answer, unknown values included, in both the cache and the stored answers.
        ->and(json_decode($cacheEntries[0], true))->toBe([unknownValuesResult()])
        ->and(array_values($fixture['store']->stored))->toBe([[unknownValuesResult()]]);

    foreach ([$fresh, $cached] as $set) {
        expect($set->isPermissive())->toBeFalse()
            ->and($set->carriers())->toBe(['hoopla'])
            ->and($set->unknownValues())->toBe([
                'carrier'      => ['HOOPLA'],
                'packageType'  => ['HOVERCRATE'],
                'deliveryType' => ['DRONE_DELIVERY'],
            ])
            ->and($set->packageTypesFor('hoopla'))->toBe([PackageType::PACKAGE_NAME])
            // Not offered until an SDK update: the module cannot send it.
            ->and($set->optionsFor('hoopla'))->not->toContain('teleport')
            ->and($set->hasOption('hoopla', null, ShipmentOption::SIGNATURE))->toBeTrue()
            ->and($set->requiresFor('hoopla', null, ShipmentOption::SIGNATURE))->toBe([]);
    }
});

it('serves the stored answer with values the SDK does not know when the API fails', function () {
    mockLoggerFacade()->shouldReceive('notice', 'warning')->byDefault();

    $fixture = makeCapabilitiesProvider([new GuzzleResponse(200, [], capabilitiesBody([unknownValuesResult()]))]);
    $request = CapabilitiesRequest::forCountry('NL');

    $fixture['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    // A new request on a fresh provider: no memo and no cache entry, the API fails, the stored answer remains.
    $again                  = makeCapabilitiesProvider([new GuzzleResponse(500, [], '')]);
    $again['store']->stored = $fixture['store']->stored;

    $set = $again['provider']->forApiKey(CAPABILITIES_TEST_API_KEY, $request);

    expect($again['history'])->toHaveCount(1)
        ->and($set->isPermissive())->toBeFalse()
        ->and($set->carriers())->toBe(['hoopla']);
});

it('stores contract definitions with values the SDK does not know, and reads them back', function () {
    $items = [
        contractDefinitionItem([
            'packageTypes'  => ['PACKAGE', 'HOVERCRATE'],
            'deliveryTypes' => ['STANDARD_DELIVERY', 'DRONE_DELIVERY'],
            'options'       => capabilityOptions(['teleport' => ['isRequired' => true]]),
        ]),
        contractDefinitionItem(['carrier' => 'HOOPLA']),
    ];

    $client = makeCapabilitiesClient([new GuzzleResponse(200, [], contractDefinitionsBody($items))]);
    $row    = json_encode(importedRow([], $client['client']));

    $contracts = contractDefinitionsFor(
        [settingsPathFor('live-key') => $row],
        [ScopeConfigInterface::SCOPE_TYPE_DEFAULT => [0 => [Config::XML_PATH_API_KEY => 'live-key']]]
    );
    $set = $contracts->forApiKey('live-key');

    expect(json_decode($row, true)['contract_definitions'])->toBe($items)
        ->and($set->isPermissive())->toBeFalse()
        ->and($set->carriers())->toBe(['postnl', 'hoopla'])
        ->and($set->unknownValues())->toBe([
            'carrier'      => ['HOOPLA'],
            'packageType'  => ['HOVERCRATE'],
            'deliveryType' => ['DRONE_DELIVERY'],
        ])
        ->and($set->optionsFor('postnl'))->not->toContain('teleport')
        ->and($contracts->insuranceRangeFor('postnl', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0)->max())
        ->toBe(5000);
});
