<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;

it('starts empty', function () {
    expect(PackageTypeCandidates::createEmpty()->has(PackageType::MAILBOX_NAME))->toBeFalse();
});

it('does not mutate the instance it was asked to extend', function () {
    $empty = PackageTypeCandidates::createEmpty();
    $empty->extendWith(PackageType::MAILBOX_NAME);

    expect($empty->has(PackageType::MAILBOX_NAME))->toBeFalse();
});

it('keeps the names it was given', function () {
    $candidates = PackageTypeCandidates::createEmpty()
        ->extendWith(PackageType::DIGITAL_STAMP_NAME)
        ->extendWith(PackageType::MAILBOX_NAME);

    expect($candidates->has(PackageType::DIGITAL_STAMP_NAME))->toBeTrue()
        ->and($candidates->has(PackageType::MAILBOX_NAME))->toBeTrue()
        ->and($candidates->has(PackageType::PACKAGE_SMALL_NAME))->toBeFalse();
});

it('refuses package, which is the fallback rather than a candidate', function () {
    PackageTypeCandidates::createEmpty()->extendWith(PackageType::PACKAGE_NAME);
})->throws(InvalidArgumentException::class, 'package is the fallback');
