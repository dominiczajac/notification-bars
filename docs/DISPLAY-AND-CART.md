# Promo Bars cart tools and display rules

- Extend include/exclude with same-site URLs and bounded path regex. Preserve earlier rules and exclusion precedence.
- Add optional cart total and direct checkout and a single eligible native WooCommerce cross-sell. The winning bar fetches the cart through WooCommerce, not through cached HTML or a new cart endpoint. Keep these controls under WooCommerce.
- Add ready-to-use CTA style presets, while retaining per-campaign color, padding, weight and border controls.

This PR is independent of the review-prompt PR. Verify live cart changes, cache isolation, classic and block cart events, mobile layout and preservation of old campaigns.
