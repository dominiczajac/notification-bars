=== Tickloom Notification & Promo Bars ===
Tags: notification bar, promo bar, announcement, schedule
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.4.10
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Display scheduled notification and promotion bars with optional links.

== Description ==

Create notification and promotion campaigns with a fixed top or bottom position, a shared editor preview, scoped CSS, optional links and weekly or one-time schedules. Choose where the bar appears, then refine the scope with post or page IDs and site paths. Device settings use the window width. Each page shows at most one campaign, with equal priorities favoring the earlier campaign ID. An active Tickloom Countdown Timers installation can supply an optional live countdown.

The bar appears as an overlay, so it can cover a portion of the viewport. Visitors can dismiss the bar for the current tab session or for the configured number of hours. JavaScript fetches the active campaign from the current site and refreshes the decision during a visible visit. A cached HTML page carries a loader. Keep the resolver outside HTML and API caching.

== Installation ==

1. Upload and activate the ZIP in WordPress. In multisite, activate it on the individual site.
2. Open Tickloom Bars and choose a color preset. Leave the name, message and button blank if you want to start with an empty bar.
3. Save and follow View website to see the bar. New campaigns are published by default. Use Draft in Schedule and status to save a campaign for later.

The Tickloom bars widget on the WordPress Dashboard can also publish a new bar with a color preset and an optional timer. It opens the campaign editor after saving.

== Privacy ==

The plugin makes same-origin requests to select a public bar. It does not record visits, impressions or clicks. Clicking dismiss writes a campaign-specific key to session storage or expiring browser local storage. The resolver does not require a visitor account or a persistent identifier.

== Changelog ==

= 0.4.10 =
* Create and publish a bar from the WordPress Dashboard with a color preset and an optional Tickloom countdown timer.

= 0.4.9 =
* Pair the bar and button color pickers with editable HEX codes. Accept three or six digits with an optional leading hash.

= 0.4.8 =
* Set the CTA vertical padding, horizontal padding and corner radius in pixels.
* Remove the close button border.

= 0.4.7 =
* Use Tickloom bars as the WordPress admin title.
* Customize or hide the close character and set the CTA border thickness and color.

= 0.4.6 =
* Give centered content more room on narrow screens while keeping the close button in the upper-right corner.

= 0.4.5 =
* Align the message, timer and CTA together. Keep the close button in the upper-right corner.
* Size timer embeds to their visible content.

= 0.4.4 =
* Customize each campaign's CTA and close button colors, font family, size, and weight.

= 0.4.3 =
* Show embedded countdowns directly on the bar background with Tickloom Countdown Timers 12.9.5 or later.
* Show a timer snapshot in the campaign editor preview.

= 0.4.2 =
* Switch to the weekly schedule when a weekday or weekly time is entered, preserving any date limits.

= 0.4.1 =
* Save date limits entered with the default schedule and switch to a date range in the editor.
* Resolve bars on the public page's origin when cached markup or a reverse proxy reports a different REST origin.

= 0.4.0 =
* Publish a new campaign with the selected preset even when its content is blank.
* Add color pickers, mobile/tablet/desktop checkboxes, and display scopes for the entire site, posts, pages and the homepage.
* Accept post and page IDs in include and exclude rules alongside path rules.

= 0.3.0 =
* Keep campaign form values after validation errors and identify the field to correct.
* List three upcoming weekly windows using the saved time zone and display both UTC offsets when a date falls in a repeated hour.

= 0.2.0 =
* Add weekly windows, public targeting, a responsive preview, scoped CSS, lifecycle controls, and optional Countdown Timers integration.

= 0.1.0 =
* Initial working development preview for editor, saving, schedule evaluation, REST lookup, and browser dismissal.
