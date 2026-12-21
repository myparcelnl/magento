<?php

declare(strict_types=1);

use Magento\Quote\Model\Quote;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\Tax;
use MyParcelNL\Sdk\Model\Consignment\AbstractConsignment;

/**
 * A getGeneralConfig() call without a store reads the context store, as the real Config does.
 *
 * @param array<string, mixed> $deliveryOptions the quote's delivery options
 * @param array<int, array<string, string>> $titles delivery_titles values per store id, by key
 * @param array<string, string> $general other general settings, by key
 * @param array<int, int|null> $requestedStores receives the store argument of every getGeneralConfig() call
 */
function methodTitleFor(
    array $deliveryOptions,
    array $titles = [],
    int $storeId = 1,
    array $general = [],
    array &$requestedStores = []
): string {
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getGeneralConfig')->andReturnUsing(
        static function (string $code, ?int $store = null) use ($titles, $general, $storeId, &$requestedStores) {
            $requestedStores[] = $store;

            if (0 === strpos($code, 'delivery_titles/')) {
                return $titles[$store ?? 99][substr($code, strlen('delivery_titles/'))] ?? null;
            }

            return $general[$code] ?? null;
        }
    );
    $config->shouldReceive('getConfigValue')->andReturn(null);
    $config->shouldReceive('getMagentoCarrierConfig')->andReturnUsing(
        static fn(string $code) => 'name' === $code ? 'MyParcel Delivery' : null
    );

    $deliveryCosts = Mockery::mock(DeliveryCosts::class);
    $deliveryCosts->shouldReceive('getBasePrice')->andReturn(5.0);
    $tax = Mockery::mock(Tax::class);
    $tax->shouldReceive('excludingVat', 'includingVat')->andReturn(5.0);

    $carrier = newInstanceWithoutConstructor(Carrier::class);
    setPrivateProperty($carrier, 'config', $config);
    setPrivateProperty($carrier, 'deliveryCosts', $deliveryCosts);
    setPrivateProperty($carrier, 'tax', $tax);

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getStoreId')->andReturn($storeId);
    $quote->shouldReceive('getData')->with(Config::FIELD_DELIVERY_OPTIONS)->andReturn(json_encode($deliveryOptions));

    return $carrier->getMethodForFrontend($quote)['method_title'];
}

function postnlDeliveryOptions(array $overrides = []): array
{
    return array_merge([
        'carrier'         => 'postnl',
        'packageType'     => AbstractConsignment::PACKAGE_TYPE_PACKAGE_NAME,
        'deliveryType'    => AbstractConsignment::DELIVERY_TYPE_STANDARD_NAME,
        'shipmentOptions' => [],
        'pickupLocation'  => [],
    ], $overrides);
}

it('uses the delivery type title configured for the quote store', function () {
    $titles = [
        1 => ['standard_delivery_title' => 'Standaard levering'],
        2 => ['standard_delivery_title' => 'Livraison standard'],
    ];

    expect(methodTitleFor(postnlDeliveryOptions(), $titles, 1))
        ->toBe('PostNL Standaard levering, Package')
        ->and(methodTitleFor(postnlDeliveryOptions(), $titles, 2))
        ->toBe('PostNL Livraison standard, Package');
});

it('reads every general setting in the scope of the quote store', function () {
    $requestedStores = [];

    methodTitleFor(
        postnlDeliveryOptions(['shipmentOptions' => ['signature' => true]]),
        [3 => ['standard_delivery_title' => 'Standaard levering']],
        3,
        [],
        $requestedStores
    );

    expect($requestedStores)->not->toBeEmpty()->each->toBe(3);
});

it('uses the configured titles of morning, evening and pickup', function (string $deliveryType, string $key, string $title) {
    $result = methodTitleFor(postnlDeliveryOptions(['deliveryType' => $deliveryType]), [1 => [$key => $title]]);

    expect($result)->toBe("PostNL $title, Package");
})->with([
    'morning' => [AbstractConsignment::DELIVERY_TYPE_MORNING_NAME, 'morning_title', 'Ochtend'],
    'evening' => [AbstractConsignment::DELIVERY_TYPE_EVENING_NAME, 'evening_title', 'Avond'],
    'pickup'  => [AbstractConsignment::DELIVERY_TYPE_PICKUP_NAME, 'pickup_title', 'Afhalen'],
]);

