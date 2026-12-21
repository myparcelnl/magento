<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\AccountSettings;

use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Service\Config;

/**
 * Whether the account behind a store may send a PostNL mailbox parcel abroad: a flag on the
 * account's general settings, not a config value or a capability. A store without a usable account
 * answers false.
 */
class PostnlMailboxInternational
{
    private Config                 $config;
    private AccountSettingsFactory $accountSettingsFactory;

    public function __construct(Config $config, AccountSettingsFactory $accountSettingsFactory)
    {
        $this->config                 = $config;
        $this->accountSettingsFactory = $accountSettingsFactory;
    }

    /** Check whether the store's account may send a PostNL mailbox parcel abroad. */
    public function isEnabled(?int $storeId): bool
    {
        $apiKey  = (string) $this->config->getConfigValue(Config::XML_PATH_API_KEY, $storeId);
        $account = $this->accountSettingsFactory->create(['apiKey' => $apiKey])->getAccount();

        return null !== $account && $account->getGeneralSettings()->hasPostnlMailboxInternational();
    }
}
