<?php

namespace GlpiPlugin\Azurecost\Compat;

// GLPI 12 gave CommonDBTM::$rightname a type and GLPI 11 did not; PHP requires a redeclaration to
// match, so the base class of the plugin items is declared for the running version.
if (version_compare(GLPI_VERSION, '12.0.0-dev', '>=')) {
    abstract class GlpiDbItem extends \CommonDBTM
    {
        public static string $rightname = 'plugin_azurecost_cost';
    }
} else {
    abstract class GlpiDbItem extends \CommonDBTM
    {
        public static $rightname = 'plugin_azurecost_cost';
    }
}
