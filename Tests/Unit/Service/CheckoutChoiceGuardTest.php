<?php

declare(strict_types=1);

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Adapter\DeliveryOptions\ShipmentOptions;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\CheckoutChoiceGuard;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\Tax;

/**
 * The honest cases follow what the delivery options widget sends: a carrier key of carrierSettings, "standard" for an
 * express moment too, and an option only with its allow flag.
 */

/** A choice as the checkout stores it: the widget output through DeliveryOptions::fromWidgetOutput(). */
function guardedChoice(array $widget = []): array
{
    return DeliveryOptions::fromWidgetOutput($widget + [
        'carrier'         => 'postnl',
        'date'            => '2026-12-24 00:00:00.000000',
        'deliveryType'    => DeliveryType::STANDARD_NAME,
        'packageType'     => PackageType::PACKAGE_NAME,
        'isPickup'        => false,
        'shipmentOptions' => [],
    ])->toArray();
}

/** An offer for NL and package, with one carrier's flags overriding "everything on". */
function guardOffer(array $flags = []): array
{
    return [
        'country'         => 'NL',
        'packageType'     => PackageType::PACKAGE_NAME,
        'carrierSettings' => ['postnl' => $flags + [
            'allowStandardDelivery' => true,
            'allowMorningDelivery'  => true,
            'allowEveningDelivery'  => true,
            'allowExpressDelivery'  => false,
            'allowMondayDelivery'   => false,
            'allowSameDayDelivery'  => false,
            'allowPickupLocations'  => true,
            'allowSignature'        => true,
            'allowOnlyRecipient'    => true,
            'allowPriorityDelivery' => true,
            'allowReceiptCode'      => true,
        ]],
    ];
}

/**
 * Run keepOffered() for $choice against $offer.
 *
 * @return array{0: ?array, 1: string[]} the kept choice, and what the warning says was left out
 */
function guardResult(array $choice, array $offer): array
{
    $checkout = Mockery::mock(Checkout::class);
    $checkout->shouldReceive('forQuote')->andReturnSelf();
    $checkout->shouldReceive('getWidgetOffer')->andReturn($offer);

    $leftOut = [];
    mockLoggerFacade()->shouldReceive('warning')->andReturnUsing(static function ($message, array $context) use (&$leftOut) {
        $leftOut = $context['left_out'];
    });

    $kept = (new CheckoutChoiceGuard($checkout))->keepOffered(Mockery::mock(Quote::class, ['getId' => 7]), 'NL', $choice);

    return [$kept, $leftOut];
}

it('keeps every choice the widget can make from its offer', function (array $widget, array $flags = []) {
    $choice = guardedChoice($widget);

    expect(guardResult($choice, guardOffer($flags)))->toBe([$choice, []]);
})->with([
    'standard with signature and only recipient' => [['shipmentOptions' => ['signature' => true, 'onlyRecipient' => true]]],
    'evening'                                    => [['deliveryType' => DeliveryType::EVENING_NAME, 'shipmentOptions' => ['onlyRecipient' => true]]],
    'morning'                                    => [['deliveryType' => DeliveryType::MORNING_NAME]],
    'pickup'                                     => [['deliveryType' => DeliveryType::PICKUP_NAME, 'isPickup' => true, 'pickupLocation' => pickupLocationData()]],
    'priority delivery in NL'                    => [['shipmentOptions' => ['priorityDelivery' => true]]],
    'receipt code when its flag is on (sent by a custom checkout)' => [['shipmentOptions' => ['receiptCode' => true]]],
    'an express moment, sent as standard'        => [[], ['allowStandardDelivery' => false, 'allowExpressDelivery' => true]],
    'options the customer left off'              => [['shipmentOptions' => ['signature' => false, 'onlyRecipient' => false]], ['allowSignature' => false]],
    'no package type'                            => [['packageType' => null]],
]);

it('drops a choice with a carrier, delivery type or package type that was not offered', function (array $widget, array $flags, string $reason) {
    expect(guardResult(guardedChoice($widget), guardOffer($flags)))->toBe([null, [$reason]]);
})->with([
    'a carrier not in carrierSettings' => [['carrier' => 'dpd'], [], 'carrier'],
    'no carrier'                       => [['carrier' => null], [], 'carrier'],
    'morning switched off'             => [['deliveryType' => DeliveryType::MORNING_NAME], ['allowMorningDelivery' => false], 'deliveryType'],
    'standard and express off'         => [[], ['allowStandardDelivery' => false], 'deliveryType'],
    'another package type'             => [['packageType' => PackageType::MAILBOX_NAME], [], 'packageType'],
]);

