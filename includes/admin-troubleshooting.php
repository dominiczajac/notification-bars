<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="tickloom-pb-troubleshooting">
    <section class="tickloom-pb-admin-card" aria-labelledby="tickloom-pb-help-start">
        <h2 id="tickloom-pb-help-start"><?php esc_html_e( 'Start here', 'tickloom-notification-promo-bars' ); ?></h2>
        <ol>
            <li><?php esc_html_e( 'Open the affected page in a private window while logged out. Use the original campaign link with its UTM parameters. A previous dismissal or visit can affect what you see.', 'tickloom-notification-promo-bars' ); ?></li>
            <li><?php esc_html_e( 'Check whether the bar is paused, scheduled, or ended. Compare the campaign time zone and schedule with the time you are testing. Check page and device targeting, UTM rules, and campaign priority. Scroll far enough to pass any configured threshold.', 'tickloom-notification-promo-bars' ); ?></li>
            <li><?php esc_html_e( 'If you suspect stale HTML or assets, clear one cache layer at a time and retest the same page after each change. Keep normal page caching enabled.', 'tickloom-notification-promo-bars' ); ?></li>
        </ol>
    </section>
    <section class="tickloom-pb-admin-card" aria-labelledby="tickloom-pb-help-server">
        <h2 id="tickloom-pb-help-server"><?php esc_html_e( 'Server and WordPress', 'tickloom-notification-promo-bars' ); ?></h2>
        <p><?php esc_html_e( 'Ask a site administrator to check Tools → Site Health for REST API errors. On the affected public page, open the browser’s Network tab and find the promo bars resolve request. Inspect the request shown there instead of opening the route without the query parameters.', 'tickloom-notification-promo-bars' ); ?></p>
        <p><?php esc_html_e( 'A successful request returns JSON, even when no campaign is eligible. A 403 can come from the host or a firewall. A 404 can point to REST routing or rewrites. For a 5xx response, check the WordPress, PHP, and hosting error logs. Use the request time and URL to locate the exact event before changing a rule.', 'tickloom-notification-promo-bars' ); ?></p>
    </section>
    <section class="tickloom-pb-admin-card" aria-labelledby="tickloom-pb-help-cache">
        <h2 id="tickloom-pb-help-cache"><?php esc_html_e( 'WP Rocket, FlyingPress, and LiteSpeed Cache', 'tickloom-notification-promo-bars' ); ?></h2>
        <p><?php esc_html_e( 'If the bar appears only after you click or scroll and no scroll threshold is set, test the script delay setting. In WP Rocket, check Delay JavaScript Execution. In FlyingPress, check Delay All JavaScript. In LiteSpeed Cache, check the deferred or delayed JavaScript exclusions. If confirmed, exclude only this script from the implicated option:', 'tickloom-notification-promo-bars' ); ?></p>
        <p><code>tickloom-notification-promo-bars/assets/bar.js</code></p>
        <p><?php esc_html_e( 'If the bar loads but is unstyled after removing unused CSS, keep this stylesheet or safelist the bar’s component selectors. Purge the relevant plugin cache and retest in a private window. If the host also caches the page, purge that layer separately.', 'tickloom-notification-promo-bars' ); ?></p>
        <p><code>tickloom-notification-promo-bars/assets/bar.css</code> · <code>tickloom-pb-</code></p>
    </section>
    <section class="tickloom-pb-admin-card" aria-labelledby="tickloom-pb-help-cloudflare">
        <h2 id="tickloom-pb-help-cloudflare">Cloudflare</h2>
        <p><?php esc_html_e( 'If a Cache Everything or Edge TTL rule caches the resolver, bypass cache only for that route. Use your actual WordPress path prefix. With plain permalinks, match only the rest_route value shown in the Network tab, including its URL-encoded form when present. Do not bypass cache for the whole home page.', 'tickloom-notification-promo-bars' ); ?></p>
        <ul class="ul-disc">
            <li><code>/wp-json/tickloom-notification-promo-bars/v1/resolve</code></li>
            <li><code>?rest_route=/tickloom-notification-promo-bars/v1/resolve</code></li>
            <li><code>?rest_route=%2Ftickloom-notification-promo-bars%2Fv1%2Fresolve</code></li>
        </ul>
        <p><?php esc_html_e( 'Keep the full query string intact, including UTM parameters. Retest the same complete request after pausing or enabling a campaign. The response should honor Cache-Control: private, no-store. On a Cloudflare-proxied site, a cache HIT or an outdated response warrants checking rule order.', 'tickloom-notification-promo-bars' ); ?></p>
        <p><?php esc_html_e( 'Cache bypass does not bypass the firewall. If Cloudflare returns a block or challenge, inspect Security Events and adjust only the rule that matches the verified request. Do not disable the proxy or firewall for the whole site.', 'tickloom-notification-promo-bars' ); ?></p>
    </section>
    <section class="tickloom-pb-admin-card" aria-labelledby="tickloom-pb-help-specific">
        <h2 id="tickloom-pb-help-specific"><?php esc_html_e( 'Placement and WooCommerce', 'tickloom-notification-promo-bars' ); ?></h2>
        <ul class="ul-disc">
            <li><?php esc_html_e( 'If a fixed bar covers the menu or mobile content, try an in-flow bar above the header or a Tickloom Promo Bar block. For block placement, check that the block on the public page points to the campaign and test at a phone width.', 'tickloom-notification-promo-bars' ); ?></li>
            <li><?php esc_html_e( 'If the free-shipping amount does not update, change quantities in a test cart and inspect the WooCommerce Store API cart request. Keep cart responses uncached and preserve the WooCommerce session. Check the bar’s Free shipping goal in Integrations and verify shipping eligibility and rates separately in WooCommerce.', 'tickloom-notification-promo-bars' ); ?> <code>/wp-json/wc/store/v1/cart</code></li>
            <li><?php esc_html_e( 'If only the countdown fails, check that Tickloom Countdown Timers is active and the timer is still available. Inspect the timer frame separately from the bar resolver.', 'tickloom-notification-promo-bars' ); ?> <code>ecd_action=frame</code></li>
        </ul>
    </section>
</div>
