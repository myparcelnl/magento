<?php

declare(strict_types=1);


use Magento\Quote\Model\Quote;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\AccountSettings\AccountProposition;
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
 * order, which never reaches a narrowed lookup.
 *
 * The cases read the PackageTypeCandidates that checkPackageType() hands to the resolver. The
 * resolver mock offers every package type the capabilities allow, as if every config toggle is on.
 *
 * @return array{checkout: Checkout, cartRules: CartShippingRules, packageTypeResolver: PackageTypeResolver, config: Config, calls: object}
 */
function createCheckoutWith(array $capabilities, string $country = 'NL', array $forced = []): array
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
        'quote'               => $quote,
        'storeId'             => 1,
        'capabilityLookup'    => capabilityLookupWith($capabilities, $country),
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
    setPrivateProperty($checkoutSetup['checkout'], 'accountProposition', Mockery::mock(AccountProposition::class, ['forStore' => null]));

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

it('rules out a package type that cannot carry an option the order forces on', function () {
    // An 18+ order cannot go as a mailbox when the account has no age check on a mailbox. The
    // agnostic answer still lists mailbox. Only the narrowed one knows.
    $checkoutSetup = createCheckoutWith(
        [
            ''        => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']])]),
            'mailbox'    => CapabilitySet::fromApiResults([
                capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => ['requiresSignature' => []]]),
            ]),
        ],
        'NL',
        [ShipmentOption::AGE_CHECK]
    );

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeFalse();
});

it('keeps a package type that can carry the forced option', function () {
    $checkoutSetup = createCheckoutWith(
        [
            ''        => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']])]),
            'mailbox'    => CapabilitySet::fromApiResults([
                capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => ['requiresAgeVerification' => []]]),
            ]),
        ],
        'NL',
        [ShipmentOption::AGE_CHECK]
    );

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue();
});

it('answers the forced-option question per carrier', function () {
    // DPD may offer an age check on a mailbox where PostNL does not, so the same 18+ order gets a
    // different answer per carrier. One narrowed set, two carriers, two outcomes.
    $capabilities = [
        ''        => CapabilitySet::fromApiResults([
            capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX']]),
            capabilityResult(['carrier' => 'DPD', 'packageTypes' => ['PACKAGE', 'MAILBOX']]),
        ]),
        'mailbox' => CapabilitySet::fromApiResults([
            capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => ['requiresSignature' => []]]),
            capabilityResult([
                'carrier'      => 'DPD',
                'packageTypes' => ['MAILBOX'],
                'options'      => ['requiresAgeVerification' => []],
            ]),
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
    // Seeding only the agnostic request also proves no narrowed call is made: a permissive answer
    // means the service is unreachable, and asking it again per package type would only fail again.
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()], 'NL', [ShipmentOption::AGE_CHECK]);

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue();
});

/**
 * getDeliveryData() is private and reaches for tax, delivery costs and a dozen config keys, so it
 * is driven with only the collaborators its carrier loop touches.
 *
 * @param array{hidesDeliveryOptions?: bool, fitsMailboxWeight?: bool, pickupActive?: bool, allowsPriorityDelivery?: bool} $answers what the cart rules,
 *        the resolver and the carrier's pickup/active setting answer
 */
function carrierSettingsFor(
    string $carrierName,
    array  $capabilities,
    array  $forced = [],
    string $packageType = PackageType::MAILBOX_NAME,
    float  $price = 0.0,
    array  $answers = []
): array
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

    return carrierSettingsOf($checkout, $packageType, $carrierName);
}

it('does not offer a carrier that cannot carry a forced option on the resolved package type', function () {
    // One package type serves the whole checkout, so DPD allowing an age check on a mailbox can
    // still land mailbox in front of a PostNL customer. PostNL is dropped instead of failing later.
    $capabilities = [
        'mailbox' => CapabilitySet::fromApiResults([
            capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => ['requiresSignature' => []]]),
            capabilityResult([
                'carrier'      => 'DPD',
                'packageTypes' => ['MAILBOX'],
                'options'      => ['requiresAgeVerification' => []],
            ]),
        ]),
    ];

    expect(carrierSettingsFor('postnl', $capabilities, [ShipmentOption::AGE_CHECK])['allowDeliveryOptions'])->toBeFalse()
        ->and(carrierSettingsFor('dpd', $capabilities, [ShipmentOption::AGE_CHECK])['allowDeliveryOptions'])->toBeTrue();
});

it('offers pickup for any package type whose capabilities have it', function (string $packageType, string $apiPackageType) {
    $capabilities = [$packageType => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => [$apiPackageType]])])];

    expect(carrierSettingsFor('postnl', $capabilities, [], $packageType)['allowPickupLocations'])->toBeTrue();
})->with([
    'package'       => [PackageType::PACKAGE_NAME, 'PACKAGE'],
    'small package' => [PackageType::PACKAGE_SMALL_NAME, 'SMALL_PACKAGE'],
]);

it('does not offer pickup for a package type whose capabilities lack it', function () {
    $capabilities = [PackageType::MAILBOX_NAME => CapabilitySet::fromApiResults([capabilityResult([
        'packageTypes'  => ['MAILBOX'],
        'deliveryTypes' => ['STANDARD_DELIVERY'],
    ])])];

    expect(carrierSettingsFor('postnl', $capabilities)['allowPickupLocations'])->toBeFalse();
});

it('prices only the options that capabilities offer', function () {
    $capabilities = [PackageType::PACKAGE_NAME => CapabilitySet::fromApiResults([capabilityResult([
        'packageTypes' => ['PACKAGE'],
        'options'      => ['requiresSignature' => []],
    ])])];

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 1.5);

    expect($settings)->toHaveKeys(['priceSignature', 'priceReceiptCode', 'priceOnlyRecipient', 'pricePriorityDelivery'])
        ->and($settings['priceSignature'])->toBe(1.5)
        ->and($settings['priceOnlyRecipient'])->toBe(0);
});

it('hides delivery options and pickup when a product in the cart forbids them', function () {
    $capabilities = ['package' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])];

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 0.0, ['hidesDeliveryOptions' => true]);

    expect($settings['allowDeliveryOptions'])->toBeFalse()
        ->and($settings['allowPickupLocations'])->toBeFalse();
});

it('offers delivery options for a mailbox cart only up to the carrier\'s mailbox maximum', function (bool $fits) {
    $capabilities = ['mailbox' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX']])])];

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::MAILBOX_NAME, 0.0, ['fitsMailboxWeight' => $fits]);

    expect($settings['allowDeliveryOptions'])->toBe($fits);
})->with(['within the maximum' => [true], 'above the maximum' => [false]]);

it('offers priority delivery only when capabilities and the cart both allow it', function (bool $capable, bool $cartAllows) {
    $options      = $capable ? ['priorityDelivery' => []] : [];
    $capabilities = ['mailbox' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => $options])])];

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::MAILBOX_NAME, 0.0, ['allowsPriorityDelivery' => $cartAllows]);

    expect($settings['allowPriorityDelivery'])->toBe($capable && $cartAllows);
})->with([
    'both allow'          => [true, true],
    'capabilities refuse' => [false, true],
    'the cart refuses'    => [true, false],
]);

it('offers no pickup locations when the carrier switched pickup off', function () {
    $capabilities = ['package' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])];

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 0.0, ['pickupActive' => false]);

    expect($settings['allowPickupLocations'])->toBeFalse();
});
