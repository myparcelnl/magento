<?php

declare(strict_types=1);

use Magento\Framework\Exception\LocalizedException;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesProvider;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Dating;
use MyParcelNL\Magento\Service\Export\ShipmentApiProvider;
use MyParcelNL\Magento\Service\OrderGridColumns;
use MyParcelNL\Magento\Service\ShipmentOptions\OptionChanges;
use MyParcelNL\Magento\Service\ShipmentOptions\OrderOptionsWriter;
use MyParcelNL\Magento\Service\ShipmentOptions\PickupLocations;
use MyParcelNL\Sdk\Model\Capabilities\CapabilitiesRequest;

/**
 * A merchant's change lands in the order's stored delivery options, and only the fields it names.
 *
 * @param array<int,\Magento\Sales\Model\Order>                             $orders
 * @param CapabilitySet|callable(CapabilitiesRequest):CapabilitySet|null $capabilities one answer for every request, or one per request
 * @param array<int,string|null>                                            $apiKeyByStore
 *
 * @return object{saved: array<int,array<string,mixed>>}
 */
function writeOrderOptions(
    array            $orders,
    array            $changes,
    $capabilities = null,
    array            $apiKeyByStore = [1 => 'key-a'],
    ?Dating          $dating = null,
    ?PickupLocations $pickupLocations = null
): object
{
    $did = new class { public array $saved = []; };

    $capabilities = $capabilities ?? CapabilitySet::fromApiResults([capabilityResult()]);
    $repository   = Mockery::mock(CapabilitiesProvider::class);
    $repository->shouldReceive('forApiKey')->andReturnUsing(
        static fn(string $apiKey, CapabilitiesRequest $request): CapabilitySet => is_callable($capabilities) ? $capabilities($request) : $capabilities
    );

    $apiProvider = Mockery::mock(ShipmentApiProvider::class);
    $apiProvider->shouldReceive('apiKeyForStoreOrNull')->andReturnUsing(
        static fn(?int $storeId): ?string => $apiKeyByStore[$storeId] ?? null
    );

    $gridColumns = Mockery::mock(OrderGridColumns::class);
    $gridColumns->shouldReceive('update')->andReturnUsing(static function (int $orderId, array $columns) use ($did): void {
        $did->saved[$orderId] = $columns;
    });

    // Without a double, any location lookup fails the test.
    $pickupLocations = $pickupLocations ?? Mockery::mock(PickupLocations::class);

    (new OrderOptionsWriter($repository, $apiProvider, $gridColumns, $dating ?? datingOn(date('Y-m-d')), $pickupLocations))
        ->write($orders, OptionChanges::fromRequest($changes));

    return $did;
}

/** An order double that records what the writer sets on it. */
function writableOrder(array $stored, array $overrides = []): \Magento\Sales\Model\Order
{
    $order = createOrder(array_merge([
        'deliveryOptions'    => json_encode($stored),
        'getShippingAddress' => createAddress(),
    ], $overrides));
    $order->written = [];
    $order->shouldReceive('setData')->andReturnUsing(static function (string $key, $value) use ($order) {
        $order->written[$key] = $value;

        return $order;
    });

    return $order;
}

function writtenOptions(object $did, int $orderId = 1): array
{
    return json_decode($did->saved[$orderId][Config::FIELD_DELIVERY_OPTIONS], true);
}

it('writes only the options the merchant changed, and keeps the rest inheriting', function () {
    $order = writableOrder([
        'carrier'         => 'postnl',
        'deliveryType'    => 'standard',
        'shipmentOptions' => ['onlyRecipient' => true, 'signature' => null],
    ]);

    $did     = writeOrderOptions([$order], ['options' => ['signature' => '0']]);
    $options = writtenOptions($did)['shipmentOptions'];

    expect($options['signature'])->toBeFalse()
        ->and($options['only_recipient'])->toBeTrue()
        ->and($options['age_check'])->toBeNull()
        ->and($did->saved[1])->not->toHaveKey(Config::FIELD_MYPARCEL_CARRIER);
});

