<?php

namespace GlpiPlugin\Azurecost;

use CommonGLPI;
use Html;
use Profile;
use Session;

/** "Azure Cost" tab on the Profile form, to assign the rights of the plugin. */
class ProfileTab extends Profile
{
    public static function getTable($classname = null)
    {
        return 'glpi_profiles';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        return $item instanceof Profile && $item->getID()
            ? self::createTabEntry(Config::title(), 0, null, Cost::getIcon()) : '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php does not ask getTabNameForItem(): the content checks the right itself
        if ($item instanceof Profile && Session::haveRight('profile', READ)) {
            (new self())->showRights((int) $item->getID());
        }
        return true;
    }

    public function showRights(int $profiles_id): void
    {
        $profile = new Profile();
        $profile->getFromDB($profiles_id);
        $canedit = Session::haveRightsOr('profile', [CREATE, UPDATE, PURGE]);

        echo "<div class='spaced'>";
        if ($canedit) {
            echo "<form method='post' action='" . htmlescape(Profile::getFormURL()) . "'>";
        }
        $choices = [READ => __('Read'), UPDATE => __('Update')];
        $profile->displayRightsChoiceMatrix([
            ['rights' => $choices, 'field' => Cost::$rightname,
                'label' => __('Cost panel (update: budgets, commitments and asset links)', 'azurecost')],
            ['rights' => $choices, 'field' => Config::RIGHT,
                'label' => __('Plugin settings and data import', 'azurecost')],
        ], ['canedit' => $canedit, 'title' => Config::title()]);
        if ($canedit) {
            echo "<div class='center'>";
            echo Html::hidden('id', ['value' => $profiles_id]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo "</div>";
            Html::closeForm();
        }
        echo "</div>";
    }
}
