<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Rest\Transformer\CarrierTransformer;
use MyParcelNL\Magento\Model\Shipment\Carrier;
use MyParcelNL\Sdk\Client\Generated\OrderApi\Model\Carrier as OrderApiCarrier;
use MyParcelNL\Sdk\Services\Mapping\ApiMapperService;

it('returns null for null input', function () {
    expect((new CarrierTransformer())->transform(null))->toBeNull();
});

it('returns an Order API enum value unchanged', function () {
    expect((new CarrierTransformer())->transform(OrderApiCarrier::POSTNL))
        ->toBe(OrderApiCarrier::POSTNL);
});

it('converts lowercase input to the matching Order API enum via snake_case', function () {
    expect((new CarrierTransformer())->transform('postnl'))->toBe(OrderApiCarrier::POSTNL);
    expect((new CarrierTransformer())->transform('cheap_cargo'))->toBe(OrderApiCarrier::CHEAP_CARGO);
});

it('maps legacy Magento carrier names to the Order API enum', function () {
    $t = new CarrierTransformer();

    expect($t->transform('bol.com'))->toBe(OrderApiCarrier::BOL);
    expect($t->transform('bol_com'))->toBe(OrderApiCarrier::BOL);
    expect($t->transform('dhlforyou'))->toBe(OrderApiCarrier::DHL_FOR_YOU);
    expect($t->transform('dhlparcelconnect'))->toBe(OrderApiCarrier::DHL_PARCEL_CONNECT);
    expect($t->transform('dhleuroplus'))->toBe(OrderApiCarrier::DHL_EUROPLUS);
    expect($t->transform('ups'))->toBe(OrderApiCarrier::UPS_STANDARD);
});

it('converts a stored carrier name to the Order API enum', function (string $stored, string $expected) {
    expect((new CarrierTransformer())->transform($stored))->toBe($expected);
})->with([
    'ups standard'      => ['upsstandard', OrderApiCarrier::UPS_STANDARD],
    'ups express saver' => ['upsexpresssaver', OrderApiCarrier::UPS_EXPRESS_SAVER],
    'poste italiane'    => ['posteitaliane', OrderApiCarrier::POSTE_ITALIANE],
    'cheap cargo'       => ['cheapcargo', OrderApiCarrier::CHEAP_CARGO],
]);

it('converts the stored name of every carrier that the SDK and the Order API both know', function () {
    $allowed = OrderApiCarrier::getAllowableEnumValues();
    $checked = 0;

    foreach (ApiMapperService::forCarrier()->allRows() as $row) {
        $v2Name = $row[ApiMapperService::COLUMN_V2_NAME] ?? null;

        if (!is_string($v2Name) || !in_array($v2Name, $allowed, true)) {
            continue;
        }

        expect((new CarrierTransformer())->transform(Carrier::fromV2Name($v2Name)))->toBe($v2Name);
        $checked++;
    }

    expect($checked)->toBeGreaterThan(10);
});

it('returns null for unknown carriers', function () {
    expect((new CarrierTransformer())->transform('does_not_exist'))->toBeNull();
});
