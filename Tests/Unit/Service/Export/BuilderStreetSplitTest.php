<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Export\ShipmentBuilder;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Services\CountryCodes;

/**
 * Both export builders split the street by the home country of the account: only a Belgian account
 * splits a Belgian street into a number and a box. An NL account sends it as one street.
 */

/** Street, number and box as strings: a shipment leaves an empty part out, an order v1 order sends ''. */
function streetPartsOf($recipient): array
{
    return array_map('strval', [$recipient->getStreet(), $recipient->getNumber(), $recipient->getBoxNumber()]);
}

/** An order to a Belgian street with a box number. */
function belgianStreetOrder()
{
    $address = createAddress([
        'getCountryId' => CountryCodes::CC_BE,
        'street'       => 'Wetstraat 16 bus 2',
        'getFirstname' => 'Jan',
        'getLastname'  => 'Peeters',
    ]);

    return createFulfilmentMagentoOrder(
        ['carrier' => CarrierPostNL::NAME, 'deliveryType' => 'standard'],
        ['getShippingAddress' => $address, 'getBillingAddress' => $address, 'getStoreId' => 1]
    );
}

it('splits a Belgian street by the home country of the account, in a shipment', function (string $homeCountry, array $expected) {
    $order    = belgianStreetOrder();
    $shipment = createShipment(['getShippingAddress' => $order->getShippingAddress(), 'getOrder' => $order]);
    $track    = createShipmentTrack(['getShipment' => $shipment]);
    $config   = createExportConfig('test-api-key', null, ['print/weight_indication' => 'gram']);

    $recipient = (new ShipmentBuilder(mockExportObjectManager($config, $homeCountry), $order))
        ->build($track, ['carrier' => CarrierPostNL::NAME, 'insurance' => 0], 1)
        ->getShipment()
        ->getRecipient();

    expect(streetPartsOf($recipient))->toBe($expected);
})->with('belgian street split');

it('splits a Belgian street by the home country of the account, in an order v1 order', function (string $homeCountry, array $expected) {
    $recipient = createFulfilmentOrderBuilder('test-api-key', null, ['print/weight_indication' => 'gram'], $homeCountry)
        ->build(belgianStreetOrder(), [])
        ->getRecipient();

    expect(streetPartsOf($recipient))->toBe($expected);
})->with('belgian street split');

dataset('belgian street split', [
    'Belgian account' => [CountryCodes::CC_BE, ['Wetstraat', '16', '2']],
    'Dutch account'   => [CountryCodes::CC_NL, ['Wetstraat 16 bus 2', '', '']],
]);
