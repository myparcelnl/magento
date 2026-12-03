<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Shipment;

use InvalidArgumentException;

/**
 * The package types one carrier may still ship a cart as, after the capabilities, the forced
 * options and the carrier's config toggles. Immutable, and without weights.
 *
 * PACKAGE_NAME is refused: it is the fallback for every cart, never a candidate.
 */
final class PackageTypeCandidates
{
    /** Every package type that can be a candidate. */
    public const ALL = [PackageType::DIGITAL_STAMP_NAME, PackageType::MAILBOX_NAME, PackageType::PACKAGE_SMALL_NAME];

    /** @var string[] */
    private array $names;

    /** @param string[] $names */
    private function __construct(array $names)
    {
        $this->names = $names;
    }

    /** Create a set that holds no package type. */
    public static function createEmpty(): self
    {
        return new self([]);
    }

    /** Get a copy of this set that also holds the package type. */
    public function extendWith(string $packageTypeName): self
    {
        if (PackageType::PACKAGE_NAME === $packageTypeName) {
            throw new InvalidArgumentException('package is the fallback, never a candidate');
        }

        return new self(array_merge($this->names, [$packageTypeName]));
    }

    /** Check whether the set holds the package type. */
    public function has(string $packageTypeName): bool
    {
        return in_array($packageTypeName, $this->names, true);
    }
}
