<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Setup\Migrations;

use Magento\Config\Model\ResourceModel\Config\Data\CollectionFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * Deletes the stored `mailbox/pickup_mailbox` row of every carrier in Config::CARRIERS_XML_PATH_MAP.
 *
 * Nothing reads the value, and merchants could set it per scope, so rows can exist in every scope.
 * Idempotent.
 */
class RemovePickupMailboxRows
{
    private const FIELD = 'mailbox/pickup_mailbox';

    // The carrier prefixes are fixed here on purpose: a later change of the carrier map must not change
    // which rows the 6.0.0 step finds. Both UPS prefixes, so the order of the 6.0.0 steps does not matter.
    private const CARRIER_PREFIXES = [
        'myparcelnl_magento_postnl_settings/',
        'myparcelnl_magento_dhlforyou_settings/',
        'myparcelnl_magento_dhleuroplus_settings/',
        'myparcelnl_magento_dhlparcelconnect_settings/',
        'myparcelnl_magento_ups_settings/',
        'myparcelnl_magento_upsstandard_settings/',
        'myparcelnl_magento_dpd_settings/',
        'myparcelnl_magento_gls_settings/',
        'myparcelnl_magento_trunkrs_settings/',
    ];

    private CollectionFactory $collectionFactory;
    private WriterInterface   $configWriter;

    public function __construct(CollectionFactory $collectionFactory, WriterInterface $configWriter)
    {
        $this->collectionFactory = $collectionFactory;
        $this->configWriter      = $configWriter;
    }

    /** Delete the rows in every scope. */
    public function run(): void
    {
        $paths = array_map(static function (string $prefix): string {
            return $prefix . self::FIELD;
        }, self::CARRIER_PREFIXES);

        $items = $this->collectionFactory->create()
            ->addFieldToFilter('path', ['in' => $paths])
            ->getItems();

        foreach ($items as $row) {
            $this->configWriter->delete(
                (string) $row->getData('path'),
                (string) $row->getData('scope'),
                (int) $row->getData('scope_id')
            );
        }
    }
}