it('sets the written columns on the order too, so a summary built after the save shows them', function () {
    $order = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard']);
    $did   = writeOrderOptions([$order], ['options' => ['signature' => '1']]);

    expect($order->written)->toBe($did->saved[1]);
});

it('records the options the merchant switches on, so they outrank the checkout', function () {
    $order = writableOrder([
        'carrier'         => 'postnl',
        'deliveryType'    => 'standard',
        'shipmentOptions' => ['only_recipient' => true],
        'merchantOptions' => ['only_recipient'],
    ]);

    $did = writeOrderOptions([$order], ['options' => ['signature' => '1', 'only_recipient' => '0']]);

    expect(writtenOptions($did)['merchantOptions'])->toBe(['signature']);
});

it('keeps the merchant\'s options through a save of other fields, and drops the key when none is left', function () {
    $kept = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'merchantOptions' => ['signature']])],
        ['label_amount' => '2']
    );
    $cleared = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'merchantOptions' => ['signature']])],
        ['options' => ['signature' => '0']]
    );

    expect(writtenOptions($kept)['merchantOptions'])->toBe(['signature'])
        ->and(writtenOptions($cleared))->not->toHaveKey('merchantOptions');
});

it('records an insurance the merchant saves, so it outranks the checkout, and forgets it at zero', function () {
    $insured = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'merchantOptions' => ['signature']])],
        ['insurance' => '500']
    );
    $uninsured = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'merchantOptions' => ['insurance']])],
        ['insurance' => '0']
    );

    expect(writtenOptions($insured)['merchantOptions'])->toBe(['signature', 'insurance'])
        ->and(writtenOptions($uninsured))->not->toHaveKey('merchantOptions');
});

it('keeps the merchant\'s insurance through a save that does not change it', function () {
    $did = writeOrderOptions(
        [writableOrder([
            'carrier'         => 'postnl',
            'deliveryType'    => 'standard',
            'shipmentOptions' => ['insurance' => 500],
            'merchantOptions' => ['insurance'],
        ])],
        ['options' => ['signature' => '1']]
    );

    expect(writtenOptions($did)['merchantOptions'])->toBe(['insurance', 'signature'])
        ->and(writtenOptions($did)['shipmentOptions']['insurance'])->toBe(500);
});

it('writes package type, insurance, label amount and digital stamp weight', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['package_type' => 'mailbox', 'insurance' => '500', 'label_amount' => '2', 'digital_stamp_weight' => '50']
    );

    $stored = writtenOptions($did);

    expect($stored['packageType'])->toBe('mailbox')
        ->and($stored['shipmentOptions']['insurance'])->toBe(500)
        ->and($stored['labelAmount'])->toBe(2)
        ->and($stored['digitalStampWeight'])->toBe(50);
});

it('resets a pickup to home delivery when the carrier changes, and syncs the carrier column', function () {
    $order = writableOrder([
        'carrier'        => 'postnl',
        'deliveryType'   => 'pickup',
        'isPickup'       => true,
        'pickupLocation' => ['locationCode' => '216877', 'postalCode' => '2132BA'],
    ]);

    $capabilities = CapabilitySet::fromApiResults([capabilityResult(), capabilityResult(['carrier' => 'DHL_FOR_YOU'])]);
    $did          = writeOrderOptions([$order], ['carrier' => 'dhlforyou'], $capabilities);
    $stored       = writtenOptions($did);

    expect($stored['carrier'])->toBe('dhlforyou')
        ->and($stored['deliveryType'])->toBe('standard')
        ->and($stored['isPickup'])->toBeFalse()
        ->and($stored['pickupLocation'])->toBeNull()
        ->and($did->saved[1][Config::FIELD_MYPARCEL_CARRIER])->toBe('dhlforyou');
});

it('refuses an option the account does not offer for the request, and writes nothing', function () {
    $order = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard']);

    expect(fn() => writeOrderOptions([$order], ['options' => ['age_check' => '1']]))
        ->toThrow(LocalizedException::class, 'age_check');
});

