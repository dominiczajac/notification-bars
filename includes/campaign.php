<?php

namespace Tickloom\PromoBars;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/url-rules.php';
require_once __DIR__ . '/woo-cross-sell.php';

final class Campaign_Field_Error extends InvalidArgumentException {
    public function __construct( public readonly string $field, string $message ) {
        parent::__construct( $message );
    }
}

final class Campaign {
    public const UTM_KEYS = array( 'utm_source', 'utm_medium', 'utm_campaign' );

    public static function utm_value( $value ): string {
        return is_string( $value ) && preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_.~ -]{0,99}$/D', $value ) ? strtolower( $value ) : '';
    }

    public static function utm_input( array $input, array $previous ): array {
        $rules = array();
        foreach ( self::UTM_KEYS as $key ) {
            $value = $input[ $key ] ?? ( $previous[ $key ] ?? '' );
            $value = is_string( $value ) ? trim( $value ) : '';
            if ( '' !== $value ) {
                $normalized = self::utm_value( $value );
                if ( '' === $normalized ) {
                    throw new \InvalidArgumentException( esc_html__( 'Use up to 100 letters, numbers, spaces, dots, underscores or hyphens in each UTM value.', 'tickloom-notification-promo-bars' ) );
                }
                $rules[ $key ] = $normalized;
            }
        }
        return $rules;
    }

    public static function matches_utm( array $rules, array $query ): bool {
        foreach ( $rules as $key => $expected ) {
            if ( ! in_array( $key, self::UTM_KEYS, true ) || '' === $expected || $expected !== self::utm_value( $query[ $key ] ?? null ) ) {
                return false;
            }
        }
        return true;
    }

    public const SCHEMA = 1;
    public const MAX_SCROLL_AFTER = 99999;
    public const CLOSE_X = array( 'left', 'center', 'right' );
    public const CLOSE_Y = array( 'top', 'bottom' );
    public const CLOSE_POSITION = array( 'close_x' => 'right', 'close_y' => 'top' );
    public const PALETTES = array(
        'midnight' => array( '#142841', '#f4f8fe' ),
        'mist' => array( '#e1f1ed', '#123d35' ),
        'coral' => array( '#fce7e3', '#49202b' ),
    );
    public const CTA_PALETTES = array(
        'midnight' => array( '#b8e7ff', '#10263c' ),
        'mist' => array( '#17483d', '#ffffff' ),
        'coral' => array( '#853547', '#ffffff' ),
    );
    public const CTA_PRESETS = array(
        'solid-blue' => array( 'background' => '#135e96', 'color' => '#ffffff', 'border_width' => '0', 'border_color' => '#135e96', 'radius' => '6' ),
        'white-outline' => array( 'background' => '#ffffff', 'color' => '#18324f', 'border_width' => '2', 'border_color' => '#18324f', 'radius' => '6' ),
        'berry-pill' => array( 'background' => '#9b2549', 'color' => '#ffffff', 'border_width' => '0', 'border_color' => '#9b2549', 'radius' => '48' ),
        'checkout-green' => array( 'background' => '#14634a', 'color' => '#ffffff', 'border_width' => '0', 'border_color' => '#14634a', 'radius' => '8' ),
    );
    private const CTA_PRESET_DEFAULTS = array( 'font' => 'system', 'size' => '16', 'weight' => '700', 'padding_block' => '8', 'padding_inline' => '18' );
    public const BUTTONS = array( 'cta', 'close' );
    public const ALIGNMENTS = array( 'left', 'center', 'right' );
    public const CTA_BORDER_WIDTHS = array( '0', '1', '2', '3', '4', '5', '6', '7', '8' );
    public const CTA_SPACING = array( 'padding_block' => 24, 'padding_inline' => 48, 'radius' => 48 );
    public const DEFAULT_CLOSE_SYMBOL = 'X';
    public const BUTTON_COLORS = array( 'color', 'background' );
    public const BUTTON_TYPOGRAPHY = array(
        'font' => array( 'system', 'arial', 'georgia', 'mono' ),
        'size' => array( '12', '14', '16', '18', '20', '24', '28', '32' ),
        'weight' => array( '400', '500', '600', '700', '800', '900' ),
    );
    public const DEVICES = array( 'mobile', 'tablet', 'desktop' );
    public const SCOPES = array( 'site', 'posts', 'pages', 'homepage' );
    public const DISPLAY_RULE_LIMIT = 16384;

    public static function message_html( string $value ): string {
        return wp_kses(
            $value,
            array( 'p' => array(), 'br' => array(), 'strong' => array(), 'b' => array(), 'em' => array(), 'i' => array(), 'a' => array( 'href' => true ) ),
            array( 'http', 'https' )
        );
    }

    public static function validate( array $input, array $previous ): array {
        $message = self::text( $input, 'message_html' );
        if ( strlen( $message ) > 4096 ) {
            throw new Campaign_Field_Error( 'message_html', esc_html__( 'Keep the campaign message within 4,096 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        $message = self::message_html( $message );

        $label = sanitize_text_field( self::text( $input, 'cta_label' ) );
        $url = trim( self::text( $input, 'cta_url' ) );
        if ( strlen( $label ) > 120 || strlen( $url ) > 2048 ) {
            $field = strlen( $label ) > 120 ? 'cta_label' : 'cta_url';
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $field, esc_html__( 'Use a button label of up to 120 bytes and a URL of up to 2,048 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        if ( '' !== $url ) {
            $url = self::cta_url( $url );
        }

        $position = self::choice( $input, 'position', array( 'bottom', 'top', 'header', 'block' ), 'bottom' );
        $preset = self::choice( $input, 'preset', array_keys( self::PALETTES ), 'midnight' );
        $custom_colors = ! isset( $input['color_pickers'] ) || '1' === self::text( $input, 'use_custom_colors' );
        $background = $custom_colors ? self::color( $input, 'background' ) : '';
        $foreground = $custom_colors ? self::color( $input, 'foreground' ) : '';
        $mode = self::choice( $input, 'schedule', array( 'always', 'once', 'weekly' ), 'always' );
        $priority = filter_var( self::text( $input, 'priority' ) ?: '0', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => -1000, 'max_range' => 1000 ) ) );
        if ( false === $priority ) {
            throw new Campaign_Field_Error( 'priority', esc_html__( 'Enter a priority between −1000 and 1000.', 'tickloom-notification-promo-bars' ) );
        }

        $days = array_values( array_filter( range( 1, 7 ), static fn( $day ) => '1' === self::text( $input, 'day_' . $day ) ) );
        $from = self::text( $input, 'weekly_from' );
        $to = self::text( $input, 'weekly_to' );
        $weekly = array(
            'days' => $days ?: range( 1, 7 ),
            'from' => '' === $from ? '00:00' : $from,
            'to' => '' === $to ? '00:00' : $to,
        );
        // An editor without the admin script may submit new weekly settings with the former mode.
        if ( ( $days || '' !== $from || '' !== $to ) && $weekly !== ( $previous['weekly'] ?? array() ) ) {
            $mode = 'weekly';
        }
        $hours = array();
        if ( 'weekly' === $mode ) {
            if ( ! self::clock_time( $weekly['from'] ) || ! self::clock_time( $weekly['to'] ) ) {
                $field = ! self::clock_time( $weekly['from'] ) ? 'weekly_from' : 'weekly_to';
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
                throw new Campaign_Field_Error( $field, esc_html__( 'Choose a valid time for the weekly schedule.', 'tickloom-notification-promo-bars' ) );
            }
            $hours = $weekly;
        }

        $zone = new DateTimeZone( $previous['timezone'] ?? wp_timezone_string() );
        $has_start = '' !== self::text( $input, 'starts_at' );
        $has_end = '' !== self::text( $input, 'ends_at' );
        if ( 'always' === $mode && ( $has_start || $has_end ) ) {
            $mode = 'once';
        }
        $start = $has_start ? self::schedule_boundary( $input, 'starts_at', 'start_fold', $zone ) : 0;
        $end = $has_end ? self::schedule_boundary( $input, 'ends_at', 'end_fold', $zone ) : 0;
        if ( $start && $end && $start >= $end ) {
            throw new Campaign_Field_Error( 'ends_at', esc_html__( 'The end must be after the start.', 'tickloom-notification-promo-bars' ) );
        }

        $posts = array();
        $ids = trim( self::text( $input, 'target_posts' ) );
        if ( '' !== $ids ) {
            if ( strlen( $ids ) > 2048 || ! preg_match( '/^[1-9][0-9]*(?:\s*,\s*[1-9][0-9]*)*$/D', $ids ) ) {
                throw new Campaign_Field_Error( 'target_posts', esc_html__( 'Enter public post or page IDs separated by commas.', 'tickloom-notification-promo-bars' ) );
            }
            foreach ( array_unique( array_map( 'trim', explode( ',', $ids ) ) ) as $id ) {
                $post = get_post( (int) $id );
                if ( ! self::public_post( $post ) ) {
                    throw new Campaign_Field_Error( 'target_posts', esc_html__( 'Every selected post or page must be public and have no password.', 'tickloom-notification-promo-bars' ) );
                }
                $posts[] = array( 'id', $post->ID );
            }
        }
        $dismissal = self::choice( $input, 'dismissal', array( 'page', 'session', 'ttl' ), 'session' );
        $ttl = 'ttl' === $dismissal ? filter_var( self::text( $input, 'ttl_hours' ) ?: '24', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 720 ) ) ) : 0;
        if ( false === $ttl ) {
            throw new Campaign_Field_Error( 'ttl_hours', esc_html__( 'Enter a dismissal period between 1 and 720 hours.', 'tickloom-notification-promo-bars' ) );
        }

        $devices = isset( $input['device_controls'] ) ? array_values( array_filter(
            self::DEVICES,
            static fn( $device ) => '1' === self::text( $input, 'device_' . $device )
        ) ) : self::devices( array_replace( $previous, array( 'hide_small' => '1' === self::text( $input, 'hide_small' ) ) ) );

        $close = self::close_position( $previous );
        $referrer = array_key_exists( 'referrer_host', $input )
            ? trim( self::text( $input, 'referrer_host' ) )
            : ( $previous['referrer_host'] ?? '' );
        if ( '' !== $referrer && '' === self::referrer_host( $referrer ) ) {
            throw new Campaign_Field_Error( 'referrer_host', esc_html__( 'Enter a domain such as example.com, without a scheme, port or path.', 'tickloom-notification-promo-bars' ) );
        }
        $variant = $previous['variant'] ?? array();
        if ( isset( $input['test_controls'] ) ) {
            $variant = array();
            $variant_message = self::text( $input, 'variant_message' );
            $variant_label = sanitize_text_field( self::text( $input, 'variant_label' ) );
            $variant_url = trim( self::text( $input, 'variant_url' ) );
            if ( strlen( $variant_message ) > 4096 || strlen( $variant_label ) > 120 || strlen( $variant_url ) > 2048 ) {
                throw new Campaign_Field_Error( 'variant_message', esc_html__( 'Variant B exceeds the message or button length limit.', 'tickloom-notification-promo-bars' ) );
            }
            $variant_message = self::message_html( $variant_message );
            if ( '' !== $variant_message || '' !== $variant_label || '' !== $variant_url ) {
                $variant = array( 'message_html' => $variant_message, 'cta_label' => $variant_label, 'cta_url' => '' === $variant_url ? '' : self::cta_url( $variant_url ) );
                $base = array( 'message_html' => $message, 'cta_label' => $label, 'cta_url' => $url );
                if ( array_filter( $variant, 'strlen' ) === array_intersect_key( $base, array_filter( $variant, 'strlen' ) ) ) {
                    $variant = array();
                }
            }
        }
        $timer = Countdown::validated_id( $input, $previous );
        $shared = array_key_exists( 'shared_timer', $input )
            ? '1' === self::choice( $input, 'shared_timer', array( '', '1' ) )
            : ! empty( $previous['shared_timer'] );
        if ( $shared && ( '' === $timer || ( ( empty( $previous['shared_timer'] ) || $timer !== ( $previous['countdown_id'] ?? '' ) )
            && ! Countdown::shared_deadline( $timer ) ) ) ) {
            throw new Campaign_Field_Error( 'countdown_id', esc_html__( 'Choose an active fixed Tickloom timer for the shared deadline.', 'tickloom-notification-promo-bars' ) );
        }
        $shared_popup = $shared ? (int) ( $previous['shared_popup_id'] ?? 0 ) : 0;
        if ( $shared && ! empty( $input['shared_popup_id'] ) ) {
            $candidate = self::signup_popup( self::text( $input, 'shared_popup_id' ) );
            if ( ! is_callable( array( '\\Tickloom\\Popups\\Shared_Campaign', 'uses_deadline' ) )
                || ! \Tickloom\Popups\Shared_Campaign::uses_deadline( $candidate, $timer ) ) {
                throw new Campaign_Field_Error( 'countdown_id', esc_html__( 'Choose a popup that uses the same fixed deadline.', 'tickloom-notification-promo-bars' ) );
            }
            $shared_popup = $candidate;
        }
        if ( '1' === self::text( $input, 'remove_shared_popup' ) || ( ! empty( $previous['countdown_id'] ) && $timer !== $previous['countdown_id'] ) ) {
            $shared_popup = 0;
        }
        list( $cross_sell_auto, $cross_sell_product ) = self::cart_cross_sell( $input, $previous );
        return array(
            'schema_version' => self::SCHEMA,
            'external_form' => Forms::input( $input, $previous['external_form'] ?? array() ),
            'hide_for_subscribers' => isset( $input['subscriber_controls'] ) && Forms::signups_available()
                ? '1' === self::text( $input, 'hide_for_subscribers' ) : ! empty( $previous['hide_for_subscribers'] ),
            'variant' => $variant,
            'measure' => isset( $input['test_controls'] ) ? '1' === self::text( $input, 'measure' ) : ( $previous['measure'] ?? false ),
            'utm' => self::utm_input( $input, $previous['utm'] ?? array() ),
            'message_html' => $message,
            'cta_label' => $label,
            'cta_url' => $url,
            'position' => $position,
            'preset' => $preset,
            'background' => $background,
            'foreground' => $foreground,
            'schedule' => $mode,
            'priority' => $priority,
            'paused' => '1' === self::text( $input, 'paused' ),
            'devices' => $devices ?: self::DEVICES,
            'timezone' => $zone->getName(),
            'start' => $start,
            'end' => $end,
            'weekly' => $hours,
            'display_scope' => self::choice( $input, 'display_scope', self::SCOPES, 'site' ),
            'scroll_after' => self::scroll_after( array_key_exists( 'scroll_after', $input )
                ? self::text( $input, 'scroll_after' ) : (string) ( $previous['scroll_after'] ?? 0 ) ),
            'visit_audience' => self::choice( $input, 'visit_audience', array( 'all', 'new', 'returning' ), $previous['visit_audience'] ?? 'all' ),
            'referrer_host' => self::referrer_host( $referrer ),
            'shipping_goal' => self::shipping_goal( array_key_exists( 'shipping_goal', $input )
                ? self::text( $input, 'shipping_goal' ) : ( $previous['shipping_goal'] ?? '' ) ),
            'shipping_goal_mode' => self::choice( $input, 'shipping_goal_mode', array( 'manual', 'automatic' ), $previous['shipping_goal_mode'] ?? 'manual' ),
            'woo_coupon_id' => array_key_exists( 'woo_coupon_id', $input )
                ? Woo_Coupon::input( self::text( $input, 'woo_coupon_id' ), (int) ( $previous['woo_coupon_id'] ?? 0 ) )
                : (int) ( $previous['woo_coupon_id'] ?? 0 ),
            'cart_summary' => isset( $input['cart_bar_controls'] ) ? '1' === self::text( $input, 'cart_summary' ) : true === ( $previous['cart_summary'] ?? false ),
            'cart_cross_sell' => $cross_sell_auto,
            'cart_cross_sell_product' => $cross_sell_product,
            'checkout_label' => self::checkout_label( array_key_exists( 'checkout_label', $input ) ? self::text( $input, 'checkout_label' ) : ( $previous['checkout_label'] ?? '' ) ),
            'signup_popup' => self::signup_popup( array_key_exists( 'signup_popup', $input )
                ? self::text( $input, 'signup_popup' ) : (string) ( $previous['signup_popup'] ?? 0 ) ),
            'include_paths' => self::display_rules( $input, 'include_paths', $posts ),
            'exclude_paths' => self::display_rules( $input, 'exclude_paths' ),
            'dismissal' => $dismissal,
            'ttl_hours' => $ttl,
            'new_tab' => '1' === self::text( $input, 'new_tab' ),
            'custom_css' => self::parse_css( self::text( $input, 'custom_css' ) ),
            'countdown_id' => $timer,
            'shared_timer' => $shared,
            'shared_popup_id' => $shared_popup,
            'cta_style' => self::button_input( 'cta', $input, $previous ),
            'close_style' => self::button_input( 'close', $input, $previous ),
            'alignment' => self::choice( $input, 'alignment', self::ALIGNMENTS,
                in_array( $previous['alignment'] ?? '', self::ALIGNMENTS, true ) ? $previous['alignment'] : '' ),
            'close_symbol' => self::close_symbol_input( $input, $previous ),
            'hide_close' => isset( $input['close_controls'] )
                ? '1' === self::text( $input, 'hide_close' )
                : true === ( $previous['hide_close'] ?? false ),
            'close_x' => self::choice( $input, 'close_x', self::CLOSE_X, $close['close_x'] ),
            'close_y' => self::choice( $input, 'close_y', self::CLOSE_Y, $close['close_y'] ),
        );
    }

    private static function cart_cross_sell( array $input, array $previous ): array {
        $saved = Woo_Cross_Sell::id( $previous['cart_cross_sell_product'] ?? 0 );
        $automatic = ! $saved && true === ( $previous['cart_cross_sell'] ?? false );
        $field = 'cart_cross_sell_product';
        if ( ! array_key_exists( $field, $input ) ) {
            // Quick Create, inactive WooCommerce and older editors omit the picker.
            return array( $automatic, $saved );
        }
        $value = self::text( $input, $field );
        if ( '' === $value || ( 'auto' === $value && $automatic ) ) {
            return array( 'auto' === $value, 0 );
        }
        $id = Woo_Cross_Sell::id( $value );
        if ( ! $id || ( $id !== $saved && ! isset( Woo_Cross_Sell::choices()[ $id ] ) ) ) {
            throw new Campaign_Field_Error( 'cart_cross_sell_product', esc_html__( 'Choose a product listed as a WooCommerce cross-sell.', 'tickloom-notification-promo-bars' ) );
        }
        // A saved product can become unavailable between visits. Keep the choice on unrelated edits.
        return array( false, $id );
    }

    public static function close_position( array $campaign ): array {
        return array(
            'close_x' => in_array( $campaign['close_x'] ?? '', self::CLOSE_X, true ) ? $campaign['close_x'] : self::CLOSE_POSITION['close_x'],
            'close_y' => in_array( $campaign['close_y'] ?? '', self::CLOSE_Y, true ) ? $campaign['close_y'] : self::CLOSE_POSITION['close_y'],
        );
    }

    public static function close_symbol( $value ): ?string {
        return is_string( $value ) && strlen( $value ) <= 32 && preg_match( '/\A(?=[^\p{C}\p{Z}])\X\z/u', $value )
            ? $value
            : null;
    }

    private static function close_symbol_input( array $input, array $previous ): string {
        if ( ! isset( $input['close_controls'] ) ) {
            return self::close_symbol( $previous['close_symbol'] ?? '' ) ?? self::DEFAULT_CLOSE_SYMBOL;
        }
        $value = trim( self::text( $input, 'close_symbol' ) );
        if ( '' === $value ) {
            return self::DEFAULT_CLOSE_SYMBOL;
        }
        if ( null === self::close_symbol( $value ) ) {
            throw new Campaign_Field_Error( 'close_symbol', esc_html__( 'Enter one visible character for the close button.', 'tickloom-notification-promo-bars' ) );
        }
        return $value;
    }

    public static function alignment( array $campaign ): string {
        $saved = $campaign['alignment'] ?? '';
        if ( in_array( $saved, self::ALIGNMENTS, true ) ) {
            return $saved;
        }
        $legacy = $campaign['custom_css']['text-align'] ?? '';
        return in_array( $legacy, array( 'start', 'center', 'end' ), true ) ? $legacy : 'start';
    }

    private static function checkout_label( string $value ): string {
        $label = sanitize_text_field( $value );
        if ( strlen( $label ) > 120 ) {
            throw new Campaign_Field_Error( 'checkout_label', esc_html__( 'Keep the checkout label within 120 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        return $label;
    }

    public static function cta_presets(): array {
        return array_map( static fn( $style ) => $style + self::CTA_PRESET_DEFAULTS, self::CTA_PRESETS );
    }

    public static function cta_preset_for( array $style ): string {
        foreach ( self::cta_presets() as $key => $preset ) {
            if ( $preset == $style ) {
                return $key;
            }
        }
        return '';
    }

    private static function button_input( string $button, array $input, array $previous ): array {
        if ( ! isset( $input['button_style_controls'] ) ) {
            return self::button_style( $previous[ $button . '_style' ] ?? array() );
        }
        if ( 'cta' === $button ) {
            $preset = self::choice( $input, 'cta_style_preset', array_merge( array( '' ), array_keys( self::CTA_PRESETS ) ), '' );
            if ( '' !== $preset ) {
                return self::cta_presets()[ $preset ];
            }
        }
        $style = array();
        foreach ( self::BUTTON_COLORS as $name ) {
            $key = $button . '_' . $name;
            if ( '1' === self::text( $input, $key . '_custom' ) ) {
                $style[ $name ] = self::color( $input, $key );
            }
        }
        foreach ( self::BUTTON_TYPOGRAPHY as $name => $choices ) {
            $style[ $name ] = self::text( $input, $button . '_' . $name );
        }
        if ( 'cta' === $button ) {
            $saved = self::button_style( $previous['cta_style'] ?? array() );
            $style['border_width'] = self::choice( $input, 'cta_border_width', self::CTA_BORDER_WIDTHS, $saved['border_width'] ?? '0' );
            $style['border_color'] = isset( $input['cta_border_color'] ) ? self::color( $input, 'cta_border_color' ) : ( $saved['border_color'] ?? '' );
            foreach ( self::CTA_SPACING as $key => $maximum ) {
                $field = 'cta_' . $key;
                $value = isset( $input[ $field ] ) ? self::text( $input, $field ) : ( $saved[ $key ] ?? '' );
                if ( '' !== $value && ! self::valid_cta_spacing( $value, $maximum ) ) {
                    /* translators: %d: maximum pixel value. */
                    $message = sprintf( esc_html__( 'Enter a whole number from 0 to %d pixels.', 'tickloom-notification-promo-bars' ), $maximum );
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed field name and escaped translated message.
                    throw new Campaign_Field_Error( $field, $message );
                }
                $style[ $key ] = $value;
            }
        }
        return self::button_style( $style );
    }

    public static function button_style( $values ): array {
        if ( ! is_array( $values ) ) {
            return array();
        }
        $style = array();
        foreach ( self::BUTTON_COLORS as $name ) {
            $value = $values[ $name ] ?? null;
            $color = is_string( $value ) ? sanitize_hex_color( $value ) : null;
            if ( $color ) {
                $style[ $name ] = $color;
            }
        }
        foreach ( self::BUTTON_TYPOGRAPHY as $name => $choices ) {
            if ( in_array( $values[ $name ] ?? null, $choices, true ) ) {
                $style[ $name ] = $values[ $name ];
            }
        }
        if ( in_array( $values['border_width'] ?? null, self::CTA_BORDER_WIDTHS, true ) ) {
            $style['border_width'] = $values['border_width'];
        }
        $border = $values['border_color'] ?? null;
        if ( is_string( $border ) && sanitize_hex_color( $border ) ) {
            $style['border_color'] = $border;
        }
        foreach ( self::CTA_SPACING as $key => $maximum ) {
            if ( self::valid_cta_spacing( $values[ $key ] ?? null, $maximum ) ) {
                $style[ $key ] = $values[ $key ];
            }
        }
        return $style;
    }

    private static function valid_cta_spacing( $value, int $maximum ): bool {
        return is_string( $value ) && preg_match( '/^(?:0|[1-9][0-9]?)$/D', $value ) && (int) $value <= $maximum;
    }

    public static function devices( array $campaign ): array {
        return $campaign['devices'] ?? ( ! empty( $campaign['hide_small'] ) ? array( 'tablet', 'desktop' ) : self::DEVICES );
    }

    private const CSS_RULES = array(
        'background-color' => '#(?:[0-9a-f]{3}|[0-9a-f]{6})',
        'color' => '#(?:[0-9a-f]{3}|[0-9a-f]{6})',
        'border-color' => '#(?:[0-9a-f]{3}|[0-9a-f]{6})',
        'border-radius' => '(?:0|(?:[1-9]|[1-3][0-9]|4[0-8])px)',
        'border-width' => '(?:0|[1-4]px)',
        'border-style' => '(?:none|solid|dashed|dotted)',
        'font-size' => '(?:1[2-9]|2[0-9]|3[0-2])px',
        'font-weight' => '[4-8]00',
        'letter-spacing' => '(?:0|[1-3]px)',
        'text-align' => '(?:start|center|end)',
        'text-transform' => '(?:none|uppercase|lowercase|capitalize)',
        'padding-block' => '(?:0|(?:[1-9]|1[0-9]|2[0-4])px)',
        'padding-inline' => '(?:0|(?:[1-9]|1[0-9]|2[0-4])px)',
    );

    public static function safe_css( array $values ): array {
        $safe = array();
        foreach ( self::CSS_RULES as $name => $rule ) {
            if ( is_string( $values[ $name ] ?? null ) && preg_match( '/^(?:' . $rule . ')$/Di', $values[ $name ] ) ) {
                $safe[ $name ] = strtolower( $values[ $name ] );
            }
        }
        return $safe;
    }

    private static function parse_css( string $raw ): array {
        if ( strlen( $raw ) > 2048 ) {
            throw new Campaign_Field_Error( 'custom_css', esc_html__( 'Keep custom CSS within 2,048 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        $values = array();
        foreach ( preg_split( '/[;\r\n]+/', $raw ) as $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                continue;
            }
            if ( ! preg_match( '/^([a-z-]+)\s*:\s*([^:]+)$/D', $line, $parts ) || ! self::safe_css( array( $parts[1] => trim( $parts[2] ) ) ) ) {
                throw new Campaign_Field_Error( 'custom_css', esc_html__( 'Use supported CSS declarations with valid values. Selectors, URLs and positioning rules are unavailable.', 'tickloom-notification-promo-bars' ) );
            }
            $values[ $parts[1] ] = trim( $parts[2] );
        }
        return self::safe_css( $values );
    }

    public static function css_text( array $values ): string {
        $lines = array();
        foreach ( self::safe_css( $values ) as $name => $value ) {
            $lines[] = $name . ': ' . $value . ';';
        }
        return implode( "\n", $lines );
    }

    public static function css_properties(): array {
        return array_keys( self::CSS_RULES );
    }

    private static function color( array $input, string $key ): string {
        $value = self::text( $input, $key );
        if ( '' !== $value && ! str_starts_with( $value, '#' ) ) {
            $value = '#' . $value;
        }
        $color = sanitize_hex_color( $value );
        if ( null === $color ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $key, esc_html__( 'Use hexadecimal colors in the format #123456.', 'tickloom-notification-promo-bars' ) );
        }
        return $color;
    }

    public static function contrast( string $first, string $second ): float {
        $luminance = static function ( string $color ): float {
            $hex = substr( $color, 1 );
            if ( strlen( $hex ) === 3 ) {
                $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
            }
            $rgb = array_map( static function ( $part ) {
                $v = hexdec( $part ) / 255;
                return $v <= 0.04045 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
            }, str_split( $hex, 2 ) );
            return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
        };
        $levels = array( $luminance( $first ), $luminance( $second ) );
        return ( max( $levels ) + 0.05 ) / ( min( $levels ) + 0.05 );
    }

    public static function public_post( $post ): bool {
        return $post instanceof \WP_Post && in_array( $post->post_type, array( 'post', 'page' ), true )
            && 'publish' === $post->post_status && '' === $post->post_password && is_post_publicly_viewable( $post );
    }

    public static function path( string $value ): ?string {
        $decoded = rawurldecode( $value );
        if ( ! str_starts_with( $decoded, '/' ) || str_starts_with( $decoded, '//' )
            || str_contains( $decoded, '\\' ) || preg_match( '/[?#\x00-\x1f\x7f]|(?:^|\/)\.{1,2}(?:\/|$)/', $decoded )
            || preg_match( '//u', $decoded ) !== 1 ) {
            return null;
        }
        return rtrim( preg_replace( '~/+~', '/', $decoded ), '/' ) ?: '/';
    }

    public static function display_rules_text( array $rules ): string {
        return implode( "\n", array_map(
            array( Url_Rules::class, 'text' ),
            $rules
        ) );
    }

    private static function display_rules( array $input, string $key, array $rules = array() ): array {
        $value = self::text( $input, $key );
        if ( strlen( $value ) > self::DISPLAY_RULE_LIMIT ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $key, esc_html__( 'Keep each set of display rules within 16,384 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        $regex = 0;
        $lines = Url_Rules::lines( $value );
        if ( null === $lines ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field identifiers route validation errors only.
            throw new Campaign_Field_Error( $key, esc_html__( 'Enter display rules as valid UTF-8 text.', 'tickloom-notification-promo-bars' ) );
        }
        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                continue;
            }
            $rule = Url_Rules::line( $line, self::path(...) );
            if ( null === $rule || ( 'regex' === $rule[0] && ++$regex > Url_Rules::MAX_REGEX ) ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field identifiers route validation errors only.
                throw new Campaign_Field_Error( $key, esc_html__( 'Use one same-site URL, post or page ID, exact path, prefix path, or valid regex followed by a pattern per line. Use up to 8 regex rules per list.', 'tickloom-notification-promo-bars' ) );
            }
            $rules[] = $rule;
        }
        if ( strlen( self::display_rules_text( $rules ) ) > self::DISPLAY_RULE_LIMIT ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $key, esc_html__( 'Keep each set of display rules within 16,384 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        return $rules;
    }


    private static function clock_time( string $value ): bool {
        return (bool) preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value );
    }

    public static function valid_schedule( array $config ): bool {
        if ( 'weekly' !== $config['schedule'] ) {
            return 'always' === $config['schedule'] || ( 'once' === $config['schedule']
                && ( ! $config['start'] || ! $config['end'] || $config['end'] > $config['start'] ) );
        }
        $rule = $config['weekly'] ?? array();
        if ( ! is_array( $rule ) || ! is_array( $rule['days'] ?? null ) || ! $rule['days']
            || array_diff( $rule['days'], range( 1, 7 ) ) || ! is_string( $rule['from'] ?? null ) || ! is_string( $rule['to'] ?? null )
            || ! self::clock_time( $rule['from'] ) || ! self::clock_time( $rule['to'] )
            || ! is_string( $config['timezone'] ?? null ) ) {
            return false;
        }
        try {
            new DateTimeZone( $config['timezone'] );
        } catch ( \Exception $error ) {
            return false;
        }
        return ! $config['start'] || ! $config['end'] || $config['end'] > $config['start'];
    }

    public static function valid_name( string $name ): bool {
        return 1 === preg_match( '/\A.{0,160}\z/us', $name );
    }

    public static function text( array $input, string $key ): string {
        $value = $input[ $key ] ?? '';
        if ( ! is_string( $value ) ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $key, esc_html__( 'Each campaign field must contain a single value.', 'tickloom-notification-promo-bars' ) );
        }
        return $value;
    }

    private static function choice( array $input, string $key, array $options, ?string $default = null ): string {
        $value = self::text( $input, $key );
        if ( '' === $value && null !== $default ) {
            return $default;
        }
        if ( ! in_array( $value, $options, true ) ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $key, esc_html__( 'One of the campaign selections is invalid.', 'tickloom-notification-promo-bars' ) );
        }
        return $value;
    }

    private static function cta_url( string $url ): string {
        if ( str_starts_with( $url, '#' ) || ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) && ! str_contains( $url, '\\' ) ) ) {
            $url = home_url( str_starts_with( $url, '#' ) ? '/' . $url : $url );
        }
        $safe = esc_url_raw( $url, array( 'http', 'https' ) );
        $parts = wp_parse_url( $safe );
        if ( ! preg_match( '~^https?://~i', $url ) || ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || str_contains( $url, '\\' ) ) {
            throw new Campaign_Field_Error( 'cta_url', esc_html__( 'Use an HTTP or HTTPS button URL, a site-relative path, or a fragment.', 'tickloom-notification-promo-bars' ) );
        }
        return $safe;
    }

    private static function schedule_boundary( array $input, string $field, string $fold, DateTimeZone $zone ): int {
        $occurrence = self::choice( $input + array( $fold => '' ), $fold, array( '', 'earlier', 'later' ) );
        $wall_time = self::text( $input, $field );
        try {
            return self::local_timestamp( $wall_time, $zone, $occurrence );
        } catch ( InvalidArgumentException $error ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the caught message is escaped by local_timestamp and rendered as text.
            throw new Campaign_Field_Error( $field, $error->getMessage() );
        }
    }

    public static function local_timestamp( string $local, DateTimeZone $zone, string $fold, bool $advance_gap = false ): int {
        $utc = new DateTimeZone( 'UTC' );
        $wall = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $local, $utc );
        if ( ! $wall || $wall->format( 'Y-m-d\TH:i' ) !== $local ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a valid date and time for both schedule boundaries.', 'tickloom-notification-promo-bars' ) );
        }
        $timestamp = $wall->getTimestamp();
        $transitions = $zone->getTransitions( $timestamp - 172800, $timestamp + 172800 );
        $offsets = $transitions ? array_unique( array_column( $transitions, 'offset' ) ) : array( $zone->getOffset( $wall ) );
        $candidates = array();
        foreach ( $offsets as $offset ) {
            $candidate = $timestamp - $offset;
            if ( ( new DateTimeImmutable( '@' . $candidate ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i' ) === $local ) {
                $candidates[] = $candidate;
            }
        }
        if ( ! $candidates ) {
            if ( $advance_gap && $transitions ) {
                $before = $transitions[0]['offset'];
                foreach ( array_slice( $transitions, 1 ) as $transition ) {
                    if ( $timestamp >= $transition['ts'] + $before && $timestamp < $transition['ts'] + $transition['offset'] ) {
                        return $transition['ts'];
                    }
                    $before = $transition['offset'];
                }
            }
            throw new InvalidArgumentException( esc_html__( 'This local time does not exist in the selected time zone. Choose another time.', 'tickloom-notification-promo-bars' ) );
        }
        return 'later' === $fold ? max( $candidates ) : min( $candidates );
    }

    public static function state( array $campaign, int $now ): string {
        return self::window( $campaign, $now )[0];
    }

    private static function window( array $campaign, int $now ): array {
        $result = self::scheduled_window( $campaign, $now );
        if ( 'active' !== $result[0] || empty( $campaign['shared_timer'] ) ) {
            return $result;
        }
        $deadline = Countdown::shared_deadline( $campaign['countdown_id'] ?? '' );
        if ( $deadline <= $now ) {
            return array( $deadline ? 'ended' : 'unavailable', null );
        }
        return array( 'active', $result[1] ? min( $result[1], $deadline ) : $deadline );
    }

    private static function scheduled_window( array $campaign, int $now ): array {
        if ( $campaign['paused'] ) {
            return array( 'paused', null );
        }
        if ( 'always' === $campaign['schedule'] ) {
            return array( 'active', null );
        }
        if ( $campaign['end'] && $now >= $campaign['end'] ) {
            return array( 'ended', null );
        }
        if ( $campaign['start'] && $now < $campaign['start'] ) {
            return array( 'scheduled', $campaign['start'] );
        }
        if ( 'once' === $campaign['schedule'] ) {
            return array( 'active', $campaign['end'] );
        }
        // Only yesterday, today and tomorrow can change a decision within 60 seconds.
        foreach ( self::weekly_windows( $campaign, $now, 1 ) as list( $start, $end ) ) {
            return $now >= $start ? array( 'active', $end ) : array( 'scheduled', $start );
        }
        return array( 'scheduled', null );
    }

    public static function upcoming_weekly_windows( array $campaign, int $now ): array {
        $windows = array();
        foreach ( self::weekly_windows( $campaign, max( $now, $campaign['start'] ), 21 ) as $window ) {
            $windows[] = $window;
            if ( 3 === count( $windows ) ) {
                break;
            }
        }
        return $windows;
    }

    private static function weekly_windows( array $campaign, int $from, int $days ): \Generator {
        $zone = new DateTimeZone( $campaign['timezone'] );
        $rule = $campaign['weekly'];
        $today = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( $zone )->format( 'Y-m-d' );
        $date = new DateTimeImmutable( $today, new DateTimeZone( 'UTC' ) );
        $overnight = $rule['from'] >= $rule['to'];
        for ( $offset = -1; $offset <= $days; $offset++ ) {
            $day = $date->modify( $offset . ' days' );
            if ( ! in_array( (int) $day->format( 'N' ), $rule['days'], true ) ) {
                continue;
            }
            $closing = $overnight ? $day->modify( '+1 day' ) : $day;
            $start = max( $campaign['start'], self::local_timestamp( $day->format( 'Y-m-d' ) . 'T' . $rule['from'], $zone, 'earlier', true ) );
            $end = self::local_timestamp( $closing->format( 'Y-m-d' ) . 'T' . $rule['to'], $zone, 'later', true );
            $end = $campaign['end'] ? min( $end, $campaign['end'] ) : $end;
            if ( $end > $start && $from < $end ) {
                yield array( $start, $end );
            }
        }
    }

    public static function scroll_after( string $value ): int {
        $value = trim( $value );
        if ( '' === $value ) {
            return 0;
        }
        if ( ! preg_match( '/^[0-9]{1,5}$/D', $value ) || (int) $value > self::MAX_SCROLL_AFTER ) {
            throw new Campaign_Field_Error( 'scroll_after', esc_html__( 'Enter a whole number from 0 to 99999 pixels.', 'tickloom-notification-promo-bars' ) );
        }
        return (int) $value;
    }

    public static function shipping_goal( string $value ): string {
        $value = str_replace( ',', '.', trim( $value ) );
        if ( '' === $value || '0' === $value ) {
            return '';
        }
        if ( ! preg_match( '/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,6})?$/D', $value ) || (float) $value <= 0 ) {
            throw new Campaign_Field_Error( 'shipping_goal', esc_html__( 'Enter a positive amount below one million or leave the field empty.', 'tickloom-notification-promo-bars' ) );
        }
        return $value;
    }

    private static function signup_popup( string $value ): int {
        if ( '' === $value || '0' === $value ) {
            return 0;
        }
        if ( ! preg_match( '/^[1-9][0-9]{0,15}$/D', $value ) || (int) $value > 9007199254740991 ) {
            throw new Campaign_Field_Error( 'signup_popup', esc_html__( 'Enter a popup ID or leave the field empty.', 'tickloom-notification-promo-bars' ) );
        }
        return (int) $value;
    }

    public static function referrer_host( string $value ): string {
        $host = strtolower( rtrim( $value, '.' ) );
        return strlen( $host ) <= 253 && preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host )
            ? $host : '';
    }

    /** Evaluate stable data against explicit time, including the next change of winner. */
    public static function resolve( array $published, int $now_ms, string $path = '/', int $post_id = 0, string $post_type = '', bool $front_page = false, string $visit = '', string $referrer = '', array $utm = array(), array $placements = array() ): array {
        $until = $now_ms + 60000;
        $winner = null;
        $now = intdiv( $now_ms, 1000 );
        foreach ( $published as $id => $campaign ) {
            $position = $campaign['position'] ?? 'bottom';
            if ( ( 'block' === $position && ! in_array( $id, $placements['blocks'] ?? array(), true ) )
                || ( 'header' === $position && empty( $placements['header'] ) ) ) {
                continue;
            }
            if ( ! self::matches_utm( $campaign['utm'] ?? array(), $utm ) ) {
                continue;
            }
            $audience = $campaign['visit_audience'] ?? 'all';
            $host = $campaign['referrer_host'] ?? '';
            if ( ( 'all' !== $audience && $audience !== $visit )
                || ( '' !== $host && $referrer !== $host && ! str_ends_with( $referrer, '.' . $host ) ) ) {
                continue;
            }
            $posts = $campaign['target_posts'] ?? array();
            $includes = $campaign['include_paths'] ?? array();
            $scope_matches = match ( $campaign['display_scope'] ?? 'site' ) {
                'site' => ! $posts && ! $includes,
                'posts' => 'post' === $post_type,
                'pages' => 'page' === $post_type,
                'homepage' => $front_page,
                default => false,
            };
            if ( Url_Rules::matches( $campaign['exclude_paths'] ?? array(), $path, $post_id, true )
                || ( ! $scope_matches && ! in_array( $post_id, $posts, true ) && ! Url_Rules::matches( $includes, $path, $post_id ) ) ) {
                continue;
            }
            list( $state, $boundary ) = self::window( $campaign, $now );
            if ( $boundary ) {
                $until = min( $until, $boundary * 1000 );
            }
            if ( 'active' !== $state ) {
                continue;
            }
            if ( null === $winner || $campaign['priority'] > $winner['priority'] || ( $campaign['priority'] === $winner['priority'] && $id < $winner['id'] ) ) {
                $winner = array( 'id' => $id ) + $campaign;
            }
        }
        return array( $winner, $until );
    }
}
