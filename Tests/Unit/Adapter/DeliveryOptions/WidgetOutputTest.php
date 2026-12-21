<?php

declare(strict_types=1);

use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/** What a customer sends from the checkout widget: never a field that only the merchant sets. */
function widgetOutput(array $overrides = []): array
{
    return $overrides + [
        'carrier'         => 'postnl',
        'date'            => '2026-12-24',
        'deliveryType'    => DeliveryType::STANDARD_NAME,
        'packageType'     => PackageType::PACKAGE_NAME,
        'isPickup'        => false,
        'shipmentOptions' => ['signature' => true, 'onlyRecipient' => false],
    ];
}

it('ignores every field that only the merchant sets', function () {
    $options = DeliveryOptions::fromWidgetOutput(widgetOutput([
        'labelAmount'        => 100000,
        'digitalStampWeight' => 2000,
        'physicalProperties' => ['length' => 40, 'width' => 30, 'height' => 99999],
        'merchantOptions'    => [ShipmentOption::LARGE_FORMAT],
    ]));

    expect($options->getLabelAmount())->toBeNull()
        ->and($options->getDigitalStampWeight())->toBeNull()
        ->and($options->getDimensions())->toBe([])
        ->and($options->getMerchantOptions())->toBe([])
        ->and($options->toArray())->not->toHaveKeys(['labelAmount', 'digitalStampWeight', 'physicalProperties', 'merchantOptions']);
});

it('keeps the fields of the widget, with an unticked option as inherit', function () {
    $options = DeliveryOptions::fromWidgetOutput(widgetOutput());

    expect($options->getCarrier())->toBe('postnl')
        ->and($options->getDate())->toBe('2026-12-24')
        ->and($options->getDeliveryType())->toBe(DeliveryType::STANDARD_NAME)
        ->and($options->getPackageType())->toBe(PackageType::PACKAGE_NAME)
        ->and($options->getShipmentOptions()->option(ShipmentOption::SIGNATURE))->toBeTrue()
        ->and($options->getShipmentOptions()->option(ShipmentOption::ONLY_RECIPIENT))->toBeNull();
});

it('keeps the pickup location of a pickup', function () {
    $options = DeliveryOptions::fromWidgetOutput(widgetOutput([
        'deliveryType'   => DeliveryType::PICKUP_NAME,
        'isPickup'       => true,
        'pickupLocation' => pickupLocationData(),
    ]));

    expect($options->isPickup())->toBeTrue()
        ->and($options->getPickupLocation())->not->toBeNull();
});

it('keeps only the on/off options a customer can send', function () {
    $options = DeliveryOptions::fromWidgetOutput(widgetOutput(['shipmentOptions' => [
        'signature'        => true,
        'insurance'        => '999999',
        'labelDescription' => 'free text',
        'priorityDelivery' => 'yes',
    ]]))->getShipmentOptions();

    expect($options->option(ShipmentOption::SIGNATURE))->toBeTrue()
        ->and($options->getInsurance())->toBeNull()
        ->and($options->getLabelDescription())->toBeNull()
        ->and($options->option(ShipmentOption::PRIORITY_DELIVERY))->toBeNull();
});

it('reads options that are no list as no options', function () {
    $options = DeliveryOptions::fromWidgetOutput(widgetOutput(['shipmentOptions' => 'signature']));

    expect($options->getShipmentOptions()->option(ShipmentOption::SIGNATURE))->toBeNull();
});

it('drops an amount option sent as on, which the export would read as an amount of 1', function () {
    $options = DeliveryOptions::fromWidgetOutput(widgetOutput(['shipmentOptions' => ['insurance' => true]]));

    expect($options->getShipmentOptions()->getInsurance())->toBeNull();
});

it('drops the insurance amount of the legacy widget shape', function () {
    $options = DeliveryOptions::fromWidgetOutput([
        'carrier' => 'postnl',
        'time'    => [['type' => DeliveryType::STANDARD]],
        'options' => ['signature' => true, 'insurance' => 999999],
    ]);

    expect($options->getShipmentOptions()->getInsurance())->toBeNull()
        ->and($options->getShipmentOptions()->option(ShipmentOption::SIGNATURE))->toBeTrue();
});

it('reads the legacy widget shape', function () {
    $options = DeliveryOptions::fromWidgetOutput([
        'carrier'     => 'postnl',
        'time'        => [['type' => DeliveryType::EVENING]],
        'labelAmount' => 100000,
    ]);

    expect($options->getDeliveryType())->toBe(DeliveryType::EVENING_NAME)
        ->and($options->getLabelAmount())->toBeNull();
});

it('encodes widget output as stored delivery options', function () {
    $stored = json_decode((string) DeliveryOptions::normaliseWidgetOutputJson(json_encode(widgetOutput(['labelAmount' => 3]))), true);

    expect($stored)->toMatchArray(['carrier' => 'postnl', 'deliveryType' => DeliveryType::STANDARD_NAME])
        ->not->toHaveKey('labelAmount');
});

it('answers null for JSON that holds no delivery options', function (string $json) {
    expect(DeliveryOptions::normaliseWidgetOutputJson($json))->toBeNull();
})->with([
    'not JSON'                 => ['{'],
    'not an object'            => ['"standard"'],
    'no known shape'           => ['{"carrier":"postnl","labelAmount":100000}'],
    'pickup without location'  => ['{"carrier":"postnl","deliveryType":"pickup"}'],
    'a field of the wrong type' => ['{"carrier":["postnl"],"deliveryType":"standard"}'],
    'a delivery type that is no name' => ['{"carrier":"postnl","deliveryType":["standard"]}'],
    'a package type that is no name'  => ['{"carrier":"postnl","deliveryType":"standard","packageType":["package"]}'],
]);
