<?php

/**
 * Who's Viewing plugin for GLPI - administrator settings.
 *
 * Only users allowed to update the GLPI general configuration (Super-Admin)
 * can open or change these settings. Regular users have nothing to configure:
 * they only see the indicator (when allowed).
 *
 * Access rule (evaluated separately for "see" and "shown"):
 *   allowed = plugin enabled   (capabilities: "see" and "shown")
 *             AND (active profile is selected OR user belongs to a selected group)
 *
 * @license GPLv3+
 */

namespace GlpiPlugin\Whoisviewing;

use Config;
use Html;
use Session;

class Settings
{
    public const CONTEXT = 'plugin:whoisviewing';

    public const CAP_SEE       = 'see';
    public const CAP_SHOWN = 'shown';

    private const KEYS = ['enabled', 'see_profiles', 'see_groups', 'shown_profiles', 'shown_groups'];

    /** @var array|null request cache */
    private static $cache = null;

    // ------------------------------------------------------------------
    // Read / write
    // ------------------------------------------------------------------

    public static function get(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $raw = Config::getConfigurationValues(self::CONTEXT, self::KEYS);

        self::$cache = [
            'enabled'            => (int) ($raw['enabled'] ?? 1) === 1,
            'see_profiles'       => self::decodeIds($raw['see_profiles'] ?? '[]'),
            'see_groups'         => self::decodeIds($raw['see_groups'] ?? '[]'),
            'shown_profiles' => self::decodeIds($raw['shown_profiles'] ?? '[]'),
            'shown_groups'   => self::decodeIds($raw['shown_groups'] ?? '[]'),
        ];
        return self::$cache;
    }

    public static function save(array $input): void
    {
        Config::setConfigurationValues(self::CONTEXT, [
            'enabled'            => empty($input['enabled']) ? 0 : 1,
            'see_profiles'       => self::encodeIds($input['see_profiles'] ?? []),
            'see_groups'         => self::encodeIds($input['see_groups'] ?? []),
            'shown_profiles' => self::encodeIds($input['shown_profiles'] ?? []),
            'shown_groups'   => self::encodeIds($input['shown_groups'] ?? []),
        ]);
        self::$cache = null;
    }

    /**
     * Default settings on first install: plugin enabled, every profile using
     * the standard (technician) interface can see and be shown. Self-service
     * profiles are left out so requesters are neither tracked nor shown.
     */
    public static function installDefaults(): void
    {
        global $DB;

        $existing = Config::getConfigurationValues(self::CONTEXT, ['enabled']);
        if (array_key_exists('enabled', $existing)) {
            return; // keep the administrator's choices on reinstall/upgrade
        }

        $central_profiles = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_profiles', 'WHERE' => ['interface' => 'central']]) as $row) {
            $central_profiles[] = (int) $row['id'];
        }

