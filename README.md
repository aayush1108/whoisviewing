# Who's Viewing for GLPI

Shows **who else has a Ticket, Problem or Change open right now**, at the top of the page, so two
technicians don't work on the same ticket at the same time.

| GLPI | Supported |
|------|-----------|
| 10.0.x | ✅ |
| 11.x | ✅ |
| 12.x | ✅ Adapted to GLPI 12 (no CSRF tokens: browser Sec-Fetch-Site/Origin check; PHP 8.3) |

**No GLPI core file is modified.** The plugin only uses official plugin hooks (`add_javascript`,
`add_css`, `config_page`) and its own files and table.

## Features

- Avatars with initials in the item header: *"Jane Doe and Bob Smith are also viewing this"*.
- Green dot = active, orange dot + faded = idle (tab hidden, or no mouse/keyboard for 5 min).
- Click it to see the full list with how long each person has been viewing.
- More than 5 viewers → "+N".
- Disappears automatically: closing the tab removes you right away; a crashed browser disappears after 45 s.
- One request every 10 s per open tab (30 s when the tab is hidden).

## Settings (administrators only)

**Setup → Plugins → Who's viewing** (wrench icon) — requires the *update general configuration* right.

| Setting | Effect |
|---------|--------|
| Enable | Global on/off switch. |
| **Can see who is viewing** — profiles / groups | These users see the viewers list. |
| **Is shown to others when viewing** — profiles / groups | These users appear in other people's list. |

A user is allowed when their **active profile OR one of their groups** is selected.
Defaults: all technician-interface (central) profiles; self-service users are neither tracked nor shown.
Regular users have nothing to configure.

## Database impact

| Table | What the plugin does |
|-------|----------------------|
| `glpi_plugin_whoisviewing_presences` (own table) | Create/read/write. Max 20 rows per user; rows expire after 45 s, purged after 5 min. |
| `glpi_configs` | 5 settings rows under context `plugin:whoisviewing`. |
| `glpi_profiles`, `glpi_groups`, `glpi_users` | Read only. |

No core table is altered. Nothing about the ticket's content is read or stored — only
"user X has item Y open since T". Uninstall drops the table and deletes the settings.

## Security

- Login required; presence is recorded/returned only for items the user can open (GLPI ACL).
- POST only, CSRF-protected by GLPI (token on 10/11, browser Sec-Fetch-Site/Origin check on 12); settings page requires *config update*.
- `itemtype` and `state` whitelisted, ids cast to int, all SQL through GLPI's query builder.
- A user can only create/delete **their own** presence; max 20 open items per user.
- If an admin removes someone's access, they vanish from lists at their next heartbeat.
- Responses expose display name + initials only (no ids, logins, emails); inactive/deleted users never shown.
- XSS: browser inserts text with `textContent` only; settings labels escaped with `htmlspecialchars`;
  JSON sent with `nosniff` and `< > & ' "` escaped. GLPI 10's HTML-encoded names are normalised once.

## Installation

1. Copy the `whoisviewing` folder into `glpi/plugins/` (or `glpi/marketplace/`).
2. **Setup → Plugins** → *Who's viewing* → **Install**, then **Enable**.
3. Optional: adjust profiles/groups on the settings page.

```bash
php bin/console glpi:plugin:install whoisviewing --username=glpi
php bin/console glpi:plugin:activate whoisviewing
```

## Files

```
whoisviewing/
├── setup.php              declaration, hooks, version constraints
├── hook.php               install / uninstall
├── src/Presence.php       storage, viewers list
├── src/Settings.php       admin settings (profiles / groups)
├── ajax/presence.php      heartbeat / leave endpoint
├── front/config.form.php  settings page
└── public/js|css/         front-end
```

License: GPLv3+
