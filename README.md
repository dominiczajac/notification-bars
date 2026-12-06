# Tickloom Notification & Promo Bars

The WordPress directory submission candidate is 0.4.11. Activate the installer, open **Tickloom bars**, create a campaign, save it and visit a public page. Use the Tickloom bars widget on the Dashboard to choose a preset and optionally attach an existing Countdown Timers campaign.

Requirements are WordPress 6.4 or later and PHP 8.1 or later. This development preview uses the WordPress MySQL/MariaDB connection's session advisory lock for concurrent edits. A database layer that rejects the lock rejects that save safely. Activate the plugin individually on each site in multisite.

Campaigns support drafts, publication, pause, duplication, trash and restore as draft. The resolver picks one bar using priority and stable campaign ID. Rules support public post IDs and exact or segment-prefix paths. Exclusions take precedence.

The editor includes weekly schedules, three presets, optional custom colors, a scoped CSS declarations editor, and a responsive preview that uses the public renderer. Session and time-limited dismissal are available. Activate Tickloom Countdown Timers to add an optional live timer from the same site. With Countdown Timers 12.9.5 or later, the timer automatically shows the bar background through its frame and uses the saved font and text colors.

The overlay uses the browser top layer when supported and a maximum CSS z-index fallback. It leaves modal dialogs and their native focus behavior alone. An administrator can opt in to removing the current site’s campaign data when uninstalling.

## Build and verify

Run `python3 scripts/build.py` from a clean source revision to build the ZIP and its SHA-256 manifest in `dist/`. Run `php tests/campaign.php` and `node --check assets/bar.js` for fast checks. See [contributing](CONTRIBUTING.md) and [cache compatibility](docs/cache-compatibility.md).
