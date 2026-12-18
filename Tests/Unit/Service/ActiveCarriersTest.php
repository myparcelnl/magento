<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Service\ActiveCarriers;
use MyParcelNL\Magento\Service\Config;

/**
 * @param string[] $reported   V2 carrier names capabilities report for $country
 * @param string[] $switchedOn module carrier names with delivery switched on
 * @param string[] $pickupOn   module carrier names with pickup switched on
 */
function activeCarriersFor(array $reported, array $switchedOn, string $country = 'NL', array $pickupOn = []): array
{
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getBoolConfig')->andReturnUsing(static function (string $path, string $key) use ($switchedOn, $pickupOn): bool {
        $on = [Config::CARRIER_DELIVERY_ACTIVE => $switchedOn, Config::CARRIER_PICKUP_ACTIVE => $pickupOn][$key] ?? [];

        return in_array(Config::getCarrierFromPath($path . $key), $on, true);
    });

    $answer = [] === $reported
        ? CapabilitySet::permissive()
        : CapabilitySet::fromApiResults(array_map(static fn (string $carrier): array => capabilityResult(['carrier' => $carrier]), $reported));

    return (new ActiveCarriers($config, capabilityLookupWith($answer, $country)))->forCountry(1, $country);
}

it('offers a reported carrier the SDK knows once it is switched on', function () {
    expect(activeCarriersFor(['POSTNL', 'CHEAP_CARGO'], ['postnl', 'cheapcargo']))
        ->toBe(['postnl', 'cheapcargo']);
});

it('never offers a carrier the SDK does not know, even with its toggle on', function () {
    expect(activeCarriersFor(['POSTNL', 'HOOPLA'], ['postnl', 'hoopla']))->toBe(['postnl']);
});

it('never offers a carrier capabilities do not report for the country, even with its toggle on', function () {
    expect(activeCarriersFor(['DPD'], ['postnl', 'dpd'], 'BE'))->toBe(['dpd']);
});

it('offers a carrier with only pickup switched on', function () {
    expect(activeCarriersFor(['POSTNL', 'DPD'], [], 'NL', ['postnl']))->toBe(['postnl']);
});

it('offers no carrier when capabilities answered permissively', function () {
    expect(activeCarriersFor([], ['postnl', 'dpd']))->toBe([]);
});
