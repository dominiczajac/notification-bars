<?php

namespace Tickloom\PromoBars;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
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
            throw new InvalidArgumentException( __( 'Keep the campaign message within 4,096 bytes.', 'tickloom-notification-promo-bars' ) );
        }
        $message = self::message_html( $message );
        if ( '' === trim( html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
            throw new InvalidArgumentException( __( 'Enter a message for the bar.', 'tickloom-notification-promo-bars' ) );
        }

        $label = sanitize_text_field( self::text( $input, 'cta_label' ) );
        $url = trim( self::text( $input, 'cta_url' ) );
        if ( strlen( $label ) > 120 || strlen( $url ) > 2048 || ( '' === $label ) !== ( '' === $url ) ) {
            throw new InvalidArgumentException( __( 'Enter both a short button label and its URL, or leave both fields empty.', 'tickloom-notification-promo-bars' ) );
        }
        if ( '' !== $url ) {
            $url = self::cta_url( $url );
        }

        $position = self::choice( $input, 'position', array( 'top', 'bottom' ) );
        $preset = self::choice( $input, 'preset', self::PRESETS );
        $mode = self::choice( $input, 'schedule', array( 'always', 'once' ) );
        $priority = filter_var( self::text( $input, 'priority' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => -1000, 'max_range' => 1000 ) ) );
        if ( false === $priority ) {
            throw new InvalidArgumentException( __( 'Enter a priority between −1000 and 1000.', 'tickloom-notification-promo-bars' ) );
        }

        $zone = new DateTimeZone( $previous['timezone'] ?? wp_timezone_string() );
        $start = $end = 0;
        if ( 'once' === $mode ) {
            $start = self::local_timestamp( self::text( $input, 'starts_at' ), $zone, self::choice( $input, 'start_fold', array( 'earlier', 'later' ) ) );
            $end = self::local_timestamp( self::text( $input, 'ends_at' ), $zone, self::choice( $input, 'end_fold', array( 'earlier', 'later' ) ) );
            if ( $start >= $end ) {
                throw new InvalidArgumentException( __( 'The end must be after the start.', 'tickloom-notification-promo-bars' ) );
            }
        }

        return array(
            'schema_version' => self::SCHEMA,
            'message_html' => $message,
            'cta_label' => $label,
            'cta_url' => $url,
            'position' => $position,
            'preset' => $preset,
            'schedule' => $mode,
            'priority' => $priority,
            'paused' => '1' === self::text( $input, 'paused' ),
            'hide_small' => '1' === self::text( $input, 'hide_small' ),
            'timezone' => $zone->getName(),
            'start' => $start,
            'end' => $end,
        );
    }

    public static function text( array $input, string $key ): string {
        $value = $input[ $key ] ?? '';
        if ( ! is_string( $value ) ) {
            throw new InvalidArgumentException( __( 'Each campaign field must contain a single value.', 'tickloom-notification-promo-bars' ) );
        }
        return $value;
    }

    private static function choice( array $input, string $key, array $options ): string {
        $value = self::text( $input, $key );
        if ( ! in_array( $value, $options, true ) ) {
            throw new InvalidArgumentException( __( 'One of the campaign selections is invalid.', 'tickloom-notification-promo-bars' ) );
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
            throw new InvalidArgumentException( __( 'Use an HTTP or HTTPS button URL, a site-relative path, or a fragment.', 'tickloom-notification-promo-bars' ) );
        }
        return $safe;
    }

    public static function local_timestamp( string $local, DateTimeZone $zone, string $fold ): int {
        $utc = new DateTimeZone( 'UTC' );
        $wall = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $local, $utc );
        if ( ! $wall || $wall->format( 'Y-m-d\TH:i' ) !== $local ) {
            throw new InvalidArgumentException( __( 'Enter a valid date and time for both schedule boundaries.', 'tickloom-notification-promo-bars' ) );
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
            throw new InvalidArgumentException( __( 'This local time does not exist in the selected time zone. Choose another time.', 'tickloom-notification-promo-bars' ) );
        }
        return 'later' === $fold ? max( $candidates ) : min( $candidates );
    }

    public static function state( array $campaign, int $now ): string {
        if ( $campaign['paused'] ) {
            return 'paused';
        }
        if ( 'always' === $campaign['schedule'] ) {
            return 'active';
        }
        if ( $now < $campaign['start'] ) {
            return 'scheduled';
        }
        return $now < $campaign['end'] ? 'active' : 'ended';
    }

    /** Evaluate stable data against explicit time, including the next change of winner. */
    public static function resolve( array $published, int $now_ms ): array {
        $until = $now_ms + 60000;
        $winner = null;
        $now = intdiv( $now_ms, 1000 );
        foreach ( $published as $id => $campaign ) {
            $state = self::state( $campaign, $now );
            if ( 'scheduled' === $state ) {
                $until = min( $until, $campaign['start'] * 1000 );
            }
            if ( 'active' !== $state ) {
                continue;
            }
            if ( 'once' === $campaign['schedule'] ) {
                $until = min( $until, $campaign['end'] * 1000 );
            }
            if ( null === $winner || $campaign['priority'] > $winner['priority'] || ( $campaign['priority'] === $winner['priority'] && $id < $winner['id'] ) ) {
                $winner = array( 'id' => $id ) + $campaign;
            }
        }
        return array( $winner, $until );
    }
}
