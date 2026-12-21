<?php

declare(strict_types=1);

use Magento\Backend\Block\Template\Context;
use MyParcelNL\Magento\Block\Sales\OrdersAction;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Config;

/** The grid's modal hides the label fields only when every store with an account has order v1. */

it('tells the grid modal the export mode of the stores with an account', function (array $orderV1ByStore, string $mode) {
    $config = Mockery::mock(Config::class);
    $config->shouldReceive('getGeneralConfig')->with('print')->andReturn(['paper_type' => 'A4']);

    mockLoggerFacade([
        Config::class        => $config,
        StoredAccount::class => Mockery::mock(StoredAccount::class, ['orderV1ByStore' => $orderV1ByStore]),
    ]);

    // A partial mock, because the test bootstrap stubs Magento\Backend\Block\Template empty.
    $block = Mockery::mock(OrdersAction::class, [Mockery::mock(Context::class)])->makePartial();

    expect(json_decode($block->getPrintSettings(), true))->toBe(['paper_type' => 'A4', 'export_mode' => $mode]);
})->with([
    'every store order v1' => [[1 => true, 2 => true], 'pps'],
    'mixed stores'         => [[1 => true, 2 => false], 'shipments'],
    'no store with a key'  => [[], 'shipments'],
]);
