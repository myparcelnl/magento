<?php

declare(strict_types=1);

use Magento\Checkout\Model\Session;
use Magento\Quote\Model\Quote;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Quote\Checkout;
use MyParcelNL\Magento\Model\Settings\Proposition;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\Capabilities\WeightRange;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\WeightType;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\ActiveCarriers;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\CheckoutCarrierSettings;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\DeliveryCosts;
use MyParcelNL\Magento\Service\DropOffSettings;
use MyParcelNL\Magento\Service\PackageTypeResolver;
use MyParcelNL\Magento\Service\Tax;

/**
 * The collaborators of Checkout and CheckoutCarrierSettings, for a cart without products in store 1.
 *
 * capabilityLookupWith() seeds the requests. $forced is what the order carries whatever the shopper
 * picks; an empty list asks without an option filter. Seed a forced option as '<package type>|<option>'.
 * Each allowed package type is asked once more, unfiltered, for its weight range.
 * The resolver mock offers every package type the capabilities allow, as if every config toggle is on.
 *
 * @return array{quote: Quote, cartRules: CartShippingRules, packageTypeResolver: PackageTypeResolver, config: Config, capabilityLookup: CapabilitiesLookup, calls: object}
 */
function checkoutCollaborators(array $capabilities, string $country = 'NL', array $forced = []): array
{
    $calls = new class {
        public ?PackageTypeCandidates $candidates = null;
        public ?array $weightRanges = null;
    };

    $packageTypeResolver = packageTypeResolverMock();
    $packageTypeResolver->shouldReceive('resolve')->andReturnUsing(
        static function (array $items, string $carrierName, string $country, PackageTypeCandidates $candidates, array $weightRanges) use ($calls): string {
            $calls->candidates = $candidates;
            $calls->weightRanges = $weightRanges;

            return PackageType::PACKAGE_NAME;
        }
    )->byDefault();

    // checkPackageType() asks each allowed package type for its weight range; a test that seeds
    // no answer for one gets the agnostic answer, which carries no weight range. Never for a permissive
    // answer: those tests prove that no narrowed question is asked.
    $sortedForced = $forced;
    sort($sortedForced);
    $agnostic = $capabilities[''] ?? $capabilities['|' . implode(',', $sortedForced)] ?? null;

    if (null !== $agnostic && ! $agnostic->isPermissive()) {
        $capabilities += array_fill_keys(PackageTypeCandidates::ALL, $agnostic);
    }

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getAllItems')->andReturn([])->byDefault();
    $quote->shouldReceive('getStoreId')->andReturn(1)->byDefault();

    return [
        'quote'               => $quote,
        'cartRules'           => cartShippingRulesMock($forced),
        'packageTypeResolver' => $packageTypeResolver,
        'config'              => createPermissiveConfig(),
        'capabilityLookup'    => capabilityLookupWith($capabilities, $country),
        'calls'               => $calls,
    ];
}

/** A stored account without a listed proposition: the real name lookup, over no proposition. */
function storedAccountOnTheDefaultProposition(array $answers = []): StoredAccount
{
    $storedAccount = Mockery::mock(StoredAccount::class)->makePartial();
    $storedAccount->shouldReceive('propositionForStore')->andReturn(null)->byDefault();

    foreach ($answers as $method => $answer) {
        $storedAccount->shouldReceive($method)->andReturn($answer);
    }

    return $storedAccount;
}

/**
 * @param array<string, object> $overrides collaborators by the keys of checkoutCollaborators(), or
 *                                         carrierSettings, storeManager, activeCarriers, storedAccount
 * @return array{checkout: Checkout, cartRules: CartShippingRules, calls: object}
 */
function createCheckoutWith(array $capabilities, string $country = 'NL', array $forced = [], array $overrides = []): array
{
    $collaborators = array_merge(checkoutCollaborators($capabilities, $country, $forced), $overrides);

    $session = $collaborators['session'] ?? Mockery::mock(Session::class);
    $session->shouldReceive('getQuote')->andReturn($collaborators['quote'])->byDefault();

    $checkout = new Checkout(
        $collaborators['config'],
        $collaborators['carrierSettings'] ?? realCarrierSettings($collaborators),
        $collaborators['packageTypeResolver'],
        $collaborators['cartRules'],
        $collaborators['storeManager'] ?? Mockery::mock(StoreManagerInterface::class),
        $collaborators['capabilityLookup'],
        $collaborators['activeCarriers'] ?? new ActiveCarriers($collaborators['config'], $collaborators['capabilityLookup']),
        $collaborators['storedAccount'] ?? storedAccountOnTheDefaultProposition(),
        new DropOffSettings($collaborators['config'], $collaborators['cartRules']),
        $session
    );

    return [
        'checkout'            => $checkout,
        'cartRules'           => $collaborators['cartRules'],
        'packageTypeResolver' => $collaborators['packageTypeResolver'],
        'calls'               => $collaborators['calls'],
    ];
}

