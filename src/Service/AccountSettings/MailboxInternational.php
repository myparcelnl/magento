<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\AccountSettings;

use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Model\Settings\InternationalMailbox;
use MyParcelNL\Magento\Service\Config;

/**
 * The carriers an account may send a mailbox parcel abroad with: a flag per carrier on the account's
 * general settings, neither configuration nor a capability. The settings form and the package type
 * decision both read the flag here. A store with no usable account answers false.
 */
class MailboxInternational
{
    private Config                 $config;
    private AccountSettingsFactory $accountSettingsFactory;

    public function __construct(Config $config, AccountSettingsFactory $accountSettingsFactory)
    {
        $this->config                 = $config;
        $this->accountSettingsFactory = $accountSettingsFactory;
    }

    /** @return string[] module carrier names whose flag is on for the account of this api key */
    public function carriersFor(string $apiKey): array
    {
        return InternationalMailbox::carriersIn($this->accountSettingsFactory->create(['apiKey' => $apiKey])->getGeneralSettings());
    }

    /** Check whether the store's account may send a mailbox parcel abroad with this carrier. */
    public function isEnabledFor(string $carrier, ?int $storeId): bool
    {
        $apiKey = (string) $this->config->getConfigValue(Config::XML_PATH_API_KEY, $storeId);

        return in_array($carrier, $this->carriersFor($apiKey), true);
    }
}
