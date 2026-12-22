<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\ShipmentOptions\ShipmentOptionsForm;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;

/*
 * hasUnverifiedCapabilities() drives the admin notice that the options on screen are the form's
 * own rather than the account's. A partial fallback is the case that matters.
 *
 * capabilityResult() lives in Tests/Helpers/CapabilitiesFixtures.php,
 * createShipmentOptionsFormWith() in Tests/Helpers/ShipmentOptionsFormMocks.php.
 */

/**
 * getFormCarriers() is the real path: the template resolves the whole form through it, then reads
 * the flag, so the flag is only meaningful after it has run. createShipmentOptionsFormWith() mocks
 * DefaultOptions and Weight, so a permissive fixture builds the insurance field and the stamp weights.
 */
function resolveFormWith(array $byPackageType): ShipmentOptionsForm
{
    $block = createShipmentOptionsFormWith($byPackageType);
    $block->getFormCarriers();

    return $block;
}

function createPlainResult(array $packageTypes, array $options): array
{
    return capabilityResult([
        'packageTypes' => $packageTypes,
        'options'      => $options,
        'collo'        => ['max' => 1],
    ]);
}

it('reports nothing unverified when every answer came from the account', function () {
    $answered = CapabilitySet::fromApiResults([
        createPlainResult(['PACKAGE', 'MAILBOX'], ['requiresSignature' => []]),
    ]);

    $block = resolveFormWith([
        ''                        => $answered,
        PackageType::PACKAGE_NAME => $answered,
        PackageType::MAILBOX_NAME => $answered,
    ]);

    expect($block->hasUnverifiedCapabilities())->toBeFalse();
});

it('reports unverified when only some package types answered', function () {
    $answered = CapabilitySet::fromApiResults([
        createPlainResult(['PACKAGE', 'MAILBOX'], ['requiresSignature' => []]),
    ]);

    $block = resolveFormWith([
        ''                        => $answered,
        PackageType::PACKAGE_NAME => $answered,
        PackageType::MAILBOX_NAME => CapabilitySet::permissive(),
    ]);

    $form    = $block->getFormCarriers();
    $byName  = array_column($form[0]['packageTypes'], 'options', 'name');

    expect($block->hasUnverifiedCapabilities())->toBeTrue()
        // and the fallback is visible in the data, not only in the flag: the mailbox offers
        // everything while the package offers the one option the account reported.
        ->and($byName[PackageType::PACKAGE_NAME])->toBe([ShipmentOption::SIGNATURE])
        ->and(count($byName[PackageType::MAILBOX_NAME]))->toBeGreaterThan(1);
});

it('reports unverified when the whole lookup fell back', function () {
    $block = resolveFormWith(array_fill_keys(
        array_merge([''], array_keys(PackageType::NAMES_IDS_MAP)),
        CapabilitySet::permissive()
    ));

    expect($block->hasUnverifiedCapabilities())->toBeTrue();
});
