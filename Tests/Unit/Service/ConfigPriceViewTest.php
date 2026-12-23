<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Source\PriceDeliveryOptionsView;
use MyParcelNL\Magento\Service\Config;

it('shows a surcharge only when the setting says surcharge', function ($stored, bool $expected) {
    $config = Mockery::mock(Config::class)->makePartial();
    $config->shouldReceive('getGeneralConfig')->with('shipping_methods/delivery_options_prices')->andReturn($stored);

    expect($config->isPriceShownAsSurcharge())->toBe($expected);
})->with([
    // Both checkout readers ask this one method, so an unsaved setting cannot mix the two views.
    'not set'   => [null, false],
    'total'     => [PriceDeliveryOptionsView::TOTAL, false],
    'surcharge' => [PriceDeliveryOptionsView::SURCHARGE, true],
]);