/** Capabilities that offer receipt code for standard delivery only. Without a delivery type, they offer it. */
function receiptCodeOnStandardOnly(): callable
{
    return static function (CapabilitiesRequest $request): CapabilitySet {
        $options = in_array($request->getDeliveryType(), [null, DeliveryType::toV2Name(DeliveryType::STANDARD_NAME)], true)
            ? capabilityOptions(['requiresReceiptCode' => ['isRequired' => false, 'isSelectedByDefault' => false]])
            : capabilityOptions();

        return CapabilitySet::fromApiResults([capabilityResult(['options' => $options])]);
    };
}

it('refuses an option that the account does not offer for the delivery type of the order', function () {
    $evening = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'evening']);

    expect(fn() => writeOrderOptions([$evening], ['options' => ['receipt_code' => '1']], receiptCodeOnStandardOnly()))
        ->toThrow(LocalizedException::class, 'receipt_code is not available for this account')
        ->and($evening->written)->toBe([]);
});

it('accepts an option that the account offers for the delivery type of the order', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['options' => ['receipt_code' => '1']],
        receiptCodeOnStandardOnly()
    );

    expect(writtenOptions($did)['shipmentOptions']['receipt_code'])->toBeTrue();
});

it('refuses no insurance when the contract requires insurance', function () {
    $order        = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard']);
    $capabilities = CapabilitySet::fromApiResults([capabilityResult(['options' => capabilityOptions(['insurance' => [
        'isRequired' => true,
        'min'        => ['amount' => 10000, 'currency' => 'EUR'],
        'max'        => ['amount' => 500000, 'currency' => 'EUR'],
    ]])])]);

    expect(fn() => writeOrderOptions([$order], ['insurance' => '0'], $capabilities))
        ->toThrow(LocalizedException::class, 'insurance');
});

it('accepts no insurance when the contract does not require it', function (array $options) {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['insurance' => '0'],
        CapabilitySet::fromApiResults([capabilityResult(['options' => $options])])
    );

    expect(writtenOptions($did)['shipmentOptions']['insurance'])->toBe(0);
})->with([
    'optional'    => [capabilityOptions()],
    'not offered' => [array_diff_key(capabilityOptions(), ['insurance' => true])],
]);

it('refuses a carrier the account has no contract for', function () {
    $order = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard']);

    expect(fn() => writeOrderOptions([$order], ['carrier' => 'dpd']))
        ->toThrow(LocalizedException::class, 'dpd');
});

it('accepts anything while the capabilities are unverified', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['options' => ['age_check' => '1']],
        CapabilitySet::permissive()
    );

    expect(writtenOptions($did)['shipmentOptions']['age_check'])->toBeTrue();
});

it('refuses a selection that spans two MyParcel accounts', function () {
    $orders = [
        writableOrder(['deliveryType' => 'standard'], ['getId' => 1, 'getStoreId' => 1]),
        writableOrder(['deliveryType' => 'standard'], ['getId' => 2, 'getStoreId' => 2]),
    ];

    expect(fn() => writeOrderOptions($orders, ['options' => ['signature' => '1']], null, [1 => 'key-a', 2 => 'key-b']))
        ->toThrow(LocalizedException::class, 'one MyParcel account');
});

it('writes no order of a selection when a later order is refused', function () {
    $orders = [
        writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'], ['getId' => 1]),
        writableOrder(['carrier' => 'postnl', 'deliveryType' => 'evening'], ['getId' => 2]),
    ];

    expect(fn() => writeOrderOptions($orders, ['options' => ['receipt_code' => '1']], receiptCodeOnStandardOnly()))
        ->toThrow(LocalizedException::class, 'receipt_code is not available for this account')
        ->and($orders[0]->written)->toBe([])
        ->and($orders[1]->written)->toBe([]);
});

it('refuses a package type the account does not offer for the carrier', function () {
    $order        = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'packageType' => 'package']);
    $capabilities = CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])]);

    expect(fn() => writeOrderOptions([$order], ['package_type' => 'mailbox'], $capabilities))
        ->toThrow(LocalizedException::class, 'mailbox is not available for this account')
        ->and($order->written)->toBe([]);
});

