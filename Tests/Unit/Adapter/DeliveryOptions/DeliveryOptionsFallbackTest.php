<?php

declare(strict_types=1);

use MyParcelNL\Magento\Adapter\DeliveryOptions\ShipmentOptions;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptionsFactory;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/** The fallback constructor the factory never reaches, and the null defaults of the stored shapes. */
it('carries what the fallback shape can carry', function () {
    $options = DeliveryOptions::fromOrderFallback([
        'carrier'      => 'dpd',
        'deliveryType' => DeliveryType::EVENING_NAME,
        'packageType'  => PackageType::MAILBOX_NAME,
    ]);

    expect($options->getCarrier())->toBe('dpd')
        ->and($options->getDeliveryType())->toBe(DeliveryType::EVENING_NAME)
        ->and($options->deliveryTypeValue()->id())->toBe(DeliveryType::EVENING)
        ->and($options->getPackageType())->toBe(PackageType::MAILBOX_NAME);
});

it('leaves every shipment option to inherit, also one the stored data names at its top level', function () {
    $options = DeliveryOptions::fromOrderFallback(['carrier' => 'postnl', ShipmentOption::SIGNATURE => true]);

    expect(array_filter($options->getShipmentOptions()->toArray(), static fn ($value): bool => null !== $value))->toBe([]);
});

/** Pinned so a later change to it is deliberate. */
it('carries the date and pickup location it is given', function () {
    // The shape of a real stored pickup order.
    $options = DeliveryOptions::fromOrderFallback([
        'carrier'        => 'postnl',
        'date'           => '2026-09-05 10:00:00',
        'deliveryType'   => DeliveryType::PICKUP_NAME,
        'packageType'    => PackageType::PACKAGE_NAME,
        'isPickup'       => true,
        'pickupLocation' => [
            'location_name'     => 'Primera Sanders',
            'location_code'     => '216877',
            'retail_network_id' => 'PNPNL-01',
            'street'            => 'Polderplein',
            'number'            => '1',
            'postal_code'       => '2132BA',
            'city'              => 'HOOFDDORP',
            'cc'                => 'NL',
        ],
    ]);

    expect($options->getDate())->toBe('2026-09-05 10:00:00')
        ->and($options->isPickup())->toBeTrue()
        ->and($options->getPickupLocation())->not->toBeNull()
        ->and($options->getPickupLocation()->getLocationCode())->toBe('216877')
        ->and($options->getPickupLocation()->getRetailNetworkId())->toBe('PNPNL-01')
        ->and($options->getPickupLocation()->getPostalCode())->toBe('2132BA');
});

it('reads a pickup location the widget wrote in camelCase', function () {
    // Both spellings are in the database, and this constructor is handed raw stored data.
    $options = DeliveryOptions::fromOrderFallback([
        'carrier'        => 'postnl',
        'deliveryType'   => DeliveryType::PICKUP_NAME,
        'pickupLocation' => [
            'locationName'    => 'Primera Sanders',
            'locationCode'    => '216877',
            'retailNetworkId' => 'PNPNL-01',
            'postalCode'      => '2132BA',
        ],
    ]);

    expect($options->getPickupLocation()->getLocationName())->toBe('Primera Sanders')
        ->and($options->getPickupLocation()->getLocationCode())->toBe('216877')
        ->and($options->getPickupLocation()->getRetailNetworkId())->toBe('PNPNL-01')
        ->and($options->getPickupLocation()->getPostalCode())->toBe('2132BA');
});

it('leaves the date and pickup location null when the stored data has neither', function () {
    $options = DeliveryOptions::fromOrderFallback(['carrier' => 'postnl']);

    expect($options->getDate())->toBeNull()
        ->and($options->getPickupLocation())->toBeNull()
        ->and($options->isPickup())->toBeFalse();
});

/** The checkout shapes keep null: an old order may genuinely not have had the option. */
it('keeps an unstored checkout option null rather than false', function () {
    expect(ShipmentOptions::of([])->option(ShipmentOption::SIGNATURE))->toBeNull()
        ->and(ShipmentOptions::of([])->getInsurance())->toBeNull()
        ->and(ShipmentOptions::fromLegacyCheckoutData([])->option(ShipmentOption::AGE_CHECK))->toBeNull();
});

it('normalises a camelCase pickup location in fromCheckoutData() and fromOrderFallback(), not only through the factory', function () {
    $camelCase = [
        'deliveryType'   => DeliveryType::PICKUP_NAME,
        'pickupLocation' => ['locationCode' => '216877', 'postalCode' => '2132BA'],
    ];

    $viaConstructor = DeliveryOptions::fromCheckoutData($camelCase);
    $viaFactory     = DeliveryOptionsFactory::create($camelCase);
    $viaFallback    = DeliveryOptions::fromOrderFallback($camelCase);

    expect($viaConstructor->getPickupLocation()->getLocationCode())->toBe('216877')
        ->and($viaFactory->getPickupLocation()->getLocationCode())->toBe('216877')
        ->and($viaFallback->getPickupLocation()->getLocationCode())->toBe('216877')
        ->and($viaConstructor->toArray())->toBe($viaFactory->toArray());
});

it('gives no date when nothing is stored', function () {
    // An empty string is a date to Dating::convertDeliveryDate(), which then answers tomorrow.
    expect(DeliveryOptions::defaults()->getDate())->toBeNull();
});