/** Overrides for createCheckoutWith() so getDeliveryOptions() can run: a store, a quote to NL and empty carrier settings. */
function widgetCollaborators(): array
{
    $store = Mockery::mock(StoreInterface::class);
    $store->shouldReceive('getCurrentCurrency->getCode')->andReturn('EUR');
    $store->shouldReceive('getUrl')->andReturn('https://shop.test/');
    $storeManager = Mockery::mock(StoreManagerInterface::class);
    $storeManager->shouldReceive('getStore')->andReturn($store);

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getAllItems')->andReturn([]);
    $quote->shouldReceive('getStoreId')->andReturn(1);
    $quote->shouldReceive('getShippingAddress->getCountryId')->andReturn('NL');

    $carrierSettings = Mockery::mock(CheckoutCarrierSettings::class);
    $carrierSettings->shouldReceive('getCarrierSettings')->andReturn([]);

    $config = createPermissiveConfig();
    $config->shouldReceive('getGeneralConfig')->andReturn('');
    $config->shouldReceive('getVersion')->andReturn('6.0.0');

    return ['storeManager' => $storeManager, 'quote' => $quote, 'carrierSettings' => $carrierSettings, 'config' => $config];
}

/** The config the widget gets from getDeliveryOptions(). */
function widgetConfigOf(Checkout $checkout): array
{
    return $checkout->getDeliveryOptions()['root']['data']['config'];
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
    // A permissive answer, so no active carrier: only the general and product rules decide.
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()], 'NL', [], widgetCollaborators());
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->once()->with([], null, 1)->andReturn(true);

    expect($checkoutSetup['checkout']->getActiveCarriers('NL'))->toBe([])
        ->and(widgetConfigOf($checkoutSetup['checkout'])['excludeParcelLockers'])->toBeTrue();
});

it('asks the fallback country of the store for a quote without a country', function () {
    $overrides = widgetCollaborators();

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getAllItems')->andReturn([]);
    $quote->shouldReceive('getStoreId')->andReturn(1);
    $quote->shouldReceive('getShippingAddress->getCountryId')->andReturn(null);

    $countries       = [];
    $carrierSettings = Mockery::mock(CheckoutCarrierSettings::class);
    $carrierSettings->shouldReceive('getCarrierSettings')->andReturnUsing(
        static function ($quote, $storeId, $packageType, string $country) use (&$countries): array {
            $countries[] = $country;

            return [];
        }
    );

    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()], 'BE', [], array_merge($overrides, [
        'quote'           => $quote,
        'carrierSettings' => $carrierSettings,
        'storedAccount'   => storedAccountOnTheDefaultProposition(['fallbackCountryForStore' => 'BE']),
    ]));
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->andReturn(false);

    $checkoutSetup['checkout']->getDeliveryOptions();

    expect($countries)->toBe(['BE']);
});

it('asks the parcel locker rule with the active carrier', function () {
    // Capabilities report PostNL and every toggle is on, so its forced age check can exclude parcel lockers.
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::fromApiResults([capabilityResult()])], 'NL', [], widgetCollaborators());
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->once()
        ->with([], 'postnl', 1)->andReturn(true);

    expect($checkoutSetup['checkout']->getActiveCarriers('NL'))->toBe(['postnl'])
        ->and(widgetConfigOf($checkoutSetup['checkout'])['excludeParcelLockers'])->toBeTrue();
});

it('excludes parcel lockers when a second active carrier excludes them', function () {
    // The widget takes one value for all carriers.
    $checkoutSetup = createCheckoutWith(
        ['' => CapabilitySet::fromApiResults([capabilityResult(), capabilityResult(['carrier' => 'DPD'])])],
        'NL',
        [],
        widgetCollaborators()
    );
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->with([], 'postnl', 1)->andReturn(false);
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->with([], 'dpd', 1)->andReturn(true);

    expect($checkoutSetup['checkout']->getActiveCarriers('NL'))->toBe(['postnl', 'dpd'])
        ->and(widgetConfigOf($checkoutSetup['checkout'])['excludeParcelLockers'])->toBeTrue();
});

