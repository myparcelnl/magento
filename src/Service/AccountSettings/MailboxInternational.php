<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\AccountSettings;

use MyParcelNL\Magento\Model\Settings\AccountSettingsFactory;
use MyParcelNL\Magento\Model\Shipment\Carrier;

/**
 * The carriers whose `{carrier}_mailbox_international` flag is on in the account's general settings.
 * The settings form shows the international mailbox toggle only for these carriers. In the checkout,
 * capabilities and that toggle decide; this flag is not read there.
 */
class MailboxInternational
{
    private const SUFFIX = '_mailbox_international';

    private AccountSettingsFactory $accountSettingsFactory;

    public function __construct(AccountSettingsFactory $accountSettingsFactory)
    {
        $this->accountSettingsFactory = $accountSettingsFactory;
    }

    /** @return string[] module carrier names whose flag is on for the account of this api key */
    public function carriersFor(string $apiKey): array
    {
        $account = $this->accountSettingsFactory->create(['apiKey' => $apiKey])->getAccount();

        return null === $account ? [] : self::carriersIn($account->getGeneralSettings()->toArray());
    }

    /**
     * Derives each carrier from its key prefix as Carrier::fromV2Name() does, and skips a prefix the
     * SDK does not know.
     *
     * @param  array<string, mixed> $generalSettings the SDK's GeneralSettings as an array
     * @return string[] module carrier names whose flag is on
     */
    private static function carriersIn(array $generalSettings): array
    {
        $carriers = [];

        foreach ($generalSettings as $key => $value) {
            $key    = (string) $key;
            $prefix = substr($key, 0, -strlen(self::SUFFIX));

            // Read as the SDK's GeneralSettings reads its booleans.
            if (! $value || '' === $prefix || self::SUFFIX !== substr($key, -strlen(self::SUFFIX))) {
                continue;
            }

            $carrier = Carrier::fromV2Name($prefix);

            if (null !== Carrier::toV2Name($carrier)) {
                $carriers[] = $carrier;
            }
        }

        return $carriers;
    }
}