it('refuses to change a pickup without a location, unless the carrier changes', function () {
    $stored = ['carrier' => 'postnl', 'deliveryType' => 'pickup', 'isPickup' => true];

    expect(fn() => writeOrderOptions([writableOrder($stored)], ['options' => ['signature' => '1']]))
        ->toThrow(LocalizedException::class, 'cannot be read');

    $capabilities = CapabilitySet::fromApiResults([capabilityResult(), capabilityResult(['carrier' => 'DHL_FOR_YOU'])]);
    $written      = writtenOptions(writeOrderOptions([writableOrder($stored)], ['carrier' => 'dhlforyou'], $capabilities));

    expect($written['carrier'])->toBe('dhlforyou')
        ->and($written['deliveryType'])->toBe('standard')
        ->and($written['isPickup'])->toBeFalse();
});

it('gives an order without stored delivery options a standard delivery to change', function () {
    // No stored carrier, so the check asks DefaultOptions for the store's default one.
    $config = createConfig();
    $config->shouldReceive('getDefaultCarrierName')->andReturn('postnl');
    mockLoggerFacade([Config::class => $config]);

    $did = writeOrderOptions([writableOrder([])], ['options' => ['signature' => '1']]);

    expect(writtenOptions($did)['deliveryType'])->toBe('standard')
        ->and(writtenOptions($did)['shipmentOptions']['signature'])->toBeTrue();
});

it('ignores an option name that is not a plain snake_case key', function () {
    expect(OptionChanges::fromRequest(['options' => ['sig<x>' => '1', 'signature' => '1']])->options())
        ->toBe(['signature' => true]);
});

it('ignores a label amount below one', function ($amount, $expected) {
    expect(OptionChanges::fromRequest(['label_amount' => $amount])->labelAmount())->toBe($expected);
})->with([
    'one'                         => ['1', 1],
    'many, the writer checks it'  => ['15', 15],
    'zero'                        => ['0', null],
    'not a number'                => ['x', null],
]);

it('writes a label amount up to the collo maximum of a multicollo carrier', function () {
    $order = writableOrder(['carrier' => 'postnl', 'packageType' => 'package', 'deliveryType' => 'standard']);
    $did   = writeOrderOptions([$order], ['label_amount' => '15'], CapabilitySet::fromApiResults([capabilityResult(['collo' => ['max' => 20]])]));

    expect(writtenOptions($did)['labelAmount'])->toBe(15);
});

it('refuses a new carrier that does not offer the stored package type', function () {
    $order        = writableOrder(['carrier' => 'postnl', 'packageType' => 'mailbox', 'deliveryType' => 'standard']);
    $capabilities = CapabilitySet::fromApiResults([
        capabilityResult(),
        capabilityResult(['carrier' => 'DPD', 'packageTypes' => ['PACKAGE']]),
    ]);

    expect(fn () => writeOrderOptions([$order], ['carrier' => 'dpd'], $capabilities))
        ->toThrow(LocalizedException::class, 'mailbox is not available');
});

it('refuses a new carrier whose maximum is below the stored label amount', function (CapabilitySet $capabilities) {
    $order = writableOrder(['carrier' => 'postnl', 'packageType' => 'package', 'deliveryType' => 'standard', 'labelAmount' => 15]);

    expect(fn () => writeOrderOptions([$order], ['carrier' => 'dpd'], $capabilities))
        ->toThrow(LocalizedException::class, 'at most 10 labels');
})->with([
    'verified'   => [CapabilitySet::fromApiResults([
        capabilityResult(['collo' => ['max' => 20]]),
        capabilityResult(['carrier' => 'DPD', 'packageTypes' => ['PACKAGE'], 'collo' => ['max' => 1]]),
    ])],
    'unverified' => [CapabilitySet::permissive()],
]);

