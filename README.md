# Tickloom Notification & Promo Bars

Version 0.1.0 implements the first working flow from the campaign editor to a visible, dismissible bar. Use the installer on a development or staging site. Activate it, open **Tickloom Bars**, create a campaign, choose **Published**, save, and visit a public page.

Requirements are WordPress 6.4 or later and PHP 8.1 or later. This development preview uses the WordPress MySQL/MariaDB connection's session advisory lock for concurrent edits. A database layer that rejects the lock rejects that save safely. Activate the plugin individually on each site in multisite.

Implemented in this slice are private campaigns, a restricted WordPress rich-text editor, optional CTA, drafts and published campaigns, pause, deterministic priorities, fixed top and bottom bars, three color presets, hide-on-small-screen, always and single date-range schedules, and session dismissal. A valid resolver response expires within 60 seconds or at the next schedule boundary if sooner.

Weekly recurrence, targeting, duplication, trash/restore, TTL dismissal, responsive editor preview, Polish localization, and opt-in uninstall are ahead. Validation errors are shown on a WordPress error screen. The full release needs field-level errors and input retention.

## Build and verify

Run `python3 scripts/build.py` from a clean source revision to produce the ZIP and its SHA-256 report in `dist/`. The report identifies the source commit and toolchain. Run `php tests/campaign.php` for deterministic time and conflict cases, and `node --check assets/bar.js` for JavaScript syntax.

Keep the REST resolver out of page and edge caches. Its route ends in `/tickloom-notification-promo-bars/v1/resolve` and can be addressed through `rest_route` with plain permalinks. The loader receives a new decision at each visible-page heartbeat. An existing cache entry from before activation needs a fresh HTML response to get the loader. Product-specific cache compatibility and load limits require their own tests.
