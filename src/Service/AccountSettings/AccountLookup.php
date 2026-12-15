<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\AccountSettings;

use MyParcelNL\Magento\Service\UserAgent;
use MyParcelNL\Sdk\Model\Account\Account;
use MyParcelNL\Sdk\Services\Web\AccountWebService;

/** Fetches the MyParcel account an API key belongs to, through the SDK's account web service. */
class AccountLookup
{
    private UserAgent $userAgent;

    public function __construct(UserAgent $userAgent)
    {
        $this->userAgent = $userAgent;
    }

    /**
     * Get the account of this API key from the API.
     *
     * @throws \MyParcelNL\Sdk\Exception\AccountNotActiveException
     * @throws \MyParcelNL\Sdk\Exception\ApiException
     * @throws \MyParcelNL\Sdk\Exception\MissingFieldException
     */
    public function getAccount(string $apiKey): Account
    {
        return (new AccountWebService())->setUserAgents($this->userAgent->map())
                                        ->setApiKey($apiKey)
                                        ->getAccount();
    }
}
