<?php

declare(strict_types=1);


use Magento\Quote\Model\Quote;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\PackageTypeResolver;
use MyParcelNL\Magento\Service\Tax;

/**
 * Create a Checkout without its constructor, which reads the checkout session.
 *
 * capabilityLookupWith() seeds the requests; see its doc block for the key format and for what an
 * unseeded request does.
 *
 * $forced is what the order carries whatever the shopper picks; an empty list is the ordinary
 * order, which asks without an option filter. A forced option is seeded as '<package type>|<option>'.
 *
 * The cases read the PackageTypeCandidates that checkPackageType() hands to the resolver. The
 * resolver mock offers every package type the capabilities allow, as if every config toggle is on.
 *
 * @return array{checkout: Checkout, cartRules: CartShippingRules, packageTypeResolver: PackageTypeResolver, config: Config, calls: object}
 */
function createCheckoutWith(array $capabilities, string $country = 'NL', array $forced = [], ?CapabilitiesLookup $lookup = null): array
{
    $calls = new class {
        public ?PackageTypeCandidates $candidates = null;
    };

    $packageTypeResolver = packageTypeResolverMock();
    $packageTypeResolver->shouldReceive('resolve')->andReturnUsing(
        static function (array $items, string $carrierName, string $country, PackageTypeCandidates $candidates) use ($calls): string {
            $calls->candidates = $candidates;

            return PackageType::PACKAGE_NAME;
        }
    )->byDefault();

    $cartRules = cartShippingRulesMock($forced);

    $config = createPermissiveConfig();

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getAllItems')->andReturn([])->byDefault();

    $checkout = checkoutWith([
        'packageTypeResolver' => $packageTypeResolver,
        'cartRules'           => $cartRules,
        'config'              => $config,
        'dropOffSettings'     => new MyParcelNL\Magento\Service\DropOffSettings($config),
        'quote'               => $quote,
        'storeId'             => 1,
        'capabilityLookup'    => $lookup ?? capabilityLookupWith($capabilities, $country),
        'storedAccount'       => storedAccountAt('NL'),
        'contractDefinitions' => contractFor($capabilities),
    ]);

    return [
        'checkout'            => $checkout,
        'cartRules'           => $cartRules,
        'packageTypeResolver' => $packageTypeResolver,
        'config'              => $config,
        'calls'               => $calls,
    ];
}

/**
 * A stored contract holding every carrier the seeded capabilities report, so the checkout offers
 * exactly those.
 *
 * @param CapabilitySet|array<string, CapabilitySet> $capabilities
 */
function contractFor($capabilities): ContractDefinitions
{
    $v2Names = [];

    foreach ($capabilities instanceof CapabilitySet ? [$capabilities] : $capabilities as $set) {
        foreach ($set->carriers() as $carrier) {
            $v2Names[] = \MyParcelNL\Magento\Model\Shipment\Carrier::toV2Name($carrier);
        }
    }

    return storedContractFor(1, array_values(array_unique($v2Names)));
}

/** Whether the candidates the resolver was handed include one package type. */
function candidateWasOffered(object $calls, string $packageTypeName): bool
{
    return null !== $calls->candidates && $calls->candidates->has($packageTypeName);
}

it('turns off a package type the account does not have, whatever configuration says', function () {
    // Config says yes to everything; only the contract should be able to say no.
    $mailboxOnly = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']]),
    ]);

    $checkoutSetup = createCheckoutWith(['' => $mailboxOnly]);
    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue()
        ->and(candidateWasOffered($checkoutSetup['calls'], PackageType::DIGITAL_STAMP_NAME))->toBeFalse()
        ->and(candidateWasOffered($checkoutSetup['calls'], PackageType::PACKAGE_SMALL_NAME))->toBeFalse();
});

