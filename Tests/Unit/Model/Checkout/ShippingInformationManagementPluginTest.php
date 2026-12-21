<?php

declare(strict_types=1);

use Magento\Checkout\Api\Data\ShippingInformationInterface;
use Magento\Checkout\Model\ShippingInformationManagement;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteRepository;
use MyParcelNL\Magento\Model\Checkout\ShippingInformationManagementPlugin;

/**
 * Run the plugin for the delivery options JSON the checkout sent.
 *
 * @return string|null what the quote was given, or null when it was given nothing
 */
function quoteDeliveryOptionsAfterCheckout(string $sent): ?string
{
    $stored = null;
    $quote  = Mockery::mock(Quote::class);
    $quote->shouldReceive('setMyparcelDeliveryOptions')->andReturnUsing(static function (string $json) use (&$stored, $quote) {
        $stored = $json;

        return $quote;
    });

    $repository = Mockery::mock(QuoteRepository::class);
    $repository->shouldReceive('getActive')->with(5)->andReturn($quote);

    $attributes = Mockery::mock();
    $attributes->shouldReceive('getMyparcelDeliveryOptions')->andReturn($sent);

    $information = Mockery::mock(ShippingInformationInterface::class);
    $information->shouldReceive('getExtensionAttributes')->andReturn($attributes);

    (new ShippingInformationManagementPlugin($repository))
        ->beforeSaveAddressInformation(Mockery::mock(ShippingInformationManagement::class), 5, $information);

    return $stored;
}

it('stores the widget output without the fields only the merchant sets', function () {
    $stored = quoteDeliveryOptionsAfterCheckout(json_encode([
        'carrier'         => 'postnl',
        'deliveryType'    => 'standard',
        'labelAmount'     => 100000,
        'merchantOptions' => ['large_format'],
        'shipmentOptions' => ['signature' => false],
    ]));

    expect(json_decode((string) $stored, true))
        ->toMatchArray(['carrier' => 'postnl', 'deliveryType' => 'standard'])
        ->not->toHaveKeys(['labelAmount', 'merchantOptions'])
        ->and(json_decode((string) $stored, true)['shipmentOptions']['signature'])->toBeNull();
});

it('refuses delivery options that cannot be read, and logs them', function (string $sent) {
    mockLoggerFacade()->shouldReceive('warning')->once();

    expect(fn () => quoteDeliveryOptionsAfterCheckout($sent))->toThrow(LocalizedException::class);
})->with([
    'no known shape'          => ['{"carrier":"postnl","labelAmount":100000}'],
    'pickup without location' => ['{"carrier":"postnl","deliveryType":"pickup"}'],
]);
