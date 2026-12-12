<?php

namespace Tickloom\PromoBars;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Reusable presentation snapshots, separate from campaign records and the public resolver. */
final class Presets {
    public const OPTION = 'tickloom_pb_presets';
    private const LIMIT = 30;
    public const NAME_LIMIT = 80;

    public static function fields(): array {
        $fields = array( 'preset', 'message_html', 'cta_label', 'cta_url', 'new_tab',
            'color_pickers', 'use_custom_colors', 'background', 'foreground', 'alignment', 'custom_css',
            'button_style_controls', 'close_controls', 'close_symbol', 'hide_close', 'close_x', 'close_y',
            'cta_border_width', 'cta_border_color', 'cta_style_preset' );
        foreach ( array_keys( Campaign::CTA_SPACING ) as $key ) {
            $fields[] = 'cta_' . $key;
        }
        foreach ( Campaign::BUTTONS as $button ) {
            foreach ( Campaign::BUTTON_COLORS as $key ) {
                $fields[] = $button . '_' . $key;
                $fields[] = $button . '_' . $key . '_custom';
            }
            foreach ( array_keys( Campaign::BUTTON_TYPOGRAPHY ) as $key ) {
                $fields[] = $button . '_' . $key;
            }
        }
        return array_fill_keys( $fields, true );
    }

    public static function is_custom( string $id ): bool {
        return 1 === preg_match( '/^custom-[a-f0-9]{24}$/D', $id );
    }

    public static function builtins(): array {
        return array(
            'midnight' => __( 'Midnight', 'tickloom-notification-promo-bars' ),
            'mist' => __( 'Mist', 'tickloom-notification-promo-bars' ),
            'coral' => __( 'Coral', 'tickloom-notification-promo-bars' ),
        );
    }

    public static function capture( array $input ): array {
        // Validate only reusable fields; unsaved targeting, schedules and integrations are irrelevant.
        $config = Campaign::validate( array_intersect_key( $input, self::fields() ), array() );
        $fields = array_intersect_key( $config, self::fields() );
        foreach ( array( 'new_tab', 'hide_close' ) as $key ) {
            $fields[ $key ] = $fields[ $key ] ? '1' : '';
        }
        $fields['alignment'] = $fields['alignment'] ?: ( is_rtl() ? 'right' : 'left' );
        $fields['custom_css'] = Campaign::css_text( $config['custom_css'] );
        $fields['color_pickers'] = $fields['button_style_controls'] = $fields['close_controls'] = '1';
        $fields['use_custom_colors'] = $fields['background'] || $fields['foreground'] ? '1' : '';
        list( $background, $foreground ) = Campaign::PALETTES[ $fields['preset'] ];
        $fields['background'] = $fields['background'] ?: $background;
        $fields['foreground'] = $fields['foreground'] ?: $foreground;
        foreach ( Campaign::BUTTONS as $button ) {
            $style = $config[ $button . '_style' ];
            list( $fill, $ink ) = 'cta' === $button ? Campaign::CTA_PALETTES[ $fields['preset'] ] : array( $fields['background'], $fields['foreground'] );
            foreach ( array( 'color' => $ink, 'background' => $fill ) as $key => $fallback ) {
                $fields[ $button . '_' . $key ] = $style[ $key ] ?? $fallback;
                $fields[ $button . '_' . $key . '_custom' ] = isset( $style[ $key ] ) ? '1' : '';
            }
            foreach ( array_keys( Campaign::BUTTON_TYPOGRAPHY ) as $key ) {
                $fields[ $button . '_' . $key ] = $style[ $key ] ?? '';
            }
        }
        $fields['cta_border_width'] = $config['cta_style']['border_width'] ?? '0';
        $fields['cta_border_color'] = $config['cta_style']['border_color'] ?? $fields['cta_color'];
        foreach ( array_keys( Campaign::CTA_SPACING ) as $key ) {
            $fields[ 'cta_' . $key ] = $config['cta_style'][ $key ] ?? '';
        }
        return $fields;
    }

    private static function records(): array {
        $records = get_option( self::OPTION, array() );
        if ( ! is_array( $records ) ) {
            return array();
        }
        return array_filter( array_slice( $records, 0, self::LIMIT, true ), static function ( $record, $id ): bool {
            return is_string( $id ) && self::is_custom( $id ) && is_array( $record )
                && is_string( $record['name'] ?? null ) && is_array( $record['fields'] ?? null );
        }, ARRAY_FILTER_USE_BOTH );
    }

    public static function choices(): array {
        $choices = array();
        foreach ( self::records() as $id => $record ) {
            $choices[ $id ] = $record['name'];
        }
        return $choices;
    }

    public static function get( string $id ): array {
        $record = self::records()[ $id ] ?? null;
        if ( null === $record ) {
            throw new InvalidArgumentException( esc_html__( 'This preset is no longer available.', 'tickloom-notification-promo-bars' ) );
        }
        // Return only canonical fields, even if an administrator has imported an older option value.
        return self::capture( $record['fields'] );
    }

    private static function normalized_name( string $name ): string {
        // Compare site-local names consistently across site and user language changes.
        $name = remove_accents( $name, 'en_US' );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
    }

    public static function save( string $name, array $input ): array {
        $name = sanitize_text_field( $name );
        if ( '' === $name || strlen( $name ) > self::NAME_LIMIT ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a preset name of up to 80 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        $builtins = self::builtins();
        $normalized = self::normalized_name( $name );
        foreach ( array_merge( array_keys( $builtins ), array_values( $builtins ) ) as $builtin ) {
            if ( $normalized === self::normalized_name( $builtin ) ) {
                throw new InvalidArgumentException( esc_html__( 'A preset with this name already exists.', 'tickloom-notification-promo-bars' ) );
            }
        }
        $fields = self::capture( $input );
        $id = 'custom-' . bin2hex( random_bytes( 12 ) );
        self::change( static function ( array $records ) use ( $id, $name, $normalized, $fields ): array {
            foreach ( $records as $record ) {
                if ( $normalized === self::normalized_name( $record['name'] ) ) {
                    throw new InvalidArgumentException( esc_html__( 'A preset with this name already exists.', 'tickloom-notification-promo-bars' ) );
                }
            }
            if ( count( $records ) >= self::LIMIT || isset( $records[ $id ] ) ) {
                throw new RuntimeException( esc_html__( 'You can save up to 30 presets. Delete one before adding another.', 'tickloom-notification-promo-bars' ) );
            }
            $records[ $id ] = array( 'name' => $name, 'fields' => $fields );
            return $records;
        } );
        return array( 'id' => $id, 'name' => $name );
    }

    public static function remove( string $id ): void {
        self::change( static function ( array $records ) use ( $id ): array {
            if ( ! isset( $records[ $id ] ) ) {
                throw new InvalidArgumentException( esc_html__( 'This preset is no longer available.', 'tickloom-notification-promo-bars' ) );
            }
            unset( $records[ $id ] );
            return $records;
        } );
    }

    private static function change( callable $update ): void {
        // A zero object ID reserves a site-level lock, separate from existing campaign locks.
        Repository::locked( 0, static function () use ( $update ): int {
            wp_cache_delete( self::OPTION, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            $records = $update( self::records() );
            if ( ! update_option( self::OPTION, $records, false ) ) {
                throw new RuntimeException( esc_html__( 'The saved presets could not be updated.', 'tickloom-notification-promo-bars' ) );
            }
            return 0;
        } );
    }
}