it('asks the parcel locker rule with no carrier when none is active', function () {
    // No stored contract, so no active carrier: only the general and product rules decide.
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()]);
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(null)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->once()->with([], null, 1)->andReturn(true);

    $store = Mockery::mock(StoreInterface::class);
    $store->shouldReceive('getCurrentCurrency->getCode')->andReturn('EUR');
    $store->shouldReceive('getBaseUrl')->andReturn('https://shop.test/');
    $storeManager = Mockery::mock(StoreManagerInterface::class);
    $storeManager->shouldReceive('getStore')->andReturn($store);
    setPrivateProperty($checkoutSetup['checkout'], 'storeManager', $storeManager);

    expect($checkoutSetup['checkout']->getActiveCarriers())->toBe([])
        ->and(invokePrivateMethod($checkoutSetup['checkout'], 'getGeneralData')['excludeParcelLockers'])->toBeTrue();
});

it('leaves the decision to configuration when capabilities could not be reached', function () {
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()]);
    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue()
        ->and(candidateWasOffered($checkoutSetup['calls'], PackageType::DIGITAL_STAMP_NAME))->toBeTrue()
        ->and(candidateWasOffered($checkoutSetup['calls'], PackageType::PACKAGE_SMALL_NAME))->toBeTrue();
});

it('asks only the package-type-agnostic question when the order forces nothing', function () {
    // Seeding only the agnostic request proves nothing else is consulted: a narrowed lookup would
    // reach the provider, which refuses every call here, and fail. That is the ordinary order, and it
    // is what keeps the extra calls off the common path.
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::fromApiResults([capabilityResult()])]);

    expect($checkoutSetup['checkout']->checkPackageType('postnl', 'NL'))->toBe(PackageType::PACKAGE_NAME);
});

it('answers per carrier, not once for the store', function () {
    $set = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX', 'DIGITAL_STAMP']]),
        capabilityResult(['carrier' => 'DPD', 'packageTypes' => ['PACKAGE']]),
    ]);

    $postnl = createCheckoutWith(['' => $set]);
    $postnl['checkout']->checkPackageType('postnl', 'NL');

    $dpd = createCheckoutWith(['' => $set]);
    $dpd['checkout']->checkPackageType('dpd', 'NL');

    expect(candidateWasOffered($postnl['calls'], PackageType::DIGITAL_STAMP_NAME))->toBeTrue()
        ->and(candidateWasOffered($dpd['calls'], PackageType::DIGITAL_STAMP_NAME))->toBeFalse();
});

it('sends the forced age check as a capabilities option filter', function () {
    [$lookup, $requests] = recordingCapabilitiesLookup();

    createCheckoutWith([], 'NL', [ShipmentOption::AGE_CHECK], $lookup)['checkout']->checkPackageType('postnl', 'NL');

    expect($requests)->not->toBeEmpty();

    foreach ($requests as $request) {
        expect($request->getOptions())->toBe([ShipmentOption::AGE_CHECK => null]);
    }
});

it('sends no option filter for a cart that forces nothing', function () {
    [$lookup, $requests] = recordingCapabilitiesLookup();

    createCheckoutWith([], 'NL', [], $lookup)['checkout']->checkPackageType('postnl', 'NL');

    expect($requests)->not->toBeEmpty();

    foreach ($requests as $request) {
        expect($request->getOptions())->toBeNull();
    }
});

it('offers no mailbox when the filtered answer leaves it out', function () {
    // Seeding only the filtered request also proves the unfiltered one is never asked: it would reach
    // the repository, which is not set here, and fatal.
    $checkoutSetup = createCheckoutWith(
        ['|age_check' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])],
        'NL',
        [ShipmentOption::AGE_CHECK]
    );

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeFalse();
});

