<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/** Check whether the form offers receipt code, which only standard delivery takes, for PostNL package. */
function hasFormReceiptCode(FormData $formData): bool
{
    return in_array(ShipmentOption::RECEIPT_CODE, getFormOptions($formData, Carrier::POSTNL, PackageType::PACKAGE_NAME), true);
}

function createFormDataFor(?string $deliveryTypeName, string $incrementId = '100000042'): FormData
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

    expect(hasFormReceiptCode(createFormDataFor('evening')))->toBeFalse();
});

it('resolves early morning rather than silently substituting standard', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(hasFormReceiptCode(createFormDataFor('early_morning')))->toBeFalse();
});

it('logs an unrecognised stored delivery type once, and does not read it as standard', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')
        ->once()
        ->withArgs(function (string $message): bool {
            return false !== strpos($message, 'teleport')
                && false !== strpos($message, '100000042');
        });

    expect(hasFormReceiptCode(createFormDataFor('teleport')))->toBeFalse();
});

it('withholds the receipt code option when the delivery type is unrecognised', function () {
    mockLoggerFacade()->shouldReceive('warning');

    // The capabilities are permissive, so a false here is the module's own standard-only rule
    // beating the capability answer rather than agreeing with it.
    $formData = createFormDataFor('teleport');

    expect(getFormOptions($formData, Carrier::POSTNL, PackageType::PACKAGE_NAME))
        ->not->toContain(ShipmentOption::RECEIPT_CODE)
        ->toContain(ShipmentOption::SIGNATURE);
});

it('defaults silently when the order carries no delivery type', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    expect(hasFormReceiptCode(createFormDataFor(null)))->toBeTrue();
});

it('reads the delivery type of the legacy time shape', function () {
    $logger = mockLoggerFacade();
    $logger->shouldNotReceive('warning');

    $formData = createFormDataWith(CapabilitySet::permissive(), [
        'deliveryOptions' => json_encode(['carrier' => 'postnl', 'time' => [['type' => DeliveryType::EVENING]]]),
    ]);

    // A standard read would offer receipt code.
    expect(hasFormReceiptCode($formData))->toBeFalse();
});

it('logs a pickup without a pickup location and shows standard delivery', function () {
    $logger = mockLoggerFacade();
    $logger->shouldReceive('warning')->once()->with(Mockery::pattern('/order 100000042/'), Mockery::hasKey('error'));

    expect(hasFormReceiptCode(createFormDataFor('pickup')))->toBeTrue();
});
