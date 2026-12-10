<?php

declare(strict_types=1);

use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;

it('weighs a digital stamp at the weight posted with the export', function () {
    [$builder, $track] = createConvertibleShipmentBuilder(
        ['carrier' => CarrierPostNL::NAME, 'deliveryType' => 'standard', 'packageType' => 'digital_stamp'],
        'test-api-key'
    );

    $shipment = $builder->build(
        $track,
        ['carrier' => CarrierPostNL::NAME, 'package_type' => 'digital_stamp', 'digital_stamp_weight' => 500, 'insurance' => 0],
        1
    );

    expect($shipment->getShipment()->getPhysicalProperties()->getWeight())->toBe(500);
});
