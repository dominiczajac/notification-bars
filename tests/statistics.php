<?php

namespace {
    define( 'ABSPATH', __DIR__ . '/' );

    final class WP_REST_Request {
        public function __construct( private array $body, private string $origin = 'https://example.test' ) {}
        public function get_header( string $name ): string { return 'origin' === $name ? $this->origin : ''; }
        public function get_body(): string { return (string) json_encode( $this->body ); }
        public function get_json_params(): array { return $this->body; }
    }

    final class WP_REST_Response {
        public array $headers = array();
        public function __construct( public $data, public int $status ) {}
        public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
    }

    final class WP_Post {
        public string $post_status = 'publish';
    }
}

namespace Tickloom\PromoBars {
    function wp_json_encode( $value ): string { return (string) json_encode( $value ); }
    function get_current_blog_id(): int { return 1; }
    function wp_salt( string $scheme ): string { return 'statistics-test-salt'; }
    function home_url( string $path ): string { return 'https://example.test' . $path; }
    function wp_parse_url( string $url ): array { return parse_url( $url ); }
    function get_post_meta( int $id, string $key, bool $single ) { return $GLOBALS['tickloom_statistics_meta'][ $id ] ?? array(); }
    function update_post_meta( int $id, string $key, array $value ): bool {
        $GLOBALS['tickloom_statistics_meta'][ $id ] = $value;
        return true;
    }

    final class Repository {
        public static function locked( int $id, callable $callback, int $wait_seconds = 0 ): int {
            $GLOBALS['tickloom_statistics_locks']++;
            return $callback();
        }
        public static function get( int $id ): \WP_Post { return new \WP_Post(); }
        public static function config( int $id ): array { return $GLOBALS['tickloom_statistics_config']; }
    }

    final class Campaign {
        public static function state( array $config, int $now ): string { return 'active'; }
    }

    require __DIR__ . '/../includes/statistics.php';

    function check( bool $value, string $description ): void {
        if ( ! $value ) throw new \RuntimeException( $description );
    }

    function request( array $decision, string $event ): \WP_REST_Request {
        return new \WP_REST_Request( array( 'id' => 7, 'variant' => $decision['variant'], 'event' => $event, 'token' => $decision['token'] ) );
    }

    $GLOBALS['tickloom_statistics_meta'] = array();
    $GLOBALS['tickloom_statistics_locks'] = 0;
    $GLOBALS['tickloom_statistics_config'] = array( 'measure' => true, 'variant' => array(), 'schedule' => 'always', 'paused' => false );
    $decision = Statistics::decision( 7, $GLOBALS['tickloom_statistics_config'], 'a' );
    $other = Statistics::decision( 7, $GLOBALS['tickloom_statistics_config'], 'a' );
    check( 1 === preg_match( '/^[0-9]{1,10}\.[0-9a-f]{64}$/D', $decision['token'] ), 'Tokens retain the format understood by cached scripts.' );
    check( $decision['token'] !== $other['token'], 'Each resolver decision receives a distinct public event token.' );
    $tampered = $decision;
    $tampered['token'] = substr( $tampered['token'], 0, -1 ) . ( str_ends_with( $tampered['token'], '0' ) ? '1' : '0' );
    check( 409 === Statistics::collect( request( $tampered, 'view' ) )->status && 0 === $GLOBALS['tickloom_statistics_locks'], 'A modified token is rejected before the campaign lock.' );
    check( 204 === Statistics::collect( request( $decision, 'view' ) )->status, 'A valid view is accepted.' );
    check( 409 === Statistics::collect( request( $decision, 'view' ) )->status, 'The same token cannot count the same view twice.' );
    check( 204 === Statistics::collect( request( $decision, 'click' ) )->status, 'The same impression can record one separate click.' );
    check( 409 === Statistics::collect( request( $decision, 'click' ) )->status, 'The same token cannot count the same click twice.' );
    check( 2 === $GLOBALS['tickloom_statistics_locks'], 'Known replays are rejected before the campaign lock.' );
    $totals = Statistics::totals( 7, $GLOBALS['tickloom_statistics_config'] );
    check( 1 === $totals['a']['view'] && 1 === $totals['a']['click'], 'Replay attempts do not inflate totals.' );

    $GLOBALS['tickloom_statistics_meta'] = array();
    $GLOBALS['tickloom_statistics_locks'] = 0;
    for ( $accepted = 0; $accepted < 600; $accepted++ ) {
        $next = Statistics::decision( 7, $GLOBALS['tickloom_statistics_config'], 'a' );
        check( 204 === Statistics::collect( request( $next, 'view' ) )->status, 'Events below the anonymous slot limit are accepted.' );
    }
    $limited = Statistics::collect( request( Statistics::decision( 7, $GLOBALS['tickloom_statistics_config'], 'a' ), 'view' ) );
    check( 429 === $limited->status && '120' === ( $limited->headers['Retry-After'] ?? '' ), 'Anonymous events have a bounded rate and retry interval.' );
    check( 600 === $GLOBALS['tickloom_statistics_locks'], 'A full anonymous event window is rejected before the campaign lock.' );
    $totals = Statistics::totals( 7, $GLOBALS['tickloom_statistics_config'] );
    check( 600 === $totals['a']['view'], 'Rate-limited events do not change totals.' );

    echo "PASS unique public event tokens, replay rejection, separate events and bounded anonymous rate\n";
}
