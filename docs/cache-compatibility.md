# Cache and overlay compatibility

Keep the page cache enabled. The HTML contains the loader and route, while the public resolve request selects the current campaign from WordPress. Warm HTML can still show newly eligible campaigns. Purge HTML after activation, removing the plugin, or changing the loader URL.

When upgrading to 0.4.0, refresh cached HTML and the loader before using homepage or new device filters. Homepage-only campaigns require a homepage marker in the HTML. Older loaders can display unrestricted campaigns and the former hide-on-mobile combination.

The resolver sends `Cache-Control: private, no-store, max-age=0`. Configure the page cache and CDN to bypass this route. Check the actual URL printed in the loader. With pretty permalinks it ends in `/wp-json/tickloom-notification-promo-bars/v1/resolve`. With plain permalinks it uses `rest_route=/tickloom-notification-promo-bars/v1/resolve`, which can be URL-encoded. Leave unrelated REST routes cached according to their own policy. Confirm that repeated requests for the **same complete resolver URL** still reflect a campaign pause or publication. A token check rejects cross-request stale JSON, while correctly configured bypass also prevents stale responses when the same URL is replayed.

For WP Rocket and FlyingPress, add the resolver route to the relevant cache exclusions if the installation caches it. If Delay JavaScript Execution delays the initial bar until user interaction, exclude only `tickloom-notification-promo-bars/assets/bar.js`. If Remove Unused CSS discards the asynchronously added markup, keep `tickloom-notification-promo-bars/assets/bar.css` or safelist the `tickloom-pb-` component selectors using the product's supported mechanism.

For Cloudflare, put a **Bypass cache** rule for the pretty REST route and the matching `rest_route` query value. Exclude the resolver from broader Cache Everything or Edge TTL rules so that the bypass takes precedence. Test both forms against the zone's effective rule order.

When using the optional timer, the same site's `ecd_action=frame` is a separate Tickloom Countdown Timers route. Follow its own cache exclusions. The bar reserves room for the lazy-loaded frame inside the fixed overlay.

Browsers with manual popovers place the visible bar in the top layer. Older browsers use a body-level fixed overlay with z-index 2147483647. Native modal dialogs keep precedence. Other top-layer elements, fullscreen boundaries and host styles can affect what is visible.