it('offers only the carriers capabilities report for the country of the quote', function () {
    $overrides = widgetCollaborators();
    $quote     = Mockery::mock(Quote::class);
    $quote->shouldReceive('getAllItems')->andReturn([]);
    $quote->shouldReceive('getStoreId')->andReturn(1);
    $quote->shouldReceive('getShippingAddress->getCountryId')->andReturn('BE');

    $offered         = [];
    $carrierSettings = Mockery::mock(CheckoutCarrierSettings::class);
    $carrierSettings->shouldReceive('getCarrierSettings')->andReturnUsing(
        static function ($quote, $storeId, $packageType, $country, array $carrierNames) use (&$offered): array {
            $offered = $carrierNames;

            return [];
        }
    );

    // Every toggle is on, PostNL's too, but capabilities report only DPD for BE.
    $checkoutSetup = createCheckoutWith(
        ['' => CapabilitySet::fromApiResults([capabilityResult(['carrier' => 'DPD'])])],
        'BE',
        [],
        array_merge($overrides, ['quote' => $quote, 'carrierSettings' => $carrierSettings])
    );
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->andReturn(false);

    $checkoutSetup['checkout']->getDeliveryOptions();

    expect($offered)->toBe(['dpd']);
});

it('hands the widget the higher of the product and the configured drop-off delay', function (int $productDelay, int $configDelay, int $expected) {
    $overrides = widgetCollaborators();
    $overrides['config']->shouldReceive('getIntegerConfig')
        ->with(Config::XML_PATH_DROP_OFF_DELAY, '', null)->andReturn($configDelay);

    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()], 'NL', [], $overrides);
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn($productDelay);
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->andReturn(false);

    expect(widgetConfigOf($checkoutSetup['checkout'])['dropOffDelay'])->toBe($expected);
})->with([
    'a product needs longer' => [3, 1, 3],
    'the setting is longer'  => [0, 2, 2],
]);

it('never offers Monday delivery, also when a stored row switches it on', function () {
    // The permissive config answers yes to delivery/monday_active as well.
    $capabilities = [PackageType::PACKAGE_NAME => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])];
    $settings     = carrierSettingsFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME);

    expect($settings['allowMondayDelivery'])->toBeFalse()
        ->and($settings)->not->toHaveKey('priceMondayDelivery');
});

it('sends the widget a capabilities proxy URL that names the store, so the proxy uses its api key', function () {
    $store = Mockery::mock(StoreInterface::class);
    $store->shouldReceive('getCurrentCurrency->getCode')->andReturn('EUR');
    $store->shouldReceive('getUrl')
        ->with('', [
            '_direct'       => 'myparcel/proxy/core/shipments/capabilities',
            '_scope_to_url' => true,
            '_nosid'        => true,
        ])
        ->andReturn('https://shop.test/myparcel/proxy/core/shipments/capabilities?___store=ITA');
    $storeManager = Mockery::mock(StoreManagerInterface::class);
    $storeManager->shouldReceive('getStore')->andReturn($store);

    $checkoutSetup = createCheckoutWith(
        ['' => CapabilitySet::permissive()],
        'NL',
        [],
        ['storeManager' => $storeManager] + widgetCollaborators()
    );
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->andReturn(false)->byDefault();

    expect(widgetConfigOf($checkoutSetup['checkout'])['proxyCapabilities'])
        ->toBe('https://shop.test/myparcel/proxy/core/shipments/capabilities?___store=ITA');
});

it('leaves the decision to configuration when capabilities could not be reached', function () {
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()]);
    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue()
        ->and(candidateWasOffered($checkoutSetup['calls'], PackageType::DIGITAL_STAMP_NAME))->toBeTrue()
        ->and(candidateWasOffered($checkoutSetup['calls'], PackageType::PACKAGE_SMALL_NAME))->toBeTrue();
});

