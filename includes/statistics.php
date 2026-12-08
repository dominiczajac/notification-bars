<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Statistics {
    private const META = '_tickloom_pb_totals';
    private const TOKEN_SECONDS = 120;
    private const EVENTS_PER_SLOT = 600;
    private const VIEW = 1;
    private const CLICK = 2;
    private const SAVED = 1;
    private const REJECTED = 0;
    private const REPLAY = -1;
    private const RATE_LIMITED = -2;
    private const PENDING = 2;

    private static function group( array $config ): string {
        unset( $config['id'], $config['config_revision'], $config['display_revision'], $config['paused'], $config['measure'] );
        ksort( $config );
        return hash( 'sha256', (string) wp_json_encode( $config ) );
    }

    private static function signature( int $id, array $config, string $arm, int $slot, string $nonce ): string {
        return substr( hash_hmac( 'sha256', get_current_blog_id() . '|bars|' . $id . '|' . self::group( $config ) . '|' . $arm . '|' . $slot . '|' . $nonce, wp_salt( 'nonce' ) ), 0, 32 );
    }

    public static function decision( int $id, array $config, string $preferred ): array {
        $experiment = ! empty( $config['variant'] );
        $arm = $experiment ? ( in_array( $preferred, array( 'a', 'b' ), true ) ? $preferred : ( random_int( 0, 1 ) ? 'a' : 'b' ) ) : 'a';
        $slot = intdiv( time(), self::TOKEN_SECONDS );
        $nonce = bin2hex( random_bytes( 16 ) );
        // Keep the 64-hex credential shape understood by scripts in cached HTML.
        return array( 'variant' => $arm, 'experiment' => $experiment, 'group' => substr( self::group( $config ), 0, 24 ),
            'token' => $slot . '.' . $nonce . self::signature( $id, $config, $arm, $slot, $nonce ) );
    }

    public static function totals( int $id, array $config ): array {
        $empty = array_fill_keys( array( 'a', 'b' ), array( 'view' => 0, 'click' => 0 ) );
        $entry = get_post_meta( $id, self::META, true );
        return ( $entry['group'] ?? '' ) === self::group( $config ) && is_array( $entry['counts'] ?? null ) ? $entry['counts'] : $empty;
    }

    private static function active_config( int $id, string $arm, int $now, int $sent, string $nonce, string $signature ): array {
        $post = Repository::get( $id );
        $config = $post && 'publish' === $post->post_status ? Repository::config( $id ) : array();
        if ( empty( $config['measure'] ) || ( 'b' === $arm && empty( $config['variant'] ) ) || 'active' !== Campaign::state( $config, $now )
            || ! hash_equals( self::signature( $id, $config, $arm, $sent, $nonce ), $signature ) ) {
            return array();
        }
        return $config;
    }

    private static function event_status( array $entry, string $group, int $sent, string $nonce, string $event ): int {
        if ( ( $entry['group'] ?? '' ) !== $group ) {
            return self::PENDING;
        }
        $windows = is_array( $entry['event_windows'] ?? null ) ? $entry['event_windows'] : array();
        $window = is_array( $windows[ (string) $sent ] ?? null ) ? $windows[ (string) $sent ] : array();
        $accepted = is_int( $window['accepted'] ?? null ) ? $window['accepted'] : 0;
        $tokens = is_array( $window['tokens'] ?? null ) ? $window['tokens'] : array();
        $mask = is_int( $tokens[ $nonce ] ?? null ) ? $tokens[ $nonce ] : 0;
        $bit = 'view' === $event ? self::VIEW : self::CLICK;
        if ( $mask & $bit ) {
            return self::REPLAY;
        }
        return $accepted >= self::EVENTS_PER_SLOT || count( $tokens ) >= self::EVENTS_PER_SLOT ? self::RATE_LIMITED : self::PENDING;
    }

    private static function rate_response(): \WP_REST_Response {
        $response = new \WP_REST_Response( null, 429 );
        $response->header( 'Retry-After', (string) self::TOKEN_SECONDS );
        return $response;
    }

    public static function collect( \WP_REST_Request $request ): \WP_REST_Response {
        $origin = $request->get_header( 'origin' );
        $site = wp_parse_url( home_url( '/' ) );
        $expected = $site['scheme'] . '://' . $site['host'] . ( isset( $site['port'] ) ? ':' . $site['port'] : '' );
        if ( $origin !== $expected || strlen( $request->get_body() ) > 256 ) {
            return new \WP_REST_Response( null, 400 );
        }
        $body = $request->get_json_params();
        $id = $body['id'] ?? null;
        $arm = $body['variant'] ?? null;
        $event = $body['event'] ?? null;
        $token = $body['token'] ?? null;
        if ( ! is_int( $id ) || $id < 1
            || ! in_array( $arm, array( 'a', 'b' ), true ) || ! in_array( $event, array( 'view', 'click' ), true )
            || ! is_string( $token ) || ! preg_match( '/^([0-9]{1,10})\.([0-9a-f]{64})$/D', $token, $parts ) ) {
            return new \WP_REST_Response( null, 400 );
        }
        $sent = (int) $parts[1];
        $nonce = substr( $parts[2], 0, 32 );
        $signature = substr( $parts[2], 32 );
        $now = time();
        $slot = intdiv( $now, self::TOKEN_SECONDS );
        if ( $sent < $slot - 1 || $sent > $slot ) return new \WP_REST_Response( null, 409 );
        $config = self::active_config( $id, $arm, $now, $sent, $nonce, $signature );
        if ( ! $config ) return new \WP_REST_Response( null, 409 );
        $entry = get_post_meta( $id, self::META, true );
        $status = self::event_status( is_array( $entry ) ? $entry : array(), self::group( $config ), $sent, $nonce, $event );
        if ( self::REPLAY === $status ) return new \WP_REST_Response( null, 409 );
        if ( self::RATE_LIMITED === $status ) return self::rate_response();
        try {
            $saved = Repository::locked( $id, static function () use ( $id, $arm, $event, $now, $sent, $slot, $nonce, $signature ): int {
                $config = self::active_config( $id, $arm, $now, $sent, $nonce, $signature );
                if ( ! $config ) {
                    return self::REJECTED;
                }
                $group = self::group( $config );
                $entry = get_post_meta( $id, self::META, true );
                if ( ! is_array( $entry ) || ( $entry['group'] ?? '' ) !== $group ) {
                    $entry = array( 'group' => $group, 'counts' => array_fill_keys( array( 'a', 'b' ), array( 'view' => 0, 'click' => 0 ) ) );
                }
                $counts = is_array( $entry['counts'] ?? null ) ? $entry['counts'] : array_fill_keys( array( 'a', 'b' ), array( 'view' => 0, 'click' => 0 ) );
                $windows = is_array( $entry['event_windows'] ?? null ) ? $entry['event_windows'] : array();
                $windows = array_intersect_key( $windows, array( (string) ( $slot - 1 ) => true, (string) $slot => true ) );
                $key = (string) $sent;
                $window = is_array( $windows[ $key ] ?? null ) ? $windows[ $key ] : array();
                $accepted = is_int( $window['accepted'] ?? null ) ? $window['accepted'] : 0;
                $tokens = is_array( $window['tokens'] ?? null ) ? $window['tokens'] : array();
                $status = self::event_status( array_replace( $entry, array( 'event_windows' => $windows ) ), $group, $sent, $nonce, $event );
                if ( self::PENDING !== $status ) return $status;
                $mask = is_int( $tokens[ $nonce ] ?? null ) ? $tokens[ $nonce ] : 0;
                $bit = 'view' === $event ? self::VIEW : self::CLICK;
                $tokens[ $nonce ] = $mask | $bit;
                $windows[ $key ] = array( 'accepted' => $accepted + 1, 'tokens' => $tokens );
                $counts[ $arm ][ $event ] = (int) ( $counts[ $arm ][ $event ] ?? 0 ) + 1;
                return update_post_meta( $id, self::META, array( 'group' => $group, 'counts' => $counts, 'event_windows' => $windows ) ) ? self::SAVED : self::REJECTED;
            }, 1 );
        } catch ( \RuntimeException $error ) {
            $saved = self::REJECTED;
        }
        if ( self::RATE_LIMITED === $saved ) return self::rate_response();
        return new \WP_REST_Response( null, self::SAVED === $saved ? 204 : 409 );
    }
}
