<?php

declare(strict_types=1);

use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use MyParcelNL\Magento\Model\Shipment\ShipmentOption;
use MyParcelNL\Magento\Service\ProductAttributes;
use MyParcelNL\Magento\Service\ShipmentOptionsResolver;

/**
 * The product tier of the age check, which DefaultOptions::hasOptionSet() reads between the
 * checkout's choice and the carrier setting.
 *
 * Null is the tier's "no opinion" and the caller depends on it: a false where nothing was set
 * silences the carrier default below it. These cases pin all three answers against a quote whose
 * products disagree, which the same-value-everywhere cases cannot reach.
 *
 * @param array<int,string> $values product id => stored myparcel_age_check value
 */
function ageCheckProductTierQuote(array $values, ?array &$loads = null): array
{
    $rows       = array_map(static fn(string $value): array => ['myparcel_age_check' => $value], $values);
    $collection = productCollectionFor($rows, $loads);

    $objectManager = Mockery::mock(ObjectManagerInterface::class);
    $objectManager->shouldReceive('create')->with(ProductCollection::class)->andReturn($collection);

    // One reader for the request, as di gives the resolver: a reader per call memoised nothing.
    $objectManager->shouldReceive('get')
                  ->with(ProductAttributes::class)
                  ->andReturn(new ProductAttributes($objectManager));

    ObjectManager::setInstance($objectManager);

    return array_map(static fn(int $productId) => quoteItemFor($productId), array_keys($values));
}

/** The tier's answer, through the shared reader that ageCheckProductTierQuote() registers. */
function productAgeCheck(array $items): ?bool
{
    return ShipmentOptionsResolver::getOptionFromProducts(
        $items,
        ObjectManager::getInstance()->get(ProductAttributes::class),
        ShipmentOption::AGE_CHECK
    );
}

it('is on when any product says so, even behind one that says no', function () {
    $items = ageCheckProductTierQuote([7 => '0', 9 => '1']);

    expect(productAgeCheck($items))->toBeTrue();
});

it('is off when every product that speaks says no', function () {
    $items = ageCheckProductTierQuote([7 => '0', 9 => '0']);

    expect(productAgeCheck($items))->toBeFalse();
});

it('has no opinion when no product carries the attribute', function () {
    // Not false: false is an opinion, and it would stop the carrier default from ever being read.
    $items = ageCheckProductTierQuote([7 => '', 9 => '']);

    expect(productAgeCheck($items))->toBeNull();
});

it('has no opinion about an empty quote', function () {
    expect(productAgeCheck(ageCheckProductTierQuote([])))->toBeNull();
});

it('reads the whole quote in one load', function () {
    $items = ageCheckProductTierQuote([7 => '0', 9 => '0', 11 => '0'], $loads);

    productAgeCheck($items);

    expect($loads)->toHaveCount(1)
        ->and($loads[0])->toBe([7, 9, 11]);
});

it('has no opinion about an option that is not a forced option', function () {
    // priority_delivery is a product attribute too, but no product forces it on the shipment.
    $attributes = productAttributesFor([7 => ['myparcel_priority_delivery' => '1']]);

    expect(ShipmentOptionsResolver::getOptionFromProducts(
        [quoteItemFor(7)],
        $attributes,
        ShipmentOption::PRIORITY_DELIVERY
    ))->toBeNull();
});
