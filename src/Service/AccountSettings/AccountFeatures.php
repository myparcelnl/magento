<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\AccountSettings;

use MyParcelNL\Magento\Service\UserAgent;
use MyParcelNL\Sdk\Client\Generated\IamApi\Model\Principal;
use MyParcelNL\Sdk\Services\Auth\ApiKeyService;
use UnexpectedValueException;

/**
 * The IAM features of the account behind an api key, from the whoami endpoint.
 *
 * One API call per use: the importer stores the answer in the account settings row, and everything
 * else reads it from there. Throws whatever the SDK throws, and when whoami gives no feature list.
 */
class AccountFeatures
{
    private UserAgent $userAgent;

    public function __construct(UserAgent $userAgent)
    {
        $this->userAgent = $userAgent;
    }

    /** @return string[] Feature values, such as Feature::LEGACY_ORDER_MANAGEMENT */
    public function forApiKey(string $apiKey): array
    {
        return self::featuresOf(
            (new ApiKeyService($apiKey))
                ->setUserAgents($this->userAgent->map())
                ->getPrincipal()
        );
    }

    /**
     * Get the feature values of a whoami principal. Throws when the principal has no feature list, so the
     * importer keeps the stored features. An empty list comes back as is: known, without order v1.
     *
     * @return string[]
     */
    public static function featuresOf(Principal $principal): array
    {
        $features = $principal->getFeatures();

        if (null === $features) {
            throw new UnexpectedValueException('The whoami answer has no feature list.');
        }

        return array_values(array_map('strval', $features));
    }
}