it('refuses a new package type whose maximum is below the stored label amount', function () {
    $order        = writableOrder(['carrier' => 'postnl', 'packageType' => 'package', 'deliveryType' => 'standard', 'labelAmount' => 15]);
    $capabilities = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE'], 'collo' => ['max' => 20]]),
        capabilityResult(['packageTypes' => ['MAILBOX'], 'collo' => ['max' => 1]]),
    ]);

    expect(fn () => writeOrderOptions([$order], ['package_type' => 'mailbox'], $capabilities))
        ->toThrow(LocalizedException::class, 'at most 10 labels');
});

it('refuses more separate labels than the module cap', function (?CapabilitySet $capabilities, string $carrier) {
    $order = writableOrder(['carrier' => $carrier, 'packageType' => 'package', 'deliveryType' => 'standard']);

    expect(fn () => writeOrderOptions([$order], ['label_amount' => '11'], $capabilities))
        ->toThrow(LocalizedException::class, 'at most 10 labels');
})->with([
    'DPD, one collo'          => [fn () => CapabilitySet::fromApiResults([capabilityResult(['carrier' => 'DPD', 'collo' => ['max' => 1]])]), 'dpd'],
    'a permissive answer'     => [fn () => CapabilitySet::permissive(), 'postnl'],
]);

it('changes the delivery date and the drop-off day with it', function () {
    $monday = date('Y-m-d', strtotime('next monday', strtotime('+1 day')));
    $did    = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'date' => '2020-01-01 00:00:00'])],
        ['delivery_date' => $monday]
    );

    expect(writtenOptions($did)['date'])->toBe($monday . ' 00:00:00')
        ->and($did->saved[1][Config::FIELD_DROP_OFF_DAY])->toBe(date('Y-m-d', strtotime($monday . ' -2 days')));
});

it('removes the delivery date and clears the drop-off day', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'date' => '2099-01-01 00:00:00'])],
        ['delivery_date' => 'none']
    );

    expect(writtenOptions($did)['date'])->toBeNull()
        ->and($did->saved[1])->toHaveKey(Config::FIELD_DROP_OFF_DAY)
        ->and($did->saved[1][Config::FIELD_DROP_OFF_DAY])->toBeNull();
});

it('refuses a delivery date before tomorrow, and ignores one that is not a date', function () {
    $order = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard']);

    expect(fn() => writeOrderOptions([$order], ['delivery_date' => date('Y-m-d')]))
        ->toThrow(LocalizedException::class, 'tomorrow')
        ->and(OptionChanges::fromRequest(['delivery_date' => '2099-02-30'])->isEmpty())->toBeTrue();
});

it('takes tomorrow from the calendar of the order store, not from the server clock', function () {
    $order  = writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'], ['getStoreId' => 7]);
    $dating = datingOn('2026-10-24', 7);

    expect(fn() => writeOrderOptions([$order], ['delivery_date' => '2026-10-24'], null, [7 => 'key-a'], $dating))
        ->toThrow(LocalizedException::class, 'tomorrow')
        ->and(writeOrderOptions([$order], ['delivery_date' => '2026-10-25'], null, [7 => 'key-a'], $dating)->saved)
        ->toHaveKey(1);
});

it('sets and removes dimensions, and drops the key when none is left', function () {
    $set = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['length' => '40', 'width' => '30', 'height' => '20']
    );
    $removed = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'physicalProperties' => ['length' => 40]])],
        ['length' => '0']
    );

    expect(writtenOptions($set)['physicalProperties'])->toBe(['length' => 40, 'width' => 30, 'height' => 20])
        ->and(writtenOptions($removed))->not->toHaveKey('physicalProperties');
});

/** PickupLocations answering find() with this location for any code, or null. */
function pickupLocationsFinding(?array $location): PickupLocations
{
    $pickupLocations = Mockery::mock(PickupLocations::class);
    $pickupLocations->shouldReceive('find')->andReturn($location);

    return $pickupLocations;
}


it('stores a morning delivery with its date', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['delivery_type' => 'morning', 'delivery_date' => '2099-10-29']
    );

    expect(writtenOptions($did))->toMatchArray(['deliveryType' => 'morning', 'date' => '2099-10-29 00:00:00', 'isPickup' => false])
        ->and($did->saved[1])->toHaveKey(Config::FIELD_DROP_OFF_DAY);
});

