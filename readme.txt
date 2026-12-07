=== Tickloom Notification & Promo Bars ===
Tags: notification bar, promo bar, announcement, schedule, countdown
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.6.2
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Show scheduled sticky promo bars and announcements with optional links and live Tickloom countdowns.

== Description ==

Create notification and promotion campaigns with a fixed top or bottom position or in the normal page layout, a shared editor preview, scoped CSS, optional links and weekly or one-time schedules. Choose where the bar appears, then refine the scope with post or page IDs and site paths. Device settings use the window width. Each page shows at most one campaign, with equal priorities favoring the earlier campaign ID. An active Tickloom Countdown Timers installation can supply an optional live countdown.

Fixed bars appear as overlays. An in-flow bar sits above the theme header or inside a Tickloom Promo Bar block without covering the page. The header position uses WordPress’s wp_body_open hook, with a top-of-body fallback. The block position requires the Tickloom block and its campaign ID. The 320 px preview helps check mobile wrapping. Visitors can dismiss the bar for the current tab session or for the configured number of hours. JavaScript fetches the active campaign from the current site and refreshes the decision during a visible visit. A cached HTML page carries a loader. Keep the resolver outside HTML and API caching.

== Installation ==

1. Upload and activate the ZIP in WordPress. In multisite, activate it on the individual site.
2. Open Tickloom Bars and choose a color preset. Leave the name, message and button blank if you want to start with an empty bar.
3. Save and follow View website to see the bar. New campaigns are published by default. Use Pause this campaign in Schedule and status to save a campaign for later.

The Tickloom bars widget on the WordPress Dashboard can also publish a new bar with a color preset and an optional timer. It opens the campaign editor after saving.

In Display rules, set Show after scrolling (px) to wait until the visitor reaches that distance from the top of the page. Enter 0 to show immediately. After appearing, the bar stays visible when scrolling back up, unless it is dismissed or becomes ineligible. Scroll depth stays in the current page and is not sent to the server.

== Frequently Asked Questions ==

= Will the bar update on cached pages? =

Keep page caching enabled and exclude the campaign lookup route from page and CDN caching. With pretty permalinks the route ends in `/wp-json/tickloom-notification-promo-bars/v1/resolve`. With plain permalinks it uses the `rest_route` query parameter. On a cached page, check that the bar appears after publication and disappears after pausing it or reaching its scheduled end. If your optimization plugin delays the bar until interaction or removes its styles, see the [cache setup guide](https://github.com/dominiczajac/notification-bars/blob/main/docs/cache-compatibility.md).

= How do I add a countdown timer to a bar? =

Activate Tickloom Countdown Timers on the same site and create a timer. Select it in the Tickloom bars Dashboard widget or enable the countdown option in the campaign editor. Countdown Timers 12.9.5 or later supports a transparent timer background.

= Can a bar show a free shipping goal or collect emails? =

With WooCommerce active, enter a Free shipping goal in the campaign editor. It compares the cart subtotal after discounts, before taxes and shipping, with your amount. Configure actual shipping eligibility in WooCommerce. The bar uses your site's WooCommerce Store API and existing cart session.

With Tickloom Popups active, enter the ID of an active popup with email subscriptions enabled to show that form inline. The bar decides where the form appears. The popup supplies the consent statement, local subscription storage and optional webhook.

= Can I target campaign links with UTM parameters? =

Use the Display rules tab to match any combination of utm_source, utm_medium and utm_campaign. All nonempty values must match the current page URL, irrespective of letter case. Values are not carried to other pages or stored by Tickloom.

= Can I embed a form I already use? =

In Integrations, pick a published Contact Form 7 or WPForms form that you can edit. Tickloom loads it on the same site only when the campaign appears. The form provider keeps its own fields, consent, spam checks and submission processing. A successful submission can keep the provider confirmation, close the campaign or show a public code. WPForms should use a message confirmation for the Tickloom action. Tickloom does not receive submitted form fields. Native form provider integrations may contact third-party services as configured separately.

= What do A/B statistics count? =

Enable local statistics in Results and optionally add variant B message or button fields. One display is counted per campaign variant on the page once the bar enters the viewport. Link clicks are counted as events after a visitor clicks a link. Both variants share the same rules and schedule. Totals are stored per campaign without recording identities and the tab only remembers its A/B choice. No winner or sales attribution is calculated.

== Privacy ==

To select a public bar, the browser sends the page path and, where available, the public page or post ID to the same site. The request omits cookies. With optional measurement enabled, only aggregate displays and clicks are recorded locally without visitor identifiers. An A/B variant is held in the current tab. Configured UTM rules use the current URL and do not persist values across pages. When a visitor dismisses a bar, the browser stores a campaign-specific entry for the tab session or saves the expiry time in local storage. Expired local entries are removed when the plugin checks them on an open page or on a later public page visit.

Optional audience rules store a visit marker and a tab-session classification in the browser. The browser sends the classification and, when requested for referrer targeting, the referring hostname to the current site. The plugin stores neither field on the server. Referrer rules depend on what the browser receives from the referring page.

== Changelog ==

= 0.6.2 =
* Show one dismissible review prompt across the WordPress admin.

= 0.6.1 =
* Show companion plugin status and add an optional review reminder.

= 0.6.0 =
* Add opt-in local A/B reports, UTM rules and in-flow bar placement.
* Embed selected Contact Form 7 or WPForms forms with a post-submit action.

= 0.5.2 =
* Add editor tabs and official companion installs from sidebar banners.

= 0.5.1 =
* Reveal a bar after an optional scroll threshold, with a slide-in animation that respects reduced-motion preferences.

= 0.5.0 =
* Add browser and referrer targeting, WooCommerce shipping goals and inline email signup with Tickloom Popups.

= 0.4.14 =
* Set the close button's horizontal and vertical position for each bar.

= 0.4.13 =
* Use the pause checkbox to control visibility when saving. Previously saved drafts start paused in the editor.

= 0.4.12 =
* Use WordPress language packs for installs from the plugin directory.

= 0.4.11 =
* Show eligible bars again after a timed dismissal and remove expired browser entries when checked.
* Document browser storage, page caching and how to attach a countdown timer.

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
