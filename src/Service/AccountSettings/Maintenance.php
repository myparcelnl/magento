<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\AccountSettings;

use Magento\Config\Model\ResourceModel\Config\Data\CollectionFactory;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use MyParcelNL\Magento\Model\Shipment\Capabilities\StoredAnswers;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\Hash\Fingerprint;
use MyParcelNL\Magento\Service\LogContext;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes stored account settings rows and stored capabilities answers whose api key is configured
 * nowhere any more.
 *
 * Invariants:
 *  - Idempotent, so calling it after every config save costs nothing when there is nothing to do.
 *  - Never deletes when the live key set is empty: that means a fresh install or a failed read.
 */
class Maintenance
{
    private const CONFIG_CACHE_TYPE = 'config';

    private CollectionFactory    $collectionFactory;
    private WriterInterface      $configWriter;
    private TypeListInterface    $cacheTypeList;
    private ScopeConfigInterface $scopeConfig;
    private Config               $config;
    private Fingerprint          $fingerprint;
    private LoggerInterface      $logger;
    private StoredAnswers        $storedAnswers;

    public function __construct(
        CollectionFactory    $collectionFactory,
        WriterInterface      $configWriter,
        TypeListInterface    $cacheTypeList,
        ScopeConfigInterface $scopeConfig,
        Config               $config,
        Fingerprint          $fingerprint,
        LoggerInterface      $logger,
        StoredAnswers        $storedAnswers
    ) {
        $this->collectionFactory = $collectionFactory;
        $this->configWriter      = $configWriter;
        $this->cacheTypeList     = $cacheTypeList;
        $this->scopeConfig       = $scopeConfig;
        $this->config            = $config;
        $this->fingerprint       = $fingerprint;
        $this->logger            = $logger;
        $this->storedAnswers     = $storedAnswers;
    }

    /**
     * Deletes stored account settings and capabilities answers whose api key is not configured.
     * Callers may run it after any config save: it is idempotent, and an empty live key set makes it a
     * no-op instead of a purge.
     */
    public function reconcile(): void
    {
        $liveKeys = $this->liveApiKeys();

        if (! $liveKeys) {
            return;
        }

        $liveFingerprints = [];
        foreach ($liveKeys as $apiKey) {
            $liveFingerprints[$this->fingerprint->of($apiKey)] = true;
        }

        $changed = false;

        foreach ($this->accountSettingsRows() as $row) {
            $path   = (string) $row->getData('path');
            $suffix = substr($path, strlen(Config::XML_PATH_ACCOUNT_SETTINGS));

            if ('' === $suffix || isset($liveFingerprints[$suffix])) {
                continue;
            }

            $this->configWriter->delete(
                $path,
                (string) $row->getData('scope'),
                (int) $row->getData('scope_id')
            );
            $this->logger->notice(
                sprintf(
                    'Deleted orphaned MyParcel account settings %s: its api key is no longer configured.',
                    substr($suffix, 0, Fingerprint::LABEL_LENGTH)
                )
            );
            $changed = true;
        }

        if ($changed) {
            $this->cacheTypeList->cleanType(self::CONFIG_CACHE_TYPE);
        }

        $this->storedAnswers->deleteExcept(array_keys($liveFingerprints));
    }

    /**
     * Get every configured api key. Reads twice on purpose: the database rows see a write made earlier
     * in this request (reconcile() runs right after one), and the scoped reads see a key locked
     * into app/etc/env.php, which has no row.
     *
     * @return string[]
     */
    private function liveApiKeys(): array
    {
        $keys = [];

        foreach ($this->configRows(Config::XML_PATH_API_KEY) as $row) {
            $this->collectKey($keys, (string) $row->getData('value'));
        }

        try {
            $coordinates = $this->config->getScopeCoordinates();
        } catch (Throwable $e) {
            $this->logger->warning(
                'Could not enumerate scopes while reconciling MyParcel account settings',
                LogContext::of($e)
            );
            return [];
        }

        foreach ($coordinates as [$scope, $scopeId]) {
            $value = ScopeConfigInterface::SCOPE_TYPE_DEFAULT === $scope
                ? $this->scopeConfig->getValue(Config::XML_PATH_API_KEY)
                : $this->scopeConfig->getValue(Config::XML_PATH_API_KEY, $scope, $scopeId);

            $this->collectKey($keys, (string) $value);
        }

        return array_keys($keys);
    }

    /**
     * @param array<string, true> $keys
     */
    private function collectKey(array &$keys, string $value): void
    {
        // As stored, not trimmed: the importer and every reader fingerprint the key as it is.
        if ('' !== $value) {
            $keys[$value] = true;
        }
    }

    /**
     * SQL treats the underscores in the prefix as single-character wildcards, so the LIKE only narrows
     * the query and the prefix is re-checked in PHP.
     *
     * @return \Magento\Framework\DataObject[]
     */
    private function accountSettingsRows(): array
    {
        $rows = [];

        foreach ($this->configRows(['like' => Config::XML_PATH_ACCOUNT_SETTINGS . '%']) as $row) {
            if (0 === strpos((string) $row->getData('path'), Config::XML_PATH_ACCOUNT_SETTINGS)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  string|array<string, mixed> $pathCondition
     * @return \Magento\Framework\DataObject[]
     */
    private function configRows($pathCondition): array
    {
        return $this->collectionFactory->create()
            ->addFieldToFilter('path', $pathCondition)
            ->getItems();
    }
}
