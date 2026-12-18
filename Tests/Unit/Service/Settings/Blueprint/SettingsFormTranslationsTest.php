<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\Settings\Blueprint\Generator;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Model\Shipment\DeliveryType;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Sdk\Services\Mapping\ApiMapperService;

/** Build the form for a contract that offers every carrier the SDK knows, with everything the module can set. */
function buildSettingsFormForEveryCarrier(): array
{
    $items = [];

    foreach (ApiMapperService::forCarrier()->allRows() as $row) {
        $v2Carrier = $row[ApiMapperService::COLUMN_V2_NAME] ?? null;

        if (! is_string($v2Carrier)) {
            continue;
        }

        $items[] = contractDefinitionItem([
            'carrier'       => $v2Carrier,
            'packageTypes'  => array_values(PackageType::V2_NAMES_MAP),
            'deliveryTypes' => array_values(DeliveryType::V2_NAMES_MAP),
            'options'       => array_fill_keys(array_map([ShipmentOption::class, 'toV2Name'], array_keys(ShipmentOption::DEFINITIONS)), []),
        ]);
    }

    return Generator::for(CapabilitySet::fromContractDefinitionItems($items), ['postnl'])->toArray()['sections'];
}

/** Get the msgid of every section, group and field text that dynamic_settings.phtml translates. */
function collectSettingsFormMsgids(array $sections): array
{
    $texts = [];

    foreach ($sections as $section) {
        $texts[] = $section['label'];

        foreach ($section['groups'] as $group) {
            array_push($texts, $group['label'] ?? null, $group['comment'] ?? null);

            foreach ($group['fields'] as $field) {
                array_push($texts, $field['label'] ?? null, $field['tooltip'] ?? null, $field['comment'] ?? null);
            }
        }
    }

    return array_values(array_unique(array_filter($texts, static fn ($text): bool => is_string($text) && '' !== $text)));
}

/** @return array<string, true> the msgids of one locale file */
function readLocaleMsgids(string $file): array
{
    $msgids = [];
    $handle = fopen($file, 'rb');

    while (false !== ($row = fgetcsv($handle, 0, ',', '"', '\\'))) {
        if (isset($row[0])) {
            $msgids[$row[0]] = true;
        }
    }

    fclose($handle);

    return $msgids;
}

// en_US.csv holds only the texts that differ from the source string, so it is left out.
dataset('locales', array_map('basename', array_filter(
    glob(__DIR__ . '/../../../../../i18n/*.csv'),
    static fn (string $file): bool => 'en_US.csv' !== basename($file)
)));

it('translates every text of the settings form', function (string $locale) {
    $msgids = readLocaleMsgids(__DIR__ . '/../../../../../i18n/' . $locale);

    $missing = array_values(array_filter(
        collectSettingsFormMsgids(buildSettingsFormForEveryCarrier()),
        static fn (string $text): bool => ! isset($msgids[$text])
    ));

    expect($missing)->toBe([]);
})->with('locales');
