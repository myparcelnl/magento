<?php

declare(strict_types=1);

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use MyParcelNL\Magento\Model\Settings\AccountSettings;
use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Service\Hash\Fingerprint;
use MyParcelNL\Magento\Service\AccountSettings\PostnlMailboxInternational;
use Psr\Log\LoggerInterface;

/**
 * AccountSettings reads the stored row through the static ObjectManager, so the row is seeded there.
 *
 * @param array<int, string> $apiKeyByStore store id => its own api key, over $apiKey
 */
function postnlMailboxInternationalFor(
    array   $rowsByPath,
    ?string $apiKey = 'live-key',
    array   $apiKeyByStore = []
): PostnlMailboxInternational
{
    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('get')->with(ScopeConfigInterface::class)->andReturn(mockScopeConfig($rowsByPath));
    $objectManager->shouldReceive('get')->with(Fingerprint::class)->andReturn(new Fingerprint());
    $objectManager->shouldReceive('get')->with(LoggerInterface::class)
                  ->andReturn(Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing());
    ObjectManager::setInstance($objectManager);

    $perStore = array_map(static fn(string $storeKey): array => ['api/key' => $storeKey], $apiKeyByStore);

    $accountSettingsFactory = Mockery::mock(AccountSettingsFactory::class);
    $accountSettingsFactory->shouldReceive('create')
                           ->andReturnUsing(static fn(array $data): AccountSettings => new AccountSettings($data['apiKey']));

    return new PostnlMailboxInternational(createConfig(['api/key' => $apiKey], [], $perStore), $accountSettingsFactory);
}

function accountRowWithGeneralSettings(array $generalSettings): string
{
    return accountSettingsRow([], [
        'account' => ['id' => 7, 'platform_id' => 1, 'general_settings' => $generalSettings],
    ]);
}

it('answers true when the account allows an international mailbox', function () {
    $service = postnlMailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings(['postnl_mailbox_international' => true]),
    ]);

    expect($service->isEnabled(1))->toBeTrue();
});

it('answers false when the account forbids it', function () {
    $service = postnlMailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings(['postnl_mailbox_international' => false]),
    ]);

    expect($service->isEnabled(1))->toBeFalse();
});

it('answers false when the account says nothing about it', function () {
    $service = postnlMailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings([]),
    ]);

    expect($service->isEnabled(1))->toBeFalse();
});

it('answers false when there is no stored row for the key', function () {
    expect(postnlMailboxInternationalFor([])->isEnabled(1))->toBeFalse();
});

it('does not read the account of another key when the store has no api key', function () {
    // Magento gives null for an unset key. As '' it still fingerprints, so it addresses its own row
    // rather than failing. What it must never do is fall through to a key of some other store.
    $service = postnlMailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings(['postnl_mailbox_international' => true]),
    ], null);

    expect($service->isEnabled(null))->toBeFalse();
});

it('reads the account behind the api key of the store it is asked about', function () {
    $service = postnlMailboxInternationalFor([
        settingsPathFor('live-key')  => accountRowWithGeneralSettings(['postnl_mailbox_international' => false]),
        settingsPathFor('store-key') => accountRowWithGeneralSettings(['postnl_mailbox_international' => true]),
    ], 'live-key', [2 => 'store-key']);

    expect($service->isEnabled(2))->toBeTrue()
        ->and($service->isEnabled(1))->toBeFalse();
});
