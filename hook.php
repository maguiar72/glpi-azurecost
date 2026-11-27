<?php

use GlpiPlugin\Azurecost\Install;

function plugin_azurecost_install(): bool
{
    return Install::install();
}

function plugin_azurecost_uninstall(): bool
{
    return Install::uninstall();
}
