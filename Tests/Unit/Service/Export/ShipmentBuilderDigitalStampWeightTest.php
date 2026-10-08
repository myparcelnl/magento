<?php

declare(strict_types=1);

use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;

it('weighs a digital stamp at the weight saved on the order', function () {
    [$builder, $track] = createConvertibleShipmentBuilder(
        ['carrier' => CarrierPostNL::NAME, 'deliveryType' => 'standard', 'packageType' => 'digital_stamp', 'digitalStampWeight' => 500],
        'test-api-key'
    );

    $shipment = $builder->build($track, 1);

    expect($shipment->getShipment()->getPhysicalProperties()->getWeight())->toBe(500);
});
