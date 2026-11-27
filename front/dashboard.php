<?php

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Panel;

Session::checkRight(Cost::$rightname, READ);

Html::header(Config::title(), '', Config::menuSection(), Cost::class);
TemplateRenderer::getInstance()->display('@azurecost/dashboard.html.twig', Panel::context());
Html::footer();
