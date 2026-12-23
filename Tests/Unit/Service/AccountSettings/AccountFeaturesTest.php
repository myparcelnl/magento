<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\AccountSettings\AccountFeatures;
use MyParcelNL\Sdk\Client\Generated\IamApi\Model\Feature;
use MyParcelNL\Sdk\Client\Generated\IamApi\Model\Principal;

it('reads the feature values of a whoami answer', function (array $features) {
    expect(AccountFeatures::featuresOf(new Principal(['features' => $features])))->toBe($features);
})->with([
    'order v1'    => [[Feature::LEGACY_ORDER_MANAGEMENT, Feature::ORDER_MANAGEMENT]],
    'no features' => [[]],
]);

it('throws for a whoami answer without a feature list, so it does not read as no order v1', function () {
    AccountFeatures::featuresOf(new Principal(['features' => null]));
})->throws(UnexpectedValueException::class);