it('hands the resolver the weight range of each allowed package type, from the answer per package type', function () {
    $maxWeight = static fn(int $grams): array => [
        'physicalProperties' => ['weight' => ['min' => ['value' => 0, 'unit' => 'g'], 'max' => ['value' => $grams, 'unit' => 'g']]],
    ];

    $checkoutSetup = createCheckoutWith([
        ''                              => CapabilitySet::fromApiResults([
            capabilityResult(['packageTypes' => ['PACKAGE', 'MAILBOX', 'SMALL_PACKAGE']]),
        ]),
        PackageType::MAILBOX_NAME       => CapabilitySet::fromApiResults([
            capabilityResult(['packageTypes' => ['MAILBOX']] + $maxWeight(2000)),
        ]),
        PackageType::PACKAGE_SMALL_NAME => CapabilitySet::fromApiResults([
            capabilityResult(['packageTypes' => ['SMALL_PACKAGE']] + $maxWeight(1000)),
        ]),
    ]);

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    $bounds = array_map(
        static fn(WeightRange $range): array => [$range->getMinGrams(), $range->getMaxGrams()],
        $checkoutSetup['calls']->weightRanges
    );

    expect($bounds)->toBe([
        PackageType::DIGITAL_STAMP_NAME => [null, null],
        PackageType::MAILBOX_NAME       => [0, 2000],
        PackageType::PACKAGE_SMALL_NAME => [0, 1000],
    ]);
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

it('offers no mailbox when the filtered answer leaves it out', function () {
    // Seeding only the filtered request also proves the forced option is sent: the provider refuses
    // an unseeded request, and the agnostic one is not seeded.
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
    // Seeding only the filtered request also proves no narrowed call is made: a permissive answer
    // means the service is unreachable, and asking it again per package type would only fail again.
    $checkoutSetup = createCheckoutWith(['|age_check' => CapabilitySet::permissive()], 'NL', [ShipmentOption::AGE_CHECK]);

    $checkoutSetup['checkout']->checkPackageType('postnl', 'NL');

    expect(candidateWasOffered($checkoutSetup['calls'], PackageType::MAILBOX_NAME))->toBeTrue();
});

/** The real CheckoutCarrierSettings over the collaborators of checkoutCollaborators(), every price at $price. */
function realCarrierSettings(array $collaborators, float $price = 0.0): CheckoutCarrierSettings
{
    $tax = Mockery::mock(Tax::class);
    $tax->shouldReceive('shippingPrice')->andReturn($price)->byDefault();

    $deliveryCosts = Mockery::mock(DeliveryCosts::class);
    $deliveryCosts->shouldReceive('getOrderAmount')->andReturn(0.0)->byDefault();
    $deliveryCosts->shouldReceive('getBasePriceForClient')->andReturn(0.0)->byDefault();

    return new CheckoutCarrierSettings(
        $tax,
        $collaborators['config'],
        $deliveryCosts,
        $collaborators['packageTypeResolver'],
        $collaborators['cartRules'],
        $collaborators['capabilityLookup'],
        new DropOffSettings($collaborators['config'], $collaborators['cartRules'])
    );
}

/**
 * The real CheckoutCarrierSettings for one carrier, with only the answers each case is about.
 *
 * @param array{hidesDeliveryOptions?: bool, fitsMailboxWeight?: bool|callable, pickupActive?: bool, allowsPriorityDelivery?: bool} $answers what the cart rules,
 *        the resolver and the carrier's pickup/active setting answer; a callable fitsMailboxWeight gets the resolver's arguments
 * @return array<string,mixed>|null the carrier's settings for the widget, null when it is left out
 */
function carrierSettingsFor(
    string $carrierName,
    array  $capabilities,
    array  $forced = [],
    string $packageType = PackageType::MAILBOX_NAME,
    float  $price = 0.0,
    array  $answers = []
): ?array
{
    $collaborators = checkoutCollaborators($capabilities, 'NL', $forced);
    $cartRules     = $collaborators['cartRules'];

    $cartRules->shouldReceive('hidesDeliveryOptions')->andReturn($answers['hidesDeliveryOptions'] ?? false);
    $fitsMailboxWeight = $answers['fitsMailboxWeight'] ?? true;
    $collaborators['packageTypeResolver']->shouldReceive('fitsMailboxWeight')->andReturnUsing(
        is_callable($fitsMailboxWeight) ? $fitsMailboxWeight : static fn(): bool => $fitsMailboxWeight
    );
    // With or without a store id: the switches are read per store.
    $collaborators['config']->shouldReceive('getBoolConfig')->withArgs(static fn($path, string $key): bool => 'pickup/active' === $key)
                            ->andReturn($answers['pickupActive'] ?? true);

    $cartRules->shouldReceive('allowsPriorityDelivery')->andReturn($answers['allowsPriorityDelivery'] ?? false);

    return realCarrierSettings($collaborators, $price)->getCarrierSettings($collaborators['quote'], 1, $packageType, 'NL', [$carrierName])[$carrierName] ?? null;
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

    expect(carrierSettingsFor('postnl', $capabilities, [ShipmentOption::AGE_CHECK]))->toBeNull()
        ->and(carrierSettingsFor('dpd', $capabilities, [ShipmentOption::AGE_CHECK])['allowDeliveryOptions'])->toBeTrue();
});

/** An 18+ cart whose filtered package answer offers these delivery types. */
function ageCheckedDeliveryTypes(array $deliveryTypes): array
{
    $answer = CapabilitySet::fromApiResults([
        capabilityResult(['packageTypes' => ['PACKAGE'], 'deliveryTypes' => $deliveryTypes]),
    ]);

    return carrierSettingsFor('postnl', ['package|age_check' => $answer], [ShipmentOption::AGE_CHECK], PackageType::PACKAGE_NAME);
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

it('leaves the carrier out when a product in the cart forbids delivery options', function () {
    $capabilities = [PackageType::PACKAGE_NAME => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])];

    expect(carrierSettingsFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 0.0, ['hidesDeliveryOptions' => true]))
        ->toBeNull();
});

