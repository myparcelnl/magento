<?php

declare(strict_types=1);
/**
 * @author      Reindert Vetter <info@myparcel.nl>
 * @copyright   2010-2019 MyParcel
 * @license     http://creativecommons.org/licenses/by-nc-nd/3.0/nl/deed.en_US  CC BY-NC-ND 3.0 NL
 * @link        https://github.com/myparcelnl/magento
 * @since       File available since Release v0.1.0
 */

namespace MyParcelNL\Magento\Cron;

use Exception;
use Magento\Framework\Exception\LocalizedException;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollectionFactory;
use MyParcelNL\Magento\Service\AccountSettings\StoredAccount;
use MyParcelNL\Magento\Service\TrackTrace\PpsBarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;

/**
 * Brings MyParcel shipment status, barcode and track & trace back into Magento.
 *
 * It never creates a shipment at MyParcel.
 */
class UpdateStatus
{
    private StoredAccount                 $storedAccount;
    private StatusOrderSelection          $orderSelection;
    private PpsBarcodeUpdate              $ppsBarcodeUpdate;
    private MagentoOrderCollectionFactory $orderCollectionFactory;

    public function __construct(
        StoredAccount                 $storedAccount,
        StatusOrderSelection          $orderSelection,
        PpsBarcodeUpdate              $ppsBarcodeUpdate,
        MagentoOrderCollectionFactory $orderCollectionFactory
    )
    {
        $this->storedAccount          = $storedAccount;
        $this->orderSelection         = $orderSelection;
        $this->ppsBarcodeUpdate       = $ppsBarcodeUpdate;
        $this->orderCollectionFactory = $orderCollectionFactory;
    }

    /**
     * Run the cron job: update the status and the barcode of the recent MyParcel orders.
     *
     * @throws LocalizedException
     * @throws Exception
     */
    public function execute(): self
    {
        // One collection per run: loadRecentOrders() replaces the orders the PPS pass loaded.
        $collection = $this->orderCollectionFactory->create();

        // PPS only acquires barcodes, and drops an order the moment one arrives. The poll below
        // carries a shipment on from there; it selects on the track's own status, so it suits
        // either export mode. It runs when any store's account has order v1.
        if (in_array(true, $this->storedAccount->orderV1ByStore(), true)) {
            $this->ppsBarcodeUpdate->update($collection);
        }

        // Carry every exported shipment on to its next status, whatever export mode made it. Do not
        // call setNewMyParcelTracks(): this cron creates no shipments.
        $this->orderSelection->loadRecentOrders($collection, $this->orderSelection->getOrderIdsToPoll());
        $collection->updateMagentoTrack();

        return $this;
    }
}
