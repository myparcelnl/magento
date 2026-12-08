<?php

declare(strict_types=1);

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\Method;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Rate\Result;
use Magento\Shipping\Model\Rate\ResultFactory;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\Tax;
use MyParcelNL\Sdk\Adapter\DeliveryOptions\DeliveryOptionsV3Adapter;

require_once __DIR__ . '/../../../Helpers/ReflectionHelpers.php';

it('uses the quote store delivery and option titles in both rate entry points', function (
    int $storeId,
    ?string $deliveryType,
    array $titles,
    array $options,
    string $expected,
    bool $omitDeliveryType = false
) {
    $scopeConfig = Mockery::mock(ScopeConfigInterface::class);
    $scopeConfig->shouldReceive('getValue')->andReturnUsing(static function ($path, $scope, $id) use ($storeId, $titles) {
        expect($scope)->toBe(ScopeInterface::SCOPE_STORES);
        if (strpos($path, Config::XML_PATH_GENERAL . 'delivery_titles/') === 0) {
            expect($id)->toBe($storeId);
        }

        return $titles[$path] ?? null;
    });
    $config = newInstanceWithoutConstructor(Config::class);
    setPrivateProperty($config, 'scopeConfig', $scopeConfig);
    // The quote scope must take precedence over a different current context.
    setPrivateProperty($config, 'storeId', 99);

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getStoreId')->andReturn($storeId);
    $costs = Mockery::mock(DeliveryCosts::class);
    $costs->shouldReceive('getBasePrice')->andReturn(5.0);
    $tax = Mockery::mock(Tax::class);
    $tax->shouldReceive('excludingVat', 'includingVat')->andReturn(5.0);
    $rateTitle = null;
    $method = Mockery::mock(Method::class);
    $method->shouldReceive('setCarrier', 'setCarrierTitle', 'setMethod', 'setPrice');
    $method->shouldReceive('setMethodTitle')->once()->andReturnUsing(static function ($title) use (&$rateTitle) {
        $rateTitle = $title;
    });
    $methodFactory = Mockery::mock(MethodFactory::class);
    $methodFactory->shouldReceive('create')->andReturn($method);
    $result = Mockery::mock(Result::class);
    $result->shouldReceive('append')->with($method)->once();
    $resultFactory = Mockery::mock(ResultFactory::class);
    $resultFactory->shouldReceive('create')->andReturn($result);

    $carrier = Mockery::mock(Carrier::class)->makePartial();
    $carrier->shouldReceive('getConfigFlag')->with('active')->andReturn(true);
    foreach ([
        'config' => $config,
        'deliveryCosts' => $costs,
        'tax' => $tax,
        'rateMethodFactory' => $methodFactory,
        'rateResultFactory' => $resultFactory,
        'deliveryOptions' => new DeliveryOptionsV3Adapter(array_merge([
            'carrier' => 'postnl',
            'packageType' => 'package',
            'shipmentOptions' => $options,
            'pickupLocation' => [],
        ], $omitDeliveryType ? [] : ['deliveryType' => $deliveryType])),
    ] as $property => $value) {
        setPrivateProperty($carrier, $property, $value);
    }

    $item = Mockery::mock();
    $item->shouldReceive('getQuote')->andReturn($quote);
    $request = Mockery::mock(RateRequest::class);
    $request->shouldReceive('getAllItems')->andReturn([$item]);
    expect($carrier->collectRates($request))->toBe($result);
    expect($rateTitle)->toBe($expected)
        ->and($carrier->getMethodForFrontend($quote)['method_title'])->toBe($expected);

    if (null === $deliveryType || '0' === ($titles[Config::XML_PATH_GENERAL . 'shipping_methods/show_details_in_summary'] ?? null)) {
        return;
    }

    setPrivateProperty($config, 'storeId', $storeId);
    $checkout = newInstanceWithoutConstructor(Checkout::class);
    setPrivateProperty($checkout, 'config', $config);
    $strings = invokePrivateMethod($checkout, 'getDeliveryOptionsStrings');
    $widgetKey = ['standard' => 'deliveryStandardTitle', 'morning' => 'deliveryMorningTitle',
        'evening' => 'deliveryEveningTitle', 'pickup' => 'deliveryPickupTitle'];
    expect($expected)->toContain((string) $strings[$widgetKey[$deliveryType]]);
})->with([
    'missing delivery type' => [1, null, [], [], 'PostNL , Package', true],
    'null delivery type' => [2, null, [], [], 'PostNL , Package'],
    'configured receipt code' => [1, 'standard', [
        Config::XML_PATH_GENERAL . 'delivery_titles/receipt_code_title' => 'Ontvangstcode',
    ], ['receipt_code' => true], 'PostNL Standard Delivery, Package, Ontvangstcode'],
    'Dutch standard' => [1, 'standard', [Config::XML_PATH_GENERAL . 'delivery_titles/standard_delivery_title' => 'Standaard levering'], [], 'PostNL Standaard levering, Package'],
    'French standard' => [2, 'standard', [Config::XML_PATH_GENERAL . 'delivery_titles/standard_delivery_title' => 'Livraison standard'], [], 'PostNL Livraison standard, Package'],
    'empty fallback' => [1, 'standard', [Config::XML_PATH_GENERAL . 'delivery_titles/standard_delivery_title' => ''], [], 'PostNL Standard Delivery, Package'],
    'morning' => [1, 'morning', [Config::XML_PATH_GENERAL . 'delivery_titles/morning_title' => 'Ochtend'], [], 'PostNL Ochtend, Package'],
    'evening' => [1, 'evening', [Config::XML_PATH_GENERAL . 'delivery_titles/evening_title' => 'Avond'], [], 'PostNL Avond, Package'],
    'pickup' => [1, 'pickup', [Config::XML_PATH_GENERAL . 'delivery_titles/pickup_title' => 'Afhalen'], [], 'PostNL Afhalen, Package'],
    'same day option' => [1, 'standard', [Config::XML_PATH_GENERAL . 'delivery_titles/same_day_title' => 'Vandaag'], ['same_day_delivery' => true], 'PostNL Standard Delivery, Package, Vandaag'],
    'missing fallback' => [2, 'standard', [], [], 'PostNL Standard Delivery, Package'],
    'option fallbacks' => [2, 'standard', [], ['signature' => true, 'only_recipient' => true, 'receipt_code' => true], 'PostNL Standard Delivery, Package, Signature, Receipt code, Only recipient'],
    'other configured options' => [2, 'standard', [
        Config::XML_PATH_GENERAL . 'delivery_titles/hide_sender_title' => 'Anoniem',
        Config::XML_PATH_GENERAL . 'delivery_titles/priority_delivery_title' => 'Voorrang',
    ], ['hide_sender' => true, 'priority_delivery' => true], 'PostNL Standard Delivery, Package, Anoniem, Voorrang'],
    'details disabled' => [2, 'standard', [
        Config::XML_PATH_GENERAL . 'shipping_methods/show_details_in_summary' => '0',
        Config::XML_PATH_MAGENTO_CARRIER . 'name' => 'MyParcel Delivery',
    ], [], 'MyParcel Delivery'],
    'options' => [1, 'standard', [
        Config::XML_PATH_GENERAL . 'delivery_titles/standard_delivery_title' => 'Standaard levering',
        Config::XML_PATH_GENERAL . 'delivery_titles/signature_title' => 'Handtekening',
        Config::XML_PATH_GENERAL . 'delivery_titles/only_recipient_title' => 'Alleen ontvanger',
    ], ['signature' => true, 'only_recipient' => true], 'PostNL Standaard levering, Package, Handtekening, Alleen ontvanger'],
]);