it('offers a mailbox cart only when it fits the capability mailbox range', function (bool $fits) {
    $capabilities = [PackageType::MAILBOX_NAME => CapabilitySet::fromApiResults([capabilityResult([
        'packageTypes'       => ['MAILBOX'],
        'physicalProperties' => ['weight' => ['min' => ['value' => 0, 'unit' => 'g'], 'max' => ['value' => 2000, 'unit' => 'g']]],
    ])])];
    $asked       = [];
    $fitsMailbox = static function (array $items, string $carrierName, WeightRange $range, ?int $storeId) use (&$asked, $fits): bool {
        $asked[$carrierName] = [$range->getMaxGrams(), $storeId];

        return $fits;
    };

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::MAILBOX_NAME, 0.0, ['fitsMailboxWeight' => $fitsMailbox]);

    expect(null !== $settings)->toBe($fits)
        ->and($asked['postnl'] ?? null)->toBe([2000, 1]);
})->with(['within the maximum' => [true], 'above the maximum' => [false]]);

it('offers priority delivery only when capabilities and the cart both allow it', function (bool $capable, bool $cartAllows) {
    $options      = $capable ? ['priorityDelivery' => []] : [];
    $capabilities = [PackageType::MAILBOX_NAME => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX'], 'options' => $options])])];

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::MAILBOX_NAME, 0.0, ['allowsPriorityDelivery' => $cartAllows]);

    expect($settings['allowPriorityDelivery'])->toBe($capable && $cartAllows);
})->with([
    'both allow'          => [true, true],
    'capabilities refuse' => [false, true],
    'the cart refuses'    => [true, false],
]);

it('offers no pickup locations when the carrier switched pickup off', function () {
    $capabilities = [PackageType::PACKAGE_NAME => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['PACKAGE']])])];

    $settings = carrierSettingsFor('postnl', $capabilities, [], PackageType::PACKAGE_NAME, 0.0, ['pickupActive' => false]);

    expect($settings['allowPickupLocations'])->toBeFalse();
});

/** The widget config that getDeliveryOptions() gives when only the given carriers have delivery or pickup on. */
function widgetConfigWithActiveCarriers(array $activeCarriers): array
{
    $collaborators = checkoutCollaborators(['' => CapabilitySet::permissive()]);

    $config = $collaborators['config'];
    $config->shouldReceive('getBoolConfig')->andReturn(false);
    $config->shouldReceive('getGeneralConfig')->andReturn(null);
    $config->shouldReceive('getVersion')->andReturn('1.0.0');

    $address = Mockery::mock();
    $address->shouldReceive('getCountryId')->andReturn('NL');
    $collaborators['quote']->shouldReceive('getShippingAddress')->andReturn($address);

    $cartRules = $collaborators['cartRules'];
    $cartRules->shouldReceive('excludesParcelLockers')->andReturn(false);
    $cartRules->shouldReceive('getDropOffDelay')->andReturn(0);

    $currency = Mockery::mock();
    $currency->shouldReceive('getCode')->andReturn('EUR');
    $store = Mockery::mock();
    $store->shouldReceive('getCurrentCurrency')->andReturn($currency);
    $store->shouldReceive('getUrl')->andReturn('https://shop.test/');
    $storeManager = Mockery::mock(StoreManagerInterface::class);
    $storeManager->shouldReceive('getStore')->andReturn($store);

    $carrierSettings = Mockery::mock(CheckoutCarrierSettings::class);
    $carrierSettings->shouldReceive('getCarrierSettings')->andReturnUsing(
        static fn (Quote $quote, int $storeId, string $packageType, string $country, array $carrierNames): array => array_fill_keys($carrierNames, ['allowDeliveryOptions' => true])
    );

    $session = Mockery::mock(Session::class);
    $session->shouldReceive('getQuote')->andReturn($collaborators['quote']);

    $checkout = new Checkout(
        $config,
        $carrierSettings,
        $collaborators['packageTypeResolver'],
        $cartRules,
        $storeManager,
        $collaborators['capabilityLookup'],
        Mockery::mock(ActiveCarriers::class, ['forCountry' => $activeCarriers]),
        storedAccountOnTheDefaultProposition(),
        new DropOffSettings($config, $cartRules),
        $session
    );

    return $checkout->getDeliveryOptions()['root']['data']['config'];
}