it('keeps mailbox when the filtered answer has it', function () {
    $checkoutSetup = createCheckoutWith(
        ['|age_check' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']])])],
        'NL',
        [ShipmentOption::AGE_CHECK]
    );

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue();
});

it('answers the forced-option question per carrier', function () {
    // DPD may carry an age check on a mailbox where PostNL does not: one filtered answer, two outcomes.
    $capabilities = [
        '|age_check' => CapabilitySet::fromApiResults([
            capabilityResult(['packageTypes' => ['PACKAGE']]),
            capabilityResult(['carrier' => 'DPD', 'packageTypes' => ['PACKAGE', 'MAILBOX']]),
        ]),
    ];

    $postnl = createCheckoutWith($capabilities, 'NL', [ShipmentOption::AGE_CHECK]);
    $postnl['checkout']->checkPackageType('postnl', 'NL');

    $dpd = createCheckoutWith($capabilities, 'NL', [ShipmentOption::AGE_CHECK]);
    $dpd['checkout']->checkPackageType('dpd', 'NL');

    expect(candidateWasOffered($postnl['calls'], PackageType::MAILBOX_NAME))->toBeFalse()
        ->and(candidateWasOffered($dpd['calls'], PackageType::MAILBOX_NAME))->toBeTrue();
});

it('restricts nothing when capabilities could not be reached, even with a forced option', function () {
    // Degrade, do not disappear: an unreachable capabilities service must not quietly reprice
    // every 18+ order as a package.
    $checkoutSetup = createCheckoutWith(['|age_check' => CapabilitySet::permissive()], 'NL', [ShipmentOption::AGE_CHECK]);

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue();
});

/**
 * getDeliveryData() is private and reaches for tax, delivery costs and a dozen config keys, so it
 * is driven with only the collaborators its carrier loop touches.
 *
 * @param array{hidesDeliveryOptions?: bool, fitsMailboxWeight?: bool, pickupActive?: bool, allowsPriorityDelivery?: bool} $answers what the cart rules,
 *        the resolver and the carrier's pickup/active setting answer
 * @return array<string,mixed>|null the carrier's settings for the widget, null when it is left out
 */
function deliveryDataFor(
    string $carrierName,
    array  $capabilities,
    array  $forced,
    string $packageType = PackageType::MAILBOX_NAME,
    float  $price = 0.0,
    array  $answers = []
): ?array
{
    $checkoutSetup = createCheckoutWith($capabilities, 'NL', $forced);
    $checkout      = $checkoutSetup['checkout'];
    $cartRules     = $checkoutSetup['cartRules'];

    $cartRules->shouldReceive('hidesDeliveryOptions')->andReturn($answers['hidesDeliveryOptions'] ?? false);
    $checkoutSetup['packageTypeResolver']->shouldReceive('fitsMailboxWeight')->andReturn($answers['fitsMailboxWeight'] ?? true);
    $checkoutSetup['config']->shouldReceive('getBoolConfig')->with(Mockery::any(), 'pickup/active')
                            ->andReturn($answers['pickupActive'] ?? true);

    $cartRules->shouldReceive('allowsPriorityDelivery')->andReturn($answers['allowsPriorityDelivery'] ?? false);

    $tax = Mockery::mock(Tax::class);
    $tax->shouldReceive('shippingPrice')->andReturn($price)->byDefault();
    setPrivateProperty($checkout, 'tax', $tax);

    $deliveryCosts = Mockery::mock(DeliveryCosts::class);
    $deliveryCosts->shouldReceive('getOrderAmount')->andReturn(0.0)->byDefault();
    $deliveryCosts->shouldReceive('getBasePriceForClient')->andReturn(0.0)->byDefault();
    setPrivateProperty($checkout, 'deliveryCosts', $deliveryCosts);

    $data = invokePrivateMethod($checkout, 'getDeliveryData', [$packageType, 'NL']);

    return $data['carrierSettings'][$carrierName] ?? null;
}

it('does not offer a carrier that cannot carry a forced option on the resolved package type', function () {
    // One package type serves the whole checkout, so DPD carrying an age check on a mailbox can
    // still land mailbox in front of a PostNL customer. PostNL is left out of carrierSettings instead
    // of failing later: widget v7 ignores allowDeliveryOptions.
    $capabilities = [
        'mailbox|age_check' => CapabilitySet::fromApiResults([
            capabilityResult(['carrier' => 'DPD', 'packageTypes' => ['MAILBOX']]),
        ]),
    ];

    expect(deliveryDataFor('postnl', $capabilities, [ShipmentOption::AGE_CHECK]))->toBeNull()
        ->and(deliveryDataFor('dpd', $capabilities, [ShipmentOption::AGE_CHECK])['allowDeliveryOptions'])->toBeTrue();
});

/** An 18+ cart whose filtered package answer offers these delivery types. */
function ageCheckedDeliveryTypes(array $deliveryTypes): array
{
    $answer = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE'], 'deliveryTypes' => $deliveryTypes]),
    ]);

    return deliveryDataFor('postnl', ['|age_check' => $answer, 'package|age_check' => $answer], [ShipmentOption::AGE_CHECK], PackageType::PACKAGE_NAME);
}

