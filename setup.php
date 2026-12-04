<?php

/**
 * -------------------------------------------------------------------------
 * Who's Viewing plugin for GLPI
 * -------------------------------------------------------------------------
 * Shows, at the top of a Ticket / Problem / Change, who else currently has
 * it open ("Also viewing: JD BS"), so two technicians don't work the same
 * ticket at the same time.
 *
 * Compatible with GLPI 10.0.x, 11.x and 12.x. Uses plugin hooks only:
 * no GLPI core file is modified.
 *
 * @license GPLv3+
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Whoisviewing\Settings;

define('PLUGIN_WHOISVIEWING_VERSION', '1.1.0');
define('PLUGIN_WHOISVIEWING_MIN_GLPI', '10.0.0');
// "max" is exclusive in GLPI requirement checks.
define('PLUGIN_WHOISVIEWING_MAX_GLPI', '12.99.99');

function plugin_init_whoisviewing()
{
    global $PLUGIN_HOOKS;

    // GLPI 10 needs this flag; GLPI 11+ always enforces CSRF.
    $PLUGIN_HOOKS['csrf_compliant']['whoisviewing'] = true;

    if (!Plugin::isPluginActive('whoisviewing')) {
        return;
    }

    // Settings page (Setup > Plugins > wrench icon), administrators only.
    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS['config_page']['whoisviewing'] = 'front/config.form.php';
    }

    // Assets are only sent to users the administrator allowed.
    if (Settings::canSee() || Settings::canBeShown()) {
        // GLPI 11+ serves the plugin "public/" dir at the plugin root URL.
        $prefix = version_compare(GLPI_VERSION, '11.0.0-dev', '>=') ? '' : 'public/';

        $PLUGIN_HOOKS['add_javascript']['whoisviewing'][] = $prefix . 'js/whoisviewing.js';
        $PLUGIN_HOOKS['add_css']['whoisviewing'][]        = $prefix . 'css/whoisviewing.css';
    }
}

function plugin_version_whoisviewing()
{
    return [
        'name'         => __("Who's viewing", 'whoisviewing'),
        'version'      => PLUGIN_WHOISVIEWING_VERSION,
        'author'       => "Who's Viewing contributors",
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_WHOISVIEWING_MIN_GLPI,
                'max' => PLUGIN_WHOISVIEWING_MAX_GLPI,
            ],
            'php'  => ['min' => '7.4'],
        ],
    ];
}

function plugin_whoisviewing_check_prerequisites()
{
    return true;
}

function plugin_whoisviewing_check_config($verbose = false)
{
    return true;
}
