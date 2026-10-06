<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Settings;

use MyParcelNL\Magento\Model\Settings\Blueprint\Blueprint;
use MyParcelNL\Magento\Service\Settings\Blueprint\Generator;
use MyParcelNL\Magento\Service\AccountSettings\AccountProposition;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\AccountSettings\MailboxInternational;
use MyParcelNL\Magento\Service\Config;

/**
 * The settings form for one admin scope, built from the account whose api key that scope holds.
 *
 * Reads the stored account settings row, so rendering the form makes no API call. Memoised per
 * scope, because the form asks once per field. Holds only the fields shown at that scope, so its
 * paths are also what a save may write there.
 */
class ScopeBlueprints
{
    private ContractDefinitions $contractDefinitions;

    private Config $config;

    private MailboxInternational $mailboxInternational;

    private AccountProposition $accountProposition;

    /** @var array<string, Blueprint> keyed by "scope|scopeId" */
    private array $memo = [];

    public function __construct(
        ContractDefinitions  $contractDefinitions,
        Config               $config,
        MailboxInternational $mailboxInternational,
        AccountProposition   $accountProposition
    ) {
        $this->contractDefinitions  = $contractDefinitions;
        $this->config               = $config;
        $this->mailboxInternational = $mailboxInternational;
        $this->accountProposition   = $accountProposition;
    }

    public function forScope(string $scopeName, ?int $scopeId): Blueprint
    {
        $key = $scopeName . '|' . (int) $scopeId;

        if (! isset($this->memo[$key])) {
            $capabilities  = $this->contractDefinitions->forScope($scopeName, $scopeId);
            $international = [];
            $proposition   = null;

            // Without a contract there is no carrier section to put either in, so no row to read.
            if (! $capabilities->isPermissive()) {
                $apiKey        = (string) $this->config->getScopedConfig(Config::XML_PATH_API_KEY, $scopeName, $scopeId);
                $international = $this->mailboxInternational->carriersFor($apiKey);
                $proposition   = '' === $apiKey ? null : $this->accountProposition->forApiKey($apiKey);
            }

            $this->memo[$key] = Generator::for($capabilities, $international, $proposition)->shownAt($scopeName);
        }

        return $this->memo[$key];
    }
}
