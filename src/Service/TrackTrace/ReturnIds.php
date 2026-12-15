<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\TrackTrace;

use Magento\Sales\Model\Order;
use MyParcelNL\Magento\Service\IdList;

/**
 * Reads and adds the return shipment ids a track holds, written when a return mail is sent.
 *
 * The column is a JSON list. A missing, empty or malformed value reads as no returns.
 */
class ReturnIds
{
    public const FIELD = 'myparcel_return_ids';

    /**
     * Get the return shipment ids of the track.
     *
     * @param \Magento\Sales\Model\Order\Shipment\Track $track
     *
     * @return int[]
     */
    public static function of(object $track): array
    {
        $decoded = json_decode((string) $track->getData(self::FIELD), true);

        return is_array($decoded) ? IdList::ints($decoded) : [];
    }

    /**
     * Get the return shipment ids mailed for this order, per track in mailing order.
     *
     * @return int[]
     */
    public static function ofOrder(Order $order): array
    {
        $lists = [];

        foreach ($order->getTracksCollection() as $track) {
            $lists[] = self::of($track);
        }

        return array_merge([], ...$lists);
    }

    /**
     * Add a return shipment id to the track's list.
     *
     * @param \Magento\Sales\Model\Order\Shipment\Track $track
     */
    public static function addTo(object $track, int $returnId): void
    {
        $track->setData(self::FIELD, json_encode(array_merge(self::of($track), [$returnId])));
    }
}
