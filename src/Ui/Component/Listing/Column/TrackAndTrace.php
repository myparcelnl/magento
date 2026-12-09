<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\TrackTrace\GridCell;
use MyParcelNL\Magento\Service\TrackTrace\LinkResolver;

class TrackAndTrace extends Column
{
    public const NAME          = 'track_number';
    public const VALUE_CONCEPT = Config::REQUEST_TYPE_CONCEPT;

    private LinkResolver $links;

    private GridCell $cell;

    public function __construct(
        ContextInterface   $context,
        UiComponentFactory $uiComponentFactory,
        LinkResolver       $links,
        GridCell           $cell,
        array              $components = [],
        array              $data = []
    )
    {
        parent::__construct($context, $uiComponentFactory, $components, $data);

        $this->links = $links;
        $this->cell  = $cell;
    }

    /**
     * Set column MyParcel barcode to order grid
     *
     * @param array $dataSource
     *
     * @return array
     */
    public function prepareDataSource(array $dataSource): array
    {
        parent::prepareDataSource($dataSource);

        if (! isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        $orderIds = array_filter(
            array_map(
                static fn(array $item): int => (int) ($item['entity_id'] ?? 0),
                $dataSource['data']['items']
            )
        );

        $linksByOrder = $this->links->forOrders($orderIds);
        $name         = $this->getData('name');

        foreach ($dataSource['data']['items'] as & $item) {
            $item[$name] = $this->cell->render(
                $linksByOrder[(int) ($item['entity_id'] ?? 0)] ?? [],
                $item[$name] ?? null
            );
        }

        return $dataSource;
    }
}
