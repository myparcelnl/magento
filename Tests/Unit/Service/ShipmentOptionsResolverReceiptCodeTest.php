<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\OptionSource;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/**
 * Receipt code on a delivery type is the capabilities' answer for that delivery type. The module has
 * no rule of its own.
 *
 * @param array<string,mixed> $offered the capabilities `options` for the asked delivery type
 */
function receiptCodeResolved(string $deliveryType, array $offered, ?array &$history = null): bool
{
    // A dropped option is logged.
    captureNotices();

    $doubles = makeCapabilitiesProvider([
        new GuzzleResponse(200, [], capabilitiesBody([
            capabilityResult(['packageTypes' => ['PACKAGE'], 'options' => $offered]),
        ])),
    ]);

    $resolved = createShipmentOptions(
        'NL',
        'postnl',
        [],
        false,
        ['deliveryType' => $deliveryType, 'packageType' => PackageType::PACKAGE_NAME],
        $doubles['provider'],
        dependencyDefaultOptions([ShipmentOption::RECEIPT_CODE => OptionSource::CHECKOUT])
    )->resolve()->toArray()[ShipmentOption::RECEIPT_CODE];

    $history = $doubles['history'];

    return $resolved;
}

function offeringReceiptCode(): array
{
    return capabilityOptions(['requiresReceiptCode' => ['isRequired' => false, 'isSelectedByDefault' => false]]);
}

it('drops receipt code when capabilities for the delivery type do not offer it', function () {
    expect(receiptCodeResolved(DeliveryType::MORNING_NAME, capabilityOptions()))->toBeFalse();
});

it('keeps receipt code when capabilities for the delivery type offer it', function (string $deliveryType) {
    expect(receiptCodeResolved($deliveryType, offeringReceiptCode()))->toBeTrue();
})->with([DeliveryType::STANDARD_NAME, DeliveryType::EVENING_NAME]);

it('asks capabilities with the stored delivery type', function () {
    receiptCodeResolved(DeliveryType::MORNING_NAME, capabilityOptions(), $history);

    expect((string) $history[0]['request']->getBody())->toContain(DeliveryType::toV2Name(DeliveryType::MORNING_NAME));
});

it('asks capabilities with standard delivery for an order without stored delivery options', function () {
    // The admin New Shipment form exports orders that never passed the widget, with the default package type.
    captureNotices();
    $doubles = makeCapabilitiesProvider([
        new GuzzleResponse(200, [], capabilitiesBody([capabilityResult(['packageTypes' => ['PACKAGE'], 'options' => capabilityOptions()])])),
    ]);

    $resolved = createShipmentOptions(
        'NL',
        'postnl',
        [ShipmentOption::RECEIPT_CODE => true],
        false,
        null,
        $doubles['provider'],
        null,
        PackageType::PACKAGE_NAME
    )->resolve()->toArray()[ShipmentOption::RECEIPT_CODE];

    expect($resolved)->toBeFalse()
        ->and((string) $doubles['history'][0]['request']->getBody())->toContain(DeliveryType::toV2Name(DeliveryType::STANDARD_NAME));
});
