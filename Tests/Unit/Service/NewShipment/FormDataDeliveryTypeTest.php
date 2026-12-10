<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

function createNewShipmentBlockFor(?string $deliveryTypeName, string $incrementId = '100000042'): FormData
{
    return createFormDataWith(CapabilitySet::permissive(), [
        'getIncrementId'  => $incrementId,
        'deliveryOptions' => json_encode(
            null === $deliveryTypeName ? [] : ['deliveryType' => $deliveryTypeName]
        ),
    ]);
}

it('resolves a known delivery type without logging', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(createNewShipmentBlockFor('evening')->getDeliveryType())->toBe(DeliveryType::EVENING);
});

it('resolves early morning rather than silently substituting standard', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(createNewShipmentBlockFor('early_morning')->getDeliveryType())
        ->toBe(DeliveryType::EARLY_MORNING)
        ->not->toBe(DeliveryType::STANDARD);
});

it('returns null rather than standard when the stored delivery type is unrecognised', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message): bool {
            return false !== strpos($message, 'teleport')
                && false !== strpos($message, '100000042');
        });

    expect(createNewShipmentBlockFor('teleport')->getDeliveryType())
        ->toBeNull()
        ->not->toBe(DeliveryType::STANDARD);
});

it('withholds the receipt code option when the delivery type is unrecognised', function () {
    mockLoggerFacade()->shouldReceive('warning');

    // The capabilities are permissive, so a false here is the module's own standard-only rule
    // beating the capability answer rather than agreeing with it.
    $formData = createNewShipmentBlockFor('teleport');

    expect($formData->hasShipmentOption(Carrier::POSTNL, PackageType::PACKAGE_NAME, ShipmentOption::RECEIPT_CODE))
        ->toBeFalse()
        ->and($formData->hasShipmentOption(Carrier::POSTNL, PackageType::PACKAGE_NAME, ShipmentOption::SIGNATURE))
        ->toBeTrue();
});

it('defaults silently when the order carries no delivery type', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(createNewShipmentBlockFor(null)->getDeliveryType())->toBe(DeliveryType::STANDARD);
});