it('stores a pickup location from the API with its earliest date', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['delivery_type' => 'pickup', 'pickup_location_code' => '176227'],
        null,
        [1 => 'key-a'],
        null,
        pickupLocationsFinding(foundPickupLocation())
    );
    $stored = writtenOptions($did);

    expect($stored)->toMatchArray(['deliveryType' => 'pickup', 'isPickup' => true, 'date' => '2099-10-29 00:00:00'])
        ->and($stored['pickupLocation'])->toMatchArray(['location_code' => '176227', 'location_name' => 'Primera', 'retail_network_id' => 'PNPNL-01'])
        ->and($stored['pickupLocation'])->not->toHaveKey('distance')
        ->and($did->saved[1])->toHaveKey(Config::FIELD_DROP_OFF_DAY);
});

it('refuses a pickup location the API does not return', function () {
    writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['delivery_type' => 'pickup', 'pickup_location_code' => '99'],
        null,
        [1 => 'key-a'],
        null,
        pickupLocationsFinding(null)
    );
})->throws(LocalizedException::class, '100000001');

it('looks for the pickup location without parcel lockers when the same save ticks the age check', function () {
    $pickupLocations = Mockery::mock(PickupLocations::class);
    $pickupLocations->shouldReceive('find')->with(Mockery::any(), 'postnl', '176227', true)->once()->andReturn(foundPickupLocation());

    writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['options' => ['age_check' => '1'], 'delivery_type' => 'pickup', 'pickup_location_code' => '176227'],
        CapabilitySet::fromApiResults([capabilityResult(['options' => capabilityOptions(['requiresAgeVerification' => ['isRequired' => false]])])]),
        [1 => 'key-a'],
        null,
        $pickupLocations
    );
});

/** A stored PostNL pickup at this location, with these shipment options. */
function storedPickupAt(string $code, array $shipmentOptions = []): array
{
    return [
        'carrier'         => 'postnl',
        'deliveryType'    => 'pickup',
        'isPickup'        => true,
        'pickupLocation'  => ['location_code' => $code, 'location_name' => 'Locker', 'street' => 'Street', 'number' => '1', 'postal_code' => '2132JE', 'city' => 'Hoofddorp', 'cc' => 'NL'],
        'shipmentOptions' => $shipmentOptions,
    ];
}

function capabilitiesWithAgeCheck(): CapabilitySet
{
    return CapabilitySet::fromApiResults([capabilityResult(['options' => capabilityOptions(['requiresAgeVerification' => ['isRequired' => false]])])]);
}

it('refuses an age check on a stored pickup location the list without parcel lockers leaves out', function () {
    $pickupLocations = Mockery::mock(PickupLocations::class);
    $pickupLocations->shouldReceive('find')->with(Mockery::any(), 'postnl', 'locker-1', true)->once()->andReturn(null);

    writeOrderOptions([writableOrder(storedPickupAt('locker-1'))], ['options' => ['age_check' => '1']], capabilitiesWithAgeCheck(), [1 => 'key-a'], null, $pickupLocations);
})->throws(LocalizedException::class, 'the stored pickup location is not available with an age check');

it('keeps a stored pickup location the list without parcel lockers still has when the age check is ticked', function () {
    $did = writeOrderOptions(
        [writableOrder(storedPickupAt('176227'))],
        ['options' => ['age_check' => '1']],
        capabilitiesWithAgeCheck(),
        [1 => 'key-a'],
        null,
        pickupLocationsFinding(foundPickupLocation())
    );

    expect(writtenOptions($did)['pickupLocation']['location_code'])->toBe('176227')
        ->and(writtenOptions($did)['shipmentOptions']['age_check'])->toBeTrue();
});

