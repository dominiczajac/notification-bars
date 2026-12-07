<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Statistics {
    private const META = '_tickloom_pb_totals';
    private const TOKEN_SECONDS = 120;

    private static function group( array $config ): string {
        unset( $config['id'], $config['config_revision'], $config['display_revision'], $config['paused'], $config['measure'] );
        ksort( $config );
        return hash( 'sha256', (string) wp_json_encode( $config ) );
    }

    private static function signature( int $id, array $config, string $arm, int $slot ): string {
        return hash_hmac( 'sha256', get_current_blog_id() . '|bars|' . $id . '|' . self::group( $config ) . '|' . $arm . '|' . $slot, wp_salt( 'nonce' ) );
    }

    public static function decision( int $id, array $config, string $preferred ): array {
        $experiment = ! empty( $config['variant'] );
        $arm = $experiment ? ( in_array( $preferred, array( 'a', 'b' ), true ) ? $preferred : ( random_int( 0, 1 ) ? 'a' : 'b' ) ) : 'a';
        $slot = intdiv( time(), self::TOKEN_SECONDS );
        return array( 'variant' => $arm, 'experiment' => $experiment, 'group' => substr( self::group( $config ), 0, 24 ), 'token' => $slot . '.' . self::signature( $id, $config, $arm, $slot ) );
    }

    public static function totals( int $id, array $config ): array {
        $empty = array_fill_keys( array( 'a', 'b' ), array( 'view' => 0, 'click' => 0 ) );
        $entry = get_post_meta( $id, self::META, true );
        return ( $entry['group'] ?? '' ) === self::group( $config ) && is_array( $entry['counts'] ?? null ) ? $entry['counts'] : $empty;
    }

    public static function collect( \WP_REST_Request $request ): \WP_REST_Response {
        $origin = $request->get_header( 'origin' );
        $site = wp_parse_url( home_url( '/' ) );
        $expected = $site['scheme'] . '://' . $site['host'] . ( isset( $site['port'] ) ? ':' . $site['port'] : '' );
        $body = $request->get_json_params();
        $id = $body['id'] ?? null;
        $arm = $body['variant'] ?? null;
        $event = $body['event'] ?? null;
        $token = $body['token'] ?? null;
        if ( $origin !== $expected || strlen( $request->get_body() ) > 256 || ! is_int( $id ) || $id < 1
            || ! in_array( $arm, array( 'a', 'b' ), true ) || ! in_array( $event, array( 'view', 'click' ), true )
            || ! is_string( $token ) || ! preg_match( '/^([0-9]{1,10})\.([0-9a-f]{64})$/D', $token, $parts ) ) {
            return new \WP_REST_Response( null, 400 );
        }
        $sent = (int) $parts[1];
        $now = time();
        $slot = intdiv( $now, self::TOKEN_SECONDS );
        if ( $sent < $slot - 1 || $sent > $slot ) return new \WP_REST_Response( null, 409 );
        try {
            $saved = Repository::locked( $id, static function () use ( $id, $arm, $event, $now, $sent, $parts ): int {
                $post = Repository::get( $id );
                $config = $post && 'publish' === $post->post_status ? Repository::config( $id ) : array();
                if ( empty( $config['measure'] ) || ( 'b' === $arm && empty( $config['variant'] ) ) || 'active' !== Campaign::state( $config, $now )
                    || ! hash_equals( self::signature( $id, $config, $arm, $sent ), $parts[2] ) ) {
                    return 0;
                }
                $counts = self::totals( $id, $config );
                $counts[ $arm ][ $event ] = (int) ( $counts[ $arm ][ $event ] ?? 0 ) + 1;
                return (int) (bool) update_post_meta( $id, self::META, array( 'group' => self::group( $config ), 'counts' => $counts ) );
            }, 1 );
        } catch ( \RuntimeException $error ) {
            $saved = 0;
        }
        return new \WP_REST_Response( null, $saved ? 204 : 409 );
    }
}
