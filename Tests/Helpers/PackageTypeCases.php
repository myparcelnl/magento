<?php

declare(strict_types=1);

use MyParcelNL\Magento\Model\Shipment\Capabilities\WeightRange;
use MyParcelNL\Magento\Model\Shipment\PackageType;
use MyParcelNL\Magento\Model\Shipment\PackageTypeCandidates;
use MyParcelNL\Magento\Model\Source\WeightType;
use MyParcelNL\Magento\Service\AccountSettings\MailboxInternational;
use MyParcelNL\Magento\Service\Config;
use MyParcelNL\Magento\Service\PackageTypeResolver;
use MyParcelNL\Magento\Service\Weight;

/**
 * One table of package-type decisions. The expected values pin the resolver's behaviour, so a change
 * to one is a behaviour change.
 *
 * Each case:
 *   items        - qty, weight and the product's MyParcel attributes, without the myparcel_ prefix.
 *                  An attribute left out has no row at all, which is not the same as a row holding '0'.
 *   country      - the destination, which decides mailbox and digital stamp eligibility.
 *   carrier      - module carrier name; its config path is derived.
 *   groups       - the carrier's config groups, exactly as Magento stores them. A group read whole
 *                  and a child read by path are the same tree, so the driver resolves both from this.
 *   weightType   - myparcelnl_magento_general/print/weight_indication.
 *   allowed      - what capabilities plus the forced options allow, before config is consulted.
 *   maxWeights   - the capability weight maximum in grams per package type; null sets no limit.
 *   minWeights   - the capability weight minimum in grams per package type; null sets no limit.
 *   emptyWeights - the empty package weight in grams per package type, which the export adds.
 *   account      - the account's general settings, for postnl mailbox international.
 *   expected     - the package type the resolver must answer.
 *
 * @return array<string, array<string, mixed>>
 */
