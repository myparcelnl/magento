<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Carrier\Carrier;
use MyParcelNL\Magento\Model\Sales\MagentoOrderCollection;
use MyParcelNL\Magento\Service\Export\ShipmentExportService;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;
use MyParcelNL\Magento\Service\TrackTrace\TrackNumber;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\SecondaryShipmentResource;
use MyParcelNL\Sdk\Client\Generated\CoreApi\Model\ShipmentDefsShipment;

/** A ShipmentExportService double answering every fetch from one map, recording what was asked for. */
function recordingExportService(array $latest, object $saved): ShipmentExportService
{
    $exportService = Mockery::mock(ShipmentExportService::class);
    $exportService->shouldReceive('fetchLatest')->andReturnUsing(
        static function (array $idsByApiKey) use ($saved, $latest) {
            $saved->fetched[] = $idsByApiKey;

            return $latest;
        }
    );

    return $exportService;
}

/**
 * A collection with one MyParcel track and a recorder of what the refresh wrote.
 *
 * @param array<int,ShipmentDefsShipment> $latest keyed by MyParcel shipment id
 *
 * @return array{0: MagentoOrderCollection, 1: object, 2: ShipmentTracks} the collection, a recorder of what was set,
 *         and the ShipmentTracks mock
 */
function collectionRefreshing(int $myParcelShipmentId, array $latest, bool $changed = true): array
{
    $saved = new class {
        public array $numbers = [];
        public array $data    = [];
        public int   $saves   = 0;
        /** @var array<int,array<string,int[]>> one per fetchLatest call, in order */
        public array $fetched = [];
        /** @var array<int,array{number: string|null, data: array}> one per track this run created */
        public array $created = [];
    };

    $track = recordingTrack(
        [
            'setTrackNumber' => static function ($number) use ($saved): void {
                $saved->numbers[] = $number;
            },
            'setData'        => static function ($key, $value) use ($saved): void {
                $saved->data[$key] = $value;
            },
            'save'           => static function () use ($saved): void {
                $saved->saves++;
            },
        ],
        [
            'getData'        => static function (?string $key = null) use ($myParcelShipmentId) {
                return 'myparcel_consignment_id' === $key ? $myParcelShipmentId : null;
            },
            // False models a refresh that brought nothing new; the caller then skips the save.
            'hasDataChanges' => $changed,
        ]
    );

    [$collection, $shipmentTracks] = buildRefreshCollection([$track], $latest, $saved);

    return [$collection, $saved, $shipmentTracks];
}

/**
 * A collection whose one Magento shipment already carries several track rows.
 *
 * This is the multicollo shape: persist() parks every collo on the parent's shipment id, so the
 * rows beyond the first are spares waiting for an id of their own. collectionRefreshing() models
 * one row and cannot express it.
 *
 * @param int[]                           $myParcelShipmentIds one per existing row, in order
 * @param array<int,ShipmentDefsShipment> $latest         keyed by MyParcel shipment id
 *
 * @return array{0: MagentoOrderCollection, 1: object, 2: ShipmentTracks} the collection, a recorder
 *         holding one entry per pre-existing row plus one per row this run created, and the
 *         ShipmentTracks mock that creates and saves the rows
 */
function collectionRefreshingTracks(array $myParcelShipmentIds, array $latest): array
{
    $saved = new class {
        /** @var array<int,array<string,int[]>> one per fetchLatest call, in order */
        public array $fetched = [];
        /** @var array<int,array{number: string|null, data: array}> pre-existing rows, in order */
        public array $rows = [];
        /** @var array<int,array{number: string|null, data: array}> rows this run created */
        public array $created = [];
    };

    $existing = [];

    foreach ($myParcelShipmentIds as $index => $myParcelShipmentId) {
        $saved->rows[$index] = ['number' => null, 'data' => []];

        $existing[] = recordingTrack(
            [
                'setTrackNumber' => static function ($number) use ($saved, $index): void {
                    $saved->rows[$index]['number'] = $number;
                },
                'setData'        => static function ($key, $value) use ($saved, $index): void {
                    $saved->rows[$index]['data'][$key] = $value;
                },
            ],
            ['getData' => static function (?string $key = null) use ($myParcelShipmentId) {
                return 'myparcel_consignment_id' === $key ? $myParcelShipmentId : null;
            }]
        );
    }

    [$collection, $shipmentTracks] = buildRefreshCollection($existing, $latest, $saved);

    return [$collection, $saved, $shipmentTracks];
}

/**
 * The wiring both refresh fixtures share: one Magento shipment that carries $existing, an export
 * service answering from $latest, and new tracks recorded in $saved->created.
 *
 * @return array{0: MagentoOrderCollection, 1: ShipmentTracks}
 */
