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
use Magento\Framework\Registry;
use Magento\Sales\Block\Adminhtml\Items\AbstractItems;
use MyParcelNL\Magento\Model\Source\DefaultOptions;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\NewShipment\FormData;
use MyParcelNL\Magento\Service\NewShipment\FormDataFactory;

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
        FormDataFactory             $formDataFactory,
        StoredAccount               $storedAccount,
        NewShipmentForm             $form
    )
    {
        $order = $registry->registry('current_shipment')->getOrder();

        $this->formData = $formDataFactory->create([
            'order'          => $order,
            'defaultOptions' => new DefaultOptions($order),
        ]);
        $this->storedAccount = $storedAccount;
        $this->storeId       = (int) $order->getStoreId();
        $this->form          = $form;

        parent::__construct($context, $stockRegistry, $stockConfiguration, $registry);
    }

    /** Check whether the carrier's settings turn this option ('signature', 'only_recipient') on by default. */
    public function hasDefaultOption(string $option, string $carrier): bool
    {
        return $this->formData->hasDefaultOption($option, $carrier);
    }

    /** Get the order weight in grams, or the digital stamp default weight for a weightless order. */
    public function getDigitalStampWeight(string $carrierName): int
    {
        return $this->formData->getDigitalStampWeight($carrierName);
    }

    /** Get the package type name to pre-select; see FormData::getPackageTypeName(). */
    public function getPackageTypeName(): string
    {
        return $this->formData->getPackageTypeName();
    }

    /** Get the carrier name to pre-select. */
    public function getCarrier(): string
    {
        return $this->formData->getCarrier();
    }

    /** Check whether an answer of this render was a fallback, not the account's own. Call getFormCarriers() first. */
    public function hasUnverifiedCapabilities(): bool
    {
        return $this->formData->hasUnverifiedCapabilities();
    }

    /**
     * Get the whole form: the carriers, their package types, and per package type its fields.
     *
     * @return array<int,array{name:string,human:string,packageTypes:array}>
     */
    public function getFormCarriers(): array
    {
        return $this->formData->getFormCarriers();
    }

    /** Get the human labels of the form. */
    public function getNewShipmentForm(): NewShipmentForm
    {
        return $this->form;
    }

    /** Check whether the order's store account sends whole orders (Order v1) instead of shipments. */
    public function hasOrderV1(): bool
    {
        return $this->storedAccount->hasOrderV1ForStore($this->storeId);
    }
}