it('leaves carrierSettings out of the widget config when no carrier is active, as the widget rejects an empty one', function () {
    expect(widgetConfigWithActiveCarriers([]))->not->toHaveKey('carrierSettings')
        ->and(widgetConfigWithActiveCarriers(['postnl']))->toHaveKey('carrierSettings.postnl');
});

it('ships a cart abroad as a mailbox only when the capabilities of that country offer one', function (array $packageTypes, string $expected) {
    $case = [
        'items'      => [['qty' => 1.0, 'weight' => 100.0, 'attributes' => ['fit_in_mailbox' => '1']]],
        'carrier'    => 'postnl',
        'groups'     => ['mailbox' => ['active' => '1', 'international_active' => '1', 'weight' => '2000']],
        'weightType' => WeightType::GRAM,
    ];
    $map      = packageTypeConfigMap($case);
    $resolver = createPackageTypeResolver(
        configAnswering(static fn(string $path) => $map[$path] ?? null),
        packageTypeProductRows($case['items'])
    );

    $quote = Mockery::mock(Quote::class);
    $quote->shouldReceive('getAllItems')->andReturn(packageTypeQuoteItems($case['items']));
    $quote->shouldReceive('getStoreId')->andReturn(1);

    $checkout = createCheckoutWith(
        ['' => CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => $packageTypes])])],
        'BE',
        [],
        ['packageTypeResolver' => $resolver, 'quote' => $quote]
    )['checkout'];

    expect($checkout->checkPackageType('postnl', 'BE'))->toBe($expected);
})->with([
    'capabilities offer a mailbox' => [['PACKAGE', 'MAILBOX'], PackageType::MAILBOX_NAME],
    'capabilities offer no mailbox' => [['PACKAGE'], PackageType::PACKAGE_NAME],
]);

it('tells the widget to show surcharges only in the surcharge price view', function (bool $surchargeView) {
    $overrides = widgetCollaborators();
    $overrides['config']->shouldReceive('isPriceShownAsSurcharge')->andReturn($surchargeView);

    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()], 'NL', [], $overrides);
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0);
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->andReturn(false);

    expect(widgetConfigOf($checkoutSetup['checkout'])['showPriceSurcharge'])->toBe($surchargeView);
})->with([
    'surcharge view' => [true],
    'total view'     => [false],
]);

it('gives the widget the proposition of the store its account, or the default one', function (?int $id, string $name) {
    $storedAccount = Mockery::mock(StoredAccount::class)->makePartial();
    $storedAccount->shouldReceive('propositionForStore')->with(1)->andReturn(Proposition::forId($id));

    $checkoutSetup = createCheckoutWith(
        ['' => CapabilitySet::permissive()],
        'NL',
        [],
        widgetCollaborators() + ['storedAccount' => $storedAccount]
    );
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->andReturn(false);

    expect(widgetConfigOf($checkoutSetup['checkout'])['platform'])->toBe($name);
})->with([
    'listed'   => [3, 'belgie'],
    'unlisted' => [99, 'myparcel'],
]);

