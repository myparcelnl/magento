<?php

namespace MyParcelNL\Magento\Observer;

use InvalidArgumentException;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Magento\Store\Model\ScopeInterface;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Cache\Type\Capabilities as CapabilitiesCache;
use MyParcelNL\Magento\Service\AccountSettings\Importer;
use MyParcelNL\Magento\Service\AccountSettings\Maintenance as AccountSettingsMaintenance;
use MyParcelNL\Magento\Service\ApiAccessToken\TokenService;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\LogContext;
use MyParcelNL\Magento\Service\Settings;
use MyParcelNL\Magento\Service\Settings\Validator\SettingValidatorInterface;
use Throwable;

class ConfigChange implements ObserverInterface
{
    private RequestInterface           $request;
    private WriterInterface            $configWriter;
    private TypeListInterface          $cacheTypeList;
    private Settings                   $dynamicSettingsConfig;
    private ManagerInterface           $messageManager;
    private ScopeConfigInterface       $scopeConfig;
    private ReinitableConfigInterface  $appConfig;
    private Importer                   $accountSettingsImporter;
    private AccountSettingsMaintenance $accountSettingsMaintenance;

    /** @var SettingValidatorInterface[] declared in etc/di.xml, one per kind of setting */
    private array $validators;

    public function __construct(
        RequestInterface           $request,
        WriterInterface            $configWriter,
        TypeListInterface          $cacheTypeList,
        Settings                   $dynamicSettingsConfig,
        ManagerInterface           $messageManager,
        ScopeConfigInterface       $scopeConfig,
        ReinitableConfigInterface  $appConfig,
        Importer                   $accountSettingsImporter,
        AccountSettingsMaintenance $accountSettingsMaintenance,
        array                      $validators = []
    )
    {
        foreach ($validators as $validator) {
            if (! $validator instanceof SettingValidatorInterface) {
                throw new InvalidArgumentException(sprintf(
                    'Setting validators must implement %s, %s given.',
                    SettingValidatorInterface::class,
                    is_object($validator) ? get_class($validator) : gettype($validator)
                ));
            }
        }

        $this->request                    = $request;
        $this->configWriter               = $configWriter;
        $this->cacheTypeList              = $cacheTypeList;
        $this->dynamicSettingsConfig      = $dynamicSettingsConfig;
        $this->messageManager             = $messageManager;
        $this->scopeConfig                = $scopeConfig;
        $this->appConfig                  = $appConfig;
        $this->accountSettingsImporter    = $accountSettingsImporter;
        $this->accountSettingsMaintenance = $accountSettingsMaintenance;
        $this->validators                 = $validators;
    }

    /**
     * Saves each posted dynamic setting that changed and that no validator refuses, then brings the
     * stored account settings in step: import for an api key that has none, and reconcile away rows
     * for keys configured nowhere.
     *
     * The api key is saved and its account settings imported before any other field, because the
     * validators judge those fields against the contract of the key this save leaves in place.
     */
    public function execute(EventObserver $observer): self
    {
        $request    = $this->request;
        $scope      = $this->convertScope($request->getParam('scope', ScopeConfigInterface::SCOPE_TYPE_DEFAULT));
        $scopeId    = (int) $request->getParam('scope_id', 0);
        $posted     = (array) $request->getParam('config', []);
        $validPaths = array_values(array_filter(
            $this->dynamicSettingsConfig->getAllFieldPaths($scope, $scopeId),
            static function (string $path): bool {
                return self::isWritable($path);
            }
        ));
        $configData = array_intersect_key($posted, array_flip($validPaths));

        $this->logSkipped(array_keys(array_diff_key($posted, $configData)), $scope, $scopeId);

        // Every field is posted on every submit, and each write costs a select, an update and a
        // message-queue poison-pill write of its own. Read the rows once and write only what moved.
        $stored = $this->dynamicSettingsConfig->storedValuesAtScope($validPaths, $scope, $scopeId);

        $apiKeyField = array_intersect_key($configData, [Config::XML_PATH_API_KEY => true]);

        try {
            if ([] !== $this->saveFields($apiKeyField, $stored, $scope, $scopeId)) {
                $this->reinitConfig(true);
            }

            $this->importMissingAccountSettings($scope, $scopeId);

            // A save that moved nothing has nothing to reload, and the reload is the expensive half.
            if ([] !== $this->saveFields(array_diff_key($configData, $apiKeyField), $stored, $scope, $scopeId)) {
                $this->reinitConfig(false);
            }

            $this->accountSettingsMaintenance->reconcile();
        } catch (\Exception $exception) {
            $this->messageManager->addErrorMessage(__('Error saving configuration: %1', $exception->getMessage()));
        }

        return $this;
    }

