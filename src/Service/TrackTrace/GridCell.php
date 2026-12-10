<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\TrackTrace;

/**
 * The track and trace cell of one order in the order grid. The grid binds the cell as HTML.
 */
class GridCell
{
    /** Unbinds the click event of the td around the barcode link, so a click opens the link and not the order. */
    private const SCRIPT_UNBIND_CLICK = "<script type='text/javascript'>jQuery('.myparcel-barcode-link').closest('td').unbind('click');</script>";

    private LinkResolver $links;

    public function __construct(LinkResolver $links)
    {
        $this->links = $links;
    }

    /**
     * Render the links of the order. Without links, a stored barcode list shows nothing, because
     * LinkResolver reads that list; any other stored value is escaped.
     *
     * @param array<int, array{number: string, url: string}> $links
     */
    public function render(array $links, ?string $storedValue): ?string
    {
        $html = $this->links->html($links);

        if ('' !== $html) {
            return $html . self::SCRIPT_UNBIND_CLICK;
        }

        if (null === $storedValue || null !== TrackNumber::barcodesFromOrderRow($storedValue)) {
            return null;
        }

        return htmlspecialchars($storedValue, ENT_QUOTES);
    }
}
