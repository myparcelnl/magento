<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\AccountSettings;

use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Model\Settings\InternationalMailbox;

/**
 * The carriers whose `{carrier}_mailbox_international` flag is on in the account's general settings.
 * The settings form shows the international mailbox toggle only for these carriers. In the checkout,
 * capabilities and that toggle decide; this flag is not read there.
 */
class MailboxInternational
{
    private AccountSettingsFactory $accountSettingsFactory;

    public function __construct(AccountSettingsFactory $accountSettingsFactory)
    {
        $this->accountSettingsFactory = $accountSettingsFactory;
    }

    /** @return string[] module carrier names whose flag is on for the account of this api key */
    public function carriersFor(string $apiKey): array
    {
        return InternationalMailbox::carriersIn($this->accountSettingsFactory->create(['apiKey' => $apiKey])->getGeneralSettings());
    }
}
