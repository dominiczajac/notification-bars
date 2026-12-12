<?php

namespace Tickloom\PromoBars;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Repository {
    public const TYPE = 'tickloom_pb';
    private const META = '_tickloom_pb_config';

    public static function register(): void {
        register_post_type(
            self::TYPE,
            array(
                'label' => __( 'Promo bars', 'tickloom-notification-promo-bars' ),
                'public' => false,
                'publicly_queryable' => false,
                'show_ui' => false,
                'show_in_rest' => false,
                'exclude_from_search' => true,
                'query_var' => false,
                'rewrite' => false,
                'can_export' => false,
                'capabilities' => array(
                    'create_posts' => 'do_not_allow',
                    'edit_posts' => 'do_not_allow',
                    'edit_post' => 'do_not_allow',
                    'delete_post' => 'do_not_allow',
                    'read_post' => 'do_not_allow',
                    'publish_posts' => 'do_not_allow',
                ),
            )
        );
    }

    public static function get( int $id ): ?\WP_Post {
        $post = $id > 0 ? get_post( $id ) : null;
        return $post && self::TYPE === $post->post_type && in_array( $post->post_status, array( 'publish', 'draft' ), true ) ? $post : null;
    }

    public static function config( int $id ): array {
        $value = get_post_meta( $id, self::META, true );
        return is_array( $value ) && Campaign::SCHEMA === ( $value['schema_version'] ?? null ) ? $value : array();
    }

