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
        return is_bool( $config['paused'] ?? null ) && is_bool( $config['hide_small'] ?? null )
            && strlen( $config['message_html'] ) <= 4096 && '' !== trim( wp_strip_all_tags( $config['message_html'] ) )
            && strlen( $config['cta_label'] ) <= 120 && strlen( $config['cta_url'] ) <= 2048
            && $config['config_revision'] > 0 && $config['display_revision'] > 0
            && in_array( $config['preset'], Campaign::PRESETS, true ) && in_array( $config['position'], array( 'top', 'bottom' ), true )
            && ( 'always' === $config['schedule'] || ( 'once' === $config['schedule'] && $config['end'] > $config['start'] ) );
    }

    public static function save( int $id, int $revision, string $name, string $status, array $input ): int {
        global $wpdb;

        if ( 0 === $id ) {
            $config = Campaign::validate( $input, array() );
            $id = wp_insert_post( array( 'post_type' => self::TYPE, 'post_title' => wp_slash( $name ), 'post_status' => 'draft' ), true );
            if ( is_wp_error( $id ) || ! $id ) {
                throw new RuntimeException( __( 'The campaign draft could not be created.', 'tickloom-notification-promo-bars' ) );
            }
            self::write( $id, $name, $status, $config, array() );
            return $id;
        }

        $lock = 'tickloom_pb_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $id );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
            throw new RuntimeException( __( 'Another request is saving this campaign. Reload the editor and try again.', 'tickloom-notification-promo-bars' ) );
        }
        try {
            wp_cache_delete( $id, 'posts' );
            wp_cache_delete( $id, 'post_meta' );
            $previous = self::config( $id );
            if ( ! self::get( $id ) || $revision !== ( $previous['config_revision'] ?? 0 ) ) {
                throw new RuntimeException( __( 'The campaign changed since you opened it. Reload the editor before saving.', 'tickloom-notification-promo-bars' ) );
            }
            self::write( $id, $name, $status, Campaign::validate( $input, $previous ), $previous );
            return $id;
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    private static function write( int $id, string $name, string $status, array $config, array $previous ): void {
        $post = self::get( $id );
        if ( ! $post ) {
            throw new RuntimeException( __( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ) );
        }
        $version = $previous['config_revision'] ?? 0;
        $display = $previous['display_revision'] ?? 0;
        $comparable = $previous;
        unset( $comparable['config_revision'], $comparable['display_revision'] );
        $presentation = array_flip( array( 'message_html', 'cta_label', 'cta_url' ) );
        $config['display_revision'] = $display + ( array_intersect_key( $config, $presentation ) !== array_intersect_key( $previous, $presentation ) ? 1 : 0 );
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
            throw new RuntimeException( __( 'The configuration could not be saved.', 'tickloom-notification-promo-bars' ) );
        }
        if ( ! $unpublishing && ( $name !== $post->post_title || $status !== $post->post_status ) ) {
            self::update_post( $id, $name, $status );
        }
    }

    private static function update_post( int $id, string $name, string $status ): void {
        $result = wp_update_post( array( 'ID' => $id, 'post_title' => wp_slash( $name ), 'post_status' => $status ), true );
        if ( is_wp_error( $result ) || ! $result ) {
            throw new RuntimeException( __( 'WordPress could not change the campaign status.', 'tickloom-notification-promo-bars' ) );
        }
    }
}
