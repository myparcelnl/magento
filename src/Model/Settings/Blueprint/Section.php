<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Settings\Blueprint;

/**
 * A tab on the settings form. A group without fields is dropped, so no tab shows an empty heading.
 */
final class Section
{
    private string $sectionId;

    private string $label;

    /** @var string[] */
    private array $labelArguments;

    /** @var Group[] */
    private array $groups;

    /**
     * @param Group[]  $groups
     * @param string[] $labelArguments the values of the %1, %2 placeholders in the label
     */
    public function __construct(string $sectionId, string $label, array $groups, array $labelArguments = [])
    {
        $this->sectionId      = $sectionId;
        $this->label          = $label;
        $this->labelArguments = $labelArguments;
        $this->groups         = array_values(array_filter($groups, static function (Group $group): bool {
            return ! $group->isEmpty();
        }));
    }

    /** @return Group[] */
    public function groups(): array
    {
        return $this->groups;
    }

    /** A copy without the fields the form hides at this scope, and without a group left empty. */
    public function shownAt(string $scopeName): self
    {
        return new self($this->sectionId, $this->label, array_map(static function (Group $group) use ($scopeName): Group {
            return $group->shownAt($scopeName);
        }, $this->groups), $this->labelArguments);
    }

    public function toArray(): array
    {
        return [
            'id'             => $this->sectionId,
            'label'          => $this->label,
            'labelArguments' => $this->labelArguments,
            'showInDefault'  => true,
            'showInWebsite'  => true,
            'showInStore'    => true,
            'groups'         => array_map(static function (Group $group): array {
                return $group->toArray();
            }, $this->groups),
        ];
    }
}
