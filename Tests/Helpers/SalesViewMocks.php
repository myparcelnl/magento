<?php

declare(strict_types=1);

use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use Magento\Sales\Helper\Admin;
use MyParcelNL\Magento\Block\Sales\View;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\TrackTrace\LinkResolver;

/** A Sales\View block whose registry holds only the given entries, such as current_shipment. */
function salesViewWith(array $registered): View
{
    $registry = Mockery::mock(Registry::class);
    $registry->shouldReceive('registry')->andReturnUsing(static fn (string $key) => $registered[$key] ?? null);

    return new View(
        Mockery::mock(Context::class),
        $registry,
        Mockery::mock(Admin::class),
        Mockery::mock(LinkResolver::class),
        Mockery::mock(StoredAccount::class)
    );
}
