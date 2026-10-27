<?php

declare(strict_types=1);

use MyParcelNL\Magento\Adapter\DeliveryOptions\ShipmentOptions as ResolvedOptions;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\ShipmentOptions\OptionChanges;
use MyParcelNL\Sdk\Model\Shipment\ShipmentOptions as SdkShipmentOptions;

/*
 * Every toggle of the shipment options form, and an option only capabilities name, from the POST to
 * the shipment the API receives.
 *
 * The form renders the options capabilities offer, or the toggles when they cannot be read. The
 * tests use NL, standard delivery and a package, where no rule turns an option off.
 */

/** The SDK shipment options that the export builds from $chosen, for a PostNL NL package. */
function sdkOptionsFor(array $chosen, ?array $storedDeliveryOptions = null, ?CapabilitySet $capabilities = null): SdkShipmentOptions
{
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn(PackageType::PACKAGE);
    $defaultOptions->shouldReceive('getSourceOf')->andReturnNull();

    return createOrderShipmentOptions($chosen, $storedDeliveryOptions, $defaultOptions, [], 'NL', $capabilities)
        ->sdkShipmentOptions();
}

/** PostNL capabilities that also offer $v2Option, an option the module has no rule for. */
function capabilitiesOffering(string $v2Option): CapabilitySet
{
    return CapabilitySet::fromApiResults([capabilityResult([
        'options' => capabilityOptions([$v2Option => ['isRequired' => false, 'isSelectedByDefault' => false]]),
    ])]);
}

function sdkValueOf(SdkShipmentOptions $options, string $option)
{
    return $options->{SdkShipmentOptions::getters()[$option]}();
}

it('reads the option out of the posted changes', function (string $option) {
    expect(OptionChanges::fromRequest(['options' => [$option => '1']])->options()[$option] ?? null)->toBeTrue();
})->with(ShipmentOption::having('toggle'));

it('resolves the option the order holds', function (string $option) {
    $resolved = createShipmentOptions('NL', 'postnl', [$option => '1'])->resolve();

    expect($resolved->toArray()[$option] ?? null)->toBeTrue();
})->with(ShipmentOption::having('toggle'));

it('sets the option on the shipment the API receives', function (string $option) {
    expect(sdkValueOf(sdkOptionsFor([$option => '1']), $option))->toBe(1);
})->with(ShipmentOption::having('toggle'));

it('sends a literal 0 when the option is not chosen', function (string $option) {
    // RefTypesIntBoolean is checked against [0, 1] with a strict in_array, so false would throw.
    expect(sdkValueOf(sdkOptionsFor([]), $option))->toBe(0);
})->with(ShipmentOption::having('toggle'));

it('never sends return on a pickup, whatever was chosen', function () {
    $options = sdkOptionsFor(
        [ShipmentOption::RETURN => '1'],
        storedDeliveryOptions(['deliveryType' => DeliveryType::PICKUP_NAME])->toArray()
    );

    expect($options->getReturn())->toBe(0);
});

it('sends an option only capabilities named, when the SDK can set it', function () {
    $options = sdkOptionsFor(['no_tracking' => '1'], null, capabilitiesOffering('noTracking'));

    expect($options->getNoTracking())->toBe(1);
});

it('keeps an option only capabilities named after the persisted keys', function () {
    $keys = array_keys(ResolvedOptions::resolved(['no_tracking' => false])->toArray());

    expect(end($keys))->toBe('no_tracking')
        ->and(ResolvedOptions::resolved(['no_tracking' => false])->getDiscovered())->toBe(['no_tracking' => false]);
});

it('keeps an option a merchant saved that only capabilities name, and drops anything else', function () {
    $stored = ResolvedOptions::of(['no_tracking' => false, 'Not An Option' => true, 'odd' => 'yes'])->toArray();

    expect($stored)->toHaveKey('no_tracking')
        ->and($stored['no_tracking'])->toBeFalse()
        ->and($stored)->not->toHaveKey('Not An Option')
        ->and($stored)->not->toHaveKey('odd');
});

it('takes no shipment option from an export request: the order holds them', function () {
    $collection = collectionFromParams(['mypa_signature' => '1', 'mypa_label_amount' => '5', 'mypa_carrier' => 'dpd']);

    expect([$collection->getOption('signature'), $collection->getOption('label_amount'), $collection->getOption('carrier')])
        ->toBe([null, null, null]);
});
