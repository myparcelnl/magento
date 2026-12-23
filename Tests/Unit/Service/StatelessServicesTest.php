<?php

declare(strict_types=1);

use MyParcelNL\Magento\Service\AccountSettings\AccountLookup;
use MyParcelNL\Magento\Service\AccountSettings\MailboxInternational;
use MyParcelNL\Magento\Service\CartShippingRules;
use MyParcelNL\Magento\Service\CheckoutCarrierSettings;
use MyParcelNL\Magento\Service\Export\OrderV1Export;
use MyParcelNL\Magento\Service\Export\OrderV1Recipients;
use MyParcelNL\Magento\Service\Export\NewShipmentExport;
use MyParcelNL\Magento\Service\Export\OrderGridExport;
use MyParcelNL\Magento\Service\Export\ReturnLabelMails;
use MyParcelNL\Magento\Service\PackageTypeResolver;
use MyParcelNL\Magento\Service\Settings\InsuranceAmountField;
use MyParcelNL\Magento\Service\Settings\WeightTypeNoteText;
use MyParcelNL\Magento\Service\ShippingMethodDetails;
use MyParcelNL\Magento\Service\TrackTrace\OrderV1Client;
use MyParcelNL\Magento\Service\TrackTrace\GridCell;
use MyParcelNL\Magento\Service\TrackTrace\OrderV1BarcodeUpdate;
use MyParcelNL\Magento\Service\TrackTrace\ShipmentTracks;
use MyParcelNL\Magento\Service\TrackTrace\StatusOrderSelection;
use MyParcelNL\Magento\Service\Dating;
use MyParcelNL\Magento\Service\ShipmentOptions\OrderOptionsWriter;

/** DI shares one instance of each of these services, so each may hold its injected collaborators only. */
$statelessServices = [
    PackageTypeResolver::class        => [PackageTypeResolver::class],
    CartShippingRules::class          => [CartShippingRules::class],
    CheckoutCarrierSettings::class    => [CheckoutCarrierSettings::class],
    ShippingMethodDetails::class      => [ShippingMethodDetails::class],
    ShipmentTracks::class             => [ShipmentTracks::class],
    ReturnLabelMails::class           => [ReturnLabelMails::class],
    OrderV1Export::class              => [OrderV1Export::class],
    NewShipmentExport::class          => [NewShipmentExport::class],
    OrderGridExport::class            => [OrderGridExport::class],
    OrderV1Recipients::class          => [OrderV1Recipients::class],
    StatusOrderSelection::class       => [StatusOrderSelection::class],
    OrderV1BarcodeUpdate::class       => [OrderV1BarcodeUpdate::class],
    OrderV1Client::class              => [OrderV1Client::class],
    MailboxInternational::class       => [MailboxInternational::class],
    AccountLookup::class              => [AccountLookup::class],
    GridCell::class                   => [GridCell::class],
    InsuranceAmountField::class       => [InsuranceAmountField::class],
    WeightTypeNoteText::class         => [WeightTypeNoteText::class],
    OrderOptionsWriter::class         => [OrderOptionsWriter::class],
    Dating::class                     => [Dating::class],
];

it('holds no property that is not an injected collaborator', function (string $class) {
    $reflection  = new ReflectionClass($class);
    $constructor = $reflection->getConstructor();
    $injected    = array_map(
        static fn(ReflectionParameter $parameter): string => $parameter->getName(),
        $constructor ? $constructor->getParameters() : []
    );
    $declared = array_map(
        static fn(ReflectionProperty $property): string => $property->getName(),
        array_filter(
            $reflection->getProperties(),
            static fn(ReflectionProperty $property): bool => $property->getDeclaringClass()->getName() === $class
        )
    );

    expect(array_values(array_diff($declared, $injected)))->toBe([]);
})->with($statelessServices);

it('declares no static property', function (string $class) {
    $static = array_map(
        static fn(ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass($class))->getProperties(ReflectionProperty::IS_STATIC)
    );

    expect($static)->toBe([]);
})->with($statelessServices);

it('offers no public setter', function (string $class) {
    $setters = array_values(array_filter(
        array_map(
            static fn(ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC)
        ),
        static fn(string $name): bool => str_starts_with($name, 'set')
    ));

    expect($setters)->toBe([]);
})->with($statelessServices);
