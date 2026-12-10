<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Model\Settings\Blueprint;

/**
 * A fieldset on the settings form: a heading, an optional note and its fields, in order.
 */
final class Group
{
    private string $groupId;

    private string $label;

    private ?string $comment;

    /** @var Field[] */
    private array $fields;

    /** @param Field[] $fields */
    public function __construct(string $groupId, string $label, array $fields, ?string $comment = null)
    {
        $this->groupId = $groupId;
        $this->label   = $label;
        $this->fields  = array_values($fields);
        $this->comment = $comment;
    }

    /** @return Field[] */
    public function fields(): array
    {
        return $this->fields;
    }

    /** A copy without the fields the form hides at this scope. */
    public function shownAt(string $scopeName): self
    {
        return new self($this->groupId, $this->label, array_filter($this->fields, static function (Field $field) use ($scopeName): bool {
            return $field->isShownAt($scopeName);
        }), $this->comment);
    }

    public function isEmpty(): bool
    {
        return [] === $this->fields;
    }

    public function toArray(): array
    {
        return [
            'id'            => $this->groupId,
            'label'         => $this->label,
            'comment'       => $this->comment,
            'showInDefault' => true,
            'showInWebsite' => true,
            'showInStore'   => true,
            'fields'        => array_map(static function (Field $field): array {
                return $field->toArray();
            }, $this->fields),
        ];
    }
}
