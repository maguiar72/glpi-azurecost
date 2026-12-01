<?php

use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Entities;

// Assigns each subscription (or imported account) to a GLPI entity, from the settings screen.
Session::checkRight(Config::RIGHT, UPDATE);

Entities::save($_POST);
Session::addMessageAfterRedirect(__('Entities saved.', 'azurecost'), false, INFO);
Html::back();
