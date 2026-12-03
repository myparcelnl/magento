<?php

declare(strict_types=1);

use Magento\Framework\App\ObjectManager;
use MyParcelNL\Magento\Adapter\DeliveryOptions\ShipmentOptions as ResolvedOptions;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Sdk\Model\Shipment\ShipmentOptions as SdkShipmentOptions;
use Psr\Log\LoggerInterface;

/**
 * Every toggle of the New Shipment form, and an option only capabilities name, from the POST to the
 * shipment the API receives.
 *
 * The form renders the options capabilities offer, or the toggles when they cannot be read. The
 * tests use NL, standard delivery and a package, where no rule turns an option off.
 */
function sdkOptionsFor(array $posted, ?array $storedDeliveryOptions = null, ?CapabilitySet $capabilities = null): SdkShipmentOptions
{
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn(PackageType::PACKAGE);

    return createOrderShipmentOptions($posted, $storedDeliveryOptions, $defaultOptions, [], 'NL', $capabilities)
        ->shipmentOptions(createAddress(['getCountryId' => 'NL']));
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

it('reads the option out of the posted parameters', function (string $option) {
    expect(optionsFromParams(['mypa_' . $option => '1'])[$option] ?? null)->toBe('1');
})->with(ShipmentOption::having('toggle'));

it('resolves the option from the posted options', function (string $option) {
    $resolved = createShipmentOptions('NL', Carrier::POSTNL, [$option => '1'])->resolve();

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

it('skips a chosen option the SDK cannot set, and says so', function () {
    sdkOptionsFor(['deliver_at_postal_point' => '1'], null, capabilitiesOffering('deliverAtPostalPoint'));

    ObjectManager::getInstance()->get(LoggerInterface::class)
        ->shouldHaveReceived('notice')->once()->with(Mockery::pattern('/"deliver_at_postal_point".*100000001/'));
});

it('keeps an option only capabilities named after the persisted keys', function () {
    $keys = array_keys(ResolvedOptions::resolved(['no_tracking' => false])->toArray());

    expect(end($keys))->toBe('no_tracking')
        ->and(ResolvedOptions::resolved(['no_tracking' => false])->getDiscovered())->toBe(['no_tracking' => false]);
});

it('drops a key it does not name from stored checkout data', function () {
    expect(ResolvedOptions::of(['no_tracking' => true])->toArray())->not->toHaveKey('no_tracking');
});

it('reads an option only capabilities name when the form rendered its checkbox', function () {
    $ticked = optionsFromParams([
        'mypa_extra_options_checkboxes_in_form' => '1',
        'mypa_rendered_options'                 => ['no_tracking'],
        'mypa_no_tracking'                      => '1',
    ]);
    $unticked = optionsFromParams([
        'mypa_extra_options_checkboxes_in_form' => '1',
        'mypa_rendered_options'                 => ['no_tracking'],
    ]);

    expect($ticked['no_tracking'] ?? null)->toBe('1')
        ->and($unticked)->toHaveKey('no_tracking')
        ->and($unticked['no_tracking'])->toBeFalse();
});

it('reads no option the form did not render, and no name that is not option-shaped', function () {
    $options = optionsFromParams([
        'mypa_extra_options_checkboxes_in_form' => '1',
        'mypa_rendered_options'                 => ['Not An Option', '../x'],
        'mypa_no_tracking'                      => '1',
    ]);

    expect($options)->not->toHaveKey('no_tracking')
        ->and($options)->not->toHaveKey('Not An Option')
        ->and($options)->not->toHaveKey('../x');
});
