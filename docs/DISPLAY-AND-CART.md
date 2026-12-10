# Promo Bars cart tools and display rules

- Extend include/exclude with same-site URLs and bounded path regex. Preserve earlier rules and exclusion precedence.
- Add optional cart total and direct checkout and a single eligible native WooCommerce cross-sell. The winning bar fetches the cart through WooCommerce, not through cached HTML or a new cart endpoint. Keep these controls under WooCommerce.
- Add ready-to-use CTA style presets, while retaining per-campaign color, padding, weight and border controls.

This PR is independent of the review-prompt PR. Verify live cart changes, cache isolation, classic and block cart events, mobile layout and preservation of old campaigns.

## Rule examples

Paste one entry per line in either field. An exclusion overrides an include and normally takes precedence over a selected display scope.

```text
https://shop.example.com/seasonal-offer/
/clearance
123
prefix /offers
regex ^/sale/[a-z-]+$
```

Full URLs are converted to paths on the current site. Queries and fragments are ignored, except for plain WordPress `?p=` and `?page_id=` permalinks. Regex rules are case-sensitive, use normalized decoded paths without trailing slashes, and support common grouping, alternatives, character classes and quantifiers. Exact and prefix exclusions also match case variants of the path. Each list accepts up to eight 240-byte regex patterns. The server bounds match work and does not execute PCRE directives or advanced constructs. An invalid rule blocks saving rather than changing the scope silently.

## WooCommerce and button design

Turn on the cart summary or choose a complementary product independently in the WooCommerce tab. A non-empty cart can show the current WooCommerce quantity and total next to a configurable checkout label. **Choose one complementary product** lists published products and variations configured as cross-sells in WooCommerce's Linked Products tab. The chosen product appears only while it is a visible, in-stock cross-sell for the current cart and is not already in it. The bar does not replace it with a different product. An existing campaign that used automatic suggestions can keep that selection until edited. The link opens the product page, with a standard product price and same-site thumbnail when available. Opening the page never puts anything in the cart.

The bar requests only the relevant fields from the existing same-site WooCommerce Store API after it appears. Keep `/wp-json/wc/store/v1/cart` (or its `rest_route` form) excluded from page caches and CDN caching. No cart values go into the cached page or the public bar decision. The unsaved preview does not load a shopper's cart.

The styles adapt familiar solid and outlined calls to action from Bootstrap and primary and secondary controls from Shopify Dawn. The four Tickloom templates use their own colors and sizes: Solid blue, White with a navy outline, Berry pill, and Checkout green. They change appearance only, not text or destination.

- [Bootstrap buttons](https://getbootstrap.com/docs/5.3/components/buttons/)
- [Shopify Dawn button styles](https://github.com/Shopify/dawn/blob/main/assets/base.css)