it('does not look up a stored pickup location when the age check was already on', function () {
    // The default double fails the test on any lookup.
    $did = writeOrderOptions([writableOrder(storedPickupAt('176227', ['age_check' => true]))], ['label_amount' => '2'], capabilitiesWithAgeCheck());

    expect(writtenOptions($did)['labelAmount'])->toBe(2);
});

it('stores the order carrier with a delivery saved on an order without stored delivery options', function () {
    // The modal keeps a stored delivery only for the carrier it names.
    $did = writeOrderOptions([writableOrder([])], ['delivery_type' => 'morning', 'delivery_date' => '2099-10-29']);

    expect(writtenOptions($did))->toMatchArray(['carrier' => 'postnl', 'deliveryType' => 'morning']);
});

it('stores a pickup location without a date, and no drop-off day, when the API gives none', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['delivery_type' => 'pickup', 'pickup_location_code' => '176227'],
        null,
        [1 => 'key-a'],
        null,
        pickupLocationsFinding(foundPickupLocation('176227', null))
    );

    expect(writtenOptions($did))->toMatchArray(['deliveryType' => 'pickup', 'date' => null])
        ->and($did->saved[1][Config::FIELD_DROP_OFF_DAY])->toBeNull();
});

it('refuses a pickup without a location', function () {
    writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard'])],
        ['delivery_type' => 'pickup']
    );
})->throws(LocalizedException::class, '100000001');

it('refuses a delivery type capabilities do not return for the options', function () {
    writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'standard', 'shipmentOptions' => ['age_check' => true]])],
        ['delivery_type' => 'morning', 'delivery_date' => '2099-10-29'],
        CapabilitySet::fromApiResults([capabilityResult(['deliveryTypes' => ['STANDARD_DELIVERY', 'PICKUP_DELIVERY']])])
    );
})->throws(LocalizedException::class, '100000001');

it('checks the delivery type without the options when they do not go together', function () {
    // A PostNL mailbox with only_recipient on: capabilities answer nothing for that combination.
    // The delivery type is still checked, against the answer without options, so the merchant can
    // save standard and the export drops the option the carrier does not offer.
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'morning', 'packageType' => 'mailbox', 'shipmentOptions' => ['only_recipient' => true]])],
        ['delivery_type' => 'standard', 'delivery_date' => 'none'],
        static fn(CapabilitiesRequest $request): CapabilitySet => null === $request->getOptions()
            ? CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX'], 'deliveryTypes' => ['STANDARD_DELIVERY']])])
            : CapabilitySet::fromApiResults([])
    );

    expect(writtenOptions($did))->toMatchArray(['deliveryType' => 'standard', 'date' => null]);
});

it('makes a home delivery of a stored pickup when the merchant chooses a new delivery', function (array $stored) {
    $did = writeOrderOptions([writableOrder($stored)], ['delivery_type' => 'standard', 'delivery_date' => 'none']);

    expect(writtenOptions($did))->toMatchArray(['deliveryType' => 'standard', 'isPickup' => false, 'pickupLocation' => null, 'date' => null]);
})->with([
    'a readable pickup'       => [['carrier' => 'postnl', 'deliveryType' => 'pickup', 'pickupLocation' => foundPickupLocation()]],
    'a pickup without a location' => [['carrier' => 'postnl', 'deliveryType' => 'pickup']],
]);

it('leaves an unchanged stored pickup untouched', function () {
    $did = writeOrderOptions(
        [writableOrder(['carrier' => 'postnl', 'deliveryType' => 'pickup', 'pickupLocation' => foundPickupLocation()])],
        ['label_amount' => '2']
    );

    expect(writtenOptions($did))->toMatchArray(['deliveryType' => 'pickup', 'isPickup' => true])
        ->and(writtenOptions($did)['pickupLocation']['location_code'])->toBe('176227');
});

it('ignores an unknown delivery type name', function () {
    $changes = OptionChanges::fromRequest(['delivery_type' => 'teleport', 'pickup_location_code' => '']);

    expect($changes->deliveryType())->toBeNull()
        ->and($changes->pickupLocationCode())->toBeNull()
        ->and($changes->isEmpty())->toBeTrue();
});

