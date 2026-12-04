<?php

/**
 * Who's Viewing plugin for GLPI - AJAX endpoint.
 *
 * POST action=heartbeat&itemtype=Ticket&items_id=12&state=active|idle
 *      -> records presence (if allowed) and returns the other viewers
 * POST action=leave&itemtype=Ticket&items_id=12
 *      -> removes the caller's presence
 *
 * Security:
 *  - login required; the item must be readable by the current user (GLPI ACL)
 *  - POST only, CSRF-checked by GLPI core
 *    (GLPI 10/11: X-Glpi-Csrf-Token header; GLPI 12+: Sec-Fetch-Site/Origin headers)
 *  - itemtype whitelisted, ids cast to int, state whitelisted
 *  - a user can only write/delete their own presence; per-user row cap
 *  - responses expose display name + initials only (no ids, logins, emails)
 *  - JSON with nosniff and HTML-significant characters escaped
 *
 * @license GPLv3+
 */

use GlpiPlugin\Whoisviewing\Presence;
use GlpiPlugin\Whoisviewing\Settings;

// GLPI 11+ boots the kernel before legacy scripts; GLPI 10 needs includes.php.
if (!defined('GLPI_ROOT')) {
    include __DIR__ . '/../../../inc/includes.php';
}

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
Html::header_nocache();

Session::checkLoginUser();

$respond = static function (array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode(
        $payload,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
};

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $respond(['error' => 'POST required'], 405);
    return;
}

$action   = (string) ($_POST['action'] ?? '');
$itemtype = (string) ($_POST['itemtype'] ?? '');
$items_id = (int) ($_POST['items_id'] ?? 0);
$state    = (string) ($_POST['state'] ?? 'active');

if (!in_array($action, ['heartbeat', 'leave'], true) || !in_array($state, ['active', 'idle'], true)) {
    $respond(['error' => 'Bad request'], 400);
    return;
}
if (!Presence::isAllowedItemtype($itemtype) || $items_id <= 0) {
    $respond(['error' => 'Invalid item'], 400);
    return;
}

$users_id     = (int) Session::getLoginUserID();
$can_see      = Settings::canSee();
$can_be_shown = Settings::canBeShown();

// Release the session lock: frequent calls must never block other tabs.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// "leave" only ever deletes the caller's own row, always allowed.
if ($action === 'leave') {
    Presence::leave($itemtype, $items_id, $users_id);
    $respond(['ok' => true]);
    return;
}

if (!$can_see && !$can_be_shown) {
    $respond(['error' => 'Access denied'], 403);
    return;
}

$item = getItemForItemtype($itemtype);
if (!$item || !$item->can($items_id, READ)) {
    $respond(['error' => 'Access denied'], 403);
    return;
}

$recorded = false;
if ($can_be_shown) {
    $recorded = Presence::heartbeat($itemtype, $items_id, $users_id, $state === 'idle');
} else {
    // Not allowed to appear anymore (rights changed): make sure we vanish.
    Presence::leave($itemtype, $items_id, $users_id);
}

$viewers = $can_see ? Presence::getViewers($itemtype, $items_id, $users_id) : [];

$respond([
    'can_see'         => $can_see,
    'can_be_shown'    => $can_be_shown,
    'recorded'        => $recorded,
    'interval_active' => Presence::INTERVAL_ACTIVE,
    'interval_hidden' => Presence::INTERVAL_HIDDEN,
    'viewers'         => array_map(static function (array $v): array {
        return [
            'name'     => $v['name'],
            'initials' => $v['initials'],
            'color'    => $v['color'],
            'idle'     => $v['idle'],
            'since'    => $v['since'],
        ];
    }, $viewers),
]);
