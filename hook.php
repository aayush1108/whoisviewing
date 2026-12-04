<?php

/**
 * Who's Viewing plugin for GLPI - install / uninstall hooks.
 *
 * @license GPLv3+
 */

use GlpiPlugin\Whoisviewing\Presence;
use GlpiPlugin\Whoisviewing\Settings;

function plugin_whoisviewing_install()
{
    $migration = new Migration(PLUGIN_WHOISVIEWING_VERSION);

    Presence::install($migration);
    Settings::installDefaults();

    $migration->executeMigration();

    return true;
}

function plugin_whoisviewing_uninstall()
{
    $migration = new Migration(PLUGIN_WHOISVIEWING_VERSION);

    Presence::uninstall($migration);
    Settings::uninstall();

    return true;
}
