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

    foreach (array_values(Config::CARRIERS_XML_PATH_MAP) as $index => $carrierPath) {
        [$scope, $scopeId] = $scopes[$index % count($scopes)];
        $harness->save($carrierPath . 'mailbox/pickup_mailbox', '1', $scope, $scopeId);
    }

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rows)->toBe([]);
});

it('removes the rows under the UPS prefix after the rename, which the carrier map does not hold yet', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save('myparcelnl_magento_upsstandard_settings/mailbox/pickup_mailbox', '1', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rows)->toBe([]);
});

it('leaves the mailbox settings that are still read', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/pickup_mailbox', '1', 'default', 0);
    $harness->save(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/active', '1', 'default', 0);
    $harness->save(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/weight', '2000', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rowAt(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/pickup_mailbox'))->toBeNull()
        ->and($harness->rowAt(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/active'))->not->toBeNull()
        ->and($harness->rowAt(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/weight'))->not->toBeNull();
});

it('leaves a row of another module that ends the same way', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save('other_module_section/mailbox/pickup_mailbox', '1', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rowAt('other_module_section/mailbox/pickup_mailbox'))->not->toBeNull();
});

it('is a no-op on a second run', function () {
    $harness = new MyParcelTokenLifecycleHarness();
    $harness->save(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/pickup_mailbox', '1', 'default', 0);
    $harness->save(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/active', '1', 'default', 0);

    createRemovePickupMailboxRows($harness)->run();
    $afterFirstRun = $harness->rows;
    createRemovePickupMailboxRows($harness)->run();

    expect($harness->rows)->toBe($afterFirstRun)
        ->and($harness->rowAt(Config::XML_PATH_POSTNL_SETTINGS . 'mailbox/active'))->not->toBeNull();
});