it('offers the widget the carrierSettings and package type that a checkout choice is checked against', function () {
    // The settings echo their input, so a widget config built from other input than the offer differs.
    $carrierSettings = Mockery::mock(CheckoutCarrierSettings::class);
    $carrierSettings->shouldReceive('getCarrierSettings')->andReturnUsing(
        static fn ($quote, int $storeId, string $packageType, string $country): array => [
            'postnl' => ['quote' => spl_object_id($quote), 'store' => $storeId, 'packageType' => $packageType, 'country' => $country],
        ]
    );

    $collaborators = array_merge(widgetCollaborators(), ['carrierSettings' => $carrierSettings]);
    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()], 'NL', [], $collaborators);
    $checkoutSetup['cartRules']->shouldReceive('getDropOffDelay')->andReturn(0)->byDefault();
    $checkoutSetup['cartRules']->shouldReceive('excludesParcelLockers')->andReturn(false);

    $widget = widgetConfigOf($checkoutSetup['checkout']);
    $offer  = $checkoutSetup['checkout']->getWidgetOffer('NL');

    expect($offer['carrierSettings'])->toBe([
        'postnl' => ['quote' => spl_object_id($collaborators['quote']), 'store' => 1, 'packageType' => PackageType::PACKAGE_NAME, 'country' => 'NL'],
    ])
        ->and($offer['packageType'])->toBe(PackageType::PACKAGE_NAME)
        ->and($offer['country'])->toBe('NL')
        ->and($widget['carrierSettings'])->toBe($offer['carrierSettings'])
        ->and($widget['packageType'])->toBe($offer['packageType']);
});

it('says whether capabilities could be read for the offer', function (CapabilitySet $capabilities, bool $permissive) {
    $checkout = createCheckoutWith(['' => $capabilities], 'NL', [], widgetCollaborators())['checkout'];

    expect($checkout->getWidgetOffer('NL')['permissive'])->toBe($permissive);
})->with([
    'unreadable' => [CapabilitySet::permissive(), true],
    'read'       => [CapabilitySet::fromApiResults([capabilityResult()]), false],
]);

it('reads the quote it is given instead of the session quote', function () {
    $given = Mockery::mock(Quote::class);
    $given->shouldReceive('getAllItems')->andReturn([]);
    $given->shouldReceive('getStoreId')->andReturn(2);
    $given->shouldReceive('getShippingAddress->getCountryId')->andReturn('BE');

    $quotes          = [];
    $carrierSettings = Mockery::mock(CheckoutCarrierSettings::class);
    $carrierSettings->shouldReceive('getCarrierSettings')->andReturnUsing(
        static function ($quote, int $storeId) use (&$quotes): array {
            $quotes[] = [$quote, $storeId];

            return [];
        }
    );

    $session = Mockery::mock(Session::class);
    $session->shouldNotReceive('getQuote');

    $checkoutSetup = createCheckoutWith(['' => CapabilitySet::permissive()], 'BE', [], array_merge(widgetCollaborators(), [
        'carrierSettings' => $carrierSettings,
        'session'         => $session,
    ]));

    $offer = $checkoutSetup['checkout']->forQuote($given)->getWidgetOffer();

    expect($offer['country'])->toBe('BE')->and($quotes)->toBe([[$given, 2]]);
});

it('does not give a quote of another store the active carriers it found for the first quote', function () {
    $other = Mockery::mock(Quote::class);
    $other->shouldReceive('getStoreId')->andReturn(2);

    $stores         = [];
    $activeCarriers = Mockery::mock(ActiveCarriers::class);
    $activeCarriers->shouldReceive('forCountry')->andReturnUsing(static function (int $storeId) use (&$stores): array {
        $stores[] = $storeId;

        return [];
    });

    $checkout = createCheckoutWith(['' => CapabilitySet::permissive()], 'NL', [], array_merge(widgetCollaborators(), [
        'activeCarriers' => $activeCarriers,
    ]))['checkout'];

    $checkout->getActiveCarriers('NL');
    $checkout->forQuote($other)->getActiveCarriers('NL');

    expect($stores)->toBe([1, 2]);
});

/**
 * Answer the questions hasCarrierToOffer() asks with one set: the one without a package type, and one
 * per package type.
 *
 * @return array<string, CapabilitySet>
 */
function answeringEveryRequest(CapabilitySet $capabilities): array
{
    return array_fill_keys(['', PackageType::PACKAGE_NAME, PackageType::MAILBOX_NAME], $capabilities);
}

it('offers a carrier when one can take the cart', function () {
    $capabilities = CapabilitySet::fromApiResults([capabilityResult()]);

    expect(createCheckoutWith(answeringEveryRequest($capabilities))['checkout']->hasCarrierToOffer('NL'))->toBeTrue();
});

