<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Settings;

/**
 * The HTML id and form name of a config path in the module's own settings form.
 *
 * The name is the module's format: Observer\ConfigChange reads it back with getParam('config').
 */
class ConfigFormField
{
    /** Get the HTML id of the field: the path with each slash replaced by an underscore. */
    public static function getHtmlId(string $path): string
    {
        return str_replace('/', '_', $path);
    }

    /** Get the form name of the field, as config[<path>]. */
    public static function getName(string $path): string
    {
        return sprintf('config[%s]', $path);
    }
}
