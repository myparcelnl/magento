<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\RefCapabilitiesResponseOptionsOptionsV2;

// Every capabilities option: its module name, and whether an outgoing shipment can take it.
$capabilityOptions = [
    'additionalInsurance'         => ['additionalInsurance', 'extra_assurance', true],
    'deliverAtPostalPoint'        => ['deliverAtPostalPoint', 'drop_off_at_postal_point', true],
    'freshFood'                   => ['freshFood', 'fresh_food', true],
    'frozen'                      => ['frozen', 'frozen', true],
    'hideSender'                  => ['hideSender', 'hide_sender', true],
    'insurance'                   => ['insurance', 'insurance', true],
    'noTracking'                  => ['noTracking', 'no_tracking', true],
    'oversizedPackage'            => ['oversizedPackage', 'large_format', true],
    // only a return shipment has this field
    'printReturnLabelAtDropOff'   => ['printReturnLabelAtDropOff', 'printerless_return', false],
    'priorityDelivery'            => ['priorityDelivery', 'priority_delivery', true],
    'recipientOnlyDelivery'       => ['recipientOnlyDelivery', 'only_recipient', true],
    // an amount, not an on/off choice
    'requiresCashOnDelivery'      => ['requiresCashOnDelivery', 'cash_on_delivery', false],
    'requiresAgeVerification'     => ['requiresAgeVerification', 'age_check', true],
    'requiresReceiptCode'         => ['requiresReceiptCode', 'receipt_code', true],
    'requiresSignature'           => ['requiresSignature', 'signature', true],
    'returnOnFirstFailedDelivery' => ['returnOnFirstFailedDelivery', 'return', true],
    'sameDayDelivery'             => ['sameDayDelivery', 'same_day_delivery', true],
    'saturdayDelivery'            => ['saturdayDelivery', 'saturday_delivery', true],
    'scheduledCollection'         => ['scheduledCollection', 'collect', true],
    // deprecated: the API sends it without the x-dmp-no-tracking flag
    'tracked'                     => ['tracked', 'tracked', false],
];

it('lists every option the SDK capabilities response model knows', function () use ($capabilityOptions) {
    expect(array_keys($capabilityOptions))
        ->toEqualCanonicalizing(array_values(RefCapabilitiesResponseOptionsOptionsV2::attributeMap()));
});

it('names each capabilities option and knows whether a shipment can take it', function (string $v2Name, string $name, bool $sendable) {
    expect(ShipmentOption::fromV2Name($v2Name))->toBe($name)
        ->and(ShipmentOption::isSendable($name))->toBe($sendable);
})->with($capabilityOptions);

it('labels the options whose shipment and v2 names differ', function () {
    expect(ShipmentOption::labelFor(ShipmentOption::EXTRA_ASSURANCE))->toBe('Additional insurance')
        ->and(ShipmentOption::labelFor(ShipmentOption::DROP_OFF_AT_POSTAL_POINT))->toBe('Drop off at a postal point');
});
