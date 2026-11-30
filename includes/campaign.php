<?php

namespace Tickloom\PromoBars;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Campaign_Field_Error extends InvalidArgumentException {
    public function __construct( public readonly string $field, string $message ) {
        parent::__construct( $message );
    }
}

final class Campaign {
    public const SCHEMA = 1;
    public const PRESETS = array( 'midnight', 'mist', 'coral' );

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
        if ( '' === trim( html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
            throw new Campaign_Field_Error( 'message_html', esc_html__( 'Enter a message for the bar.', 'tickloom-notification-promo-bars' ) );
        }

        $label = sanitize_text_field( self::text( $input, 'cta_label' ) );
        $url = trim( self::text( $input, 'cta_url' ) );
        if ( strlen( $label ) > 120 || strlen( $url ) > 2048 || ( '' === $label ) !== ( '' === $url ) ) {
            $field = '' === $label || strlen( $label ) > 120 ? 'cta_label' : 'cta_url';
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $field, esc_html__( 'Enter both a short button label and its URL, or leave both fields empty.', 'tickloom-notification-promo-bars' ) );
        }
        if ( '' !== $url ) {
            $url = self::cta_url( $url );
        }

        $position = self::choice( $input, 'position', array( 'top', 'bottom' ) );
        $preset = self::choice( $input, 'preset', self::PRESETS );
        $background = self::color( $input, 'background' );
        $foreground = self::color( $input, 'foreground' );
        if ( ( '' === $background ) !== ( '' === $foreground ) ) {
            throw new Campaign_Field_Error( '' === $background ? 'background' : 'foreground', esc_html__( 'Enter both custom colors, or leave both empty to use the preset.', 'tickloom-notification-promo-bars' ) );
        }
        $mode = self::choice( $input, 'schedule', array( 'always', 'once', 'weekly' ) );
        $priority = filter_var( self::text( $input, 'priority' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => -1000, 'max_range' => 1000 ) ) );
        if ( false === $priority ) {
            throw new Campaign_Field_Error( 'priority', esc_html__( 'Enter a priority between −1000 and 1000.', 'tickloom-notification-promo-bars' ) );
        }

        $zone = new DateTimeZone( $previous['timezone'] ?? wp_timezone_string() );
        $start = $end = 0;
        if ( 'once' === $mode || ( 'weekly' === $mode && '' !== self::text( $input, 'starts_at' ) ) ) {
            $start = self::schedule_boundary( $input, 'starts_at', 'start_fold', $zone );
        }
        if ( 'once' === $mode || ( 'weekly' === $mode && '' !== self::text( $input, 'ends_at' ) ) ) {
            $end = self::schedule_boundary( $input, 'ends_at', 'end_fold', $zone );
        }
        if ( ( 'once' === $mode || ( $start && $end ) ) && $start >= $end ) {
            throw new Campaign_Field_Error( 'ends_at', esc_html__( 'The end must be after the start.', 'tickloom-notification-promo-bars' ) );
        }

        $hours = array();
        if ( 'weekly' === $mode ) {
            $days = array_filter( range( 1, 7 ), static fn( $day ) => '1' === self::text( $input, 'day_' . $day ) );
            $from = self::text( $input, 'weekly_from' );
            $to = self::text( $input, 'weekly_to' );
            if ( ! $days || $from === $to || ! self::clock_time( $from ) || ! self::clock_time( $to ) ) {
                $field = ! $days ? 'weekly_days' : ( ! self::clock_time( $from ) ? 'weekly_from' : 'weekly_to' );
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
                throw new Campaign_Field_Error( $field, esc_html__( 'Select a weekday and enter two different weekly times.', 'tickloom-notification-promo-bars' ) );
            }
            $hours = array( 'days' => array_values( $days ), 'from' => $from, 'to' => $to );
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
                $posts[] = $post->ID;
            }
        }
        $dismissal = self::choice( $input + array( 'dismissal' => 'session' ), 'dismissal', array( 'session', 'ttl' ) );
        $ttl = 'ttl' === $dismissal ? filter_var( self::text( $input, 'ttl_hours' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 720 ) ) ) : 0;
        if ( false === $ttl ) {
            throw new Campaign_Field_Error( 'ttl_hours', esc_html__( 'Enter a dismissal period between 1 and 720 hours.', 'tickloom-notification-promo-bars' ) );
        }

        return array(
            'schema_version' => self::SCHEMA,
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
            'hide_small' => '1' === self::text( $input, 'hide_small' ),
            'timezone' => $zone->getName(),
            'start' => $start,
            'end' => $end,
            'weekly' => $hours,
            'target_posts' => $posts,
            'include_paths' => self::path_rules( $input, 'include_paths' ),
            'exclude_paths' => self::path_rules( $input, 'exclude_paths' ),
            'dismissal' => $dismissal,
            'ttl_hours' => $ttl,
            'new_tab' => '1' === self::text( $input, 'new_tab' ),
            'custom_css' => self::parse_css( self::text( $input, 'custom_css' ) ),
            'countdown_id' => Countdown::validated_id( $input, $previous ),
        );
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

    private static function path_rules( array $input, string $key ): array {
        $value = self::text( $input, $key );
        if ( strlen( $value ) > 4096 ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $key, esc_html__( 'The path rules exceed the 4,096-byte limit.', 'tickloom-notification-promo-bars' ) );
        }
        $rules = array();
        foreach ( preg_split( '/\R/', $value ) as $line ) {
            if ( '' === trim( $line ) ) {
                continue;
            }
            if ( ! preg_match( '/^(exact|prefix)\s+(.+)$/D', trim( $line ), $match ) || null === ( $path = self::path( trim( $match[2] ) ) ) ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
                throw new Campaign_Field_Error( $key, esc_html__( 'Start each path rule with exact or prefix, followed by a path beginning with /.', 'tickloom-notification-promo-bars' ) );
            }
            $rules[] = array( $match[1], $path );
        }
        return $rules;
    }

    private static function matches( array $rules, string $path ): bool {
        foreach ( $rules as $rule ) {
            if ( $rule[1] === $path || ( 'prefix' === $rule[0] && ( '/' === $rule[1] || str_starts_with( $path, $rule[1] . '/' ) ) ) ) {
                return true;
            }
        }
        return false;
    }

    private static function clock_time( string $value ): bool {
        return (bool) preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value );
    }

    public static function valid_schedule( array $config ): bool {
        if ( 'weekly' !== $config['schedule'] ) {
            return 'always' === $config['schedule'] || ( 'once' === $config['schedule'] && $config['end'] > $config['start'] );
        }
        $rule = $config['weekly'] ?? array();
        if ( ! is_array( $rule ) || ! is_array( $rule['days'] ?? null ) || ! $rule['days']
            || array_diff( $rule['days'], range( 1, 7 ) ) || ! is_string( $rule['from'] ?? null ) || ! is_string( $rule['to'] ?? null )
            || $rule['from'] === $rule['to'] || ! self::clock_time( $rule['from'] ) || ! self::clock_time( $rule['to'] )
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

    public static function text( array $input, string $key ): string {
        $value = $input[ $key ] ?? '';
        if ( ! is_string( $value ) ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $key, esc_html__( 'Each campaign field must contain a single value.', 'tickloom-notification-promo-bars' ) );
        }
        return $value;
    }

    private static function choice( array $input, string $key, array $options ): string {
        $value = self::text( $input, $key );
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
            $first = self::local_timestamp( $wall_time, $zone, 'earlier' );
            $last = self::local_timestamp( $wall_time, $zone, 'later' );
        } catch ( InvalidArgumentException $error ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the caught message is escaped by local_timestamp and rendered as text.
            throw new Campaign_Field_Error( $field, $error->getMessage() );
        }
        if ( $first !== $last && '' === $occurrence ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is routing metadata; the message and markup are escaped separately.
            throw new Campaign_Field_Error( $fold, esc_html__( 'This hour repeats. Choose the UTC offset for this boundary.', 'tickloom-notification-promo-bars' ) );
        }
        return 'later' === $occurrence ? $last : $first;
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
        $overnight = $rule['from'] > $rule['to'];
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

    /** Evaluate stable data against explicit time, including the next change of winner. */
    public static function resolve( array $published, int $now_ms, string $path = '/', int $post_id = 0 ): array {
        $until = $now_ms + 60000;
        $winner = null;
        $now = intdiv( $now_ms, 1000 );
        foreach ( $published as $id => $campaign ) {
            $posts = $campaign['target_posts'] ?? array();
            $includes = $campaign['include_paths'] ?? array();
            if ( self::matches( $campaign['exclude_paths'] ?? array(), $path )
                || ( ( $posts || $includes ) && ! in_array( $post_id, $posts, true ) && ! self::matches( $includes, $path ) ) ) {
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
