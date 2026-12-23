<?php

declare(strict_types=1);

use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use MyParcelNL\Magento\Adapter\DeliveryOptions\DeliveryOptions;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\DeliveryCostsMatrix;
use MyParcelNL\Magento\Service\OrderAmount;
use MyParcelNL\Magento\Service\ShippingMethodDetails;
use MyParcelNL\Magento\Service\Tax;
use MyParcelNL\Magento\Service\Weight;
use MyParcelNL\Sdk\Services\CountryService;

// End to end: the real DeliveryCosts, CheckoutCarrierSettings and ShippingMethodDetails on one matrix.

/**
 * NL 6.95, free pickup, standard 1.00 from 50.
 *
 * @param array<string, float|string> $fees stored values by key, such as 'evening/fee'; the checkout and the order read the same values
 */
function parityConfig(bool $totalView, array $fees = [], string $carrier = 'postnl'): Config
{
    $matrix = [
        ['name' => 'Base', 'price' => 6.95, 'conditions' => [['type' => 'country', 'value' => 'NL']]],
        ['name' => 'Free pickup', 'price' => 0, 'conditions' => [
            ['type' => 'country', 'value' => 'NL'],
            ['type' => 'delivery_type', 'value' => 'pickup'],
        ]],
        ['name' => 'Home delivery from 50', 'price' => 1, 'conditions' => [
            ['type' => 'country', 'value' => 'NL'],
            ['type' => 'minimum_order_amount', 'value' => 50],
            ['type' => 'delivery_type', 'value' => 'standard'],
        ]],
    ];

    $config = checkoutPriceConfig($totalView, [], array_map('strval', $fees), $carrier);
    // The real getFloatConfig() parses the stored strings, as in the shop.
    $config->shouldReceive('getFloatConfig')->passthru();
    $config->shouldReceive('getGeneralConfig')->with('matrix/delivery_costs')->andReturn(json_encode($matrix));
    $config->shouldReceive('getGeneralConfig')->andReturn('')->byDefault();
    $config->shouldReceive('getMagentoCarrierConfig')->with('shipping_cost')->andReturn('9.99');

    return $config;
}

function parityTax(): Tax
{
    $tax = Mockery::mock(Tax::class);
    $tax->shouldReceive('shippingPrice')->andReturnUsing(static fn ($price) => $price);

    return $tax;
}

function parityStoredAccount(string $homeCountry = 'NL'): StoredAccount
{
    return Mockery::mock(StoredAccount::class, ['fallbackCountryForStore' => $homeCountry]);
}

function parityDeliveryCosts(Config $config, float $orderAmount, string $homeCountry = 'NL'): DeliveryCosts
{
    $weight = Mockery::mock(Weight::class);
    $weight->shouldReceive('getItemsParcelWeightInGrams')->andReturn(1000);

    $amount = Mockery::mock(OrderAmount::class);
    $amount->shouldReceive('get')->andReturn($orderAmount);

    return new DeliveryCosts($weight, $config, parityTax(), $amount, new DeliveryCostsMatrix($config), parityStoredAccount($homeCountry));
}

function parityQuote(?string $country = 'NL'): Quote
{
    $address = Mockery::mock(Address::class);
    $address->shouldReceive('getCountryId')->andReturn($country);

    $quote = Mockery::mock(Quote::class)->shouldIgnoreMissing();
    $quote->shouldReceive('getAllItems')->andReturn([])->byDefault();
    $quote->shouldReceive('getStoreId')->andReturn(1);
    $quote->shouldReceive('getShippingAddress')->andReturn($address);

    return $quote;
}

function parityObjectManager(Config $config): void
{
    $om = Mockery::mock(ObjectManagerInterface::class);
    $om->shouldReceive('get')->with(Config::class)->andReturn($config);
    $om->shouldReceive('get')->with(CountryService::class)->andReturn(new CountryService());
    ObjectManager::setInstance($om);
}

/** What the order charges for the chosen delivery type, through the real ShippingMethodDetails. */
function parityOrderAmount(Config $config, float $orderAmount, string $deliveryType, string $carrier = 'postnl', array $shipmentOptions = []): float
{
    $checkoutData = [
        'carrier'         => $carrier,
        'packageType'     => PackageType::PACKAGE_NAME,
        'deliveryType'    => $deliveryType,
        'shipmentOptions' => $shipmentOptions,
    ];
    if (DeliveryType::PICKUP_NAME === $deliveryType) {
        $checkoutData['pickupLocation'] = [
            'location_name' => 'Shop', 'location_code' => 'X1', 'street' => 'Main',
            'number' => '1', 'postal_code' => '1000AA', 'city' => 'Amsterdam', 'cc' => 'NL',
        ];
    }
    $methodDetails = new ShippingMethodDetails($config, parityDeliveryCosts($config, $orderAmount));

    return $methodDetails->getAmount(parityQuote(), DeliveryOptions::fromCheckoutData($checkoutData));
}

