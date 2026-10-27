<?php

declare(strict_types=1);

use MyParcelNL\Magento\Adapter\DeliveryOptions\ShipmentOptions as ResolvedOptions;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Export\OrderShipmentOptions;
use MyParcelNL\Magento\Service\ShipmentOptions\OptionChanges;
use MyParcelNL\Sdk\Model\Shipment\ShipmentOptions as SdkShipmentOptions;

/*
 * Every toggle of the shipment options form, and an option only capabilities name, from the options
 * stored on the order to the shipment the API receives, through the real DefaultOptions.
 *
 * Unless a test says otherwise, it uses NL, standard delivery and a package, where no rule turns an
 * option off.
 */

/** The SDK shipment options that the export builds from the delivery options $stored on a PostNL NL order. */
function sdkOptionsFor(array $stored, ?CapabilitySet $capabilities = null): SdkShipmentOptions
{
    $config = createConfig();

    mockAttributeValueLookup('', [Config::class => $config, StoredAccount::class => storedAccountAt('NL')]);

    $order = createOrder([
        'getItems'           => [createOrderItem(['product_id' => '7'])],
        'getShippingAddress' => createAddress(['getCountryId' => 'NL']),
        'deliveryOptions'    => json_encode(storedDeliveryOptions($stored + [
            'carrier'      => 'postnl',
            'deliveryType' => DeliveryType::DEFAULT_NAME,
            'packageType'  => PackageType::PACKAGE_NAME,
        ])->toArray()),
    ]);

    $objectManager = orderShipmentOptionsObjectManager($config, $capabilities);

    return (new OrderShipmentOptions($objectManager, $order, new DefaultOptions($order)))->sdkShipmentOptions();
}

/** Delivery options in which the merchant saved $option on in the options modal. */
function savedByMerchant(string $option): array
{
    return ['shipmentOptions' => [$option => true], 'merchantOptions' => [$option]];
}

/** PostNL capabilities that also offer $v2Option, an option the module has no rule for. */
function capabilitiesOffering(string $v2Option): CapabilitySet
{
    return CapabilitySet::fromApiResults([capabilityResult([
        'options' => capabilityOptions([$v2Option => ['isRequired' => false, 'isSelectedByDefault' => false]]),
    ])]);
}

function sdkValueOf(SdkShipmentOptions $options, string $option)
{
    return $options->{SdkShipmentOptions::getters()[$option]}();
}

it('reads the option out of the posted changes', function (string $option) {
    expect(OptionChanges::fromRequest(['options' => [$option => '1']])->options()[$option] ?? null)->toBeTrue();
})->with(ShipmentOption::having('toggle'));

it('sets an option the merchant saved on the shipment the API receives', function (string $option) {
    expect(sdkValueOf(sdkOptionsFor(savedByMerchant($option)), $option))->toBe(1);
})->with(ShipmentOption::having('toggle'));

it('sets an option the checkout stored on the shipment the API receives', function (string $option) {
    expect(sdkValueOf(sdkOptionsFor(['shipmentOptions' => [$option => true]]), $option))->toBe(1);
})->with(ShipmentOption::having('toggle'));

it('sends a literal 0 when the option is not chosen', function (string $option) {
    // RefTypesIntBoolean is checked against [0, 1] with a strict in_array, so false would throw.
    expect(sdkValueOf(sdkOptionsFor([]), $option))->toBe(0);
})->with(ShipmentOption::having('toggle'));

it('never sends return on a pickup, whatever was chosen', function () {
    $options = sdkOptionsFor(savedByMerchant(ShipmentOption::RETURN) + ['deliveryType' => DeliveryType::PICKUP_NAME]);

    expect($options->getReturn())->toBe(0);
});

it('sends an option only capabilities named, when the SDK can set it', function () {
    $options = sdkOptionsFor(savedByMerchant('no_tracking'), capabilitiesOffering('noTracking'));

    expect($options->getNoTracking())->toBe(1);
});

it('keeps an option only capabilities named after the persisted keys', function () {
    $keys = array_keys(ResolvedOptions::resolved(['no_tracking' => false])->toArray());

    expect(end($keys))->toBe('no_tracking')
        ->and(ResolvedOptions::resolved(['no_tracking' => false])->getDiscovered())->toBe(['no_tracking' => false]);
});

it('keeps an option a merchant saved that only capabilities name, and drops anything else', function () {
    $stored = ResolvedOptions::of(['no_tracking' => false, 'Not An Option' => true, 'odd' => 'yes'])->toArray();

    expect($stored)->toHaveKey('no_tracking')
        ->and($stored['no_tracking'])->toBeFalse()
        ->and($stored)->not->toHaveKey('Not An Option')
        ->and($stored)->not->toHaveKey('odd');
});

it('takes no shipment option from an export request: the order holds them', function () {
    // Every option the collection read from the request before the options modal.
    $optionNames = [
        'package_type', 'carrier', 'signature', 'collect', 'receipt_code', 'only_recipient', 'priority_delivery',
        'return', 'large_format', 'age_check', 'insurance', 'label_amount', 'digital_stamp_weight',
        'return_in_the_box', 'same_day_delivery',
    ];
    $params = ['mypa_extra_options_checkboxes_in_form' => '1', 'mypa_request_type' => 'concept'];

    foreach ($optionNames as $name) {
        $params['mypa_' . $name] = '1';
    }

    $collection = collectionFromParams($params);

    expect(array_map([$collection, 'getOption'], $optionNames))->toBe(array_fill(0, count($optionNames), null))
        ->and($collection->getOption('request_type'))->toBe('concept')
        ->and($collection->getOption('create_track_if_one_already_exist'))->toBeFalse();
});