    /**
     * Writes the posted fields that a validator accepts and that differ from their stored row.
     *
     * @param  array<string, array>       $fields posted params by path
     * @param  array<string, string|null> $stored the rows at this scope, by path
     * @return string[] the paths this call wrote or deleted
     */
    private function saveFields(array $fields, array $stored, string $scope, int $scopeId): array
    {
        $changed = [];

        foreach ($fields as $path => $postedParams) {
            $value   = $postedParams['value'] ?? null;
            $inherit = '1' === ($postedParams['inherit'] ?? '');
            $hasRow  = array_key_exists($path, $stored);

            // Handle checkbox "use default" - if inherit is set, delete the value for this scope
            if ($scope !== ScopeConfigInterface::SCOPE_TYPE_DEFAULT && $inherit) {
                if ($hasRow) {
                    $this->configWriter->delete($path, $scope, $scopeId);
                    $changed[] = $path;
                }
                continue;
            }

            if (is_array($value)) {
                $value = implode(',', $value);
            }

            // The one place the key is trimmed: every reader fingerprints the row by the key as stored.
            if (Config::XML_PATH_API_KEY === $path && is_string($value)) {
                $value = trim($value);
            }

            $rejection = $this->rejectionFor($path, $value, $scope, $scopeId);
            $unchanged = $hasRow && (string) $stored[$path] === (string) $value;
            // For the message only: an untouched value from a parent scope or a generated default has no row.
            $untouched = $unchanged
                || (! $hasRow && (string) $this->scopeConfig->getValue($path, $scope, $scopeId) === (string) $value);

            // Refuse this one field rather than the whole save: the form posts every field on
            // every submit, so failing the lot would make one bad value block every other change.
            // An unchanged value is checked too, so a stored value that became invalid is reported.
            if (null !== $rejection) {
                $this->reportRejection($path, $rejection, $untouched, $scope, $scopeId);
                continue;
            }

            if ($unchanged) {
                continue;
            }

            if ($scope === ScopeConfigInterface::SCOPE_TYPE_DEFAULT) {
                $this->configWriter->save($path, $value);
            } else {
                $this->configWriter->save($path, $value, $scope, $scopeId);
            }

            $changed[] = $path;
        }

        return $changed;
    }

    /**
     * The stored account row and a token hash sit under the general section, so a crafted post could
     * otherwise overwrite them. The token button's own path is the hash path, so the form offers it.
     */
    private static function isWritable(string $path): bool
    {
        return 0 !== strpos($path, Config::XML_PATH_ACCOUNT_SETTINGS) && TokenService::CONFIG_PATH !== $path;
    }

    /**
     * A field that left the form between render and save loses its value, so say which.
     *
     * @param string[] $paths
     */
    private function logSkipped(array $paths, string $scope, int $scopeId): void
    {
        if ([] !== $paths) {
            Logger::notice(sprintf(
                'MyParcel settings: not saved, because the form at %s %d does not accept them: %s',
                $scope,
                $scopeId,
                implode(', ', $paths)
            ));
        }
    }

    /** Import the account settings when the scope's api key has no complete row yet, changed or not. */
    private function importMissingAccountSettings(string $scope, int $scopeId): void
    {
        // reinit() reset the in-memory config too, so this is the post-save key, not a cached one.
        $apiKey = (string) ($this->scopeConfig->getValue(Config::XML_PATH_API_KEY, $scope, $scopeId) ?? '');

        if ('' === $apiKey || $this->accountSettingsImporter->hasSettingsFor($apiKey)) {
            return;
        }

        // Before reconcile(), which deletes rows for unconfigured keys.
        $this->importAccountSettings($apiKey);
        // The import wrote a row of its own, so the merged config has to pick it up.
        $this->appConfig->reinit();
    }

    /**
     * Get the first reason a validator gives to refuse this field, or null when none refuses.
     *
     * A path that no validator claims is saved unexamined.
     *
     * @param mixed $value
     */
    private function rejectionFor(string $path, $value, string $scopeName, int $scopeId): ?Phrase
    {
        foreach ($this->validators as $validator) {
            if (! $validator->handles($path)) {
                continue;
            }

            $rejection = $validator->validate($path, $value, $scopeName, $scopeId);

            if (null !== $rejection) {
                return $rejection;
            }
        }

        return null;
    }

    /**
     * A refused new value is an error; a value the admin did not change (stored or inherited) stays,
     * so it is a warning.
     */
    private function reportRejection(string $path, Phrase $reason, bool $untouched, string $scope, int $scopeId): void
    {
        $field = $this->dynamicSettingsConfig->fieldLabel($path, $scope, $scopeId) ?? $path;

        if ($untouched) {
            $this->messageManager->addWarningMessage(
                __('%1 holds a value that is no longer valid: %2. Change it.', $field, $reason)
            );

            return;
        }

        $this->messageManager->addErrorMessage(__('%1 was not saved: %2.', $field, $reason));
    }

    /** Import the account settings; on failure only warn, so the admin can still save the form. */
    private function importAccountSettings(string $apiKey): void
    {
        try {
            $this->accountSettingsImporter->importFor($apiKey);
        } catch (Throwable $exception) {
            Logger::warning('Could not import MyParcel account settings after an api key change.', LogContext::of($exception));
            $this->messageManager->addWarningMessage(
                __(
                    'Your API key was saved, but the MyParcel account settings could not be imported: %1. Check the API key.',
                    $exception->getMessage()
                )
            );
        }
    }

    /**
     * Convert scope type string to Magento scope constant.
     *
     * @param string $scopeType
     * @return string
     */
    private function convertScope(string $scopeType): string
    {
        switch ($scopeType) {
            case 'websites':
            case 'website':
                return ScopeInterface::SCOPE_WEBSITES;
            case 'stores':
            case 'store':
                return ScopeInterface::SCOPE_STORES;
            default:
                return ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
        }
    }

    /**
     * Reload what this save wrote, and nothing else, the same way Magento's own config save does.
     *
     * Do not use cleanType('config'): it also drops the merged system.xml structure, which every next
     * request then rebuilds. Only an api key change drops the capabilities, which are keyed on the
     * key. Rendered output is marked invalid, not flushed.
     */
    private function reinitConfig(bool $apiKeyChanged): void
    {
        $this->appConfig->reinit();

        if ($apiKeyChanged) {
            $this->cacheTypeList->cleanType(CapabilitiesCache::TYPE_IDENTIFIER);
        }

        $this->cacheTypeList->invalidate(['block_html', 'full_page']);
    }
}
