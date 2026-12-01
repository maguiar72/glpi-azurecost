<?php

use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Link;

// Links or unlinks an Azure resource from the "Azure Cost" tab of a GLPI asset.
// Link::set() and Link::remove() check the right to update the asset.
Session::checkRight(Cost::$rightname, UPDATE);

try {
    if (isset($_POST['link'])) {
        Link::set((string) ($_POST['resource'] ?? ''), (string) ($_POST['itemtype'] ?? ''), (int) ($_POST['items_id'] ?? 0));
    } elseif (isset($_POST['unlink'])) {
        Link::remove((string) ($_POST['resource'] ?? ''));
    }
} catch (InvalidArgumentException $e) {
    Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
}
Html::back();
