<?php

namespace GlpiPlugin\Azurecost\Compat;

// GLPI 12 gave CommonGLPI::$rightname a type and GLPI 11 did not; PHP requires a redeclaration to
// match, so the base class of the plugin items is declared for the running version.
if (version_compare(GLPI_VERSION, '12.0.0-dev', '>=')) {
    abstract class GlpiItem extends \CommonGLPI
    {
        public static string $rightname = 'plugin_azurecost_cost';
    }
} else {
    abstract class GlpiItem extends \CommonGLPI
    {
        public static $rightname = 'plugin_azurecost_cost';
    }
}
