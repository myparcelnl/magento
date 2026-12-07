<?php

declare(strict_types=1);

/** @return array<string, array> every field of a sections array, keyed by path */
function fieldsByPath(array $sections): array
{
    $fields = [];

    foreach ($sections as $section) {
        foreach ($section['groups'] as $group) {
            foreach ($group['fields'] as $field) {
                $fields[$field['path']] = $field;
            }
        }
    }

    return $fields;
}
