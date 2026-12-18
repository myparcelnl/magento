<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\OptionSource;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Model\Source\DefaultOptions;

/**
 * A resolver for a PostNL NL package, with requires and excludes from $capabilityOptions.
 *
 * @param array<string,int> $sources         option => OptionSource tier, for what DefaultOptions switches on
 * @param array|null        $capabilityOptions null for a lookup that fails, which falls open
 */
function dependencyResolver(
    ?array $capabilityOptions,
    array  $posted = [],
    array  $sources = [],
    int    $requiredInsurance = 0,
    string $countryId = 'NL'
) {
    $repository = null;

    if (null !== $capabilityOptions) {
        $repository = makeCapabilitiesProvider([
            new GuzzleResponse(200, [], capabilitiesBody([
                capabilityResult(['packageTypes' => ['PACKAGE'], 'options' => $capabilityOptions]),
            ])),
        ])['provider'];
    }

    $defaultOptions = Mockery::mock(DefaultOptions::class);
    $defaultOptions->shouldReceive('hasOptionSet')->andReturnUsing(static fn(string $option): bool => isset($sources[$option]));
    $defaultOptions->shouldReceive('getSourceOf')->andReturnUsing(static fn(string $option): ?int => $sources[$option] ?? null);
    $defaultOptions->shouldReceive('getDefaultInsurance')->andReturn(0);
    $defaultOptions->shouldReceive('getRequiredInsurance')->andReturn($requiredInsurance);

    return createShipmentOptions(
        $countryId,
        Carrier::POSTNL,
        $posted,
        false,
        ['deliveryType' => DeliveryType::STANDARD_NAME, 'packageType' => PackageType::PACKAGE_NAME],
        $repository,
        $defaultOptions
    );
}

/** Collects every notice, so a test can assert on the one it cares about. */
function captureNotices(): ArrayObject
{
    $notices = new ArrayObject();

    mockLoggerFacade()->shouldReceive('notice')->andReturnUsing(static function (string $message) use ($notices): void {
        $notices->append($message);
    });

    return $notices;
}

it('adds the companions an option requires, and says so', function () {
    $notices = captureNotices();

    $resolved = dependencyResolver(acceptanceOptionsFor('POSTNL'), [], [ShipmentOption::AGE_CHECK => OptionSource::CONFIGURATION])
        ->resolve()->toArray();

    expect($resolved[ShipmentOption::SIGNATURE])->toBeTrue()
        ->and($resolved[ShipmentOption::ONLY_RECIPIENT])->toBeTrue()
        ->and($notices->getArrayCopy())->toContain(
            'Shipment option signature added to order 100000001, because age_check requires it.'
        );
});

it('follows requires one level only, so receipt code keeps the options it excludes off', function () {
    captureNotices();

    $resolved = dependencyResolver(acceptanceOptionsFor('POSTNL'), [], [ShipmentOption::RECEIPT_CODE => OptionSource::CONFIGURATION], 250)
        ->resolve()->toArray();

    expect($resolved[ShipmentOption::RECEIPT_CODE])->toBeTrue()
        ->and($resolved[ShipmentOption::INSURANCE])->toBe(250)
        ->and($resolved[ShipmentOption::SIGNATURE])->toBeFalse()
        ->and($resolved[ShipmentOption::ONLY_RECIPIENT])->toBeFalse();
});

it('adds the companion of a companion only when an option on requires it itself', function () {
    captureNotices();

    // Age check requires signature, and signature requires only recipient: a chain, without excludes.
    $resolved = dependencyResolver([
        'requiresAgeVerification' => ['requires' => ['requiresSignature'], 'excludes' => []],
        'requiresSignature'       => ['requires' => ['recipientOnlyDelivery'], 'excludes' => []],
        'recipientOnlyDelivery'   => ['requires' => [], 'excludes' => []],
    ], [], [ShipmentOption::AGE_CHECK => OptionSource::CONFIGURATION])->resolve()->toArray();

    expect($resolved[ShipmentOption::SIGNATURE])->toBeTrue()
        ->and($resolved[ShipmentOption::ONLY_RECIPIENT])->toBeFalse();
});

it('adds no companion that a companion added just before excludes', function () {
    captureNotices();

    // Age check requires signature and only recipient, and the two exclude each other here.
    $resolved = dependencyResolver([
        'requiresAgeVerification' => ['requires' => ['requiresSignature', 'recipientOnlyDelivery'], 'excludes' => []],
        'requiresSignature'       => ['requires' => [], 'excludes' => ['recipientOnlyDelivery']],
        'recipientOnlyDelivery'   => ['requires' => [], 'excludes' => []],
    ], [], [ShipmentOption::AGE_CHECK => OptionSource::CONFIGURATION])->resolve()->toArray();

    expect($resolved[ShipmentOption::SIGNATURE])->toBeTrue()
        ->and($resolved[ShipmentOption::ONLY_RECIPIENT])->toBeFalse();
});

