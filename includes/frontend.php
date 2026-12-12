<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Frontend {
    private const ROUTE = '/' . SLUG . '/v1/resolve';

    public static function register(): void {
        add_action( 'rest_api_init', array( self::class, 'routes' ) );
        add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
        add_action( 'wp_body_open', array( self::class, 'header_slot' ), 0 );
        add_action( 'init', array( self::class, 'register_block' ) );
        add_action( 'wp_footer', array( self::class, 'slot' ) );
        add_filter( 'rest_post_dispatch', array( self::class, 'headers' ), 10, 3 );
    }

    public static function register_block(): void {
        wp_register_script( SLUG . '-block', plugins_url( 'assets/block.js', FILE ), array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ), VERSION, true );
        register_block_type( 'tickloom/promo-bar', array( 'editor_script' => SLUG . '-block',
            'attributes' => array( 'campaignId' => array( 'type' => 'number', 'default' => 0 ) ),
            'render_callback' => array( self::class, 'block_slot' ) ) );
    }

    public static function block_slot( array $attributes ): string {
        $id = absint( $attributes['campaignId'] ?? 0 );
        return $id ? '<div data-tickloom-pb-inline="' . esc_attr( (string) $id ) . '" hidden></div>' : '';
    }

    public static function header_slot(): void {
        if ( self::supported() ) {
            echo '<div data-tickloom-pb-header hidden></div>';
        }
    }

    private static function supported(): bool {
        if ( Forms::is_frame() ) return false;
        return ! is_feed() && ! is_embed() && ! is_preview() && ! is_404() && ! is_trackback();
    }

    public static function enqueue(): void {
        if ( self::supported() ) {
            wp_enqueue_script( SLUG, plugins_url( 'assets/bar.js', FILE ), array(), VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
        }
    }

    public static function slot(): void {
        if ( ! self::supported() ) {
            return;
        }
        wp_enqueue_style( SLUG, plugins_url( 'assets/bar.css', FILE ), array(), VERSION );
        $post = is_singular() ? get_queried_object() : null;
        $id = Campaign::public_post( $post ) ? $post->ID : 0;
        $layer_settings = (array) get_option( 'tickloom_pb_datalayer', array() );
        printf(
            '<div id="tickloom-pb-slot" hidden data-resolver="%s" data-measure="%s" data-form-module="%s" data-site="%s" data-post="%d" data-front-page="%d" data-label="%s" data-close="%s" data-datalayer="%s"></div>',
            esc_url( wp_make_link_relative( rest_url( ltrim( self::ROUTE, '/' ) ) ) ),
            esc_url( wp_make_link_relative( rest_url( SLUG . '/v1/measure' ) ) ),
            esc_url( add_query_arg( 'ver', VERSION, plugins_url( 'assets/form-host.js', FILE ) ) ),
            esc_attr( substr( hash( 'sha256', home_url( '/' ) . '|' . get_current_blog_id() ), 0, 16 ) ),
            (int) $id,
            (int) is_front_page(),
            esc_attr__( 'Site announcement', 'tickloom-notification-promo-bars' ),
            esc_attr__( 'Dismiss announcement', 'tickloom-notification-promo-bars' ),
            ! empty( $layer_settings['enabled'] ) ? '1' : '0'
        );
    }

    public static function routes(): void {
        register_rest_route(
            SLUG . '/v1',
            '/resolve',
            array(
                'methods' => \WP_REST_Server::READABLE,
                'callback' => array( self::class, 'resolve' ),
                'permission_callback' => '__return_true',
                'args' => array(
                    'token' => array( 'required' => true, 'type' => 'string', 'pattern' => '^[0-9a-f]{32}$', 'maxLength' => 32 ),
                    'path' => array( 'required' => true, 'type' => 'string', 'pattern' => '^/[^?#\\s]*$', 'maxLength' => 1024 ),
                    'postId' => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
                    'frontPage' => array( 'type' => 'string', 'enum' => array( '0', '1' ) ),
                    'deviceTargeting' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                    'audienceSupport' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                    'scrollSupport' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                    'pageOnlyDismissalSupport' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                    'visit' => array( 'type' => 'string', 'enum' => array( 'new', 'returning' ) ),
                    'headerSlot' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                    'inlineIds' => array( 'type' => 'string', 'pattern' => '^[1-9][0-9]{0,15}(?:,[1-9][0-9]{0,15}){0,15}$', 'maxLength' => 271 ),
                    'measureSupport' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                    'abCampaign' => array( 'type' => 'integer', 'minimum' => 1 ),
                    'abVariant' => array( 'type' => 'string', 'enum' => array( 'a', 'b' ) ),
                    'referrerHost' => array( 'type' => 'string', 'maxLength' => 253 ),
                    'popupPage' => array( 'type' => 'string', 'maxLength' => 3100 ),
                ) + array_fill_keys( Campaign::UTM_KEYS, array( 'type' => 'string', 'maxLength' => 100 ) ),
            )
        );
        register_rest_route( SLUG . '/v1', '/measure', array( 'methods' => \WP_REST_Server::CREATABLE,
            'callback' => array( Statistics::class, 'collect' ), 'permission_callback' => '__return_true' ) );
    }

    public static function headers( \WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_REST_Response {
        if ( in_array( $request->get_route(), array( self::ROUTE, '/' . SLUG . '/v1/measure' ), true ) ) {
            $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
            $response->header( 'X-Content-Type-Options', 'nosniff' );
        }
        return $response;
    }

    public static function resolve( \WP_REST_Request $request ): \WP_REST_Response {
        $path = Campaign::path( $request['path'] );
        $campaigns = null === $path ? array() : Repository::published();
        if ( '1' !== $request['scrollSupport'] ) {
            // An older script from cached HTML cannot enforce a scroll trigger.
            $campaigns = array_filter( $campaigns, static fn( $campaign ) => empty( $campaign['scroll_after'] ) );
        }
        if ( '1' !== $request['pageOnlyDismissalSupport'] ) {
            // An older cached loader would mistake page-only dismissal for a tab preference.
            $campaigns = array_filter( $campaigns, static fn( $campaign ) => 'page' !== ( $campaign['dismissal'] ?? '' ) );
        }
        $id = 0;
        $type = '';
        if ( $request['postId'] ) {
            $post = get_post( $request['postId'] );
            if ( Campaign::public_post( $post ) ) {
                $id = $post->ID;
                $type = $post->post_type;
            }
        }
        $front_page = false;
        if ( $campaigns && '1' === $request['frontPage'] ) {
            $home_path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
            $front_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
            $front_page = $path === Campaign::path( is_string( $home_path ) ? $home_path : '/' )
                && $id === $front_id;
        }
        $now = (int) floor( microtime( true ) * 1000 );
        $visit = in_array( $request['visit'], array( 'new', 'returning' ), true ) ? $request['visit'] : '';
        $referrer = Campaign::referrer_host( (string) $request['referrerHost'] );
        $needs_visit = false;
        $needs_referrer = false;
        if ( '1' === $request['audienceSupport'] ) {
            foreach ( $campaigns as $campaign ) {
                $needs_visit = $needs_visit || 'all' !== ( $campaign['visit_audience'] ?? 'all' );
                $needs_referrer = $needs_referrer || '' !== ( $campaign['referrer_host'] ?? '' );
            }
        }
        $utm = array_intersect_key( $request->get_query_params(), array_flip( Campaign::UTM_KEYS ) );
        list( $winner, $until ) = Campaign::resolve( $campaigns, $now, $path ?? '/', $id, $type, $front_page, $visit, $referrer, $utm, array(
            'header' => '1' === $request['headerSlot'], 'blocks' => array_map( 'intval', explode( ',', (string) $request['inlineIds'] ) ),
        ) );
        if ( $winner && '1' !== $request['deviceTargeting'] ) {
            $devices = Campaign::devices( $winner );
            // Legacy loaders can show all widths or both tablet and desktop.
            if ( ! in_array( 'tablet', $devices, true ) || ! in_array( 'desktop', $devices, true ) ) {
                $winner = null;
            }
        }
        $statistics = null;
        if ( $winner && ! empty( $winner['measure'] ) && '1' === $request['measureSupport'] ) {
            $preferred = (int) $request['abCampaign'] === $winner['id'] ? (string) $request['abVariant'] : '';
            $statistics = Statistics::decision( $winner['id'], $winner, $preferred );
            if ( 'b' === $statistics['variant'] ) {
                $winner = array_filter( array_intersect_key( $winner['variant'], array_flip( array( 'message_html', 'cta_label', 'cta_url' ) ) ), 'strlen' ) + $winner;
            }
        }
        return rest_ensure_response(
            array(
                'schemaVersion' => Campaign::SCHEMA,
                'token' => $request['token'],
                'serverNow' => $now,
                'validUntil' => $until,
                'nextCheckAt' => min( $until, $now + 52000 ),
                'configRevision' => $winner['config_revision'] ?? 0,
                'visitorTargeting' => $needs_visit,
                'referrerTargeting' => $needs_referrer,
                'winner' => $winner ? self::presentation( $winner, false, (string) $request['popupPage'], $utm ) + ( $statistics ? array( 'statistics' => $statistics ) : array() ) : null,
            )
        );
    }

    public static function presentation( array $winner, bool $snapshot = false, string $popup_page = '', array $utm = array() ): array {
        $embed = is_string( $winner['countdown_id'] ?? null ) ? Countdown::embed( $winner['countdown_id'], $snapshot ) : array();
        $timer = $embed['url'] ?? '';
        $devices = Campaign::devices( $winner );
        $background = is_string( $winner['background'] ?? null ) ? sanitize_hex_color( $winner['background'] ) : '';
        $foreground = is_string( $winner['foreground'] ?? null ) ? sanitize_hex_color( $winner['foreground'] ) : '';
        list( $default_background, $default_foreground ) = Campaign::PALETTES[ $winner['preset'] ];
        $custom_colors = $background || $foreground;
        $close = Campaign::close_position( $winner );
        $presentation = array(
                'id' => $winner['id'],
                'displayRevision' => $winner['display_revision'],
                'messageHtml' => Campaign::message_html( $winner['message_html'] ),
                'ctaLabel' => sanitize_text_field( $winner['cta_label'] ),
                'ctaUrl' => esc_url_raw( $winner['cta_url'], array( 'http', 'https' ) ),
                'position' => $winner['position'],
                'scrollAfter' => $winner['scroll_after'] ?? 0,
                'preset' => $winner['preset'],
                'hideSmall' => ! in_array( 'mobile', $devices, true ),
                'devices' => $devices,
                'dismissHours' => 'ttl' === ( $winner['dismissal'] ?? '' ) ? max( 1, min( 720, (int) ( $winner['ttl_hours'] ?? 1 ) ) ) : 0,
                'dismissOnPageOnly' => 'page' === ( $winner['dismissal'] ?? '' ),
                'newTab' => true === ( $winner['new_tab'] ?? false ),
                'background' => $custom_colors ? ( $background ?: $default_background ) : '',
                'foreground' => $custom_colors ? ( $foreground ?: $default_foreground ) : '',
                'styles' => Campaign::safe_css( is_array( $winner['custom_css'] ?? null ) ? $winner['custom_css'] : array() ),
                'ctaStyle' => Campaign::button_style( $winner['cta_style'] ?? array() ),
                'closeStyle' => Campaign::button_style( $winner['close_style'] ?? array() ),
                'closeSymbol' => Campaign::close_symbol( $winner['close_symbol'] ?? '' ) ?? Campaign::DEFAULT_CLOSE_SYMBOL,
                'hideClose' => true === ( $winner['hide_close'] ?? false ),
                'closeX' => $close['close_x'],
                'closeY' => $close['close_y'],
                'alignment' => Campaign::alignment( $winner ),
                'timerUrl' => $timer,
                'timerSize' => $embed['size'] ?? null,
                'timerLabel' => '' !== $timer ? __( 'Tickloom countdown timer', 'tickloom-notification-promo-bars' ) : '',
        );
        if ( ! empty( $winner['shared_timer'] ) ) {
            $presentation['sharedEnd'] = Countdown::shared_deadline( $winner['countdown_id'] ?? '' );
            $popup = (int) ( $winner['shared_popup_id'] ?? 0 );
            if ( ! $snapshot && '' === $presentation['ctaUrl']
                && Shared_Campaign::offers_popup_here( $popup, $winner['countdown_id'] ?? '', $popup_page, $utm ) ) {
                // A cached legacy script ignores this ID instead of redirecting to a default page.
                $presentation['sharedPopupId'] = $popup;
                $presentation['ctaLabel'] = __( 'See offer', 'tickloom-notification-promo-bars' );
            }
        }
        if ( ! $snapshot && ! empty( $winner['hide_for_subscribers'] ) && Forms::signups_available() ) {
            $presentation['hideForSubscribers'] = true;
        }
        $goal = $winner['shipping_goal'] ?? '';
        $automatic = 'automatic' === ( $winner['shipping_goal_mode'] ?? '' );
        if ( ( $automatic || ( is_string( $goal ) && '' !== $goal ) ) && function_exists( 'wc_get_price_decimals' ) ) {
            $decimals = max( 0, min( 6, wc_get_price_decimals() ) );
            $presentation['shipping'] = array(
                'url' => wp_make_link_relative( rest_url( 'wc/store/v1/cart' ) ),
                'goal' => $automatic ? 0 : (int) round( (float) $goal * 10 ** $decimals ),
                'automatic' => $automatic,
                'currency' => get_woocommerce_currency(),
                'decimals' => $decimals,
                /* translators: %s: shop currency amount still needed. */
                'remaining' => __( 'Spend %s more to reach the free shipping goal.', 'tickloom-notification-promo-bars' ),
                'complete' => $automatic ? __( 'Free shipping is available for this cart.', 'tickloom-notification-promo-bars' )
                    : __( 'You reached the free shipping goal.', 'tickloom-notification-promo-bars' ),
            );
        }
        $cross_sell_product = Woo_Cross_Sell::id( $winner['cart_cross_sell_product'] ?? 0 );
        if ( ! $snapshot && function_exists( 'wc_get_checkout_url' ) && ( ! empty( $winner['cart_summary'] ) || $cross_sell_product || ! empty( $winner['cart_cross_sell'] ) ) ) {
            $presentation['cartBar'] = array(
                'url' => wp_make_link_relative( rest_url( 'wc/store/v1/cart' ) ),
                'summary' => ! empty( $winner['cart_summary'] ),
                // Cached legacy scripts must not replace a specific choice with their automatic suggestion.
                'crossSell' => ! $cross_sell_product && ! empty( $winner['cart_cross_sell'] ),
                'crossSellProduct' => $cross_sell_product,
                'checkout' => esc_url_raw( wc_get_checkout_url(), array( 'http', 'https' ) ),
                'checkoutLabel' => ( $winner['checkout_label'] ?? '' ) ?: __( 'Checkout', 'tickloom-notification-promo-bars' ),
                /* translators: 1: item quantity in the cart, 2: current cart total in the shop currency. */
                'cartText' => __( 'Your cart (%1$s) · %2$s', 'tickloom-notification-promo-bars' ),
                'recommendation' => __( 'Pairs well with your cart', 'tickloom-notification-promo-bars' ),
            );
        }
        if ( ! $snapshot ) {
            $coupon = ! empty( $winner['woo_coupon_id'] ) ? Woo_Coupon::offer( (int) $winner['woo_coupon_id'] ) : array();
            if ( $coupon ) {
                $presentation['wooCoupon'] = $coupon;
            }
            $form = Forms::offer( $winner['id'], $winner );
            if ( $form ) {
                $presentation['externalForm'] = $form;
                return $presentation;
            }
        }
        if ( ! $snapshot && ! empty( $winner['signup_popup'] ) && is_callable( array( '\Tickloom\Popups\Leads', 'embedded_form' ) ) ) {
            $form = \Tickloom\Popups\Leads::embedded_form( (int) $winner['signup_popup'] );
            if ( $form ) {
                $presentation['signup'] = $form;
            }
        }
        return $presentation;
    }
}
