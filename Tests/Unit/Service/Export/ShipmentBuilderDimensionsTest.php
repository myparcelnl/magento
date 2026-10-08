<?php

declare(strict_types=1);

use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;

/** The physical properties of the built shipment, for an order whose delivery options carry $stored. */
function builtPhysicalProperties(array $stored)
{
    [$builder, $track] = createConvertibleShipmentBuilder(
        ['carrier' => CarrierPostNL::NAME, 'deliveryType' => 'standard', 'packageType' => 'digital_stamp', 'digitalStampWeight' => 500] + $stored,
        'test-api-key'
    );

    return $builder->build($track, 1)->getShipment()->getPhysicalProperties();
}

it('sends the dimensions a merchant saved beside the weight', function () {
    $properties = builtPhysicalProperties(['physicalProperties' => ['length' => 40, 'width' => 30, 'height' => 20]]);

    expect([$properties->getWeight(), $properties->getLength(), $properties->getWidth(), $properties->getHeight()])
        ->toBe([500, 40, 30, 20]);
});

it('sends only the weight when the merchant saved no dimensions', function () {
    $properties = builtPhysicalProperties([]);

    expect([$properties->getWeight(), $properties->getLength(), $properties->getWidth(), $properties->getHeight()])
        ->toBe([500, null, null, null]);
});
