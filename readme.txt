=== Tickloom Notification & Promo Bars ===
Tags: notification bar, announcement bar, promo bar, sticky bar, free shipping bar
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.11.0
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Guide shoppers to free shipping or a deadline with lightweight promo bars, live countdowns, and local A/B testing. Always free.

== Description ==

Give visitors one clear next step without redesigning the page. Guide shoppers toward free shipping, make a deadline easy to spot, or match an offer to the link a subscriber followed.

**Free now and always.** No paid tier, subscription, or Tickloom account. The companion plugins are free too.

= Get more from the space at the top or bottom of a page =

* **Help shoppers reach free shipping.** Show how much more shoppers need in their WooCommerce cart. Keep shipping rules in WooCommerce.
* **Make real deadlines visible.** Add a live, self-hosted timer with the free Tickloom Countdown Timers plugin.
* **See which message earns more clicks.** Compare two messages or buttons. Optional A/B testing counts views and clicks locally without visitor profiles.
* **Keep the forms you already use.** Use Contact Form 7, WPForms, or a Tickloom Popups signup inline. Choose what happens after a successful submission.
* **Show the offer that fits the visit.** Target pages, devices, UTM links, referrers, or new and returning browsers. Reveal a bar after scrolling.
* **Run offers on your schedule.** Use a one-time window or repeat on weekdays. Create from the Dashboard and pause without deleting.
* **Keep navigation usable.** Use a fixed bar, an in-flow bar above the header, or a block. Preview at phone width and save your own reusable designs.

= Fast, self-hosted, and private by design =

The deferred script and styles total about 10 KiB gzipped before integrations. Keep page caching on. Core Web Vitals depend on the theme, placement and integrations.