    public static function published(): array {
        global $wpdb;

        // A single read observes status and configuration together during concurrent saves.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the consistent current public snapshot, independent of cached HTML.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON p.ID = m.post_id WHERE p.post_type = %s AND p.post_status = 'publish' AND m.meta_key = %s",
                self::TYPE,
                self::META
            ),
            ARRAY_A
        );
        $configs = array();
        $seen = array();
        foreach ( $rows ?? array() as $row ) {
            $id = (int) $row['ID'];
            if ( isset( $seen[ $id ] ) ) {
                unset( $configs[ $id ] );
                continue;
            }
            $seen[ $id ] = true;
            $config = maybe_unserialize( $row['meta_value'] );
            if ( is_array( $config ) && Campaign::SCHEMA === ( $config['schema_version'] ?? null ) && self::valid_public_config( $config ) ) {
                $configs[ $id ] = $config;
            }
        }
        return $configs;
    }

    private static function valid_public_config( array $config ): bool {
        foreach ( array( 'message_html', 'cta_label', 'cta_url', 'position', 'preset', 'schedule' ) as $field ) {
            if ( ! is_string( $config[ $field ] ?? null ) ) {
                return false;
            }
        }
        foreach ( array( 'priority', 'start', 'end', 'config_revision', 'display_revision' ) as $field ) {
            if ( ! is_int( $config[ $field ] ?? null ) ) {
                return false;
            }
        }
        if ( ! is_array( $config['target_posts'] ?? array() ) ) {
            return false;
        }
        if ( isset( $config['utm'] ) && ( ! is_array( $config['utm'] ) || ! Campaign::matches_utm( $config['utm'], $config['utm'] ) ) ) {
            return false;
        }
        if ( ! Forms::valid( $config['external_form'] ?? array() ) || ! is_bool( $config['hide_for_subscribers'] ?? false ) ) return false;
        $cross_sell_product = $config['cart_cross_sell_product'] ?? 0;
        if ( ! is_bool( $config['cart_summary'] ?? false ) || ! is_bool( $config['cart_cross_sell'] ?? false )
            || ! is_int( $cross_sell_product ) || $cross_sell_product < 0 || $cross_sell_product > Woo_Cross_Sell::MAX_ID
            || ! is_string( $config['checkout_label'] ?? '' ) || strlen( $config['checkout_label'] ?? '' ) > 120 ) {
            return false;
        }
        if ( ! is_bool( $config['shared_timer'] ?? false ) || ! is_int( $config['shared_popup_id'] ?? 0 )
            || ( ! empty( $config['shared_timer'] ) && ! is_string( $config['countdown_id'] ?? null ) ) ) return false;
        if ( isset( $config['measure'] ) && ! is_bool( $config['measure'] ) ) {
            return false;
        }
        if ( isset( $config['variant'] ) && ! is_array( $config['variant'] ) ) return false;
        if ( ! empty( $config['variant'] ) ) {
            if ( ! is_array( $config['variant'] ) ) return false;
            foreach ( array( 'message_html' => 4096, 'cta_label' => 120, 'cta_url' => 2048 ) as $key => $limit ) {
                if ( ! is_string( $config['variant'][ $key ] ?? null ) || strlen( $config['variant'][ $key ] ) > $limit ) return false;
            }
        }
        $scroll = $config['scroll_after'] ?? 0;
        if ( ! is_int( $scroll ) || $scroll < 0 || $scroll > Campaign::MAX_SCROLL_AFTER ) {
            return false;
        }
        if ( ! in_array( $config['display_scope'] ?? 'site', Campaign::SCOPES, true )
            || ! in_array( $config['visit_audience'] ?? 'all', array( 'all', 'new', 'returning' ), true )
            || ( isset( $config['referrer_host'] ) && ( ! is_string( $config['referrer_host'] )
                || Campaign::referrer_host( $config['referrer_host'] ) !== $config['referrer_host'] ) )
            || ( isset( $config['devices'] ) && ( ! is_array( $config['devices'] ) || ! $config['devices'] ) ) ) {
            return false;
        }
        foreach ( Campaign::devices( $config ) as $device ) {
            if ( ! in_array( $device, Campaign::DEVICES, true ) ) {
                return false;
            }
        }
        foreach ( array( 'include_paths', 'exclude_paths' ) as $field ) {
            $rules = $config[ $field ] ?? array();
            if ( ! is_array( $rules ) ) {
                return false;
            }
            $regex = 0;
            foreach ( $rules as $rule ) {
                if ( ! is_array( $rule ) || ! isset( $rule[0], $rule[1] ) ) {
                    return false;
                }
                $valid = match ( $rule[0] ) {
                    'id' => is_int( $rule[1] ) && $rule[1] > 0,
                    'regex' => ++$regex <= Url_Rules::MAX_REGEX && Url_Rules::regex_allowed( $rule[1] ),
                    'exact', 'prefix' => is_string( $rule[1] ),
                    default => false,
                };
                if ( ! $valid ) {
                    return false;
                }
            }
        }
        return is_bool( $config['paused'] ?? null ) && strlen( $config['message_html'] ) <= 4096
            && strlen( $config['cta_label'] ) <= 120 && strlen( $config['cta_url'] ) <= 2048
            && $config['config_revision'] > 0 && $config['display_revision'] > 0
            && isset( Campaign::PALETTES[ $config['preset'] ] ) && in_array( $config['position'], array( 'top', 'bottom', 'header', 'block' ), true )
            && Campaign::valid_schedule( $config );
    }

    public static function save( int $id, int $revision, string $name, string $status, array $input ): int {
        if ( 0 === $id ) {
            $config = Campaign::validate( $input, array() );
            return self::create( $name, $status, $config );
        }
        return self::locked( $id, static function () use ( $id, $revision, $name, $status, $input ): int {
            $previous = self::config( $id );
            if ( ! self::get( $id ) || $revision !== ( $previous['config_revision'] ?? 0 ) ) {
                throw new RuntimeException( esc_html__( 'The campaign changed since you opened it. Reload the editor before saving.', 'tickloom-notification-promo-bars' ) );
            }
            self::write( $id, $name, $status, Campaign::validate( $input, $previous ), $previous );
            return $id;
        } );
    }

    private static function create( string $name, string $status, array $config ): int {
        $id = wp_insert_post( array( 'post_type' => self::TYPE, 'post_title' => wp_slash( $name ), 'post_status' => 'draft' ), true );
        if ( is_wp_error( $id ) || ! $id ) {
            throw new RuntimeException( esc_html__( 'The campaign draft could not be created.', 'tickloom-notification-promo-bars' ) );
        }
        self::write( $id, $name, $status, $config, array() );
        return $id;
    }

    public static function locked( int $id, callable $callback, int $wait_seconds = 0 ): int {
        global $wpdb;
        $lock = 'tickloom_pb_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $id );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session advisory locks must execute on the live database connection.
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $wait_seconds ) ) ) {
            throw new RuntimeException( esc_html__( 'Another request is saving this campaign. Reload the editor and try again.', 'tickloom-notification-promo-bars' ) );
        }
        try {
            wp_cache_delete( $id, 'posts' );
            wp_cache_delete( $id, 'post_meta' );
            return $callback();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the lock held by this database connection.
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    public static function manage( int $id, string $operation ): int {
        return self::locked( $id, static function () use ( $id, $operation ): int {
            $post = get_post( $id );
            $allowed_statuses = 'restore' === $operation ? array( 'trash' ) : array( 'draft', 'publish' );
            if ( ! $post || self::TYPE !== $post->post_type || ! in_array( $post->post_status, $allowed_statuses, true ) ) {
                throw new RuntimeException( esc_html__( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ) );
            }
            $config = self::config( $id );
            if ( 'duplicate' === $operation ) {
                if ( ! self::valid_public_config( $config ) ) {
                    throw new RuntimeException( esc_html__( 'The configuration could not be duplicated.', 'tickloom-notification-promo-bars' ) );
                }
                return self::create( $post->post_title, 'draft', $config );
            }
            if ( 'trash' === $operation ) {
                self::update_post( $id, $post->post_title, 'trash' );
            }
            if ( $config ) {
                $config['config_revision']++;
                if ( 'reset' === $operation ) {
                    $config['display_revision']++;
                }
                if ( ! update_post_meta( $id, self::META, wp_slash( $config ) ) ) {
                    throw new RuntimeException( esc_html__( 'The configuration could not be saved.', 'tickloom-notification-promo-bars' ) );
                }
            }
            if ( 'restore' === $operation ) {
                self::update_post( $id, $post->post_title, 'draft' );
            }
            return 'trash' === $operation ? 0 : $id;
        } );
    }

    private static function write( int $id, string $name, string $status, array $config, array $previous ): void {
        $post = self::get( $id );
        if ( ! $post ) {
            throw new RuntimeException( esc_html__( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ) );
        }
        $version = $previous['config_revision'] ?? 0;
        $display = $previous['display_revision'] ?? 0;
        $comparable = $previous + array( 'cta_style' => array(), 'close_style' => array(), 'alignment' => '',
            'close_symbol' => Campaign::DEFAULT_CLOSE_SYMBOL, 'hide_close' => false,
            'visit_audience' => 'all', 'referrer_host' => '', 'shipping_goal' => '', 'shipping_goal_mode' => 'manual', 'cart_summary' => false, 'cart_cross_sell' => false, 'cart_cross_sell_product' => 0, 'checkout_label' => '', 'woo_coupon_id' => 0, 'shared_timer' => false, 'shared_popup_id' => 0, 'signup_popup' => 0, 'utm' => array(), 'variant' => array(), 'measure' => false, 'external_form' => array() ) + Campaign::CLOSE_POSITION;
        // The resolver does not need to rewrite an old record merely to add the immediate default.
        if ( ! array_key_exists( 'scroll_after', $previous ) && 0 === $config['scroll_after'] ) {
            unset( $config['scroll_after'] );
        }
        unset( $comparable['config_revision'], $comparable['display_revision'] );
        $previous += array( 'new_tab' => false, 'countdown_id' => '', 'shipping_goal' => '', 'shipping_goal_mode' => 'manual', 'cart_summary' => false, 'cart_cross_sell' => false, 'cart_cross_sell_product' => 0, 'checkout_label' => '', 'woo_coupon_id' => 0, 'shared_timer' => false, 'shared_popup_id' => 0, 'signup_popup' => 0, 'variant' => array(), 'external_form' => array() );
        $presentation = array( 'message_html', 'cta_label', 'cta_url', 'new_tab', 'countdown_id', 'shipping_goal', 'shipping_goal_mode', 'cart_summary', 'cart_cross_sell', 'cart_cross_sell_product', 'checkout_label', 'woo_coupon_id', 'shared_timer', 'shared_popup_id', 'signup_popup', 'variant', 'external_form' );
        $config['display_revision'] = $display;
        foreach ( $presentation as $field ) {
            // Older records can acquire default values in a different key order on their first save.
            if ( ( $config[ $field ] ?? null ) !== ( $previous[ $field ] ?? null ) ) {
                ++$config['display_revision'];
                break;
            }
        }
        $changed = $config;
        unset( $changed['display_revision'] );
        if ( $changed !== $comparable || $status !== $post->post_status || $name !== $post->post_title ) {
            $config['config_revision'] = $version + 1;
        } else {
            return;
        }

        // Unpublish first. Publish only after the complete configuration is persisted.
        $unpublishing = 'draft' === $status && 'publish' === $post->post_status;
        if ( $unpublishing ) {
            self::update_post( $id, $name, 'draft' );
        }
        if ( ! update_post_meta( $id, self::META, wp_slash( $config ) ) ) {
            throw new RuntimeException( esc_html__( 'The configuration could not be saved.', 'tickloom-notification-promo-bars' ) );
        }
        if ( ! $unpublishing && ( $name !== $post->post_title || $status !== $post->post_status ) ) {
            self::update_post( $id, $name, $status );
        }
    }

    private static function update_post( int $id, string $name, string $status ): void {
        $result = wp_update_post( array( 'ID' => $id, 'post_title' => wp_slash( $name ), 'post_status' => $status ), true );
        if ( is_wp_error( $result ) || ! $result ) {
            throw new RuntimeException( esc_html__( 'WordPress could not change the campaign status.', 'tickloom-notification-promo-bars' ) );
        }
    }
}