it('leaves out an option that was not offered and keeps the rest', function (array $widget, array $flags, string $option) {
    [$kept, $leftOut] = guardResult(guardedChoice($widget), guardOffer($flags));

    expect($leftOut)->toBe(['shipmentOptions.' . $option])
        ->and($kept['shipmentOptions'][$option])->toBeNull()
        ->and($kept['carrier'])->toBe('postnl');
})->with([
    'signature switched off'        => [['shipmentOptions' => ['signature' => true]], ['allowSignature' => false], ShipmentOption::SIGNATURE],
    'receipt code switched off'     => [['shipmentOptions' => ['receiptCode' => true]], ['allowReceiptCode' => false], ShipmentOption::RECEIPT_CODE],
    'label description, no flag'    => [['shipmentOptions' => ['labelDescription' => true]], [], ShipmentOptions::LABEL_DESCRIPTION],
    'age check, no flag'            => [['shipmentOptions' => ['ageCheck' => true]], [], ShipmentOption::AGE_CHECK],
    'priority delivery switched off' => [['shipmentOptions' => ['priorityDelivery' => true]], ['allowPriorityDelivery' => false], ShipmentOption::PRIORITY_DELIVERY],
]);

it('reads exactly the flags the checkout sends the widget', function () {
    $deliveryCosts = Mockery::mock(DeliveryCosts::class);
    $deliveryCosts->shouldReceive('getOrderAmount')->andReturn(0.0);
    $deliveryCosts->shouldReceive('getBasePriceForClient')->andReturn(5.0);
    $tax = Mockery::mock(Tax::class);
    $tax->shouldReceive('shippingPrice')->andReturnUsing(static fn ($price) => $price);
    $quote = Mockery::mock(Quote::class)->shouldIgnoreMissing();
    $quote->shouldReceive('getAllItems')->andReturn([]);

    $sent = checkoutCarrierSettings(checkoutPriceConfig(true), $tax, $deliveryCosts, $quote);

    $read = array_unique(array_merge(array_values(CheckoutChoiceGuard::OPTION_FLAGS), ...array_values(CheckoutChoiceGuard::DELIVERY_TYPE_FLAGS)));
    $sentFlags = array_filter(array_keys($sent), static fn (string $key) => 0 === strpos($key, 'allow'));

    // The guard reads a missing flag as off, and leaves out a paid option it has no flag for, so both lists must match.
    // Widget v7 does not read allowDeliveryOptions.
    expect($sent)->toHaveKeys($read)
        ->and(array_values(array_diff($sentFlags, $read)))->toBe(['allowDeliveryOptions']);
});

it('logs what it leaves out, by name only', function () {
    $checkout = Mockery::mock(Checkout::class);
    $checkout->shouldReceive('forQuote')->andReturnSelf();
    $checkout->shouldReceive('getWidgetOffer')->with('NL')->andReturn(guardOffer(['allowSignature' => false]));
    $quote = Mockery::mock(Quote::class, ['getId' => 7]);

    mockLoggerFacade()->shouldReceive('warning')->once()
        ->with(Mockery::type('string'), ['quote' => 7, 'left_out' => ['shipmentOptions.signature']]);

    $kept = (new CheckoutChoiceGuard($checkout))->keepOffered($quote, 'NL', guardedChoice(['shipmentOptions' => ['signature' => true]]));

    expect($kept['shipmentOptions']['signature'])->toBeNull();
});

it('keeps the choice when the check itself fails', function () {
    $checkout = Mockery::mock(Checkout::class);
    $checkout->shouldReceive('forQuote')->andThrow(new RuntimeException('capabilities down'));
    mockLoggerFacade()->shouldReceive('error')->once();
    $choice = guardedChoice(['shipmentOptions' => ['signature' => true]]);

    expect((new CheckoutChoiceGuard($checkout))->keepOffered(Mockery::mock(Quote::class), 'NL', $choice))->toBe($choice);
});