it('offers no carrier when capabilities answered permissively', function () {
    // A permissive set names no carrier, and capabilities decide which carriers the checkout offers.
    $checkoutSetup = createCheckoutWith(answeringEveryRequest(CapabilitySet::permissive()));

    expect($checkoutSetup['checkout']->hasCarrierToOffer('NL'))->toBeFalse();
});

it('offers no carrier when a product in the cart hides the delivery options', function () {
    $checkoutSetup = createCheckoutWith(answeringEveryRequest(CapabilitySet::fromApiResults([capabilityResult()])));
    $checkoutSetup['cartRules']->shouldReceive('hidesDeliveryOptions')->andReturn(true);

    expect($checkoutSetup['checkout']->hasCarrierToOffer('NL'))->toBeFalse();
});

it('offers no carrier whose capabilities lack the package type of the cart', function () {
    $capabilities = CapabilitySet::fromApiResults([capabilityResult(['packageTypes' => ['MAILBOX']])]);

    expect(createCheckoutWith(answeringEveryRequest($capabilities))['checkout']->hasCarrierToOffer('NL'))->toBeFalse();
});

it('offers no carrier for a mailbox cart above every mailbox maximum', function () {
    $checkoutSetup = createCheckoutWith(answeringEveryRequest(CapabilitySet::fromApiResults([capabilityResult()])));
    $checkoutSetup['packageTypeResolver']->shouldReceive('resolve')->andReturn(PackageType::MAILBOX_NAME);
    $checkoutSetup['packageTypeResolver']->shouldReceive('fitsMailboxWeight')->andReturn(false);

    expect($checkoutSetup['checkout']->hasCarrierToOffer('NL'))->toBeFalse();
});

it('answers for the quote it was given, and leaves the shared instance alone', function () {
    $checkoutSetup = createCheckoutWith(answeringEveryRequest(CapabilitySet::fromApiResults([capabilityResult()])));
    $hiding        = quoteItemFor(7);
    $otherQuote    = Mockery::mock(Quote::class);
    $otherQuote->shouldReceive('getAllItems')->andReturn([$hiding]);
    $otherQuote->shouldReceive('getStoreId')->andReturn(1);
    $checkoutSetup['cartRules']->shouldReceive('hidesDeliveryOptions')->with([$hiding])->andReturn(true);

    expect($checkoutSetup['checkout']->forQuote($otherQuote)->hasCarrierToOffer('NL'))->toBeFalse()
        ->and($checkoutSetup['checkout']->hasCarrierToOffer('NL'))->toBeTrue();
});

/** The real carrier settings with only these carrier switches on, each at the store that has it. */
function carrierOfferedWith(CapabilitySet $capabilities, array $switchesOnByStore, int $storeId = 1): bool
{
    $collaborators = checkoutCollaborators(answeringEveryRequest($capabilities));
    $collaborators['cartRules']->shouldReceive('hidesDeliveryOptions')->andReturn(false);
    $collaborators['config']->shouldReceive('getBoolConfig')->andReturnUsing(
        static fn($path, string $key, $scopeId = null): bool => in_array($key, $switchesOnByStore[$scopeId] ?? [], true)
    );

    return realCarrierSettings($collaborators)->isCarrierOffered($collaborators['quote'], $storeId, 'postnl', PackageType::PACKAGE_NAME, 'NL');
}

it('reads the carrier switches of the quote store, not of the current store', function () {
    $capabilities = CapabilitySet::fromApiResults([capabilityResult()]);

    expect(carrierOfferedWith($capabilities, [2 => [Config::CARRIER_DELIVERY_ACTIVE]], 2))->toBeTrue()
        ->and(carrierOfferedWith($capabilities, [1 => [Config::CARRIER_DELIVERY_ACTIVE]], 2))->toBeFalse();
});

it('offers a carrier with only pickup on only when capabilities have pickup', function (array $deliveryTypes, bool $offered) {
    $capabilities = CapabilitySet::fromApiResults([capabilityResult(['deliveryTypes' => $deliveryTypes])]);

    expect(carrierOfferedWith($capabilities, [1 => [Config::CARRIER_PICKUP_ACTIVE]]))->toBe($offered);
})->with([
    'pickup in capabilities'    => [['STANDARD_DELIVERY', 'PICKUP_DELIVERY'], true],
    'no pickup in capabilities' => [['STANDARD_DELIVERY'], false],
]);
