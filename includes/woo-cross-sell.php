<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Woo_Cross_Sell {
    public const MAX_ID = 9007199254740991;

    public static function id( $value ): int {
        if ( ! is_int( $value ) && ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]{0,15}$/D', $value ) || (string) (int) $value !== $value ) ) {
            return 0;
        }
        return (int) $value > 0 && (int) $value <= self::MAX_ID ? (int) $value : 0;
    }

    /** Only the campaign editor and its authenticated save ever enumerate the catalog. */
    public static function choices(): array {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return array();
        }

        $catalog = array(
            'post_type' => array( 'product', 'product_variation' ),
            'post_status' => 'publish',
            'has_password' => false,
            'update_post_term_cache' => false,
            'update_post_meta_cache' => false,
            'orderby' => 'none',
        );
        // WooCommerce's product data store uses this key for Linked Products > Cross-sells.
        $sources = get_posts( $catalog + array(
            'fields' => 'ids',
            'posts_per_page' => -1,
            'meta_key' => '_crosssell_ids', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin-only indexed lookup for explicitly linked WooCommerce products.
            'meta_value' => array( '', 'a:0:{}' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin-only filter on this single indexed meta key excludes empty links before loading product data.
            'meta_compare' => 'NOT IN',
        ) );
        $linked = array();
        foreach ( array_chunk( $sources, 200 ) as $batch ) {
            update_meta_cache( 'post', $batch );
            foreach ( $batch as $source ) {
                foreach ( (array) get_post_meta( $source, '_crosssell_ids', true ) as $candidate ) {
                    $id = self::id( $candidate );
                    if ( $id ) {
                        $linked[ $id ] = $id;
                    }
                }
            }
        }

        $choices = array();
        foreach ( array_chunk( $linked, 200 ) as $batch ) {
            foreach ( get_posts( $catalog + array( 'post__in' => $batch, 'posts_per_page' => count( $batch ) ) ) as $post ) {
                if ( 'product_variation' === $post->post_type ) {
                    $parent = get_post( $post->post_parent );
                    if ( ! $parent || 'publish' !== $parent->post_status || '' !== $parent->post_password ) {
                        continue;
                    }
                }
                $name = trim( wp_strip_all_tags( $post->post_title, true ) );
                $choices[ $post->ID ] = sprintf(
                    /* translators: 1: Product name, 2: WooCommerce product ID. */
                    __( '%1$s (#%2$d)', 'tickloom-notification-promo-bars' ),
                    '' !== $name ? $name : __( 'Unnamed product', 'tickloom-notification-promo-bars' ),
                    $post->ID
                );
            }
        }
        natcasesort( $choices );
        return $choices;
    }
}