        self::save([
            'enabled'        => 1,
            'see_profiles'   => $central_profiles,
            'shown_profiles' => $central_profiles,
        ]);
    }

    public static function uninstall(): void
    {
        Config::deleteConfigurationValues(self::CONTEXT, self::KEYS);
    }

    // ------------------------------------------------------------------
    // Access checks (current session)
    // ------------------------------------------------------------------

    public static function userCan(string $cap): bool
    {
        if (!Session::getLoginUserID()) {
            return false;
        }

        $settings = self::get();
        if (!$settings['enabled']) {
            return false;
        }

        $profiles_id = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if (in_array($profiles_id, $settings[$cap . '_profiles'], true)) {
            return true;
        }

        $user_groups = array_map('intval', (array) ($_SESSION['glpigroups'] ?? []));
        return count(array_intersect($user_groups, $settings[$cap . '_groups'])) > 0;
    }

    public static function canSee(): bool
    {
        return self::userCan(self::CAP_SEE);
    }

    public static function canBeShown(): bool
    {
        return self::userCan(self::CAP_SHOWN);
    }

    public static function canConfigure(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    // ------------------------------------------------------------------
    // Configuration form
    // ------------------------------------------------------------------

    public static function showForm(): void
    {
        global $DB;

        $settings = self::get();

        $profiles = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_profiles', 'ORDER' => 'name']) as $row) {
            $profiles[(int) $row['id']] = Presence::plainText((string) $row['name']);
        }
        $groups = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_groups', 'ORDER' => 'completename']) as $row) {
            $groups[(int) $row['id']] = Presence::plainText((string) $row['completename']);
        }

        $e = [self::class, 'e'];

        echo "<div class='container-fluid'>";
        echo "<form method='post' action=''>";
        echo "<div class='card'>";
        echo "<div class='card-header'><h3 class='card-title'><i class='ti ti-eye me-2'></i>"
            . $e(__("Who's viewing settings", 'whoisviewing')) . "</h3></div>";
        echo "<div class='card-body'>";

        // Enable switch
        echo "<div class='form-check form-switch mb-4'>";
        echo "<input type='hidden' name='enabled' value='0'>";
        echo "<input class='form-check-input' type='checkbox' role='switch' id='wv_enabled' name='enabled' value='1'"
            . ($settings['enabled'] ? ' checked' : '') . ">";
        echo "<label class='form-check-label' for='wv_enabled'>" . $e(__("Enable “who's viewing”", 'whoisviewing')) . "</label>";
        echo "</div>";

        echo "<table class='table table-bordered align-middle'>";
        echo "<thead><tr><th style='width:22%'></th><th>" . $e(__('Profiles', 'whoisviewing')) . "</th><th>"
            . $e(__('Groups', 'whoisviewing')) . "</th></tr></thead><tbody>";

        echo "<tr><th>" . $e(__('Can see who is viewing', 'whoisviewing'))
            . "<div class='text-muted small fw-normal'>" . $e(__('The list of viewers is displayed to these users.', 'whoisviewing')) . "</div></th>";
        echo "<td>" . self::multiSelect('see_profiles', $profiles, $settings['see_profiles']) . "</td>";
        echo "<td>" . self::multiSelect('see_groups', $groups, $settings['see_groups']) . "</td></tr>";

        echo "<tr><th>" . $e(__('Is shown to others when viewing', 'whoisviewing'))
            . "<div class='text-muted small fw-normal'>" . $e(__('These users appear in the viewers list of others.', 'whoisviewing')) . "</div></th>";
        echo "<td>" . self::multiSelect('shown_profiles', $profiles, $settings['shown_profiles']) . "</td>";
        echo "<td>" . self::multiSelect('shown_groups', $groups, $settings['shown_groups']) . "</td></tr>";

        echo "</tbody></table>";

        echo "<div class='alert alert-info mb-0'>"
            . $e(__('A user is allowed when their active profile OR one of their groups is selected. Leave both empty to allow nobody. The list is only shown on items the user is allowed to open, and only names are disclosed. Users cannot change these settings; only administrators with the right to update the general configuration can.', 'whoisviewing'))
            . "</div>";

        echo "</div>"; // card-body
        echo "<div class='card-footer text-end'>";
        echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
        echo "</div>";
        echo "</div>"; // card
        if (version_compare(GLPI_VERSION, '12.0.0-dev', '<')) {
            Html::closeForm(); // GLPI 10/11: adds the CSRF token field
        } else {
            echo '</form>';    // GLPI 12+: CSRF checked from browser headers, no token field
        }
        echo "</div>";

        // Progressive enhancement with GLPI's bundled select2 (escapes text by default).
        echo Html::scriptBlock(
            "$(function () { if ($.fn.select2) { $('select.whoisviewing-multiselect').select2({ width: '100%' }); } });"
        );
    }

    /**
     * Native multi-select whose labels and values are escaped here, so the
     * output is safe whatever the GLPI version.
     *
     * @param array<int, string> $options id => plain text label
     * @param int[]              $selected
     */
    private static function multiSelect(string $name, array $options, array $selected): string
    {
        // Field names are internal constants, never user input.
        $html = "<input type='hidden' name='" . self::e($name) . "[]' value='0'>"
            . "<select multiple size='6' class='form-select whoisviewing-multiselect' name='"
            . self::e($name) . "[]'>";
        foreach ($options as $id => $label) {
            $html .= "<option value='" . (int) $id . "'"
                . (in_array((int) $id, $selected, true) ? ' selected' : '')
                . ">" . self::e($label) . "</option>";
        }
        return $html . "</select>";
    }

    /**
     * HTML-escapes a plain text value for element content and quoted attributes.
     */
    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function decodeIds($value): array
    {
        $ids = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($ids)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', $ids), static function ($id) {
            return $id > 0;
        })));
    }

    private static function encodeIds($value): string
    {
        return json_encode(self::decodeIds(is_array($value) ? $value : []));
    }
}