it('offers morning and evening when the filtered answer has them', function () {
    // No module rule is left: capabilities decide what an age check excludes.
    $settings = ageCheckedDeliveryTypes(['STANDARD_DELIVERY', 'MORNING_DELIVERY', 'EVENING_DELIVERY']);

    expect($settings['allowMorningDelivery'])->toBeTrue()
        ->and($settings['allowEveningDelivery'])->toBeTrue();
});

it('offers no morning or evening when the filtered answer leaves them out', function () {
    $settings = ageCheckedDeliveryTypes(['STANDARD_DELIVERY', 'PICKUP_DELIVERY']);

    expect($settings['allowMorningDelivery'])->toBeFalse()
        ->and($settings['allowEveningDelivery'])->toBeFalse();
});

it('offers pickup for any package type whose capabilities have it', function (string $packageType, string $apiPackageType) {
    $capabilities = [$packageType => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => [$apiPackageType]])])];

    expect(deliveryDataFor('postnl', $capabilities, [], $packageType)['allowPickupLocations'])->toBeTrue();
})->with([
    'package'       => [PackageType::PACKAGE_NAME, 'PACKAGE'],
    'small package' => [PackageType::PACKAGE_SMALL_NAME, 'SMALL_PACKAGE'],
]);

it('does not offer pickup for a package type whose capabilities lack it', function () {
    $capabilities = [PackageType::MAILBOX_NAME => CapabilitySet::fromApiResults([capabilityResult([
        'packageTypes'  => ['MAILBOX'],
        'deliveryTypes' => ['STANDARD_DELIVERY'],
    ])])];

    expect(deliveryDataFor('postnl', $capabilities, [])['allowPickupLocations'])->toBeFalse();
});

it('prices only the options that capabilities offer', function () {
    $capabilities = [PackageType::PACKAGE_NAME => CapabilitySet::fromApiResults([capabilityResult([
        'packageTypes' => ['PACKAGE'],
        'options'      => ['requiresSignature' => []],
    ])])];

    $settings = deliveryDataFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 1.5);

    expect($settings)->toHaveKeys(['priceSignature', 'priceReceiptCode', 'priceOnlyRecipient', 'pricePriorityDelivery'])
        ->and($settings['priceSignature'])->toBe(1.5)
        ->and($settings['priceOnlyRecipient'])->toBe(0);
});

it('leaves the carrier out when a product in the cart forbids delivery options', function () {
    $capabilities = ['package' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])];

    expect(deliveryDataFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 0.0, ['hidesDeliveryOptions' => true]))
        ->toBeNull();
});

it('offers a mailbox cart only up to the carrier\'s mailbox maximum', function () {
    $capabilities = ['mailbox' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX']])])];

    expect(deliveryDataFor('postnl', $capabilities, [], PackageType::MAILBOX_NAME, 0.0, ['fitsMailboxWeight' => true])['allowDeliveryOptions'])
        ->toBeTrue()
        ->and(deliveryDataFor('postnl', $capabilities, [], PackageType::MAILBOX_NAME, 0.0, ['fitsMailboxWeight' => false]))
        ->toBeNull();
});

it('offers priority delivery only when capabilities and the cart both allow it', function (bool $capable, bool $cartAllows) {
    $options      = $capable ? ['priorityDelivery' => []] : [];
    $capabilities = ['mailbox' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => $options])])];

    $settings = deliveryDataFor('postnl', $capabilities, [], PackageType::MAILBOX_NAME, 0.0, ['allowsPriorityDelivery' => $cartAllows]);

    expect($settings['allowPriorityDelivery'])->toBe($capable && $cartAllows);
})->with([
    'both allow'          => [true, true],
    'capabilities refuse' => [false, true],
    'the cart refuses'    => [true, false],
]);

it('offers no pickup locations when the carrier switched pickup off', function () {
    $capabilities = ['package' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])];

    $settings = deliveryDataFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 0.0, ['pickupActive' => false]);

    expect($settings['allowPickupLocations'])->toBeFalse();
});