Carry a deadline from email to your site with [Tickloom Countdown Timers](https://wordpress.org/plugins/tickloom-countdown-timers/), or give a message more room with [Tickloom Popups](https://wordpress.org/plugins/tickloom-popups/). Collect email addresses on the bar with [Tickloom Signups](https://wordpress.org/plugins/tickloom-signups/). Each works independently.

== Installation ==

1. Install and activate the plugin. On multisite, activate it on the individual site.
2. Open Tickloom Bars, choose a preset, add a message and optional link, then check the preview.
3. Save and open your site. Campaigns publish by default. Choose Pause this campaign to prepare one without displaying it.
4. To place it in content, add the Tickloom Promo Bar block and select the campaign.

== Frequently Asked Questions ==

= Can the bar and a popup share one deadline? =

Use the **Shared campaign deadline** form in the editor of a saved fixed Countdown timer. Edit and activate each draft separately. The bar disappears at the original deadline, or if the timer is unavailable. With current versions of both companions, the automatic button opens a linked popup on the current page and preserves the URL query. It is omitted if the popup is unavailable or its page or UTM rules do not match. To send visitors to another eligible landing page, set the complete popup link as the bar's **Button URL**. An ordinary bar does not require Countdown or Popups.

= Can shoppers apply a WooCommerce coupon from a bar? =

In the WooCommerce tab, pick an existing, published coupon you intend to promote publicly. The shopper clicks **Apply discount** to ask WooCommerce to apply it to their cart. WooCommerce checks its own restrictions and the bar shows the outcome. The coupon button uses the bar's CTA style.

= Can the free shipping bar read my WooCommerce settings? =

In the WooCommerce tab, use **WooCommerce shipping zones** for the free shipping goal mode. Once WooCommerce resolves the destination of a single shipping package, the bar reads that zone's native free shipping minimum and follows its before or after coupon rule. If the destination, package or method cannot be resolved, or the method has no amount threshold, the bar omits the amount. Manual mode remains available. Keep the WooCommerce Store API cart URL out of your cache.

= How do I send bar views and clicks to GA4? =
Enable the optional **Analytics data layer** setting and clear affected page caches. Visible bars push `tickloom_bar_view`; link clicks push `tickloom_bar_click`; close-button clicks push `tickloom_bar_close`. Each event includes `tickloom_plugin`, `tickloom_id`, and `tickloom_variant`. In Google Tag Manager, add Custom Event triggers for these exact names and Data Layer Variables for the three parameters, then map them to GA4 events. Require analytics consent in GTM before GA4 fires. Tickloom does not load Google Analytics or send data to Google by itself.

= Do I need coding skills or a shop? =

No coding required. Ordinary bars work without WooCommerce or a companion. Shipping goals and WooCommerce discount buttons need WooCommerce.

= Why is my bar not showing? =

Check pausing, the schedule and time zone, targeting, scroll threshold, and placement. Try a private window to rule out dismissal. The highest priority wins, with ties favoring the earlier campaign.

= Can I stop a sticky bar from covering my menu? =

Yes. Use an in-flow bar above the header or in a block. Fixed bars overlay the page. Use the 320 px preview and test your theme on a phone.

= Does it work with page caches and Cloudflare? =

Keep the page cache on. Exclude the bar lookup route ending in `/wp-json/tickloom-notification-promo-bars/v1/resolve`, or its `rest_route` equivalent with plain permalinks. If an optimizer delays the bar or removes its styles, see the [cache setup guide](https://github.com/dominiczajac/notification-bars/blob/main/docs/cache-compatibility.md).

= Can I run a weekend offer or show a bar only after scrolling? =

Yes. Set a date range or a weekly window under Schedule. In Display rules, set Show after scrolling (px), or enter 0 to show as soon as the campaign is eligible. Scroll depth stays on the page and reduced-motion preferences are respected.

= How do I target ads, newsletters, or a particular page? =

Use Display rules to include or exclude post IDs or paths. Fill in one or more of `utm_source`, `utm_medium`, and `utm_campaign`. All filled values must match the current URL, ignoring case. They are not carried to the next page. Referrer rules depend on what the browser shares.

= Does the free shipping bar change my rates? =

No. It compares the cart subtotal after discounts, before taxes and shipping, with the amount you enter. Set rates and eligibility in WooCommerce. The bar uses its Store API and cart session.

= How do I add a live countdown? =

Activate Tickloom Countdown Timers on the same site, create an eligible campaign, and select it in Integrations or in the Tickloom Bars Dashboard widget. The timer loads from your website, not a Tickloom server.

= Can I use my current form or offer a code after signup? =

Select a published Contact Form 7 or WPForms form in Integrations. It loads only when the bar appears. You can keep its confirmation, close the bar, or show a public code after success. WPForms needs a message confirmation for Tickloom's action. Tickloom does not receive those form fields.

= What does the A/B test measure? =

Enable measurement in A/B Test and fill in the variant B message or button. A view counts once per variant on a page when the bar enters the viewport. Clicks and displays are local totals. Both versions use the same targeting and schedule. Choose the winner yourself.

= Can visitors close the bar? =

Yes. Set a dismissal for the current browser tab or for a chosen number of hours. You can change the close button or hide it for a specific campaign.

= Does Tickloom Promo Bars support GDPR and ePrivacy compliance? =

No developer telemetry or tracking cookies. Dismissal, new/returning targeting and A/B tests can use browser storage. For storage-free bars, choose page-only dismissal and leave audience targeting and measurement off. Optional statistics store aggregate counts. If you connect the optional data layer to GA4, require analytics consent in GTM. Review notices and any required consent before enabling these features. Forms follow the provider’s settings. Popups signups can be forwarded via its webhook. Hosting and CDN logs are separate. No plugin alone ensures compliance.

== Screenshots ==

1. Build a promotional bar and preview its layout.
2. Set display rules and campaign targeting.
3. Connect a countdown or form.
4. See a promotional bar live on a WordPress page.

== Changelog ==

= 0.11.0 =
* Preview unsaved edits with a ticking countdown, find variant results under A/B Test and open or install Signups from the sidebar.
* Embed a published Tickloom Signups form in a bar and keep its confirmation or close the bar.
* Optionally hide the bar for visitors who signed up in this browser.

= 0.10.0 =
* Show the current WooCommerce cart total and quantity with a direct checkout button.
* Choose one complementary product from WooCommerce cross-sells and display it only when relevant to the cart.
* Apply one of four editable CTA button designs.
* Paste same-site URLs or regular expressions into display rules, one per line.

= 0.9.1 =
* Open a shared popup on the current eligible page without dropping its URL parameters. A custom button URL still takes priority.

= 0.9.0 =
* Put free shipping and discount settings in a dedicated WooCommerce tab.
* Size buttons to their labels and wrap long labels only when space runs out.
* Read the free shipping threshold automatically from the shopper's current WooCommerce shipping zone.
* Add an optional WooCommerce coupon button with feedback after the shopper clicks.
* Use the original fixed Countdown deadline for companion drafts, with an optional link to a popup.

= 0.8.0 =
* Add optional data layer events for visible bars, link clicks and closes, with GA4 setup guidance.

= 0.7.1 =
* Add page-only dismissal without browser storage.
* Explain benefits on the Plugins screen.

= 0.7.0 =
* Save and reuse named presets for bar designs and messages.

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
