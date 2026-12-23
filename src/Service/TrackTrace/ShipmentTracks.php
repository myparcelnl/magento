<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\TrackTrace;

use Magento\Sales\Api\ShipmentTrackRepositoryInterface;
use Magento\Sales\Model\Order\Shipment;
use Magento\Sales\Model\Order\Shipment\Track;
use Magento\Sales\Model\Order\Shipment\TrackFactory;
use Magento\Sales\Model\ResourceModel\Order\Shipment\Track\CollectionFactory as TrackCollectionFactory;
use MyParcelNL\Magento\Model\Carrier\Carrier as MagentoCarrier;
use MyParcelNL\Magento\Service\Config;

/**
 * Reads and writes the track rows of Magento shipments, for the export services and collections.
 *
 * Never read $shipment->getAllTracks(): a Shipment caches its tracks with no way to reset them,
 * so after a track write it answers with stale tracks.
 */
class ShipmentTracks
{
    private TrackCollectionFactory           $trackCollectionFactory;
    private TrackFactory                     $trackFactory;
    private ShipmentTrackRepositoryInterface $trackRepository;

    public function __construct(
        TrackCollectionFactory           $trackCollectionFactory,
        TrackFactory                     $trackFactory,
        ShipmentTrackRepositoryInterface $trackRepository
    )
    {
        $this->trackCollectionFactory = $trackCollectionFactory;
        $this->trackFactory           = $trackFactory;
        $this->trackRepository        = $trackRepository;
    }

    /**
     * Get the MyParcel tracks of these shipments, grouped by shipment id, in one query.
     *
     * @param int[] $shipmentIds
     * @return array<int,Track[]>
     */
    public function getMyParcelTracksByShipmentId(array $shipmentIds): array
    {
        if (! $shipmentIds) {
            return [];
        }

        $collection = $this->trackCollectionFactory->create();
        $collection->addAttributeToFilter('parent_id', ['in' => $shipmentIds]);
        MyParcelTracks::scopeCollection($collection);
        // Loaded tracks start unchanged, or updateMagentoTrack() saves every one of them.
        $collection->setResetItemsDataChanged(true);

        $grouped = [];

        foreach ($collection->getItems() as $track) {
            $grouped[(int) $track->getParentId()][] = $track;
        }

        return $grouped;
    }

    /**
     * Get the ids of these shipments that have a track of any carrier: a shipment with another
     * carrier's track must not get a MyParcel track next to it.
     *
     * @param int[] $shipmentIds
     * @return array<int,true>
     */
    public function getShipmentIdsWithAnyTrack(array $shipmentIds): array
    {
        if (! $shipmentIds) {
            return [];
        }

        $collection = $this->trackCollectionFactory->create();
        $collection
            ->addAttributeToFilter('parent_id', ['in' => $shipmentIds])
            ->addFieldToSelect('parent_id');

        $withTrack = [];

        foreach ($collection->getItems() as $track) {
            $withTrack[(int) $track->getParentId()] = true;
        }

        return $withTrack;
    }

    /**
     * Build a MyParcel track for this shipment without saving it; the caller decides when to save it.
     *
     * Sets parent_id itself: TrackRepository::save() checks it before the resource model would.
     */
    public function createTrack(Shipment $shipment): Track
    {
        return $this->trackFactory->create()
            ->setOrderId($shipment->getOrderId())
            ->setParentId($shipment->getId())
            ->setShipment($shipment)
            ->setCarrierCode(MagentoCarrier::CODE)
            ->setTitle(Config::MYPARCEL_TRACK_TITLE)
            ->setQty($shipment->getTotalQty())
            ->setTrackNumber(TrackNumber::EMPTY);
    }

    /** Save the track through the track repository. */
    public function saveTrack(Track $track): void
    {
        $this->trackRepository->save($track);
    }
}
