<?php

declare(strict_types=1);

use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Setup\Migrations\RemovePickupMailboxRows;
use MyParcelNL\Magento\Tests\Helpers\MyParcelTokenLifecycleHarness;

function createRemovePickupMailboxRows(MyParcelTokenLifecycleHarness $harness): RemovePickupMailboxRows
{
    return new RemovePickupMailboxRows($harness->collectionFactory(), $harness->writer());
}

it('removes the dead rows for every carrier and every scope', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $scopes  = [['default', 0], [ScopeInterface::SCOPE_WEBSITES, 2], [ScopeInterface::SCOPE_STORES, 5]];

    $carrierPrefixes = [
        'myparcelnl_magento_postnl_settings/',
        'myparcelnl_magento_dhlforyou_settings/',
        'myparcelnl_magento_dhleuroplus_settings/',
        'myparcelnl_magento_dhlparcelconnect_settings/',
        // RenameUpsSettingsPath has already moved the ups rows when this step runs.
        'myparcelnl_magento_upsstandard_settings/',
        'myparcelnl_magento_dpd_settings/',
        'myparcelnl_magento_gls_settings/',
        'myparcelnl_magento_trunkrs_settings/',
    ];

    foreach ($carrierPrefixes as $index => $carrierPrefix) {
        [$scope, $scopeId] = $scopes[$index % count($scopes)];
        $harness->save($carrierPrefix . 'mailbox/pickup_mailbox', '1', $scope, $scopeId);
    }

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rows)->toBe([]);
});

it('leaves the mailbox settings that are still read', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(Config::getCarrierPath('postnl') . 'mailbox/pickup_mailbox', '1', 'default', 0);
    $harness->save(Config::getCarrierPath('postnl') . 'mailbox/active', '1', 'default', 0);
    $harness->save(Config::getCarrierPath('postnl') . 'mailbox/weight', '2000', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rowAt(Config::getCarrierPath('postnl') . 'mailbox/pickup_mailbox'))->toBeNull()
        ->and($harness->rowAt(Config::getCarrierPath('postnl') . 'mailbox/active'))->not->toBeNull()
        ->and($harness->rowAt(Config::getCarrierPath('postnl') . 'mailbox/weight'))->not->toBeNull();
});

it('leaves a row of another module that ends the same way', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save('other_module_section/mailbox/pickup_mailbox', '1', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rowAt('other_module_section/mailbox/pickup_mailbox'))->not->toBeNull();
});

it('is a no-op on a second run', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(Config::getCarrierPath('postnl') . 'mailbox/pickup_mailbox', '1', 'default', 0);
    $harness->save(Config::getCarrierPath('postnl') . 'mailbox/active', '1', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();
    $afterFirstRun = $harness->rows;
    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rows)->toBe($afterFirstRun)
        ->and($harness->rowAt(Config::getCarrierPath('postnl') . 'mailbox/active'))->not->toBeNull();
});

it('leaves a path that matches only because `_` is a LIKE wildcard', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save('myparcelnlXmagentoYfooZsettings/mailbox/pickup_mailbox', '1', 'default', 0);
    $harness->save('myparcelnl_magento_postnl_settings/mailbox/pickupXmailbox', '1', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rows)->toHaveCount(2);
});
