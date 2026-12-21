<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Source\DefaultOptions;

/** The delivery date is not limited to package type package or to NL. */

it('sends the delivery date with a package small', function () {
    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('getPackageType')->andReturn(PackageType::PACKAGE_SMALL);

    $subject = createOrderShipmentOptions(
        [],
        ['deliveryType' => 'standard', 'date' => '2099-08-20'],
        $defaultOptions,
        [],
        'DE'
    );

    expect($subject->shipmentOptions()->getDeliveryDate())->toBe('2099-08-20 00:00:00');
});