it('uses the configured titles of the shipment options', function () {
    $result = methodTitleFor(
        postnlDeliveryOptions(['shipmentOptions' => [
            'signature'         => true,
            'only_recipient'    => true,
            'hide_sender'       => true,
            'priority_delivery' => true,
            'same_day_delivery' => true,
        ]]),
        [1 => [
            'signature_title'         => 'Handtekening',
            'only_recipient_title'    => 'Alleen ontvanger',
            'hide_sender_title'       => 'Anoniem',
            'priority_delivery_title' => 'Voorrang',
            'same_day_title'          => 'Vandaag',
        ]]
    );

    expect($result)->toBe('PostNL Standard Delivery, Package, Handtekening, Alleen ontvanger, Vandaag, Anoniem, Voorrang');
});

it('uses the configured title of the receipt code', function () {
    $result = methodTitleFor(
        postnlDeliveryOptions(['shipmentOptions' => ['receipt_code' => true]]),
        [1 => ['receipt_code_title' => 'Ontvangstcode']]
    );

    expect($result)->toBe('PostNL Standard Delivery, Package, Ontvangstcode');
});

it('uses the configured title of the package type', function (string $packageType, string $key, string $title) {
    $result = methodTitleFor(postnlDeliveryOptions(['packageType' => $packageType]), [1 => [$key => $title]]);

    expect($result)->toBe("PostNL Standard Delivery, $title");
})->with([
    'mailbox'       => [AbstractConsignment::PACKAGE_TYPE_MAILBOX_NAME, 'mailbox_title', 'Brievenbuspakje'],
    'digital stamp' => [AbstractConsignment::PACKAGE_TYPE_DIGITAL_STAMP_NAME, 'digital_stamp_title', 'Digitale postzegel'],
    'small package' => [AbstractConsignment::PACKAGE_TYPE_PACKAGE_SMALL_NAME, 'package_small_title', 'Kleinpakket'],
]);

it('uses the title of the package type configured for the quote store', function () {
    $titles = [
        1 => ['mailbox_title' => 'Brievenbuspakje'],
        2 => ['mailbox_title' => 'Petit colis'],
    ];
    $options = postnlDeliveryOptions(['packageType' => AbstractConsignment::PACKAGE_TYPE_MAILBOX_NAME]);

    expect(methodTitleFor($options, $titles, 1))->toBe('PostNL Standard Delivery, Brievenbuspakje')
        ->and(methodTitleFor($options, $titles, 2))->toBe('PostNL Standard Delivery, Petit colis');
});

it('keeps the package label for the package type, which has no setting', function () {
    $result = methodTitleFor(postnlDeliveryOptions(), [1 => ['mailbox_title' => 'Brievenbuspakje']]);

    expect($result)->toBe('PostNL Standard Delivery, Package');
});

it('falls back to the default labels when no title is configured', function () {
    $result = methodTitleFor(
        postnlDeliveryOptions([
            'packageType'     => AbstractConsignment::PACKAGE_TYPE_MAILBOX_NAME,
            'shipmentOptions' => ['signature' => true, 'only_recipient' => true],
        ]),
        [1 => ['standard_delivery_title' => '', 'signature_title' => '', 'mailbox_title' => '']]
    );

    expect($result)->toBe('PostNL Standard Delivery, Mailbox, Signature, Only recipient');
});

it('keeps the base output when the delivery type is null', function () {
    expect(methodTitleFor(postnlDeliveryOptions(['deliveryType' => null])))->toBe('PostNL , Package');
});

it('returns the carrier name when the details in the summary are disabled', function () {
    $result = methodTitleFor(
        postnlDeliveryOptions(),
        [1 => ['standard_delivery_title' => 'Standaard levering']],
        1,
        ['shipping_methods/show_details_in_summary' => '0']
    );

    expect($result)->toBe('MyParcel Delivery');
});