it('adds no companion that a shipment cannot take', function () {
    captureNotices();

    // Cash on delivery is an amount the export cannot fill, so it is no companion.
    $resolved = dependencyResolver([
        'requiresAgeVerification' => ['requires' => ['requiresCashOnDelivery', 'requiresSignature'], 'excludes' => []],
        'requiresSignature'       => ['requires' => [], 'excludes' => []],
    ], [], [ShipmentOption::AGE_CHECK => OptionSource::CONFIGURATION])->resolve()->toArray();

    expect($resolved[ShipmentOption::SIGNATURE])->toBeTrue()
        ->and($resolved)->not->toHaveKey('cash_on_delivery');
});

it('adds no companion that an option already on excludes', function () {
    captureNotices();

    // Posted insurance requires signature and only recipient, but configured receipt code excludes
    // both: a valid PostNL shipment.
    $resolved = dependencyResolver(
        acceptanceOptionsFor('POSTNL'),
        [ShipmentOption::INSURANCE => 100],
        [ShipmentOption::RECEIPT_CODE => OptionSource::CONFIGURATION]
    )->resolve()->toArray();

    expect($resolved[ShipmentOption::INSURANCE])->toBe(100)
        ->and($resolved[ShipmentOption::SIGNATURE])->toBeFalse()
        ->and($resolved[ShipmentOption::ONLY_RECIPIENT])->toBeFalse();
});

it('settles a mutual exclusion by where each value came from', function (int $ageCheck, int $receiptCode, string $loser) {
    $notices = captureNotices();

    $resolved = dependencyResolver(acceptanceOptionsFor('POSTNL'), [], [
        ShipmentOption::AGE_CHECK    => $ageCheck,
        ShipmentOption::RECEIPT_CODE => $receiptCode,
    ], 250)->resolve()->toArray();

    $winner = ShipmentOption::AGE_CHECK === $loser ? ShipmentOption::RECEIPT_CODE : ShipmentOption::AGE_CHECK;

    expect($resolved[$loser])->toBeFalse()
        ->and($resolved[$winner])->toBeTrue()
        ->and($notices->getArrayCopy())->toContain(sprintf(
            'Shipment option %s left off order 100000001: it excludes %s, which came from a stronger source.',
            $loser,
            $winner
        ));
})->with([
    '18+ product beats a configured receipt code'  => [OptionSource::PRODUCT, OptionSource::CONFIGURATION, ShipmentOption::RECEIPT_CODE],
    'customer choice beats a configured age check' => [OptionSource::CONFIGURATION, OptionSource::CHECKOUT, ShipmentOption::AGE_CHECK],
    '18+ product beats a customer choice'          => [OptionSource::PRODUCT, OptionSource::CHECKOUT, ShipmentOption::RECEIPT_CODE],
]);

it('ranks an option posted for this shipment below a product and above a customer choice', function (array $posted, array $sources, string $loser) {
    captureNotices();

    $resolved = dependencyResolver(acceptanceOptionsFor('POSTNL'), $posted, $sources, 250)->resolve()->toArray();
    $winner   = ShipmentOption::AGE_CHECK === $loser ? ShipmentOption::RECEIPT_CODE : ShipmentOption::AGE_CHECK;

    expect($resolved[$loser])->toBeFalse()
        ->and($resolved[$winner])->toBeTrue();
})->with([
    '18+ product beats a posted receipt code' => [[ShipmentOption::RECEIPT_CODE => '1'], [ShipmentOption::AGE_CHECK => OptionSource::PRODUCT], ShipmentOption::RECEIPT_CODE],
    'posted age check beats a customer choice' => [[ShipmentOption::AGE_CHECK => '1'], [ShipmentOption::RECEIPT_CODE => OptionSource::CHECKOUT], ShipmentOption::RECEIPT_CODE],
    'posted 18+ product beats a posted configured receipt code' => [
        [ShipmentOption::AGE_CHECK => '1', ShipmentOption::RECEIPT_CODE => '1'],
        [ShipmentOption::AGE_CHECK => OptionSource::PRODUCT, ShipmentOption::RECEIPT_CODE => OptionSource::CONFIGURATION],
        ShipmentOption::RECEIPT_CODE,
    ],
]);

it('switches off an excluded insurance as an amount of 0, and says so', function () {
    $notices = captureNotices();

    $resolved = dependencyResolver(
        acceptanceOptionsFor('POSTNL', ['hideSender' => ['requires' => [], 'excludes' => ['insurance']]]),
        [ShipmentOption::INSURANCE => 100],
        [ShipmentOption::HIDE_SENDER => OptionSource::PRODUCT]
    )->resolve()->toArray();

    expect($resolved[ShipmentOption::INSURANCE])->toBe(0)
        ->and($resolved[ShipmentOption::HIDE_SENDER])->toBeTrue()
        ->and($notices->getArrayCopy())->toContain(
            'Shipment option insurance left off order 100000001: it excludes hide_sender, which came from a stronger source.'
        );
});

