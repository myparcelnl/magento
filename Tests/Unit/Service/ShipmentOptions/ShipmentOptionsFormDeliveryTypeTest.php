<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

function createNewShipmentBlockFor(?string $deliveryTypeName, string $incrementId = '100000042'): ShipmentOptionsForm
{
    // Permissive says yes to everything, so a refused option is the module's own rule.
    return createShipmentOptionsFormWith(CapabilitySet::permissive(), [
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

    // Real capabilities, so the form asks the delivery type for each package type and option.
    $block = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([capabilityResult()]), [
        'getIncrementId'  => '100000042',
        'deliveryOptions' => json_encode(['deliveryType' => 'teleport']),
    ]);

    expect($block->getFormCarriers())->not->toBe([])
        ->and($block->getDeliveryType())
        ->toBeNull()
        ->not->toBe(DeliveryType::STANDARD);
});

it('withholds the receipt code option when the delivery type is unrecognised', function () {
    mockLoggerFacade()->shouldReceive('warning');

    // A false here is the module's own standard-only rule beating the permissive answer.
    $block = createNewShipmentBlockFor('teleport');

    expect($block->hasShipmentOption('postnl', PackageType::PACKAGE_NAME, ShipmentOption::RECEIPT_CODE))
        ->toBeFalse()
        ->and($block->hasShipmentOption('postnl', PackageType::PACKAGE_NAME, ShipmentOption::SIGNATURE))
        ->toBeTrue();
});

it('defaults silently when the order carries no delivery type', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(createNewShipmentBlockFor(null)->getDeliveryType())->toBe(DeliveryType::STANDARD);
});

it('logs delivery options that do not build once per form', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()->withArgs(static function (string $message): bool {
        return false !== strpos($message, 'Unreadable delivery options');
    });

    // A delivery type that is no name: the known shape fails to build.
    $block = createShipmentOptionsFormWith(CapabilitySet::fromApiResults([capabilityResult()]), [
        'deliveryOptions' => json_encode(['deliveryType' => ['standard'], 'carrier' => 'postnl']),
    ]);

    expect($block->getFormCarriers())->not->toBe([])
        ->and($block->getDeliveryType())->toBe(DeliveryType::STANDARD);
});

it('reads the delivery type of the legacy time shape', function () {
    mockLoggerFacade()->shouldNotReceive('warning');

    $block = createShipmentOptionsFormWith(CapabilitySet::permissive(), [
        'deliveryOptions' => json_encode(['carrier' => 'postnl', 'time' => [['type' => DeliveryType::EVENING]]]),
    ]);

    // A standard read would offer receipt code.
    expect($block->getDeliveryType())->toBe(DeliveryType::EVENING)
        ->and($block->hasShipmentOption('postnl', PackageType::PACKAGE_NAME, ShipmentOption::RECEIPT_CODE))
        ->toBeFalse();
});

it('logs a pickup without a pickup location and shows standard delivery', function () {
    mockLoggerFacade()->shouldReceive('warning')->once()
        ->with(Mockery::pattern('/order 100000042/'), Mockery::hasKey('error'));

    $block = createNewShipmentBlockFor('pickup');

    expect($block->getDeliveryType())->toBe(DeliveryType::STANDARD)
        ->and($block->hasShipmentOption('postnl', PackageType::PACKAGE_NAME, ShipmentOption::RECEIPT_CODE))
        ->toBeTrue();
});
