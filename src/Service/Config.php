<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Sales\Model\Order\Address;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Sdk\Model\Carrier\CarrierDHLEuroplus;
use MyParcelNL\Sdk\Model\Carrier\CarrierDHLForYou;
use MyParcelNL\Sdk\Model\Carrier\CarrierDHLParcelConnect;
use MyParcelNL\Sdk\Model\Carrier\CarrierDPD;
use MyParcelNL\Sdk\Model\Carrier\CarrierGLS;
use MyParcelNL\Sdk\Model\Carrier\CarrierPostNL;
use MyParcelNL\Sdk\Model\Carrier\CarrierTrunkrs;
use MyParcelNL\Sdk\Model\Carrier\CarrierUPSStandard;

class Config extends AbstractHelper
{
    public const MODULE_NAME                        = 'MyParcelNL_Magento';
    public const PLATFORM                           = 'myparcel';
    public const XML_PATH_MAGENTO_CARRIER           = 'carriers/' . Carrier::CODE . '/';
    public const XML_PATH_GENERAL                   = 'myparcelnl_magento_general/';
    public const XML_PATH_API_KEY                   = self::XML_PATH_GENERAL . 'api/key';
    /** Default scope only: product weight is a global attribute. */
    public const XML_PATH_WEIGHT_TYPE               = self::XML_PATH_GENERAL . 'print/weight_indication';
    /**
     * Prefix; append the fingerprint of the api key the settings belong to.
     *
     * Keyed by api key, not scope: the settings describe an account that several stores can share.
     * Always default scope (scope_id 0). Never pass a store or website scope here.
     */
    public const XML_PATH_ACCOUNT_SETTINGS          = self::XML_PATH_GENERAL . 'account_settings_';
    public const XML_PATH_POSTNL_SETTINGS           = 'myparcelnl_magento_postnl_settings/';
    public const XML_PATH_DHLFORYOU_SETTINGS        = 'myparcelnl_magento_dhlforyou_settings/';
    public const XML_PATH_DHLEUROPLUS_SETTINGS      = 'myparcelnl_magento_dhleuroplus_settings/';
    public const XML_PATH_DHLPARCELCONNECT_SETTINGS = 'myparcelnl_magento_dhlparcelconnect_settings/';
    public const XML_PATH_UPSSTANDARD_SETTINGS      = 'myparcelnl_magento_upsstandard_settings/';
    public const XML_PATH_DPD_SETTINGS              = 'myparcelnl_magento_dpd_settings/';
    public const XML_PATH_GLS_SETTINGS              = 'myparcelnl_magento_gls_settings/';
    public const XML_PATH_TRUNKRS_SETTINGS          = 'myparcelnl_magento_trunkrs_settings/';

    /** API feature flags, as headers; see Confluence "API feature flags". Enables noTracking. */
    public const API_FEATURE_FLAGS                  = ['x-dmp-no-tracking' => 'true'];

    public const FIELD_DROP_OFF_DAY                 = 'drop_off_day';
    public const FIELD_MYPARCEL_CARRIER             = 'myparcel_carrier';
    public const FIELD_DELIVERY_OPTIONS             = 'myparcel_delivery_options';
    public const FIELD_TRACK_STATUS                 = 'track_status';
    public const FIELD_MYPARCEL_UUID                = 'myparcel_uuid';
    /** The track_status of an order that the Order v1 API confirmed. */
    public const ORDER_STATUS_EXPORTED              = 'Exported';
    public const DEFAULT_LABEL_AMOUNT               = 1;
    public const MYPARCEL_TRACK_TITLE               = 'MyParcel';
    public const EXPORT_MODE_PPS                    = 'pps';
    public const EXPORT_MODE_SHIPMENTS              = 'shipments';
    /** The mypa_request_type of an export that makes concepts and no labels. */
    public const REQUEST_TYPE_CONCEPT               = 'concept';

    /**
     * Records or shipments per export request; both export paths chunk by it. 20 is our choice, to keep
     * an export clear of timeouts; 100 is the most the API takes in one request.
     */
    private const DEFAULT_EXPORT_CHUNK_SIZE  = 20;
    private const MAX_EXPORT_CHUNK_SIZE      = 100;
    private const XML_PATH_EXPORT_CHUNK_SIZE = 'print/export_chunk_size';

    private const CARRIER_PATH_PREFIX = 'myparcelnl_magento_';
    private const CARRIER_PATH_SUFFIX = '_settings';

