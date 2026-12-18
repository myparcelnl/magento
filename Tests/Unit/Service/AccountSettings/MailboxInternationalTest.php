<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Settings\AccountSettings;
use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Service\AccountSettings\MailboxInternational;
use MyParcelNL\Sdk\Model\Account\Account;
use MyParcelNL\Sdk\Model\Account\GeneralSettings;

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
        'account' => ['id' => 7, 'proposition_id' => 1, 'general_settings' => $generalSettings],
    ]);
}

/** @return string[] the carriers that carriersFor() lists when the SDK's general settings hold these keys */
function listCarriersFlaggedIn(array $generalSettings): array
{
    $settings = Mockery::mock(GeneralSettings::class);
    $settings->shouldReceive('toArray')->andReturn($generalSettings);
    $account = Mockery::mock(Account::class);
    $account->shouldReceive('getGeneralSettings')->andReturn($settings);
    $accountSettings = Mockery::mock(AccountSettings::class);
    $accountSettings->shouldReceive('getAccount')->andReturn($account);
    $factory = Mockery::mock(AccountSettingsFactory::class);
    $factory->shouldReceive('create')->andReturn($accountSettings);

    return (new MailboxInternational($factory))->carriersFor('live-key');
}

it('lists the carrier the stored account flags, by api key', function () {
    $service = mailboxInternationalFor([
        settingsPathFor('live-key') => accountRowWithGeneralSettings(['postnl_mailbox_international' => true]),
    ]);

    expect($service->carriersFor('live-key'))->toBe(['postnl'])
        ->and($service->carriersFor('other-key'))->toBe([]);
});

it('lists no carrier for a stored row without a usable account', function () {
    $service = mailboxInternationalFor([
        settingsPathFor('live-key') => accountSettingsRow([], ['account' => ['general_settings' => ['postnl_mailbox_international' => true]]]),
    ]);

    expect($service->carriersFor('live-key'))->toBe([]);
});

it('lists every carrier the SDK flags', function () {
    expect(listCarriersFlaggedIn([
        'postnl_mailbox_international' => true,
        'dpd_mailbox_international'    => true,
    ]))->toBe(['postnl', 'dpd']);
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

it('reads the carrier from the flag the API sends today', function () {
    // The SDK's own key, so a rename in the API and the SDK fails here rather than hiding the field.
    $settings = (new GeneralSettings(['postnl_mailbox_international' => true]))->toArray();

    expect(listCarriersFlaggedIn($settings))->toBe(['postnl']);
});

it('derives a carrier with underscores in its name the way module names derive', function () {
    expect(listCarriersFlaggedIn(['dhl_for_you_mailbox_international' => true]))->toBe(['dhlforyou']);
});

it('reads only flags that are on', function () {
    expect(listCarriersFlaggedIn([
        'postnl_mailbox_international' => false,
        'dpd_mailbox_international'    => true,
    ]))->toBe(['dpd']);
});

it('ignores a flag whose prefix is no carrier the SDK knows', function () {
    expect(listCarriersFlaggedIn([
        'hoopla_mailbox_international' => true,
        '_mailbox_international'       => true,
    ]))->toBe([]);
});

it('ignores every other general setting', function () {
    expect(listCarriersFlaggedIn([
        'order_mode'                       => true,
        'postnl_mailbox_international_old' => true,
        'has_carrier_contract'             => true,
    ]))->toBe([]);
});
