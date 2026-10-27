<?php

declare(strict_types=1);

use Magento\Backend\Block\Template\Context;
use MyParcelNL\Magento\Block\Sales\OrdersAction;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;

/** The grid's modal hides the label fields only when every store with an account has order v1. */

it('tells the grid modal whether every store with an account has order v1', function (array $orderV1ByStore, bool $orderV1) {
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getGeneralConfig')->with('print')->andReturn(['paper_type' => 'A4']);

    mockLoggerFacade([
        Config::class        => $config,
        StoredAccount::class => Mockery::mock(StoredAccount::class, ['orderV1ByStore' => $orderV1ByStore]),
    ]);

    $block = new OrdersAction(Mockery::mock(Context::class));

    expect(json_decode($block->getPrintSettings(), true))->toBe(['paper_type' => 'A4', 'order_v1' => $orderV1]);
})->with([
    'every store order v1' => [[1 => true, 2 => true], true],
    'mixed stores'         => [[1 => true, 2 => false], false],
    'no store with a key'  => [[], false],
]);
