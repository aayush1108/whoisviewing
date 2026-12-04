<?php

/**
 * Who's Viewing plugin for GLPI - administrator configuration page.
 * Reachable from Setup > Plugins > Who's viewing (wrench icon).
 *
 * @license GPLv3+
 */

use GlpiPlugin\Whoisviewing\Settings;

// GLPI 11+ boots the kernel before legacy scripts; GLPI 10 needs includes.php.
if (!defined('GLPI_ROOT')) {
    include __DIR__ . '/../../../inc/includes.php';
}

// Only administrators allowed to change the general configuration.
Session::checkRight('config', UPDATE);

if (isset($_POST['update'])) {
    Settings::save($_POST);
    Session::addMessageAfterRedirect(__('Settings saved', 'whoisviewing'), true, INFO);
    Html::back();
    return;
}

Html::header(__("Who's viewing", 'whoisviewing'), $_SERVER['PHP_SELF'], 'config', 'plugin');
Settings::showForm();
Html::footer();
