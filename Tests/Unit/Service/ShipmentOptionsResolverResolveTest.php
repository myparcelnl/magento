<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesProvider;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * resolve() is the builder's single source of shipment options, and the builder
 * writes them into setters that reject null. ShipmentOptions::of() is a
 * bare constructor call that enforces nothing, and every getter is declared
 * nullable, so the non-null guarantee is a convention held here and nowhere
 * else. These tests are what make it a contract.
 */
it('resolves every option to a non-null value', function () {
    $resolved = createShipmentOptions(CountryCodes::CC_NL, CarrierPostNL::NAME, [])->resolve()->toArray();

    expect($resolved)->not->toContain(null)
        ->and(array_keys($resolved))->toHaveCount(13);
});

it('types every resolved option as the setters expect', function () {
    $resolved = createShipmentOptions(CountryCodes::CC_NL, CarrierPostNL::NAME, [])->resolve();
    $values   = $resolved->toArray();

    expect($resolved->getInsurance())->toBeInt()
        ->and($resolved->getLabelDescription())->toBeString();

    // toArray(), not option(): option() casts, so a stored 1 would pass as a bool.
    foreach (ShipmentOption::having('toggle') as $option) {
        expect($values[$option])->toBeBool("'$option' is not a bool");
    }
});

it('asks no capabilities for an order without a shipping address', function () {
    // Without the country guard the lookup fails on a null country and logs a notice.
    mockLoggerFacade()->shouldNotReceive('notice');
    $provider = Mockery::mock(CapabilitiesProvider::class);
    $provider->shouldNotReceive('forApiKey');

    $resolved = createShipmentOptions(null, CarrierPostNL::NAME, [ShipmentOption::SIGNATURE => '1'], false, null, $provider, null, PackageType::PACKAGE_NAME)
        ->resolve()->toArray();

    expect($resolved[ShipmentOption::SIGNATURE])->toBeTrue();
});
