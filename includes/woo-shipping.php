<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Project the native free shipping method for the shopper's current WooCommerce cart. */
final class Woo_Shipping {
    public static function register(): void {
        add_filter( 'rest_request_after_callbacks', array( self::class, 'cart_response' ), 10, 3 );
    }

    public static function cart_response( $response, $handler, \WP_REST_Request $request ) {
        $shipping = '1' === $request->get_header( 'x_tickloom_shipping' );
        $cart = '1' === $request->get_header( 'x_tickloom_cart' );
        if ( '/wc/store/v1/cart' !== $request->get_route() || 'GET' !== $request->get_method()
            || ( ! $shipping && ! $cart ) || ! $response instanceof \WP_REST_Response || 200 !== $response->get_status() ) {
            return $response;
        }
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $data = $response->get_data();
        if ( is_array( $data ) ) {
            if ( $shipping && function_exists( 'WC' ) && WC()->cart ) {
                $data['tickloom_promo_bars_shipping'] = self::position( $data );
            }
            if ( $cart && '1' === $request->get_header( 'x_tickloom_cross_sell' ) ) {
                // WordPress _fields filters nested objects, but not the keys of entries in a nested list.
                // Project the native product records here, before WordPress keeps the cross_sells field.
                $requested = $request->get_header( 'x_tickloom_cross_sell_product' );
                $selection = Woo_Cross_Sell::id( $requested );
                $data['cross_sells'] = null === $requested || $selection
                    ? self::cross_sells( $data['cross_sells'] ?? array(), $selection ) : array();
            }
            $response->set_data( $data );
        }
        return $response;
    }

    private static function cross_sells( $products, int $selection ): array {
        if ( ! is_array( $products ) ) {
            return array();
        }
        $result = array();
        foreach ( $selection ? $products : array_slice( $products, 0, 20 ) as $product ) {
            if ( ! is_array( $product ) || true !== ( $product['is_purchasable'] ?? false ) || true !== ( $product['is_in_stock'] ?? false )
                || ( $selection && $selection !== Woo_Cross_Sell::id( $product['id'] ?? null ) )
                || ! is_string( $product['name'] ?? null ) || ! is_string( $product['permalink'] ?? null ) ) {
                continue;
            }
            $text = html_entity_decode( $product['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            $label = trim( mb_substr( wp_strip_all_tags( $text, true ), 0, 200, 'UTF-8' ) );
            $link = esc_url_raw( $product['permalink'], array( 'https', 'http' ) );
            if ( '' === $label || '' === $link ) {
                continue;
            }
            $thumbnail = $product['images'][0]['thumbnail'] ?? null;
            $item = array(
                'name' => $label,
                'permalink' => $link,
                'thumbnail' => is_string( $thumbnail ) ? esc_url_raw( $thumbnail, array( 'https', 'http' ) ) : '',
                'prices' => 'simple' === ( $product['type'] ?? '' )
                    ? array_intersect_key( (array) ( $product['prices'] ?? array() ), array_fill_keys( array( 'price', 'currency_code', 'currency_minor_unit' ), true ) )
                    : array(),
            );
            if ( $selection ) {
                return array( $item + array( 'id' => $selection ) );
            }
            $result[] = $item;
        }
        return $result;
    }

    private static function position( array $data ): ?array {
        $cart = WC()->cart;
        if ( $cart->is_empty() || ! $cart->needs_shipping() ) {
            return null;
        }
        $packages = WC()->shipping()->get_packages();
        if ( 1 !== count( $packages ) || 1 !== count( $data['shipping_rates'] ?? array() ) ) {
            return null;
        }
        $package = reset( $packages );
        $address = $package['destination'] ?? array();
        $country = $address['country'] ?? '';
        if ( ! isset( WC()->countries->get_shipping_countries()[ $country ] ) ) {
            return null;
        }
        $fields = WC()->countries->get_address_fields( $country, 'shipping_' );
        foreach ( array( 'state', 'postcode' ) as $field ) {
            if ( ! empty( $fields[ 'shipping_' . $field ]['required'] ) && '' === ( $address[ $field ] ?? '' ) ) {
                return null;
            }
        }
        $zone = \WC_Shipping_Zones::get_zone_matching_package( $package );
        $methods = array_values( array_filter( $zone->get_shipping_methods( true ), static fn( $method ) => $method instanceof \WC_Shipping_Free_Shipping ) );
        if ( 1 !== count( $methods ) ) {
            return null;
        }
        $method = $methods[0];
        if ( ! in_array( $method->requires, array( 'min_amount', 'either', 'both' ), true ) || ! is_numeric( $method->min_amount ) ) {
            return null;
        }
        $calculated = reset( $data['shipping_rates'] );
        $rate_id = $method->get_rate_id();
        foreach ( $calculated['shipping_rates'] ?? array() as $rate ) {
            if ( $rate_id === ( $rate['rate_id'] ?? '' ) ) {
                return array( 'remaining' => 0 );
            }
        }
        // An extension can override availability. Do not promise a threshold we cannot verify.
        if ( has_filter( 'woocommerce_shipping_free_shipping_is_available' ) ) {
            return null;
        }
        if ( 'both' === $method->requires ) {
            $free_coupon = array_filter( $cart->get_coupons(), static fn( $coupon ) => $coupon->get_free_shipping() && $coupon->is_valid() );
            if ( ! $free_coupon ) {
                return null;
            }
        }
        // WooCommerce uses displayed subtotal and subtracts the discount (and its tax when included)
        // unless the method explicitly applies the minimum before coupons.
        $amount = $cart->get_displayed_subtotal();
        if ( 'no' === $method->ignore_discounts ) {
            $amount -= $cart->get_discount_total();
            if ( $cart->display_prices_including_tax() ) {
                $amount -= $cart->get_discount_tax();
            }
        }
        $decimals = max( 0, min( 6, wc_get_price_decimals() ) );
        $remaining = ceil( ( (float) $method->min_amount - round( $amount, $decimals ) ) * 10 ** $decimals - 1e-6 );
        return $remaining > 0 && $remaining <= 999999999999999 ? array( 'remaining' => (int) $remaining ) : null;
    }
}