it('the checkout shows per delivery type the price the order charges', function (float $orderAmount) {
    // a positive fee, and a negative one that takes morning below 0, so both paths must floor the same way
    $config = parityConfig(true, ['pickup/fee' => 1.5, 'morning/fee' => -10.0, 'evening/fee' => 2.5]);
    parityObjectManager($config);

    $widget = checkoutCarrierSettings($config, parityTax(), parityDeliveryCosts($config, $orderAmount), parityQuote());

    foreach ([
        'standard' => $widget['priceStandardDelivery'],
        'pickup'   => $widget['pricePickup'],
        'morning'  => $widget['priceMorningDelivery'],
        'evening'  => $widget['priceEveningDelivery'],
    ] as $deliveryType => $widgetPrice) {
        $orderPrice = parityOrderAmount($config, $orderAmount, $deliveryType);
        expect($orderPrice)->toBe($widgetPrice, "order and widget disagree on $deliveryType at $orderAmount");
    }
})->with(['below the threshold' => [30.0], 'above the threshold' => [120.0]]);

it('the checkout shows per option the fee the order charges', function () {
    // A fee of its own per option, so a path that reads another option's fee shows too.
    $fees = [];
    foreach (array_values(ShipmentOption::feePaths()) as $i => $feePath) {
        $fees[$feePath] = 1.25 + $i;
    }

    $config = parityConfig(true, $fees);
    parityObjectManager($config);

    $widget = checkoutCarrierSettings($config, parityTax(), parityDeliveryCosts($config, 120.0), parityQuote());

    // The widget's own key names, so a key the checkout builds wrong shows too.
    $priceKeys = [
        'signature'         => 'priceSignature',
        'receipt_code'      => 'priceReceiptCode',
        'only_recipient'    => 'priceOnlyRecipient',
        'priority_delivery' => 'pricePriorityDelivery',
    ];
    expect(array_keys($priceKeys))->toEqualCanonicalizing(array_keys(ShipmentOption::feePaths()));

    foreach ($priceKeys as $option => $priceKey) {
        $orderPrice = parityOrderAmount($config, 120.0, 'standard', 'postnl', [$option => true]);

        expect($widget)->toHaveKey($priceKey)
            ->and($orderPrice)->toBe($widget['priceStandardDelivery'] + $widget[$priceKey], "order and widget disagree on $option");
    }
});

it('the order charges a fee stored with a comma as the checkout shows it', function () {
    $config = parityConfig(true, ['evening/fee' => '2,50', 'delivery/signature_fee' => '0,95']);
    parityObjectManager($config);

    $widget     = checkoutCarrierSettings($config, parityTax(), parityDeliveryCosts($config, 120.0), parityQuote());
    $priceKey   = 'priceSignature';
    $orderPrice = parityOrderAmount($config, 120.0, 'evening', 'postnl', [ShipmentOption::SIGNATURE => true]);

    expect($widget[$priceKey])->toBe(0.95)
        ->and($orderPrice)->toBe($widget['priceEveningDelivery'] + $widget[$priceKey]);
});

it('surcharge view shows the difference with standard delivery', function () {
    $config = parityConfig(false);
    parityObjectManager($config);

    $widget = checkoutCarrierSettings($config, parityTax(), parityDeliveryCosts($config, 120.0), parityQuote());

    expect($widget['priceStandardDelivery'])->toBe(0.0)
        ->and($widget['pricePickup'])->toBe(-1.0)          // free pickup against the 1.00 standard tier
        ->and($widget['priceMorningDelivery'])->toBe(5.95); // the 1.00 tier names standard only, so morning takes the 6.95 base
});

it('weighs the cart for the package type it prices', function () {
    $config = parityConfig(true);
    parityObjectManager($config);

    $weight = Mockery::mock(Weight::class);
    $weight->shouldReceive('getItemsParcelWeightInGrams')->once()->with([], PackageType::MAILBOX)->andReturn(1000);
    $amount = Mockery::mock(OrderAmount::class);
    $amount->shouldReceive('get')->andReturn(10.0);

    $price = (new DeliveryCosts($weight, $config, parityTax(), $amount, new DeliveryCostsMatrix($config), parityStoredAccount()))
        ->getBasePrice(parityQuote(), 'postnl', PackageType::MAILBOX_NAME, 'NL', 'standard', 10.0);

    expect($price)->toBe(6.95);
});

it('prices a quote without a country for the home country of the account', function (string $homeCountry, float $expected) {
    $config = parityConfig(true);
    parityObjectManager($config);

    $price = parityDeliveryCosts($config, 10.0, $homeCountry)
        ->getBasePrice(parityQuote(null), 'postnl', PackageType::PACKAGE_NAME, null, 'standard', 10.0);

    expect($price)->toBe($expected);
})->with([
    'NL account, priced by the NL rows'       => ['NL', 6.95],
    'BE account, the shipping_cost fallback' => ['BE', 9.99],
]);
