<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Settings\AccountSettings;
use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Service\AccountSettings\MailboxInternational;

/** AccountSettings reads the stored row through the static ObjectManager, so the row is seeded there. */
function mailboxInternationalFor(array $rowsByPath): MailboxInternational
{
    stubAccountSettingsReader($rowsByPath);

    $accountSettingsFactory = Mockery::mock(AccountSettingsFactory::class);
    $accountSettingsFactory->shouldReceive('create')
                           ->andReturnUsing(static fn(array $data): AccountSettings => new AccountSettings($data['apiKey']));

    return new MailboxInternational($accountSettingsFactory);
}

function accountRowWithGeneralSettings(array $generalSettings): string
{
    return accountSettingsRow([], [
        'account' => ['id' => 7, 'platform_id' => 1, 'general_settings' => $generalSettings],
    ]);
}

it('lists every carrier the account flags, by api key', function () {
    $service = mailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings([
            'postnl_mailbox_international' => true,
            'dpd_mailbox_international'    => true,
        ]),
    ]);

    expect($service->carriersFor('live-key'))->toBe(['postnl', 'dpd'])
        ->and($service->carriersFor('other-key'))->toBe([]);
});

it('lists no carrier whose flag is off', function () {
    $service = mailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings(['postnl_mailbox_international' => false]),
    ]);

    expect($service->carriersFor('live-key'))->toBe([]);
});

it('lists no carrier when the account says nothing about it', function () {
    $service = mailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings([]),
    ]);

    expect($service->carriersFor('live-key'))->toBe([]);
});
