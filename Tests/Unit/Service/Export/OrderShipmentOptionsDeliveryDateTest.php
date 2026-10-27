<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\DefaultOptions;

/** The delivery date is not limited to package type package or to NL. */

it('sends the delivery date with a package small', function () {
    // Stored, as the checkout and the modal store it: the real DefaultOptions answers package without one.
    $subject = createOrderShipmentOptions(
        [],
        ['deliveryType' => 'standard', 'date' => '2099-08-20', 'packageType' => PackageType::PACKAGE_SMALL_NAME],
        Mockery::mock(DefaultOptions::class),
        [],
        'DE'
    );

    expect($subject->sdkShipmentOptions()->getDeliveryDate())->toBe('2099-08-20 00:00:00');
});

/** The API refuses a delivery date for DPD and bpost, and together with collect. */
function deliveryDateSentFor(string $carrier, array $chosen = []): ?string
{
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn(PackageType::PACKAGE);
    $defaultOptions->shouldReceive('getCarrierName')->andReturn($carrier);

    return createOrderShipmentOptions(
        $chosen,
        ['carrier' => $carrier, 'deliveryType' => 'standard', 'date' => '2099-08-20'],
        $defaultOptions
    )->sdkShipmentOptions()->getDeliveryDate();
}

it('sends no delivery date for a carrier that refuses one', function (string $carrier) {
    expect(deliveryDateSentFor($carrier))->toBeNull();
})->with(['dpd', 'bpost']);

it('sends no delivery date together with collect', function () {
    expect(deliveryDateSentFor('postnl', ['collect' => '1']))->toBeNull()
        ->and(deliveryDateSentFor('postnl'))->toBe('2099-08-20 00:00:00');
});

it('sends no delivery date when none is stored', function () {
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn(PackageType::PACKAGE);

    $subject = createOrderShipmentOptions([], ['deliveryType' => 'standard', 'date' => ''], $defaultOptions);

    expect($subject->sdkShipmentOptions()->getDeliveryDate())->toBeNull();
});