it('lets a posted option beat a configured one it excludes', function () {
    captureNotices();

    $resolved = dependencyResolver(
        acceptanceOptionsFor('POSTNL'),
        [ShipmentOption::RECEIPT_CODE => '1'],
        [ShipmentOption::AGE_CHECK => OptionSource::CONFIGURATION],
        250
    )->resolve()->toArray();

    expect($resolved[ShipmentOption::AGE_CHECK])->toBeFalse()
        ->and($resolved[ShipmentOption::RECEIPT_CODE])->toBeTrue();
});

it('settles exclusions before requires, so a dropped option adds no companion', function () {
    captureNotices();

    $resolved = dependencyResolver(acceptanceOptionsFor('POSTNL'), [], [
        ShipmentOption::AGE_CHECK    => OptionSource::PRODUCT,
        ShipmentOption::RECEIPT_CODE => OptionSource::CONFIGURATION,
    ], 250)->resolve()->toArray();

    expect($resolved[ShipmentOption::RECEIPT_CODE])->toBeFalse()
        ->and($resolved[ShipmentOption::INSURANCE])->toBe(0)
        ->and($resolved[ShipmentOption::SIGNATURE])->toBeTrue();
});

it('keeps both options of an equal tier and leaves the refusal to the API', function () {
    captureNotices();

    $resolved = dependencyResolver(
        acceptanceOptionsFor('POSTNL'),
        [ShipmentOption::AGE_CHECK => '1', ShipmentOption::RECEIPT_CODE => '1'],
        [],
        250
    )->resolve()->toArray();

    expect($resolved[ShipmentOption::AGE_CHECK])->toBeTrue()
        ->and($resolved[ShipmentOption::RECEIPT_CODE])->toBeTrue();
});

it('changes nothing when the capabilities cannot be read', function () {
    captureNotices();

    $resolved = dependencyResolver(null, [ShipmentOption::AGE_CHECK => '1', ShipmentOption::RECEIPT_CODE => '1'])
        ->resolve()->toArray();

    expect($resolved[ShipmentOption::AGE_CHECK])->toBeTrue()
        ->and($resolved[ShipmentOption::RECEIPT_CODE])->toBeTrue()
        ->and($resolved[ShipmentOption::SIGNATURE])->toBeFalse();
});

it('lets capabilities decide signature with only recipient on a BE shipment', function (array $overrides, bool $signature) {
    captureNotices();

    $resolved = dependencyResolver(
        acceptanceOptionsFor('POSTNL', $overrides),
        [],
        [ShipmentOption::SIGNATURE => OptionSource::CONFIGURATION, ShipmentOption::ONLY_RECIPIENT => OptionSource::CHECKOUT],
        0,
        'BE'
    )->resolve()->toArray();

    expect($resolved[ShipmentOption::ONLY_RECIPIENT])->toBeTrue()
        ->and($resolved[ShipmentOption::SIGNATURE])->toBe($signature);
})->with([
    'capabilities exclude it' => [['requiresSignature' => ['requires' => [], 'excludes' => ['recipientOnlyDelivery']]], false],
    'capabilities allow both' => [[], true],
]);

it('insures a required companion at the contract minimum when nothing is configured', function () {
    captureNotices();

    $graph = acceptanceOptionsFor('POSTNL', ['insurance' => ['min' => ['amount' => 10000]]]);

    $resolved = dependencyResolver($graph, [], [ShipmentOption::RECEIPT_CODE => OptionSource::CONFIGURATION])
        ->resolve()->toArray();

    expect($resolved[ShipmentOption::INSURANCE])->toBe(100);
});

it('leaves insurance off when no amount can be found, and says so', function () {
    $notices = captureNotices();

    $resolved = dependencyResolver(acceptanceOptionsFor('POSTNL'), [], [ShipmentOption::RECEIPT_CODE => OptionSource::CONFIGURATION])
        ->resolve()->toArray();

    expect($resolved[ShipmentOption::INSURANCE])->toBe(0)
        ->and($notices->getArrayCopy())->toContain(
            'Order 100000001: receipt_code requires insurance, but no insurance amount is configured and the contract sets no minimum.'
        );
});

it('keeps tracking unless no tracking is chosen', function (array $posted, bool $noTracking) {
    captureNotices();

    $resolved = dependencyResolver(
        acceptanceOptionsFor('POSTNL', ['noTracking' => ['requires' => [], 'excludes' => []]]),
        $posted
    )->resolve();

    expect($resolved->getDiscovered())->toBe(['no_tracking' => $noTracking]);
})->with([
    'offered, nothing chosen' => [[], false],
    'posted as on'            => [['no_tracking' => '1'], true],
]);

it('resolves an option only capabilities offer, so it reaches the export', function () {
    captureNotices();

    $resolved = dependencyResolver(
        acceptanceOptionsFor('POSTNL', ['noTracking' => ['requires' => [], 'excludes' => []]]),
        [],
        ['no_tracking' => OptionSource::CONFIGURATION]
    )->resolve();

    expect($resolved->getDiscovered())->toBe(['no_tracking' => true]);
});