function packageTypeCases(): array
{
    $allActive = [
        'mailbox'       => ['active' => '1', 'weight' => '2000'],
        'digital_stamp' => ['active' => '1'],
        'package_small' => ['active' => '1', 'weight' => '2000'],
    ];
    $all  = ['digital_stamp' => true, 'mailbox' => true, 'package_small' => true];
    $none = ['digital_stamp' => false, 'mailbox' => false, 'package_small' => false];

    $case = static function (array $overrides) use ($allActive, $all): array {
        return array_replace([
            'items'        => [],
            'country'      => 'NL',
            'carrier'      => 'postnl',
            'groups'       => $allActive,
            'weightType'   => WeightType::GRAM,
            'allowed'      => $all,
            'maxWeights'   => ['digital_stamp' => 2000, 'mailbox' => 2000, 'package_small' => 2000],
            'minWeights'   => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => null],
            'emptyWeights' => [],
            'account'      => ['postnl_mailbox_international' => false],
            'expected'     => PackageType::PACKAGE_NAME,
        ], $overrides);
    };

    $item = static function (float $qty, float $weight, array $attributes = []): array {
        return ['qty' => $qty, 'weight' => $weight, 'attributes' => $attributes];
    };

    $mailboxOnly      = ['digital_stamp' => false, 'mailbox' => true, 'package_small' => false];
    $packageSmallOnly = ['digital_stamp' => false, 'mailbox' => false, 'package_small' => true];
    $noPackageSmall   = ['digital_stamp' => true, 'mailbox' => true, 'package_small' => false];

    return [
        'a cart that qualifies for everything ships as a digital stamp' => $case([
            'items'    => [$item(1.0, 1.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '1'])],
            'expected' => PackageType::DIGITAL_STAMP_NAME,
        ]),

        'one item that is not a digital stamp drops the whole cart to mailbox' => $case([
            // Two per mailbox each, so the pair fills exactly one and the percentage lands on 100.
            'items'    => [
                $item(1.0, 1.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '2']),
                $item(1.0, 1.0, ['fit_in_mailbox' => '2']),
            ],
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'a mailbox percentage above 100 falls through to package small' => $case([
            'items'    => [$item(2.0, 1.0, ['fit_in_mailbox' => '1'])],
            'expected' => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'no candidate at all leaves the fallback package' => $case([
            'items'    => [$item(1.0, 1.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '1'])],
            'allowed'  => $none,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'fit_in_mailbox of -1 rules the mailbox out' => $case([
            'items'    => [$item(1.0, 1.0, ['fit_in_mailbox' => '-1'])],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'fit_in_mailbox of 0 derives the count from the weight' => $case([
            // 2000 / 1000 = two per mailbox, so two of them fill exactly one.
            'items'    => [$item(2.0, 1000.0, ['fit_in_mailbox' => '0'])],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'fit_in_mailbox of 0 counts its derived share toward a full mailbox' => $case([
            // 1000 g is half a mailbox, so with a whole one beside it the cart is 150% full.
            'items'    => [
                $item(1.0, 1000.0, ['fit_in_mailbox' => '0']),
                $item(1.0, 1.0, ['fit_in_mailbox' => '1']),
            ],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'fit_in_mailbox of 0 rounds the derived count down' => $case([
            // 2000 / 1200 rounds down to one per mailbox, so with a half one beside it the cart is 150% full.
            'items'    => [
                $item(1.0, 1200.0, ['fit_in_mailbox' => '0']),
                $item(1.0, 1.0, ['fit_in_mailbox' => '2']),
            ],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'the items after one that rules the mailbox out still count' => $case([
            'items'    => [
                $item(1.0, 1.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1']),
                $item(1.0, 1.0, ['fit_in_mailbox' => '1']),
            ],
            'expected' => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'an item with qty below one does not stop the items after it from counting' => $case([
            'items'    => [
                $item(0.5, 1.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '1']),
                $item(1.0, 1.0, ['fit_in_mailbox' => '1']),
            ],
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'fit_in_mailbox of 0 on a weightless item leaves the percentage alone' => $case([
            'items'    => [$item(1.0, 0.0, ['fit_in_mailbox' => '0'])],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'a product with no fit_in_mailbox row reads as 0, so the weight decides' => $case([
            'items'    => [$item(2.0, 1000.0)],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'a product with no fit_in_mailbox row counts its derived share toward a full mailbox' => $case([
            'items'    => [
                $item(1.0, 1000.0),
                $item(1.0, 1.0, ['fit_in_mailbox' => '1']),
            ],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'an item with qty below one contributes neither weight nor percentage' => $case([
            'items'    => [
                $item(0.5, 5000.0, ['fit_in_mailbox' => '-1']),
                $item(1.0, 1.0, ['fit_in_mailbox' => '1']),
            ],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'a cart past a full mailbox still sums its weight for package small' => $case([
            'items'    => [
                $item(3.0, 1.0, ['fit_in_mailbox' => '1']),
                $item(1.0, 2.0, ['fit_in_mailbox' => '1']),
            ],
            'groups'   => [
                'mailbox'       => ['active' => '1', 'weight' => '2000'],
                'digital_stamp' => ['active' => '1'],
                'package_small' => ['active' => '1', 'weight' => '4'],
            ],
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a kilo weight type reads the configured mailbox weight as kilos' => $case([
            'items'      => [$item(1.0, 1.2, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '1.5']],
            'weightType' => WeightType::KILO,
            'allowed'    => $mailboxOnly,
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'a kilo weight type reads a decimal comma in the configured weight' => $case([
            'items'      => [$item(1.0, 1.2, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '1,5']],
            'weightType' => WeightType::KILO,
            'allowed'    => $mailboxOnly,
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'a kilo weight type refuses a cart above the configured kilos' => $case([
            'items'      => [$item(1.0, 2.5, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '2']],
            'weightType' => WeightType::KILO,
            'allowed'    => $mailboxOnly,
            'expected'   => PackageType::PACKAGE_NAME,
        ]),

        'a kilo weight type with no configured weight reads the capability maximum in kilos' => $case([
            'items'      => [$item(1.0, 1.9, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '']],
            'weightType' => WeightType::KILO,
            'allowed'    => $mailboxOnly,
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'a kilo weight type with no configured weight refuses a cart above the capability maximum' => $case([
            'items'      => [$item(1.0, 2.1, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '']],
            'weightType' => WeightType::KILO,
            'allowed'    => $mailboxOnly,
            'expected'   => PackageType::PACKAGE_NAME,
        ]),

        'a gram weight type with no configured weight falls back to the capability maximum' => $case([
            'items'    => [$item(1.0, 1500.0, ['fit_in_mailbox' => '1'])],
            'groups'   => ['mailbox' => ['active' => '1', 'weight' => '']],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'a gram weight type with no configured weight refuses a cart above the capability maximum' => $case([
            'items'    => [$item(1.0, 2001.0, ['fit_in_mailbox' => '1'])],
            'groups'   => ['mailbox' => ['active' => '1', 'weight' => '']],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a cart of exactly the mailbox maximum is a mailbox' => $case([
            'items'    => [$item(1.0, 2000.0, ['fit_in_mailbox' => '1'])],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'package small with no configured weight falls back to the capability maximum' => $case([
            'items'    => [$item(1.0, 1999.0)],
            'groups'   => ['package_small' => ['active' => '1', 'weight' => '']],
            'allowed'  => $packageSmallOnly,
            'expected' => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'package small with no configured weight refuses a cart above the capability maximum' => $case([
            'items'    => [$item(1.0, 2001.0)],
            'groups'   => ['package_small' => ['active' => '1', 'weight' => '']],
            'allowed'  => $packageSmallOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a cart of exactly the package small maximum is a package small' => $case([
            'items'    => [$item(1.0, 2000.0)],
            'allowed'  => $packageSmallOnly,
            'expected' => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'a configured mailbox weight above the capability maximum does not raise it' => $case([
            'items'    => [$item(1.0, 2500.0, ['fit_in_mailbox' => '1'])],
            'groups'   => ['mailbox' => ['active' => '1', 'weight' => '3000']],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a configured mailbox weight with a thousands separator reads as whole grams' => $case([
            'items'    => [$item(1.0, 1200.0, ['fit_in_mailbox' => '1'])],
            'groups'   => ['mailbox' => ['active' => '1', 'weight' => '1 500']],
            'allowed'  => $mailboxOnly,
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'a configured package small weight below the capability maximum lowers it' => $case([
            'items'    => [$item(1.0, 1500.0)],
            'groups'   => ['package_small' => ['active' => '1', 'weight' => '1000']],
            'allowed'  => $packageSmallOnly,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'without a capability maximum or a configured weight, any weight fits a mailbox' => $case([
            'items'      => [$item(1.0, 5000.0, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '']],
            'allowed'    => $mailboxOnly,
            'maxWeights' => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => null],
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'without a capability maximum, a product with no fit_in_mailbox takes no share by weight' => $case([
            'items'      => [$item(3.0, 5000.0)],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '']],
            'allowed'    => $mailboxOnly,
            'maxWeights' => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => null],
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'without a capability maximum, the configured weight still limits the mailbox' => $case([
            'items'      => [$item(1.0, 2500.0, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '2000']],
            'allowed'    => $mailboxOnly,
            'maxWeights' => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => null],
            'expected'   => PackageType::PACKAGE_NAME,
        ]),

        'a cart below the capability minimum of the mailbox is not a mailbox' => $case([
            'items'      => [$item(1.0, 50.0, ['fit_in_mailbox' => '1'])],
            'allowed'    => $mailboxOnly,
            'minWeights' => ['digital_stamp' => null, 'mailbox' => 100, 'package_small' => null],
            'expected'   => PackageType::PACKAGE_NAME,
        ]),

        'a cart of exactly the capability minimum of the mailbox is a mailbox' => $case([
            'items'      => [$item(1.0, 100.0, ['fit_in_mailbox' => '1'])],
            'allowed'    => $mailboxOnly,
            'minWeights' => ['digital_stamp' => null, 'mailbox' => 100, 'package_small' => null],
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'a cart below the capability minimum of package small is not a package small' => $case([
            'items'      => [$item(1.0, 50.0)],
            'allowed'    => $packageSmallOnly,
            'minWeights' => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => 100],
            'expected'   => PackageType::PACKAGE_NAME,
        ]),

        'a kilo weight type reads the capability minimum in kilos' => $case([
            'items'      => [$item(1.0, 0.05, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '']],
            'weightType' => WeightType::KILO,
            'allowed'    => $mailboxOnly,
            'minWeights' => ['digital_stamp' => null, 'mailbox' => 100, 'package_small' => null],
            'expected'   => PackageType::PACKAGE_NAME,
        ]),

        'a kilo weight type accepts a cart above the capability minimum in kilos' => $case([
            'items'      => [$item(1.0, 0.15, ['fit_in_mailbox' => '1'])],
            'groups'     => ['mailbox' => ['active' => '1', 'weight' => '']],
            'weightType' => WeightType::KILO,
            'allowed'    => $mailboxOnly,
            'minWeights' => ['digital_stamp' => null, 'mailbox' => 100, 'package_small' => null],
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'postnl abroad may use a mailbox when the account allows it' => $case([
            'items'    => [$item(1.0, 1.0, ['fit_in_mailbox' => '1'])],
            'country'  => 'DE',
            'groups'   => ['mailbox' => ['active' => '1', 'international_active' => '1', 'weight' => '2000']],
            'allowed'  => $mailboxOnly,
            'account'  => ['postnl_mailbox_international' => true],
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'postnl abroad may not use a mailbox when the account forbids it' => $case([
            'items'    => [$item(1.0, 1.0, ['fit_in_mailbox' => '1'])],
            'country'  => 'DE',
            'groups'   => ['mailbox' => ['active' => '1', 'international_active' => '1', 'weight' => '2000']],
            'allowed'  => $mailboxOnly,
            'account'  => ['postnl_mailbox_international' => false],
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a carrier abroad gets no mailbox on the flag of another carrier' => $case([
            'items'    => [$item(1.0, 1.0, ['fit_in_mailbox' => '1'])],
            'country'  => 'DE',
            'carrier'  => 'dpd',
            'groups'   => ['mailbox' => ['active' => '1', 'international_active' => '1', 'weight' => '2000']],
            'allowed'  => $mailboxOnly,
            'account'  => ['postnl_mailbox_international' => true],
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'another carrier abroad may use a mailbox when its own flag is on' => $case([
            'items'    => [$item(1.0, 1.0, ['fit_in_mailbox' => '1'])],
            'country'  => 'DE',
            'carrier'  => 'dpd',
            'groups'   => ['mailbox' => ['active' => '1', 'international_active' => '1', 'weight' => '2000']],
            'allowed'  => $mailboxOnly,
            'account'  => ['dpd_mailbox_international' => true],
            'expected' => PackageType::MAILBOX_NAME,
        ]),

        'a mailbox off at home is off abroad, whatever the international toggle says' => $case([
            'items'    => [$item(1.0, 0.0, ['fit_in_mailbox' => '1'])],
            'country'  => 'DE',
            'groups'   => ['mailbox' => ['active' => '0', 'international_active' => '1', 'weight' => '2000']],
            'allowed'  => $mailboxOnly,
            'account'  => ['postnl_mailbox_international' => true],
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a mailbox on at home stays off abroad without the international toggle' => $case([
            'items'    => [$item(1.0, 1.0, ['fit_in_mailbox' => '1'])],
            'country'  => 'DE',
            'groups'   => ['mailbox' => ['active' => '1', 'international_active' => '0', 'weight' => '2000']],
            'allowed'  => $mailboxOnly,
            'account'  => ['postnl_mailbox_international' => true],
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a weightless cart fits a digital stamp' => $case([
            'items'    => [$item(1.0, 0.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'expected' => PackageType::DIGITAL_STAMP_NAME,
        ]),

        'a weightless cart counts as the default weight against the digital stamp maximum' => $case([
            'items'      => [$item(1.0, 0.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'maxWeights' => ['digital_stamp' => 500, 'mailbox' => 2000, 'package_small' => 2000],
            'expected'   => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'a weightless cart counts as the default weight against the digital stamp minimum' => $case([
            'items'      => [$item(1.0, 0.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'minWeights' => ['digital_stamp' => 20, 'mailbox' => null, 'package_small' => null],
            'expected'   => PackageType::DIGITAL_STAMP_NAME,
        ]),

        'a weightless cart counts as the default weight against the mailbox minimum' => $case([
            'items'      => [$item(1.0, 0.0, ['fit_in_mailbox' => '1'])],
            'allowed'    => $mailboxOnly,
            'minWeights' => ['digital_stamp' => null, 'mailbox' => 50, 'package_small' => null],
            'expected'   => PackageType::MAILBOX_NAME,
        ]),

        'a weightless cart counts as the default weight against the package small minimum' => $case([
            'items'      => [$item(1.0, 0.0)],
            'allowed'    => $packageSmallOnly,
            'minWeights' => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => 50],
            'expected'   => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'the empty package weight counts against the digital stamp maximum, as in the export' => $case([
            'items'        => [$item(1.0, 1990.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'emptyWeights' => ['digital_stamp' => 20],
            'expected'     => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'a digital stamp of exactly the maximum with its empty package weight is a digital stamp' => $case([
            'items'        => [$item(1.0, 1980.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'emptyWeights' => ['digital_stamp' => 20],
            'expected'     => PackageType::DIGITAL_STAMP_NAME,
        ]),

        'the empty package weight counts against the mailbox maximum' => $case([
            'items'        => [$item(1.0, 1990.0, ['fit_in_mailbox' => '1'])],
            'allowed'      => $mailboxOnly,
            'emptyWeights' => ['mailbox' => 20],
            'expected'     => PackageType::PACKAGE_NAME,
        ]),

        'a mailbox of exactly the maximum with its empty package weight is a mailbox' => $case([
            'items'        => [$item(1.0, 1980.0, ['fit_in_mailbox' => '1'])],
            'allowed'      => $mailboxOnly,
            'emptyWeights' => ['mailbox' => 20],
            'expected'     => PackageType::MAILBOX_NAME,
        ]),

        'the empty package weight counts against the configured mailbox weight' => $case([
            'items'        => [$item(1.0, 1490.0)],
            'groups'       => ['mailbox' => ['active' => '1', 'weight' => '1500']],
            'allowed'      => $mailboxOnly,
            'emptyWeights' => ['mailbox' => 20],
            'expected'     => PackageType::PACKAGE_NAME,
        ]),

        'the empty mailbox takes room from a product that fits by weight' => $case([
            // Half the mailbox for the first product; 1000 g is more than half of the 1980 g left.
            'items'        => [$item(1.0, 10.0, ['fit_in_mailbox' => '2']), $item(1.0, 1000.0)],
            'allowed'      => $mailboxOnly,
            'emptyWeights' => ['mailbox' => 20],
            'expected'     => PackageType::PACKAGE_NAME,
        ]),

        'the empty package weight counts against the package small maximum' => $case([
            'items'        => [$item(1.0, 1990.0)],
            'allowed'      => $packageSmallOnly,
            'emptyWeights' => ['package_small' => 20],
            'expected'     => PackageType::PACKAGE_NAME,
        ]),

        'the empty package weight counts against the package small minimum' => $case([
            'items'        => [$item(1.0, 80.0)],
            'allowed'      => $packageSmallOnly,
            'minWeights'   => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => 100],
            'emptyWeights' => ['package_small' => 20],
            'expected'     => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'a digital stamp cart abroad is not a digital stamp' => $case([
            'items'    => [$item(1.0, 100.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'country'  => 'DE',
            'expected' => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'a digital stamp cart of exactly the capability maximum is a digital stamp' => $case([
            'items'    => [$item(1.0, 2000.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'expected' => PackageType::DIGITAL_STAMP_NAME,
        ]),

        'a digital stamp cart over the capability maximum is not a digital stamp' => $case([
            'items'    => [$item(1.0, 2001.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'a kilo weight type reads the digital stamp maximum in kilos' => $case([
            'items'      => [$item(1.0, 2.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'weightType' => WeightType::KILO,
            'expected'   => PackageType::DIGITAL_STAMP_NAME,
        ]),

        'a kilo weight type refuses a digital stamp cart above the maximum in kilos' => $case([
            'items'      => [$item(1.0, 2.1, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'weightType' => WeightType::KILO,
            'expected'   => PackageType::PACKAGE_NAME,
        ]),

        'without a capability maximum, a heavy digital stamp cart is a digital stamp' => $case([
            'items'      => [$item(1.0, 5000.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'maxWeights' => ['digital_stamp' => null, 'mailbox' => null, 'package_small' => null],
            'expected'   => PackageType::DIGITAL_STAMP_NAME,
        ]),

        'a digital stamp cart below the capability minimum is not a digital stamp' => $case([
            'items'      => [$item(1.0, 10.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'minWeights' => ['digital_stamp' => 20, 'mailbox' => null, 'package_small' => null],
            'expected'   => PackageType::PACKAGE_SMALL_NAME,
        ]),

        'an inactive digital stamp group takes digital stamp out of the candidates' => $case([
            'items'    => [$item(1.0, 0.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'groups'   => ['digital_stamp' => ['active' => '0']],
            'allowed'  => $noPackageSmall,
            'expected' => PackageType::PACKAGE_NAME,
        ]),

        'capabilities refusing a digital stamp beats the config that allows it' => $case([
            'items'    => [$item(1.0, 0.0, ['digital_stamp' => '1', 'fit_in_mailbox' => '-1'])],
            'allowed'  => ['digital_stamp' => false, 'mailbox' => true, 'package_small' => false],
            'expected' => PackageType::PACKAGE_NAME,
        ]),
    ];
}

/**
 * packageTypeCases() as a Pest dataset. Each case is wrapped in its own array, because Pest spreads
 * a dataset entry across the test's arguments and every driver wants the case whole.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function packageTypeDataset(): array
{
    return array_map(static fn(array $case): array => [$case], packageTypeCases());
}

/**
 * A case's allowed package types, as PackageTypeResolver::getCandidates() takes them. A case keys
 * its package types by name.
 *
 * @return array<string, bool>
 */
function packageTypeAllowed(array $case): array
{
    $allowed = [];

    foreach (PackageTypeCandidates::ALL as $packageType) {
        $allowed[$packageType] = $case['allowed'][$packageType];
    }

    return $allowed;
}

/**
 * A case's capability weight ranges, as PackageTypeResolver::resolve() takes them.
 *
 * @return array<string, WeightRange>
 */
function packageTypeWeightRanges(array $case): array
{
    $ranges = [];

    foreach (PackageTypeCandidates::ALL as $packageType) {
        $ranges[$packageType] = new WeightRange($case['minWeights'][$packageType], $case['maxWeights'][$packageType]);
    }

    return $ranges;
}

/** The carrier's config path for a case's carrier name. */
function packageTypeCarrierPath(string $carrier): string
{
    return Config::getCarrierPath($carrier);
}

/**
 * Get every config path a case answers, group reads and child reads alike. Magento resolves both
 * from one tree, so a driver must too.
 *
 * @return array<string, mixed>
 */
function packageTypeConfigMap(array $case): array
{
    $carrierPath = packageTypeCarrierPath($case['carrier']);
    $map         = [Config::XML_PATH_WEIGHT_TYPE => $case['weightType']];

    foreach ($case['emptyWeights'] ?? [] as $packageType => $grams) {
        $map[Config::XML_PATH_GENERAL . "empty_package_weight/{$packageType}"] = (string) $grams;
    }

    foreach ($case['groups'] as $group => $children) {
        $map[$carrierPath . $group] = $children;

        foreach ($children as $key => $value) {
            $map[$carrierPath . $group . '/' . $key] = $value;
        }
    }

    return $map;
}

/**
 * The product attribute rows a case describes, keyed by product id and prefixed the way the
 * collection stores them. Ids start at $firstId, so cases that share one ProductAttributes do not collide.
 *
 * @return array<int, array<string, string>>
 */
function packageTypeProductRows(array $items, int $firstId = 1): array
{
    $rows = [];

    foreach ($items as $index => $item) {
        $row = [];

        foreach ($item['attributes'] as $column => $value) {
            $row['myparcel_' . $column] = $value;
        }

        $rows[$firstId + $index] = $row;
    }

    return $rows;
}

/**
 * The quote items a case describes, numbered to match packageTypeProductRows().
 *
 * @return object[]
 */
function packageTypeQuoteItems(array $items, int $firstId = 1): array
{
    $quoteItems = [];

    foreach ($items as $index => $item) {
        $quoteItems[] = quoteItemFor($firstId + $index, $item['qty'], $item['weight']);
    }

    return $quoteItems;
}

/**
 * Create a resolver over this config and these product rows.
 *
 * @param callable(string, ?int): bool $isMailboxInternational answers MailboxInternational::isEnabledFor() per carrier and store id
 */
function createPackageTypeResolver(Config $config, array $rows, callable $isMailboxInternational): PackageTypeResolver
{
    $mailbox = Mockery::mock(MailboxInternational::class);
    $mailbox->shouldReceive('isEnabledFor')->andReturnUsing($isMailboxInternational);

    return new PackageTypeResolver($config, productAttributesFor($rows), new Weight($config), $mailbox);
}