    public const CARRIERS_XML_PATH_MAP
        = [
            CarrierPostNL::NAME           => self::XML_PATH_POSTNL_SETTINGS,
            CarrierDHLForYou::NAME        => self::XML_PATH_DHLFORYOU_SETTINGS,
            CarrierDHLEuroplus::NAME      => self::XML_PATH_DHLEUROPLUS_SETTINGS,
            CarrierDHLParcelConnect::NAME => self::XML_PATH_DHLPARCELCONNECT_SETTINGS,
            CarrierUPSStandard::NAME      => self::XML_PATH_UPSSTANDARD_SETTINGS,
            CarrierDPD::NAME              => self::XML_PATH_DPD_SETTINGS,
            CarrierGLS::NAME              => self::XML_PATH_GLS_SETTINGS,
            CarrierTrunkrs::NAME          => self::XML_PATH_TRUNKRS_SETTINGS,
        ];

    private ModuleListInterface   $moduleList;
    private StoreManagerInterface $storeManager;
    private ?int                  $storeId;

    /**
     * @param Context               $context
     * @param StoreManagerInterface $storeManager
     * @param Session               $authSession
     * @param ModuleListInterface   $moduleList
     */
    public function __construct(
        Context               $context,
        StoreManagerInterface $storeManager,
        Session               $authSession,
        ModuleListInterface   $moduleList
    )
    {
        parent::__construct($context);
        $this->moduleList   = $moduleList;
        $this->storeManager = $storeManager;

        try {
            // contrary to documentation store->getId() does not always return an int, so please cast it here
            $this->storeId = (int) $storeManager->getStore()->getId(); // non-admin
        } catch (\Exception $e) {
            $this->storeId = null;
        }

        if ($authSession->isLoggedIn() && 0 !== ($storeIdParam = $context->getRequest()->getParam('store', 0))) {
            $this->storeId = (int) $storeIdParam; // only for admin ($authSession) can we get store id from request
        }
    }

    /**
     * Get settings by field
     *
     * @param string   $field
     * @param int|null $storeId falls back to storeId based on context when null
     * @return mixed
     */
    public function getConfigValue(string $field, ?int $storeId = null)
    {
        return $this->scopeConfig->getValue($field, ScopeInterface::SCOPE_STORES, $storeId ?? $this->storeId);
    }

    /**
     * Get the current config value for a field path, for specific scope.
     *
     * @param string   $path
     * @param string   $scopeName
     * @param int|null $scopeId
     * @return mixed
     */
    public function getScopedConfig(string $path, string $scopeName = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, ?int $scopeId = null)
    {
        if (ScopeConfigInterface::SCOPE_TYPE_DEFAULT === $scopeName) {
            return $this->scopeConfig->getValue($path);
        }

        return $this->scopeConfig->getValue($path, $scopeName, $scopeId);
    }

    /**
     * Get every (scope, scopeId) a config value can be stored at, except the admin store.
     *
     * Skips a website that has no stores. Throws what the store manager throws: the caller decides
     * whether an incomplete list is better than none.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    public function getScopeCoordinates(): array
    {
        $coordinates = [[ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 0]];
        $websiteIds  = [];

        foreach ($this->storeManager->getStores(false) as $store) {
            $coordinates[]                            = [ScopeInterface::SCOPE_STORES, (int) $store->getId()];
            $websiteIds[(int) $store->getWebsiteId()] = true;
        }

        foreach (array_keys($websiteIds) as $websiteId) {
            $coordinates[] = [ScopeInterface::SCOPE_WEBSITES, $websiteId];
        }

        return $coordinates;
    }

    /** Check whether the setting below $path is stored as '1'. */
    public function getBoolConfig(string $path, string $key, ?int $storeId = null): bool
    {
        return '1' === $this->getConfigValue("$path$key", $storeId);
    }

    public function getFloatConfig(string $path, string $key): float
    {
        return self::parseDecimal((string) $this->getConfigValue("$path$key"));
    }

    /**
     * Reads a number as a merchant types it: "5,95", "1.234,56", "1 234.56".
     *
     * A lone "." or "," is the decimal separator, so "1.234" stays 1.234. Spaces, a repeated separator,
     * or one that comes before the other kind group thousands. Magento's FormatInterface::getNumber()
     * reads "1.234.567" as 1.234.
     */
    public static function parseDecimal(string $value): float
    {
        $value     = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value) ?? trim($value);
        $lastComma = strrpos($value, ',');
        $lastDot   = strrpos($value, '.');
        $decimalAt = null;

