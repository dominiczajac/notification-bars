=== Tickloom Notification & Promo Bars ===
Tags: notification bar, promo bar, announcement, schedule
Requires at least: 6.4
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Display scheduled notification and promotion bars with optional links.

== Description ==

This development preview lets you save draft and published campaigns, pick a fixed top or bottom position, select a color preset, and add an optional button. Display a published campaign all the time or within one date range. The highest priority wins. Equal priorities favor the earliest campaign.

The bar appears as an overlay, so it can cover a portion of the viewport. Visitors can dismiss it for the current tab session. JavaScript fetches the active campaign from the current site and refreshes the decision during a visible visit. A cached HTML page carries a loader. Keep the resolver outside HTML and API caching.

== Installation ==

1. Upload and activate the ZIP in WordPress. In multisite, activate it on the individual site.
2. Open Tickloom Bars. Enter a private campaign name and a message. Optionally add a button and choose a color preset.
3. Set Campaign status to Published and save. Open a public page to see the bar.

== Privacy ==

The plugin makes same-origin requests to select a public bar. It does not record visits, impressions or clicks. Clicking dismiss writes a campaign-specific key to session storage for the current tab. The resolver does not require a visitor account or a persistent identifier.

== Changelog ==

= 0.1.0 =
* Initial working development preview for editor, saving, schedule evaluation, REST lookup, and browser dismissal.
