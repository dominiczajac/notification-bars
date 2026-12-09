<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Reuse published WooCommerce coupons and WooCommerce's own validation. */
final class Woo_Coupon {
    public static function input( string $value, int $previous ): int {
        if ( '' === $value || '0' === $value ) {
            return 0;
        }
        if ( ! preg_match( '/^[1-9][0-9]{0,15}$/D', $value ) || (int) $value > 9007199254740991
            || ( (int) $value !== $previous && ( ! self::available() || ! self::valid_id( (int) $value ) || ! current_user_can( 'edit_post', (int) $value ) ) ) ) {
            throw new Campaign_Field_Error( 'woo_coupon_id', esc_html__( 'Choose a published WooCommerce coupon you can edit.', 'tickloom-notification-promo-bars' ) );
        }
        return (int) $value;
    }

    public static function available(): bool {
        return function_exists( 'wc_coupons_enabled' ) && wc_coupons_enabled();
    }

    public static function valid_id( int $id ): bool {
        return $id > 0 && 'shop_coupon' === get_post_type( $id ) && 'publish' === get_post_status( $id );
    }

    public static function choices( int $current ): array {
        if ( ! self::available() || ! current_user_can( 'edit_shop_coupons' ) ) {
            return array();
        }
        $ids = get_posts( array(
            'post_type' => 'shop_coupon',
            'post_status' => 'publish',
            'numberposts' => 100,
            'fields' => 'ids',
            'orderby' => 'title',
            'order' => 'ASC',
        ) );
        if ( self::valid_id( $current ) && ! in_array( $current, $ids, true ) ) {
            $ids[] = $current;
        }
        $choices = array();
        foreach ( $ids as $id ) {
            if ( current_user_can( 'edit_post', $id ) ) {
                $choices[ $id ] = get_post_field( 'post_title', $id );
            }
        }
        return $choices;
    }

    public static function offer( int $id ): array {
        if ( ! self::available() || ! self::valid_id( $id ) ) {
            return array();
        }
        $code = ( new \WC_Coupon( $id ) )->get_code();
        if ( ! is_string( $code ) || '' === $code || strlen( $code ) > 200 ) {
            return array();
        }
        return array(
            'code' => $code,
            'module' => wp_make_link_relative( add_query_arg( 'ver', VERSION, plugins_url( 'assets/woo-coupon.js', FILE ) ) ),
            'cart' => wp_make_link_relative( rest_url( 'wc/store/v1/cart' ) ),
            'apply' => wp_make_link_relative( rest_url( 'wc/store/v1/cart/apply-coupon' ) ),
            'label' => __( 'Apply discount', 'tickloom-notification-promo-bars' ),
            'pending' => __( 'Applying discount…', 'tickloom-notification-promo-bars' ),
            'applied' => __( 'Discount applied to your cart.', 'tickloom-notification-promo-bars' ),
            'already' => __( 'This discount is already applied.', 'tickloom-notification-promo-bars' ),
            'rejected' => __( 'This discount is not available for your cart.', 'tickloom-notification-promo-bars' ),
            'unavailable' => __( 'Your cart could not be reached. Please try again.', 'tickloom-notification-promo-bars' ),
        );
    }
}
