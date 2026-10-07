<?php

declare(strict_types=1);

/**
 * The class to provide functions for new_shipment.phtml
 *
 * If you want to add improvements, please create a fork in our GitHub:
 * https://github.com/myparcelnl
 *
 * @author      Reindert Vetter <info@myparcel.nl>
 * @copyright   2010-2019 MyParcel
 * @license     http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US  CC BY-NC-ND 3.0 NL
 * @link        https://github.com/myparcelnl/magento
 * @since       File available since Release v0.1.0
 */

namespace MyParcelNL\Magento\Block\Sales;

use Magento\Backend\Block\Template\Context;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Sales\Block\Adminhtml\Items\AbstractItems;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\ContractDefinitions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\Capabilities\CapabilitiesLookup;
use MyParcelNL\Magento\Service\DigitalStampWeight;
use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Service\Weight;

/**
 * The admin New Shipment form. The form data comes from Service\NewShipment\FormData; the template
 * must call getFormCarriers() before hasUnverifiedCapabilities().
 */
class NewShipment extends AbstractItems
{
    private FormData $formData;

    private NewShipmentForm $form;

    private StoredAccount $storedAccount;

    private int $storeId;

    public function __construct(
        Context                     $context,
        StockRegistryInterface      $stockRegistry,
        StockConfigurationInterface $stockConfiguration,
        Registry                    $registry,
        ObjectManagerInterface      $objectManager,
        CapabilitiesLookup          $capabilityLookup,
        DigitalStampWeight          $digitalStampWeight,
        ContractDefinitions         $contractDefinitions
    )
    {
        $order = $registry->registry('current_shipment')->getOrder();

        $this->formData = new FormData(
            $order,
            $capabilityLookup,
            $digitalStampWeight,
            $objectManager->get(Weight::class),
            new DefaultOptions($order),
            $contractDefinitions
        );
        $this->storedAccount = $objectManager->get(StoredAccount::class);
        $this->storeId       = (int) $order->getStoreId();
        $this->form          = new NewShipmentForm();

        parent::__construct($context, $stockRegistry, $stockConfiguration, $registry);
    }

    /** @param string $option 'signature', 'only_recipient' */
    public function hasDefaultOption(string $option, string $carrier): bool
    {
        return $this->formData->hasDefaultOption($option, $carrier);
    }

    public function getDigitalStampWeight(): int
    {
        return $this->formData->getDigitalStampWeight();
    }

    public function getPackageTypeName(): string
    {
        return $this->formData->getPackageTypeName();
    }

    public function getCarrier(): string
    {
        return $this->formData->getCarrier();
    }

    public function hasUnverifiedCapabilities(): bool
    {
        return $this->formData->hasUnverifiedCapabilities();
    }

    /** @return array<int,array{name:string,human:string,packageTypes:array}> */
    public function getFormCarriers(): array
    {
        return $this->formData->getFormCarriers();
    }

    public function getNewShipmentForm(): NewShipmentForm
    {
        return $this->form;
    }

    public function hasOrderV1(): bool
    {
        return $this->storedAccount->hasOrderV1ForStore($this->storeId);
    }
}