        if (false !== $lastComma && false !== $lastDot) {
            $decimalAt = max($lastComma, $lastDot);
        } elseif (1 === substr_count($value, ',') + substr_count($value, '.')) {
            $decimalAt = false !== $lastComma ? $lastComma : $lastDot;
        }

        if (null === $decimalAt) {
            return (float) str_replace([',', '.'], '', $value);
        }

        $whole = str_replace([',', '.'], '', substr($value, 0, $decimalAt));

        return (float) ($whole . '.' . substr($value, $decimalAt + 1));
    }

    public function getTimeConfig(string $carrier, string $key): string
    {
        $timeAsString   = str_replace(',', ':', (string) $this->getConfigValue("$carrier$key"));
        $timeComponents = explode(':', $timeAsString);
        if ($timeComponents && count($timeComponents) >= 3) {
            [$hours, $minutes] = $timeComponents;
            $timeAsString = $hours . ':' . $minutes;
        }

        return $timeAsString;
    }

    /**
     * @param string $path
     * @param string $key
     * @return int
     */
    public function getIntegerConfig(string $path, string $key): int
    {
        return (int) $this->getConfigValue("$path$key");
    }

    /** The config path prefix of a carrier's settings section, for any carrier name. */
    public static function getCarrierPath(string $carrier): string
    {
        return self::CARRIER_PATH_PREFIX . $carrier . self::CARRIER_PATH_SUFFIX . '/';
    }

    /**
     * The name in `myparcelnl_magento_<name>_settings/` at the start of this path, or null for another path.
     * Any such section gives a name, also `dynamic_settings`: the caller decides whether it is a carrier.
     */
    public static function getCarrierFromPath(string $path): ?string
    {
        $section = strstr($path, '/', true);
        $carrier = (string) substr((string) $section, strlen(self::CARRIER_PATH_PREFIX), -strlen(self::CARRIER_PATH_SUFFIX));

        return '' !== $carrier && self::getCarrierPath($carrier) === "$section/" ? $carrier : null;
    }

    /**
     * Get setting for carrier
     *
     * @param string   $carrier
     * @param string   $code
     * @param int|null $storeId
     * @return mixed
     */
    public function getCarrierConfig(string $carrier, string $code = '', ?int $storeId = null)
    {
        $path = self::getCarrierPath($carrier);

        return $this->getConfigValue("$path$code", $storeId);
    }

    /**
     * Get general settings
     *
     * @param string   $code
     * @param null|int $storeId fallback to storeId based on context when null
     *
     * @return mixed
     */
    public function getGeneralConfig(string $code = '', ?int $storeId = null)
    {
        return $this->getConfigValue(self::XML_PATH_GENERAL . $code, $storeId);
    }

    public function getMagentoCarrierConfig(string $code = '')
    {
        return $this->getConfigValue(self::XML_PATH_MAGENTO_CARRIER . $code);
    }

    /** Get how many records one export request carries; a value the admin field refuses gives the default. */
    public function getExportChunkSize(): int
    {
        $configured = $this->getGeneralConfig(self::XML_PATH_EXPORT_CHUNK_SIZE);

        // digits only, as the field's validate-digits: is_numeric() would let 20.5 and 1e2 through
        if (! ctype_digit((string) $configured)) {
            return self::DEFAULT_EXPORT_CHUNK_SIZE;
        }

        $size = (int) $configured;

        return 1 <= $size && $size <= self::MAX_EXPORT_CHUNK_SIZE
            ? $size
            : self::DEFAULT_EXPORT_CHUNK_SIZE;
    }

    /**
     * @return string|null
     */
    public function getExportMode(): ?string
    {
        return $this->getGeneralConfig('print/export_mode');
    }

    /**
     * @param Address|Magento\Quote\Model\Quote\Address\Interceptor|null $address
     * @param int|null                                                   $storeId // for scoping
     * @return string the carrier name configured for this address
     */
    public function getDefaultCarrierName($address, $storeId): string
    {
        return 'postnl';
        // todo make config value that allows carriers per country / region / etc, select it here based on address.
        return $this->getConfigValue(self::XML_PATH_GENERAL . "default_carrier/$country");
    }

    /**
     * Get the version number of the installed module
     *
     * @return string
     */
    public function getVersion(): string
    {
        $moduleInfo = $this->moduleList->getOne(self::MODULE_NAME);

        return (string) $moduleInfo['setup_version'];
    }
}