function buildRefreshCollection(array $existing, array $latest, object $saved): array
{
    $shipment = createShipment();

    $shipmentTracks = shipmentTracksWith(
        [(int) $shipment->getId() => $existing],
        static function () use ($saved) {
            $key = array_push($saved->created, ['number' => null, 'data' => []]) - 1;

            return recordingTrack([
                'setTrackNumber' => static function ($number) use ($saved, $key): void {
                    $saved->created[$key]['number'] = $number;
                },
                'setData'        => static function ($field, $value) use ($saved, $key): void {
                    $saved->created[$key]['data'][$field] = $value;
                },
            ]);
        }
    );

    $collection = orderCollectionOver([$shipment], [
        ShipmentTracks::class        => $shipmentTracks,
        ShipmentExportService::class => recordingExportService($latest, $saved),
    ]);

    return [$collection, $shipmentTracks];
}

function apiShipment(int $id, ?string $barcode, ?string $link, ?int $status = 3): ShipmentDefsShipment
{
    $shipment = (new ShipmentDefsShipment())->setId($id);

    if (null !== $barcode) {
        $shipment->setBarcode($barcode);
    }

    if (null !== $link) {
        $shipment->setLinkConsumerPortal($link);
    }

    if (null !== $status) {
        $shipment->setStatus($status);
    }

    return $shipment;
}

/**
 * One collo of a multicollo, as the shipment API returns it: a full shipment in its own right, with
 * its own id, barcode, status and link.
 */
function apiCollo(int $id, string $barcode, ?string $link = null, ?int $status = 3): SecondaryShipmentResource
{
    $collo = (new SecondaryShipmentResource())->setId($id)->setBarcode($barcode);

    if (null !== $link) {
        $collo->setLinkConsumerPortal($link);
    }

    if (null !== $status) {
        $collo->setStatus($status);
    }

    return $collo;
}

/** @param SecondaryShipmentResource[] $colli */
function apiShipmentWithColli(int $id, string $barcode, array $colli): ShipmentDefsShipment
{
    return apiShipment($id, $barcode, null)->setSecondaryShipments($colli);
}

/**
 * @param array<int,array{number: string, carrier?: string, myParcelShipmentId?: int}> $tracks
 *
 * @return array{0: MagentoOrderCollection, 1: object, 2: ShipmentTracks} the collection, a recorder that
 *         keeps what was written to the tracks that already existed apart from what was written to the
 *         tracks this run created, and the ShipmentTracks mock
 */
function collectionWithTracks(string $incrementId, array $tracks, int $shipmentCount = 1): array
{
    $saved = new class {
        /** @var string[] numbers written to tracks that already existed */
        public array $numbers = [];
        /** @var array<string,mixed> data set on tracks that already existed, last write wins */
        public array $data = [];
        /** @var string[] numbers written to tracks created by this run */
        public array $createdNumbers = [];
        /** @var int[] every myparcel_consignment_id written, existing and created */
        public array $ids = [];
    };

    $makeTrack = static function (array $track, bool $isNew) use ($saved) {
        return recordingTrack(
            [
                'setTrackNumber' => static function ($number) use ($saved, $isNew): void {
                    if ($isNew) {
                        $saved->createdNumbers[] = $number;
                    } else {
                        $saved->numbers[] = $number;
                    }
                },
                'setData'        => static function ($key, $value) use ($saved): void {
                    $saved->data[$key] = $value;

                    if ('myparcel_consignment_id' === $key) {
                        $saved->ids[] = $value;
                    }
                },
            ],
            [
                'getCarrierCode' => $track['carrier'] ?? Carrier::CODE,
                'getTrackNumber' => $track['number'],
                'getData'        => static function (string $key) use ($track) {
                    return 'myparcel_consignment_id' === $key ? ($track['myParcelShipmentId'] ?? null) : null;
                },
            ]
        );
    };

    $order        = createOrder(['getIncrementId' => $incrementId]);
    $shipmentList = [];
    $tracksById   = [];

    // Each Magento shipment carries its own track rows, which is what the id-keyed map expresses.
    for ($i = 0; $i < $shipmentCount; $i++) {
        $shipmentId     = 123 + $i;
        $shipmentList[] = createShipment([
            'getOrder'    => $order,
            'getId'       => $shipmentId,
            'getEntityId' => $shipmentId,
        ]);

        $tracksById[$shipmentId] = array_map(static function (array $track) use ($makeTrack) {
            return $makeTrack($track, false);
        }, $tracks);
    }

    $shipmentTracks = shipmentTracksWith($tracksById, static function () use ($makeTrack) {
        return $makeTrack(['number' => TrackNumber::EMPTY], true);
    });

    return [orderCollectionOver($shipmentList, [ShipmentTracks::class => $shipmentTracks], [], [$order]), $saved, $shipmentTracks];
}
