<?php

namespace Tickloom\PromoBars;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/admin-suite.php';
require_once __DIR__ . '/admin-design-preview.php';
require_once __DIR__ . '/presets.php';

final class Admin {
    private static ?array $submitted = null;
    private static ?\Exception $save_error = null;

    public static function register(): void {
        Admin_Suite::register_review();
        add_action( 'admin_menu', array( self::class, 'menu' ) );
        add_action( 'wp_dashboard_setup', array( self::class, 'register_dashboard_widget' ) );
        add_action( 'admin_post_tickloom_pb_save', array( self::class, 'save' ) );
        add_action( 'admin_post_tickloom_pb_design_preview', static function (): void {
            self::process_save( false, true );
        } );
        add_action( 'admin_post_tickloom_pb_manage', array( self::class, 'manage' ) );
        add_action( 'admin_post_tickloom_pb_cleanup_setting', array( self::class, 'cleanup_setting' ) );
        add_action( 'admin_post_tickloom_pb_datalayer_setting', array( self::class, 'datalayer_setting' ) );
        add_action( 'wp_ajax_tickloom_pb_preset', array( self::class, 'preset_request' ) );
        add_action( 'admin_init', array( self::class, 'privacy' ) );
    }

    public static function register_dashboard_widget(): void {
        if ( current_user_can( CAPABILITY ) ) {
            wp_add_dashboard_widget(
                'tickloom_pb_quick_create',
                __( 'Tickloom bars', 'tickloom-notification-promo-bars' ),
                array( self::class, 'render_dashboard_widget' )
            );
        }
    }

    public static function render_dashboard_widget(): void {
        self::require_access();
        $timers = Countdown::choices();
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'tickloom_pb_save' ); ?>
            <input type="hidden" name="action" value="tickloom_pb_save">
            <input type="hidden" name="campaign_id" value="0">
            <input type="hidden" name="config_revision" value="0">
            <p>
                <label for="tickloom-pb-quick-name"><?php esc_html_e( 'Campaign name (optional)', 'tickloom-notification-promo-bars' ); ?></label>
                <input id="tickloom-pb-quick-name" class="widefat" name="campaign_name" type="text" maxlength="160">
            </p>
            <?php self::select( 'preset', __( 'Campaign preset', 'tickloom-notification-promo-bars' ), 'midnight', Presets::builtins() + Presets::choices() ); ?>
            <?php if ( $timers ) : ?>
                <input type="hidden" name="include_countdown" value="1">
                <?php self::select( 'countdown_id', __( 'Countdown timer', 'tickloom-notification-promo-bars' ), '', array( '' => __( 'No timer', 'tickloom-notification-promo-bars' ) ) + $timers ); ?>
            <?php elseif ( Countdown::available() ) : ?>
                <p class="description"><?php esc_html_e( 'Create an active timer in Tickloom Countdown Timers first.', 'tickloom-notification-promo-bars' ); ?></p>
            <?php else : ?>
                <p class="description"><?php esc_html_e( 'Install and activate Tickloom Countdown Timers to use a countdown on this bar.', 'tickloom-notification-promo-bars' ); ?></p>
            <?php endif; ?>
            <p>
                <button class="button button-primary" type="submit"><?php esc_html_e( 'Create and publish bar', 'tickloom-notification-promo-bars' ); ?></button>
                <a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Manage bars', 'tickloom-notification-promo-bars' ); ?></a>
            </p>
        </form>
        <?php
    }

    public static function menu(): void {
        $screen = add_menu_page(
            __( 'Tickloom bars', 'tickloom-notification-promo-bars' ),
            __( 'Tickloom bars', 'tickloom-notification-promo-bars' ),
            CAPABILITY,
            SLUG,
            array( self::class, 'render' ),
            'dashicons-megaphone'
        );
        add_action( 'load-' . $screen, static function (): void {
            Admin_Suite::enqueue_review( self::primary_screen() );
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only dispatch here; form_values checks the nonce before reading fields.
            if ( isset( $_POST['action'] ) && 'tickloom_pb_save' === $_POST['action'] ) {
                self::process_save( true );
            }
            wp_enqueue_style( SLUG . '-admin', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
            wp_enqueue_script( SLUG . '-admin-tabs', plugins_url( 'assets/admin-tabs.js', FILE ), array(), VERSION, true );
            wp_enqueue_script( SLUG . '-admin', plugins_url( 'assets/admin.js', FILE ), array(), VERSION, true );
            wp_enqueue_script( SLUG . '-admin-presets', plugins_url( 'assets/admin-presets.js', FILE ), array( SLUG . '-admin' ), VERSION, true );
            Design_Preview::assets();
            $editor = wp_enqueue_code_editor( array( 'type' => 'text/css', 'codemirror' => array( 'lint' => false ) ) );
            if ( $editor ) {
                wp_add_inline_script( 'code-editor', 'document.addEventListener("DOMContentLoaded", function () { if (document.getElementById("tickloom-pb-css")) wp.codeEditor.initialize("tickloom-pb-css", ' . wp_json_encode( $editor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '); });' );
            }
        } );
        add_submenu_page(
            SLUG,
            __( 'Tickloom bars', 'tickloom-notification-promo-bars' ),
            __( 'Campaigns', 'tickloom-notification-promo-bars' ),
            CAPABILITY,
            SLUG
        );
        $help_screen = add_submenu_page(
            SLUG,
            __( 'Troubleshooting', 'tickloom-notification-promo-bars' ),
            __( 'Troubleshooting', 'tickloom-notification-promo-bars' ),
            CAPABILITY,
            SLUG . '-troubleshooting',
            array( self::class, 'render_troubleshooting' )
        );
        if ( $help_screen ) {
            add_action( 'load-' . $help_screen, static function (): void {
                wp_enqueue_style( SLUG . '-admin', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
            } );
        }
    }

    private static function primary_screen(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation controls asset and card placement, not authorization.
        return ! isset( $_GET['edit'] );
    }

    private static function url( array $args = array() ): string {
        return add_query_arg( array( 'page' => SLUG ) + $args, admin_url( 'admin.php' ) );
    }

    private static function troubleshooting_url(): string {
        return add_query_arg( 'page', SLUG . '-troubleshooting', admin_url( 'admin.php' ) );
    }

    private static function navigation( bool $troubleshooting = false ): void {
        ?>
        <nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Tickloom navigation', 'tickloom-notification-promo-bars' ); ?>">
            <a class="nav-tab<?php echo $troubleshooting ? '' : ' nav-tab-active'; ?>" href="<?php echo esc_url( self::url() . '#tickloom-pb-campaigns' ); ?>" <?php if ( ! $troubleshooting ) : ?>aria-current="page"<?php endif; ?>><?php esc_html_e( 'Campaigns', 'tickloom-notification-promo-bars' ); ?></a>
            <a class="nav-tab<?php echo $troubleshooting ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::troubleshooting_url() ); ?>" <?php if ( $troubleshooting ) : ?>aria-current="page"<?php endif; ?>><?php esc_html_e( 'Troubleshooting', 'tickloom-notification-promo-bars' ); ?></a>
        </nav>
        <?php
    }

    public static function render_troubleshooting(): void {
        self::require_access();
        ?>
        <div class="wrap tickloom-pb-admin">
            <h1><?php esc_html_e( 'Tickloom bars', 'tickloom-notification-promo-bars' ); ?></h1>
            <?php self::navigation( true ); ?>
            <?php require __DIR__ . '/admin-troubleshooting.php'; ?>
        </div>
        <?php
    }

    private static function require_access(): void {
        if ( ! current_user_can( CAPABILITY ) ) {
            wp_die( esc_html__( 'You are not allowed to manage promo bars.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 403 ) );
        }
    }

    private static function require_post(): void {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        if ( 'POST' !== $method ) {
            wp_die( esc_html__( 'Use the campaign form to save changes.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 405 ) );
        }
    }

    public static function privacy(): void {
        wp_add_privacy_policy_content(
            'Tickloom Notification & Promo Bars',
            wpautop( esc_html__( 'The browser requests the active promo bar from this site using the page path and, where available, the public page or post ID. Optional UTM and referrer rules use campaign parameters or the referring hostname. New or returning audience targeting uses a site marker in local storage and a classification for the browser tab. Optional local statistics count visible displays and clicks without visitor identifiers. A/B tests remember the trial variant in the current tab. The dismissal setting can remember a closure only on this page, for the current tab or in local storage for a limited time. If enabled, the analytics data layer adds bar view, link click and close events with campaign ID and variant to the page. A site-installed tag manager may send these events to third parties, subject to your consent configuration. The optional cart summary and cross-sell read the relevant fields from the same-site WooCommerce Store API using the existing WooCommerce session. They do not add items or send cart data to Tickloom. Review whether these features require consent and explain the actual configuration on your site.', 'tickloom-notification-promo-bars' ) )
        );
    }

    public static function manage(): void {
        self::require_access();
        self::require_post();
        check_admin_referer( 'tickloom_pb_manage' );
        $operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
        $id = isset( $_POST['campaign_id'] ) && is_string( $_POST['campaign_id'] ) ? filter_var( wp_unslash( $_POST['campaign_id'] ), FILTER_VALIDATE_INT ) : 0;
        if ( $id <= 0 || ! in_array( $operation, array( 'duplicate', 'trash', 'restore', 'reset' ), true ) ) {
            wp_die( '', '', array( 'response' => 400 ) );
        }
        try {
            $edit = Repository::manage( $id, $operation );
        } catch ( RuntimeException $error ) {
            wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
        }
        wp_safe_redirect( self::url( $edit ? array( 'edit' => $edit ) : array( 'updated' => '1' ) ) );
        exit;
    }

    public static function cleanup_setting(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( '', '', array( 'response' => 403 ) );
        }
        self::require_post();
        check_admin_referer( 'tickloom_pb_cleanup_setting' );
        update_option( 'tickloom_pb_clean_uninstall', isset( $_POST['clean_uninstall'] ) && '1' === $_POST['clean_uninstall'] ? '1' : '0', false );
        wp_safe_redirect( self::url( array( 'updated' => '1' ) ) );
        exit;
    }

    public static function datalayer_setting(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( '', '', array( 'response' => 403 ) );
        }
        self::require_post();
        check_admin_referer( 'tickloom_pb_datalayer_setting' );
        $settings = (array) get_option( 'tickloom_pb_datalayer', array() );
        $revision = max( 0, (int) ( $settings['revision'] ?? 0 ) );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict decimal and revision comparison below.
        $submitted = $_POST['settings_revision'] ?? null;
        if ( ! is_string( $submitted ) || ! ctype_digit( $submitted ) || (string) $revision !== $submitted ) {
            wp_die( esc_html__( 'The analytics setting changed in another tab. Reload and try again.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 409, 'back_link' => true ) );
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact allowlist; unchecked controls are absent.
        $choice = $_POST['datalayer'] ?? '0';
        if ( ! is_string( $choice ) || ! in_array( $choice, array( '0', '1' ), true ) ) {
            wp_die( esc_html__( 'Invalid analytics setting.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 400 ) );
        }
        update_option( 'tickloom_pb_datalayer', array( 'enabled' => '1' === $choice, 'revision' => $revision + 1 ), false );
        wp_safe_redirect( self::url( array( 'updated' => '1' ) ) );
        exit;
    }

    public static function save(): void {
        self::process_save( false );
    }

    public static function preset_request(): void {
        self::require_access();
        self::require_post();
        check_ajax_referer( 'tickloom_pb_preset', 'preset_nonce' );
        try {
            $operation = self::preset_field( 'preset_operation', 16 );
            if ( 'save' === $operation ) {
                $input = array();
                foreach ( Presets::fields() as $key => $allowed ) {
                    if ( isset( $_POST[ $key ] ) ) {
                        $input[ $key ] = self::preset_field( $key );
                    }
                }
                wp_send_json_success( Presets::save( self::preset_field( 'preset_name', 256 ), $input ) );
            }
            $id = self::preset_field( 'preset_id', 32 );
            if ( 'read' === $operation ) {
                wp_send_json_success( Presets::get( $id ) );
            }
            if ( 'delete' === $operation ) {
                Presets::remove( $id );
                wp_send_json_success();
            }
            wp_send_json_error( array( 'message' => __( 'Choose a supported preset action.', 'tickloom-notification-promo-bars' ) ), 400 );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            wp_send_json_error( array( 'message' => $error->getMessage() ), 422 );
        }
    }

    private static function preset_field( string $key, int $limit = 8192 ): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by the authenticated preset action after check_ajax_referer().
        if ( ! isset( $_POST[ $key ] ) ) {
            return '';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate raw types and size before unescaping.
        if ( ! is_string( $_POST[ $key ] ) || strlen( $_POST[ $key ] ) > $limit ) {
            throw new InvalidArgumentException( esc_html__( 'A preset field has an invalid type or is too long.', 'tickloom-notification-promo-bars' ) );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The preset store reuses the campaign validators for every allowlisted field.
        return wp_unslash( $_POST[ $key ] );
    }

    private static function process_save( bool $in_editor, bool $preview = false ): void {
        self::require_access();
        self::require_post();
        $input = array();
        $id = false;
        try {
            $input = self::form_values();
            $id = filter_var( Campaign::text( $input, 'campaign_id' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            $revision = filter_var( Campaign::text( $input, 'config_revision' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            $name = sanitize_text_field( Campaign::text( $input, 'campaign_name' ) );
            $legacy_status = Campaign::text( $input, 'campaign_status' );
            $preview = $preview || '1' === ( $input['preview_campaign'] ?? '' );
            $post = $id ? Repository::get( $id ) : null;
            if ( false === $id || false === $revision || ( $id && ! $post ) ) {
                throw new InvalidArgumentException( esc_html__( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ) );
            }
            $preset = Campaign::text( $input, 'preset' );
            if ( ! $in_editor && ! $id && Presets::is_custom( $preset ) ) {
                // Materialize the template into real campaign fields. No custom selector ID is persisted.
                $input = Presets::get( $preset ) + $input;
            }
            // An editor opened before the update may still submit the old status field.
            if ( ! in_array( $legacy_status, array( '', 'draft', 'publish' ), true ) ) {
                throw new InvalidArgumentException( esc_html__( 'Choose Draft or Published.', 'tickloom-notification-promo-bars' ) );
            }
            if ( 'draft' === $legacy_status || ( '' === $legacy_status && ! isset( $input['paused'] ) && 'draft' === ( $post->post_status ?? '' ) ) ) {
                $input['paused'] = '1';
            }
            $input['paused'] ??= '';
            if ( ! Campaign::valid_name( $name ) ) {
                throw new Campaign_Field_Error( 'campaign_name', esc_html__( 'Enter a campaign name of up to 160 characters.', 'tickloom-notification-promo-bars' ) );
            }
            $name = '' === $name ? __( 'Untitled campaign', 'tickloom-notification-promo-bars' ) : $name;
            if ( $preview ) {
                self::preview( Campaign::validate( $input, $id ? Repository::config( $id ) : array() ) );
                exit;
            }
            $id = Repository::save( $id, $revision, $name, 'publish', $input );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            if ( ! $in_editor || $preview || false === $id || ( $id && ! Repository::get( $id ) ) ) {
                wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
            }
            status_header( 422 );
            self::$submitted = $input;
            self::$save_error = $error;
            return;
        }
        Admin_Suite::note_publication( $id );
        wp_safe_redirect( self::url( array( 'edit' => $id, 'saved' => '1' ) ) );
        exit;
    }

    private static function form_values(): array {
        check_admin_referer( 'tickloom_pb_save' );
        $fields = array( 'campaign_id', 'config_revision', 'campaign_name', 'campaign_status', 'preview_campaign',
            'message_html', 'cta_label', 'cta_url', 'test_controls', 'measure', 'variant_message', 'variant_label', 'variant_url', 'position', 'preset', 'background', 'foreground', 'priority', 'hide_small', 'paused',
            'color_pickers', 'use_custom_colors', 'device_controls', 'device_mobile', 'device_tablet', 'device_desktop', 'display_scope',
            'schedule', 'starts_at', 'ends_at', 'start_fold', 'end_fold', 'weekly_from', 'weekly_to',
            'target_posts', 'include_paths', 'exclude_paths', 'visit_audience', 'referrer_host', 'scroll_after', 'shipping_goal', 'shipping_goal_mode', 'woo_coupon_id', 'signup_popup', 'new_tab', 'dismissal', 'ttl_hours',
            'custom_css', 'include_countdown', 'countdown_id', 'shared_timer', 'remove_shared_popup', 'button_style_controls', 'alignment',
            'close_controls', 'close_symbol', 'hide_close', 'close_x', 'close_y', 'cta_border_width', 'cta_border_color', 'cta_style_preset',
            'cart_bar_controls', 'cart_summary', 'cart_cross_sell_product', 'checkout_label' );
        $fields = array_merge( $fields, Campaign::UTM_KEYS, Forms::FIELDS );
        foreach ( array_keys( Campaign::CTA_SPACING ) as $key ) {
            $fields[] = 'cta_' . $key;
        }
        foreach ( Campaign::BUTTONS as $button ) {
            foreach ( Campaign::BUTTON_COLORS as $name ) {
                $fields[] = $button . '_' . $name;
                $fields[] = $button . '_' . $name . '_custom';
            }
            foreach ( array_keys( Campaign::BUTTON_TYPOGRAPHY ) as $name ) {
                $fields[] = $button . '_' . $name;
            }
        }
        $input = array();
        foreach ( array_merge( $fields, array_map( static fn( $day ) => 'day_' . $day, range( 1, 7 ) ) ) as $key ) {
            if ( isset( $_POST[ $key ] ) ) {
                // WordPress slashes form input. Allow for escaping before enforcing the canonical limit.
                $limit = in_array( $key, array( 'include_paths', 'exclude_paths' ), true ) ? 2 * Campaign::DISPLAY_RULE_LIMIT : 8192;
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reject arrays and bound raw bytes before processing.
                if ( ! is_string( $_POST[ $key ] ) || strlen( $_POST[ $key ] ) > $limit ) {
                    throw new InvalidArgumentException( esc_html__( 'A campaign field has an invalid type or is too long.', 'tickloom-notification-promo-bars' ) );
                }
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Campaign validates per type (HTML, URL, color, date or exact enum) before use.
                $input[ $key ] = wp_unslash( $_POST[ $key ] );
            }
        }
        return $input;
    }

    private static function preview( array $config ): void {
        Design_Preview::headers();
        Design_Preview::assets();
        if ( 'b' === Design_Preview::choice( 'tickloom_preview_variant', array( 'a', 'b' ) ) ) {
            $config = array_filter( $config['variant'] ?? array(), 'strlen' ) + $config;
        }
        $preview = Frontend::presentation( $config + array( 'id' => 1, 'display_revision' => 1 ), true );
        wp_enqueue_style( SLUG . '-preview', plugins_url( 'assets/bar.css', FILE ), array(), VERSION );
        wp_enqueue_script( SLUG . '-preview', plugins_url( 'assets/bar.js', FILE ), array(), VERSION, true );
        ?>
        <!doctype html><html <?php language_attributes(); ?>><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php esc_html_e( 'Unsaved preview', 'tickloom-notification-promo-bars' ); ?></title>
        <?php Design_Preview::print_styles( array( SLUG . '-preview' ) ); ?></head>
        <body class="tickloom-pb-preview-page tickloom-preview-document" data-tickloom-preview-document><div data-tickloom-pb-header hidden></div>
        <header class="tickloom-pb-preview-heading"><?php esc_html_e( 'Example site header', 'tickloom-notification-promo-bars' ); ?></header>
        <main class="tickloom-pb-preview-content tickloom-preview-document-main">
            <h1><?php esc_html_e( 'Example page content', 'tickloom-notification-promo-bars' ); ?></h1>
            <div data-tickloom-pb-inline="1" hidden></div>
            <p class="tickloom-preview-bar-hidden"><?php esc_html_e( 'The bar is hidden at this width or has been dismissed.', 'tickloom-notification-promo-bars' ); ?></p>
        </main>
        <div id="tickloom-pb-slot" hidden data-label="<?php esc_attr_e( 'Unsaved preview', 'tickloom-notification-promo-bars' ); ?>"
         data-close="<?php esc_attr_e( 'Dismiss announcement', 'tickloom-notification-promo-bars' ); ?>" data-preview="<?php echo esc_attr( wp_json_encode( $preview ) ); ?>"></div>
         <?php Design_Preview::print_scripts( array( SLUG . '-preview' ) ); ?></body></html>
        <?php
    }

    public static function render(): void {
        self::require_access();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation after capability check.
        $edit = isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) ? filter_var( wp_unslash( $_GET['edit'] ), FILTER_VALIDATE_INT ) : 0;
        if ( null !== self::$submitted ) {
            $edit = (int) self::value( 'campaign_id' );
        }
        $post = $edit ? Repository::get( $edit ) : null;
        if ( $edit && ! $post ) {
            wp_die( esc_html__( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 404 ) );
        }
        ?>
        <div class="wrap tickloom-pb-admin">
            <header class="tickloom-pb-header">
                <div><h1><?php esc_html_e( 'Tickloom bars', 'tickloom-notification-promo-bars' ); ?></h1>
                    <p><?php esc_html_e( 'Manage scheduled announcements and offers for your website.', 'tickloom-notification-promo-bars' ); ?></p></div>
                <nav aria-label="<?php esc_attr_e( 'Campaign navigation', 'tickloom-notification-promo-bars' ); ?>">
                    <a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'New campaign', 'tickloom-notification-promo-bars' ); ?></a>
                </nav>
            </header>
            <?php self::navigation(); ?>
            <?php if ( self::primary_screen() ) { Admin_Suite::review(); } ?>
            <div class="tickloom-pb-admin-grid">
                <div><?php self::editor( $post ); ?></div>
                <aside><?php self::preview_panel(); Admin_Suite::companions(); self::datalayer_panel(); self::list_campaigns(); self::cleanup_panel(); ?></aside>
            </div>
            <?php if ( self::primary_screen() ) { Admin_Suite::review_links(); } ?>
        </div>
        <?php
    }

    private static function cleanup_panel(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <form class="tickloom-pb-admin-card" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <h2><?php esc_html_e( 'Clean uninstall', 'tickloom-notification-promo-bars' ); ?></h2>
            <?php wp_nonce_field( 'tickloom_pb_cleanup_setting' ); ?>
            <input type="hidden" name="action" value="tickloom_pb_cleanup_setting">
            <p><label><input type="checkbox" name="clean_uninstall" value="1" <?php checked( '1', get_option( 'tickloom_pb_clean_uninstall', '0' ) ); ?>>
                <?php esc_html_e( 'Delete this site’s campaigns when the plugin is uninstalled', 'tickloom-notification-promo-bars' ); ?></label></p>
            <?php submit_button( __( 'Save uninstall setting', 'tickloom-notification-promo-bars' ), 'secondary', 'submit', false ); ?>
        </form>
        <?php
    }

    private static function datalayer_panel(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $settings = (array) get_option( 'tickloom_pb_datalayer', array() );
        ?>
        <form class="tickloom-pb-admin-card" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <h2><?php esc_html_e( 'Analytics data layer', 'tickloom-notification-promo-bars' ); ?></h2>
            <?php wp_nonce_field( 'tickloom_pb_datalayer_setting' ); ?>
            <input type="hidden" name="action" value="tickloom_pb_datalayer_setting">
            <input type="hidden" name="settings_revision" value="<?php echo esc_attr( (string) max( 0, (int) ( $settings['revision'] ?? 0 ) ) ); ?>">
            <p><label><input type="checkbox" name="datalayer" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?>> <?php esc_html_e( 'Push visible bar views, link clicks and closes to dataLayer', 'tickloom-notification-promo-bars' ); ?></label></p>
            <p class="description"><?php esc_html_e( 'Off by default. In Google Tag Manager, create Custom Event triggers for tickloom_bar_view, tickloom_bar_click and tickloom_bar_close. Map tickloom_id and tickloom_variant to GA4 event parameters. Require analytics consent in GTM before firing GA4. The plugin does not load Google Analytics or include visitor identifiers.', 'tickloom-notification-promo-bars' ); ?></p>
            <?php submit_button( __( 'Save analytics setting', 'tickloom-notification-promo-bars' ), 'secondary', 'submit', false ); ?>
        </form>
        <?php
    }

    private static function list_campaigns(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination after capability check.
        $page = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
        $query = new \WP_Query( array( 'post_type' => Repository::TYPE, 'post_status' => array( 'draft', 'publish', 'trash' ), 'posts_per_page' => 20, 'paged' => $page, 'update_post_term_cache' => false ) );
        $labels = array(
            'unavailable' => __( 'Unavailable', 'tickloom-notification-promo-bars' ),
            'active' => __( 'Active', 'tickloom-notification-promo-bars' ),
            'paused' => __( 'Paused', 'tickloom-notification-promo-bars' ),
            'scheduled' => __( 'Scheduled', 'tickloom-notification-promo-bars' ),
            'ended' => __( 'Ended', 'tickloom-notification-promo-bars' ),
            'trash' => __( 'Trash', 'tickloom-notification-promo-bars' ),
        );
        ?>
        <section id="tickloom-pb-campaigns" class="tickloom-pb-admin-card">
            <h2><?php esc_html_e( 'Campaigns', 'tickloom-notification-promo-bars' ); ?></h2>
            <?php if ( $query->posts ) : ?>
                <ul class="tickloom-pb-campaign-list">
                    <?php foreach ( $query->posts as $campaign ) :
                        $config = Repository::config( $campaign->ID );
                        $state = match ( $campaign->post_status ) {
                            'trash' => 'trash',
                            'draft' => 'paused',
                            default => $config ? Campaign::state( $config, time() ) : 'unavailable',
                        };
                        ?>
                        <li>
                            <?php if ( 'trash' === $state ) : ?>
                                <span><?php echo esc_html( $campaign->post_title ); ?></span>
                            <?php else : ?>
                                <a href="<?php echo esc_url( self::url( array( 'edit' => $campaign->ID ) ) ); ?>"><?php echo esc_html( $campaign->post_title ); ?></a>
                            <?php endif; ?>
                            <span><?php echo esc_html( $labels[ $state ] ); ?></span>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <?php wp_nonce_field( 'tickloom_pb_manage' ); ?>
                                <input type="hidden" name="action" value="tickloom_pb_manage">
                                <input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $campaign->ID ); ?>">
                                <?php if ( 'trash' === $state ) : ?>
                                    <button class="button button-small" name="operation" value="restore"><?php esc_html_e( 'Restore paused', 'tickloom-notification-promo-bars' ); ?></button>
                                <?php else : ?>
                                    <button class="button button-small" name="operation" value="duplicate"><?php esc_html_e( 'Duplicate', 'tickloom-notification-promo-bars' ); ?></button>
                                    <button class="button button-small" name="operation" value="trash"><?php esc_html_e( 'Move to trash', 'tickloom-notification-promo-bars' ); ?></button>
                                    <button class="button button-small" name="operation" value="reset"><?php esc_html_e( 'Reset dismissals', 'tickloom-notification-promo-bars' ); ?></button>
                                <?php endif; ?>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <nav aria-label="<?php esc_attr_e( 'Campaign pages', 'tickloom-notification-promo-bars' ); ?>">
                    <?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( self::url( array( 'paged' => $page - 1 ) ) ); ?>"><?php esc_html_e( 'Previous page', 'tickloom-notification-promo-bars' ); ?></a><?php endif; ?>
                    <?php if ( $page < $query->max_num_pages ) : ?><a href="<?php echo esc_url( self::url( array( 'paged' => $page + 1 ) ) ); ?>"><?php esc_html_e( 'Next page', 'tickloom-notification-promo-bars' ); ?></a><?php endif; ?>
                </nav>
            <?php else : ?>
                <p><?php esc_html_e( 'Create your first campaign to see it here.', 'tickloom-notification-promo-bars' ); ?></p>
            <?php endif; ?>
            <p><a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'New campaign', 'tickloom-notification-promo-bars' ); ?></a></p>
        </section>
        <?php
    }

    private static function editor( ?\WP_Post $post ): void {
        $id = $post ? $post->ID : 0;
        $config = $post ? Repository::config( $id ) : array();
        $zone = new DateTimeZone( $config['timezone'] ?? wp_timezone_string() );
        ?>
        <form id="tickloom-pb-editor" class="tickloom-pb-admin-form" method="post" action="<?php echo esc_url( self::url( $id ? array( 'edit' => $id ) : array() ) ); ?>">
            <?php wp_nonce_field( 'tickloom_pb_save' ); ?>
            <input type="hidden" name="action" value="tickloom_pb_save">
            <input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $id ); ?>">
            <input type="hidden" name="config_revision" value="<?php echo esc_attr( self::value( 'config_revision', (string) ( $config['config_revision'] ?? 0 ) ) ); ?>">
            <?php self::preset_picker(); ?>
            <?php if ( self::$save_error ) : ?>
                <div class="notice notice-error inline" role="alert"><p>
                    <?php if ( self::$save_error instanceof Campaign_Field_Error ) : ?>
                        <a href="<?php echo esc_attr( '#tickloom-pb-error-' . self::$save_error->field ); ?>"><?php esc_html_e( 'Review the highlighted field before saving.', 'tickloom-notification-promo-bars' ); ?></a>
                    <?php else : ?>
                        <?php echo esc_html( self::$save_error->getMessage() ); ?>
                    <?php endif; ?>
                </p></div>
            <?php endif; ?>
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Exact literal controls a read-only notice.
            if ( ! self::$save_error && isset( $_GET['saved'] ) && '1' === $_GET['saved'] ) : ?>
                <div class="notice notice-success inline"><p><span><?php esc_html_e( 'Campaign saved.', 'tickloom-notification-promo-bars' ); ?></span>
                    <?php if ( 'publish' === ( $post->post_status ?? '' ) ) : ?>
                        <a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'View website', 'tickloom-notification-promo-bars' ); ?></a>
                    <?php endif; ?>
                </p></div>
            <?php endif; ?>
            <?php Admin_Suite::tabs( array(
                'tickloom-panel-general' => __( 'General', 'tickloom-notification-promo-bars' ),
                'tickloom-panel-appearance' => __( 'Appearance', 'tickloom-notification-promo-bars' ),
                'tickloom-panel-rules' => __( 'Display rules', 'tickloom-notification-promo-bars' ),
                'tickloom-panel-schedule' => __( 'Schedule', 'tickloom-notification-promo-bars' ),
                'tickloom-panel-results' => __( 'Results', 'tickloom-notification-promo-bars' ),
                'tickloom-panel-integrations' => __( 'Integrations', 'tickloom-notification-promo-bars' ),
                'tickloom-panel-woocommerce' => __( 'WooCommerce', 'tickloom-notification-promo-bars' ),
            ) ); ?>
            <div id="tickloom-panel-general" data-tickloom-panel>
            <section class="tickloom-pb-admin-card">
                <h2><?php echo esc_html( $post ? __( 'Edit campaign', 'tickloom-notification-promo-bars' ) : __( 'New campaign', 'tickloom-notification-promo-bars' ) ); ?></h2>
                <?php self::field( 'campaign_name', __( 'Campaign name', 'tickloom-notification-promo-bars' ), $post->post_title ?? '', 'text', 160 ); ?>
                <p class="description"><?php esc_html_e( 'The name appears only in the administration area.', 'tickloom-notification-promo-bars' ); ?>
                    <?php if ( ! $post ) : ?>
                        <?php esc_html_e( 'Save to show a bar with the selected preset. You can add a message later.', 'tickloom-notification-promo-bars' ); ?>
                    <?php endif; ?>
                </p>
                <p><label for="tickloom_pb_message"><?php esc_html_e( 'Bar message', 'tickloom-notification-promo-bars' ); ?></label></p>
                <?php
                wp_editor(
                    Campaign::message_html( self::value( 'message_html', $config['message_html'] ?? '' ) ),
                    'tickloom_pb_message',
                    array(
                        'textarea_name' => 'message_html',
                        'textarea_rows' => 5,
                        'media_buttons' => false,
                        'tinymce' => array(
                            'toolbar1' => 'bold,italic,link,unlink,undo,redo',
                            'toolbar2' => '',
                            'valid_elements' => 'p,br,strong,b,em,i,a[href]',
                        ),
                        'quicktags' => array( 'buttons' => 'strong,em,link' ),
                    )
                );
                self::field_error( 'message_html' );
                self::alignment_settings( $config );
                ?>
                <div class="tickloom-pb-fields">
                    <?php self::field( 'cta_label', __( 'Button label', 'tickloom-notification-promo-bars' ), $config['cta_label'] ?? '', 'text', 120 ); ?>
                    <?php self::field( 'cta_url', __( 'Button URL', 'tickloom-notification-promo-bars' ), $config['cta_url'] ?? '', 'text', 2048 ); ?>
                </div>
                <p class="description"><?php esc_html_e( 'The optional button accepts an HTTP or HTTPS URL, a site-relative path beginning with /, or a fragment.', 'tickloom-notification-promo-bars' ); ?></p>
                <label><input type="checkbox" name="new_tab" value="1" <?php checked( '1', self::value( 'new_tab', (string) ( $config['new_tab'] ?? false ) ) ); ?>> <?php esc_html_e( 'Open the button link in a new tab', 'tickloom-notification-promo-bars' ); ?></label>
            </section>
            </div>
            <div id="tickloom-panel-appearance" data-tickloom-panel>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Appearance', 'tickloom-notification-promo-bars' ); ?></h2>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'position', __( 'Position', 'tickloom-notification-promo-bars' ), $config['position'] ?? 'bottom', array( 'bottom' => __( 'Bottom', 'tickloom-notification-promo-bars' ), 'top' => __( 'Top', 'tickloom-notification-promo-bars' ), 'header' => __( 'In page flow above the header', 'tickloom-notification-promo-bars' ), 'block' => __( 'In a Tickloom Promo Bar block', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <p class="description"><?php esc_html_e( 'In-flow bars move the page content instead of covering it. Choose the mobile preview to check wrapping. For block placement, insert a Tickloom Promo Bar block and enter this campaign ID.', 'tickloom-notification-promo-bars' ); ?> <?php echo esc_html( $post ? (string) $post->ID : '' ); ?></p>
                    <?php self::select( 'preset', __( 'Color preset', 'tickloom-notification-promo-bars' ), $config['preset'] ?? 'midnight', Presets::builtins() ); ?>
                </div>
                <?php self::color_settings( $config ); ?>
                <?php self::button_settings( $config ); ?>
                <h3><?php esc_html_e( 'Custom CSS', 'tickloom-notification-promo-bars' ); ?></h3>
                <label for="tickloom-pb-css"><?php esc_html_e( 'Bar style declarations', 'tickloom-notification-promo-bars' ); ?></label>
                <textarea id="tickloom-pb-css" name="custom_css" rows="5" maxlength="2048" class="large-text code" <?php self::field_state( 'custom_css', 'tickloom-pb-css-help' ); ?>><?php
                    echo esc_textarea( self::value( 'custom_css', Campaign::css_text( $config['custom_css'] ?? array() ) ) );
                ?></textarea>
                <?php self::field_error( 'custom_css' ); ?>
                <p id="tickloom-pb-css-help" class="description"><?php esc_html_e( 'Enter declarations for this bar, such as border-radius: 12px; or font-weight: 700;. Use one per line.', 'tickloom-notification-promo-bars' ); ?>
                    <code><?php echo esc_html( implode( ', ', Campaign::css_properties() ) ); ?></code></p>
            </section>
            </div>
            <div id="tickloom-panel-rules" data-tickloom-panel>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Display rules', 'tickloom-notification-promo-bars' ); ?></h2>
                <?php self::field( 'priority', __( 'Priority', 'tickloom-notification-promo-bars' ), (string) ( $config['priority'] ?? 0 ), 'number' ); ?>
                <p class="description"><?php esc_html_e( 'The highest priority wins. If priorities match, the earliest campaign wins.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php self::device_settings( $config ); ?>
                <?php if ( Forms::signups_available() ) : ?>
                    <input type="hidden" name="subscriber_controls" value="1">
                    <p><label><input type="checkbox" name="hide_for_subscribers" value="1" <?php checked( '1', self::value( 'hide_for_subscribers', isset( self::$submitted['subscriber_controls'] ) || empty( $config['hide_for_subscribers'] ) ? '' : '1' ) ); ?>> <?php esc_html_e( 'Hide for subscribers in this browser', 'tickloom-notification-promo-bars' ); ?></label></p>
                <?php endif; ?>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'dismissal', __( 'Remember dismissal', 'tickloom-notification-promo-bars' ), $config['dismissal'] ?? 'session', array( 'page' => __( 'This page only (no browser storage)', 'tickloom-notification-promo-bars' ), 'session' => __( 'This tab session', 'tickloom-notification-promo-bars' ), 'ttl' => __( 'For a set number of hours', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <?php self::field( 'ttl_hours', __( 'Hours remembered in this browser', 'tickloom-notification-promo-bars' ), (string) ( ( $config['ttl_hours'] ?? 0 ) ?: 24 ), 'number' ); ?>
                </div>
                <?php self::select( 'display_scope', __( 'Display on', 'tickloom-notification-promo-bars' ), $config['display_scope'] ?? 'site', array(
                    'site' => __( 'Entire site', 'tickloom-notification-promo-bars' ),
                    'posts' => __( 'All posts', 'tickloom-notification-promo-bars' ),
                    'pages' => __( 'All pages', 'tickloom-notification-promo-bars' ),
                    'homepage' => __( 'Homepage', 'tickloom-notification-promo-bars' ),
                ) ); ?>
                <?php foreach ( array( 'include_paths' => __( 'Include rules', 'tickloom-notification-promo-bars' ), 'exclude_paths' => __( 'Exclude rules', 'tickloom-notification-promo-bars' ) ) as $rule_field => $label ) :
                    $legacy_ids = 'include_paths' === $rule_field ? ( $config['target_posts'] ?? array() ) : array();
                    $rules = array_merge( array_map( static fn( $id ) => array( 'id', $id ), $legacy_ids ), $config[ $rule_field ] ?? array() );
                    ?>
                    <p><label><span><?php echo esc_html( $label ); ?></span><textarea name="<?php echo esc_attr( $rule_field ); ?>" rows="3" class="large-text" maxlength="<?php echo esc_attr( (string) Campaign::DISPLAY_RULE_LIMIT ); ?>" <?php self::field_state( $rule_field ); ?>><?php
                        echo esc_textarea( self::value( $rule_field, Campaign::display_rules_text( $rules ) ) );
                    ?></textarea></label></p>
                    <?php self::field_error( $rule_field ); ?>
                <?php endforeach; ?>
                <p class="description"><?php esc_html_e( 'Use one rule per line. Examples: 123, exact /offers, prefix /shop, a full URL from this site, or regex ^/offers/[a-z-]+$. A URL is saved as an exact path, without tracking parameters or fragments. Includes add exceptions to the selected scope. With Entire site selected, includes limit display to matching entries. Exclusions always take precedence.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php self::select( 'visit_audience', __( 'Visitor audience', 'tickloom-notification-promo-bars' ), $config['visit_audience'] ?? 'all', array(
                    'all' => __( 'All visitors', 'tickloom-notification-promo-bars' ),
                    'new' => __( 'First visit in this browser', 'tickloom-notification-promo-bars' ),
                    'returning' => __( 'Returning visitors', 'tickloom-notification-promo-bars' ),
                ) ); ?>
                <?php self::field( 'referrer_host', __( 'Referrer domain', 'tickloom-notification-promo-bars' ), $config['referrer_host'] ?? '', 'text', 253 ); ?>
                <?php foreach ( Campaign::UTM_KEYS as $key ) { self::field( $key, $key, self::value( $key, $config['utm'][ $key ] ?? '' ), 'text', 100 ); } ?>
                <p class="description"><?php esc_html_e( 'Optional UTM targeting. All filled values must match the current URL. Matches are case-insensitive. Empty fields do not restrict display.', 'tickloom-notification-promo-bars' ); ?></p>
                <p class="description"><?php esc_html_e( 'Leave the domain empty to accept any source. A domain also matches its subdomains. Returning visits use browser storage when audience targeting is enabled.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php self::field( 'scroll_after', __( 'Show after scrolling (px)', 'tickloom-notification-promo-bars' ), (string) ( $config['scroll_after'] ?? 0 ), 'number', 0, Campaign::MAX_SCROLL_AFTER ); ?>
                <p class="description"><?php esc_html_e( 'Use 0 to show immediately. Otherwise the bar waits until the visitor reaches this distance from the top of the page.', 'tickloom-notification-promo-bars' ); ?></p>
            </section>
            </div>
            <div id="tickloom-panel-results" data-tickloom-panel>
                <section class="tickloom-pb-admin-card">
                    <h2><?php esc_html_e( 'Statistics and A/B test', 'tickloom-notification-promo-bars' ); ?></h2>
                    <input type="hidden" name="test_controls" value="1">
                    <label><input type="checkbox" name="measure" value="1" <?php checked( '1', self::value( 'measure', ! self::$submitted && ! empty( $config['measure'] ) ? '1' : '' ) ); ?>> <?php esc_html_e( 'Count visible displays and link clicks locally', 'tickloom-notification-promo-bars' ); ?></label>
                    <p><label for="tickloom-pb-variant-message"><?php esc_html_e( 'Variant B message', 'tickloom-notification-promo-bars' ); ?></label><textarea class="large-text" id="tickloom-pb-variant-message" name="variant_message" rows="3" maxlength="4096"><?php echo esc_textarea( self::value( 'variant_message', $config['variant']['message_html'] ?? '' ) ); ?></textarea></p>
                    <?php self::field( 'variant_label', __( 'Variant B button label', 'tickloom-notification-promo-bars' ), $config['variant']['cta_label'] ?? '', 'text', 120 ); ?>
                    <?php self::field( 'variant_url', __( 'Variant B button URL', 'tickloom-notification-promo-bars' ), $config['variant']['cta_url'] ?? '', 'text', 2048 ); ?>
                    <p class="description"><?php esc_html_e( 'Blank fields use variant A. With statistics on, the same display rules apply to both variants. The test stays in the current browser tab. Changing the tested content or display rules starts fresh counts.', 'tickloom-notification-promo-bars' ); ?></p>
                    <?php if ( $post && ! empty( $config['measure'] ) ) : ?>
                        <table class="widefat"><thead><tr><th scope="col"><?php esc_html_e( 'Variant', 'tickloom-notification-promo-bars' ); ?></th><th scope="col"><?php esc_html_e( 'Displays', 'tickloom-notification-promo-bars' ); ?></th><th scope="col"><?php esc_html_e( 'Clicks', 'tickloom-notification-promo-bars' ); ?></th></tr></thead><tbody>
                        <?php foreach ( Statistics::totals( $post->ID, $config ) as $arm => $counts ) : ?>
                            <?php if ( 'b' === $arm && empty( $config['variant'] ) ) { continue; } ?>
                            <tr><th scope="row"><?php echo esc_html( strtoupper( $arm ) ); ?></th><td><?php echo esc_html( (string) $counts['view'] ); ?></td><td><?php echo esc_html( (string) $counts['click'] ); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                </section>
            </div>
            <div id="tickloom-panel-schedule" data-tickloom-panel>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Schedule and status', 'tickloom-notification-promo-bars' ); ?></h2>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'schedule', __( 'Schedule', 'tickloom-notification-promo-bars' ), $config['schedule'] ?? 'always', array( 'always' => __( 'Always', 'tickloom-notification-promo-bars' ), 'once' => __( 'One date range', 'tickloom-notification-promo-bars' ), 'weekly' => __( 'Weekly', 'tickloom-notification-promo-bars' ) ) ); ?>
                </div>
                <p><?php echo esc_html( sprintf( /* translators: %s: the saved time zone. */ __( 'Date range time zone: %s', 'tickloom-notification-promo-bars' ), $zone->getName() ) ); ?></p>
                <div class="tickloom-pb-fields">
                    <?php
                    foreach ( array( 'start' => __( 'Start', 'tickloom-notification-promo-bars' ), 'end' => __( 'End', 'tickloom-notification-promo-bars' ) ) as $key => $label ) {
                        self::date_boundary( $key, $label, $config[ $key ] ?? 0, $zone );
                    }
                    ?>
                </div>
                <p class="description"><?php esc_html_e( 'Start and end dates are optional. Entering a date switches Always to One date range. Clear both dates to run without date limits. When a local hour repeats, the first occurrence is used by default.', 'tickloom-notification-promo-bars' ); ?></p>
                <fieldset class="tickloom-pb-weekdays" <?php self::field_state( 'weekly_days' ); ?>>
                    <legend><?php esc_html_e( 'Weekdays for a weekly schedule', 'tickloom-notification-promo-bars' ); ?></legend>
                    <?php
                    $days = array( __( 'Monday', 'tickloom-notification-promo-bars' ), __( 'Tuesday', 'tickloom-notification-promo-bars' ), __( 'Wednesday', 'tickloom-notification-promo-bars' ), __( 'Thursday', 'tickloom-notification-promo-bars' ), __( 'Friday', 'tickloom-notification-promo-bars' ), __( 'Saturday', 'tickloom-notification-promo-bars' ), __( 'Sunday', 'tickloom-notification-promo-bars' ) );
                    foreach ( $days as $index => $day ) :
                        $number = $index + 1;
                        $field = 'day_' . $number;
                        ?>
                        <label class="tickloom-pb-day"><input type="checkbox" name="<?php echo esc_attr( $field ); ?>" value="1" <?php checked( '1', self::value( $field, in_array( $number, $config['weekly']['days'] ?? array(), true ) ? '1' : '' ) ); ?>> <?php echo esc_html( $day ); ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <?php self::field_error( 'weekly_days' ); ?>
                <div class="tickloom-pb-fields">
                    <?php self::field( 'weekly_from', __( 'Weekly start', 'tickloom-notification-promo-bars' ), $config['weekly']['from'] ?? '', 'time' ); ?>
                    <?php self::field( 'weekly_to', __( 'Weekly end', 'tickloom-notification-promo-bars' ), $config['weekly']['to'] ?? '', 'time' ); ?>
                </div>
                <p class="description"><?php esc_html_e( 'Selecting a weekday or entering a time switches the schedule to Weekly. Start and end dates still apply. Without selected weekdays, the weekly schedule applies every day. Blank times use midnight. An end time at or before the start ends on the following day. Fixed UTC offsets do not follow daylight saving time.', 'tickloom-notification-promo-bars' ); ?></p>
                <input type="hidden" name="paused" value="">
                <label><input type="checkbox" name="paused" value="1" <?php checked( '1', self::value( 'paused', ! empty( $config['paused'] ) || 'draft' === ( $post->post_status ?? '' ) ? '1' : '' ) ); ?>> <?php esc_html_e( 'Pause this campaign', 'tickloom-notification-promo-bars' ); ?></label>
                <?php if ( 'weekly' === ( $config['schedule'] ?? '' ) && Campaign::valid_schedule( $config ) ) : ?>
                    <?php self::weekly_preview( $config, $zone ); ?>
                <?php endif; ?>
            </section>
            </div>
            <div id="tickloom-panel-integrations" data-tickloom-panel>
            <section class="tickloom-pb-admin-card"><h2><?php esc_html_e( 'Integrations', 'tickloom-notification-promo-bars' ); ?></h2>
                <?php self::countdown_fields( $config['countdown_id'] ?? '' ); ?>
                <?php if ( is_callable( array( '\\Email_Countdown_Timer_Campaign', 'deadline' ) ) || ! empty( $config['shared_timer'] ) ) : ?>
                    <input type="hidden" name="shared_timer" value="">
                    <p><label><input type="checkbox" name="shared_timer" value="1" <?php checked( '1', self::value( 'shared_timer', empty( $config['shared_timer'] ) ? '' : '1' ) ); ?>>
                        <?php esc_html_e( 'Require the shared campaign deadline', 'tickloom-notification-promo-bars' ); ?></label></p>
                    <p class="description"><?php esc_html_e( 'Use a fixed deadline. With this enabled, the bar stays hidden if the timer is archived, removed or unavailable.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php endif; ?>
                <?php if ( ! empty( $config['shared_popup_id'] ) ) : ?>
                    <?php $linked_url = is_callable( array( '\\Tickloom\\Popups\\Shared_Campaign', 'edit_url' ) )
                        ? \Tickloom\Popups\Shared_Campaign::edit_url( $config['shared_popup_id'] ) : ''; ?>
                    <?php if ( $linked_url ) : ?><p><a href="<?php echo esc_url( $linked_url ); ?>"><?php esc_html_e( 'Edit the linked popup', 'tickloom-notification-promo-bars' ); ?></a></p><?php endif; ?>
                    <label><input type="checkbox" name="remove_shared_popup" value="1"> <?php esc_html_e( 'Remove the shared popup link', 'tickloom-notification-promo-bars' ); ?></label>
                    <p class="description"><?php esc_html_e( 'The automatic button opens the linked popup on the current page when its page and UTM rules allow it. Set a Button URL to choose a different destination.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php endif; ?>
                <?php if ( is_callable( array( '\Tickloom\Popups\Leads', 'embedded_form' ) ) ) : ?>
                    <?php self::field( 'signup_popup', __( 'Email signup popup ID', 'tickloom-notification-promo-bars' ), (string) ( $config['signup_popup'] ?? 0 ), 'number', 0, 9007199254740991 ); ?>
                    <p class="description"><?php esc_html_e( 'Optional. Enter the ID of an active Tickloom Popups campaign with an email form. The bar shows that form inline using the bar’s display rules.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php endif; ?>
            </section>
            <section class="tickloom-pb-admin-card"><?php Forms::fields( $config['external_form'] ?? array(), self::$submitted ?? array() ); ?></section>
            </div>
            <div id="tickloom-panel-woocommerce" data-tickloom-panel>
            <section class="tickloom-pb-admin-card"><h2><?php esc_html_e( 'WooCommerce', 'tickloom-notification-promo-bars' ); ?></h2>
                <?php if ( function_exists( 'WC' ) ) : ?>
                    <h3><?php esc_html_e( 'Cart and checkout', 'tickloom-notification-promo-bars' ); ?></h3>
                    <input type="hidden" name="cart_bar_controls" value="1">
                    <p><label><input type="checkbox" name="cart_summary" value="1" <?php checked( '1', self::value( 'cart_summary', self::$submitted ? '' : ( ! empty( $config['cart_summary'] ) ? '1' : '' ) ) ); ?>> <?php esc_html_e( 'Show cart summary and checkout button', 'tickloom-notification-promo-bars' ); ?></label></p>
                    <?php self::field( 'checkout_label', __( 'Checkout button label', 'tickloom-notification-promo-bars' ), $config['checkout_label'] ?? '', 'text', 120 ); ?>
                    <p class="description"><?php esc_html_e( 'Leave blank to use Checkout. The summary shows the current quantity and WooCommerce cart total when the cart has items.', 'tickloom-notification-promo-bars' ); ?></p>
                    <?php self::cross_sell_picker( $config ); ?>
                    <h3><?php esc_html_e( 'Free shipping', 'tickloom-notification-promo-bars' ); ?></h3>
                    <?php self::select( 'shipping_goal_mode', __( 'Free shipping goal mode', 'tickloom-notification-promo-bars' ), $config['shipping_goal_mode'] ?? 'manual', array(
                        'manual' => __( 'Manual amount', 'tickloom-notification-promo-bars' ),
                        'automatic' => __( 'Use WooCommerce shipping zones', 'tickloom-notification-promo-bars' ),
                    ) ); ?>
                    <?php self::field( 'shipping_goal', __( 'Manual free shipping amount', 'tickloom-notification-promo-bars' ), $config['shipping_goal'] ?? '', 'text', 14 ); ?>
                    <p class="description"><?php esc_html_e( 'In manual mode the shop currency amount is optional and is compared with the cart subtotal after discounts, before tax and shipping. Automatic mode uses the destination zone and its native minimum, and waits for a known destination and a single eligible method. It does not alter checkout.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php else : ?>
                    <p class="description"><?php esc_html_e( 'Activate WooCommerce to use cart summaries, cross-sells, free shipping goals and discount buttons.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php endif; ?>
                <?php if ( Woo_Coupon::available() || ! empty( $config['woo_coupon_id'] ) ) : ?>
                    <h3><?php esc_html_e( 'Discount button', 'tickloom-notification-promo-bars' ); ?></h3>
                    <?php
                    $coupon_id = (int) self::value( 'woo_coupon_id', (string) ( $config['woo_coupon_id'] ?? 0 ) );
                    $coupons = array( 0 => __( 'No discount button', 'tickloom-notification-promo-bars' ) ) + Woo_Coupon::choices( $coupon_id );
                    if ( $coupon_id > 0 && ! isset( $coupons[ $coupon_id ] ) ) {
                        $coupons[ $coupon_id ] = __( 'Current coupon is unavailable', 'tickloom-notification-promo-bars' );
                    }
                    self::select( 'woo_coupon_id', __( 'WooCommerce coupon', 'tickloom-notification-promo-bars' ), (string) $coupon_id, $coupons );
                    ?>
                    <p class="description"><?php esc_html_e( 'Choose a public promotion coupon from the first 100 published coupons you can edit. Visitors must click Apply discount. WooCommerce checks eligibility and applies the coupon to their cart.', 'tickloom-notification-promo-bars' ); ?></p>
                <?php endif; ?>
            </section>
            </div>
            <div class="tickloom-pb-editor-actions">
                <?php submit_button( __( 'Save campaign', 'tickloom-notification-promo-bars' ), 'primary', 'submit', false ); ?>
                <div class="tickloom-pb-preset-actions" id="tickloom-pb-preset-save-controls" hidden>
                    <label class="screen-reader-text" for="tickloom-pb-preset-name"><?php esc_html_e( 'Preset name', 'tickloom-notification-promo-bars' ); ?></label>
                    <input type="text" id="tickloom-pb-preset-name" maxlength="<?php echo esc_attr( (string) Presets::NAME_LIMIT ); ?>" placeholder="<?php esc_attr_e( 'Preset name', 'tickloom-notification-promo-bars' ); ?>" autocomplete="off">
                    <button class="button" type="button" id="tickloom-pb-save-preset"><?php esc_html_e( 'Save as preset', 'tickloom-notification-promo-bars' ); ?></button>
                </div>
            </div>
            <p id="tickloom-pb-preset-save-status" class="tickloom-pb-preset-status" role="status"></p>
        </form>
        <?php
    }

    private static function preset_picker(): void {
        ?>
        <div id="tickloom-pb-preset-controls" class="tickloom-pb-admin-card" hidden
            data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
            data-nonce="<?php echo esc_attr( wp_create_nonce( 'tickloom_pb_preset' ) ); ?>"
            data-fields="<?php echo esc_attr( wp_json_encode( array_keys( Presets::fields() ) ) ); ?>"
            data-saved="<?php esc_attr_e( 'Preset saved. The campaign was not changed.', 'tickloom-notification-promo-bars' ); ?>"
            data-applied="<?php esc_attr_e( 'Preset applied to the editor. Save the campaign to publish your changes.', 'tickloom-notification-promo-bars' ); ?>"
            data-deleted="<?php esc_attr_e( 'Preset deleted. Existing campaigns were not changed.', 'tickloom-notification-promo-bars' ); ?>"
            data-error="<?php esc_attr_e( 'The preset request failed. Try again.', 'tickloom-notification-promo-bars' ); ?>"
            data-confirm="<?php esc_attr_e( 'Delete this saved preset? Existing campaigns will not change.', 'tickloom-notification-promo-bars' ); ?>">
            <div class="tickloom-pb-preset-actions">
                <label for="tickloom-pb-saved-preset"><?php esc_html_e( 'Saved preset', 'tickloom-notification-promo-bars' ); ?></label>
                <select id="tickloom-pb-saved-preset">
                    <option value=""><?php esc_html_e( 'Select a saved preset', 'tickloom-notification-promo-bars' ); ?></option>
                    <?php foreach ( Presets::choices() as $id => $name ) : ?>
                        <option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="button" type="button" id="tickloom-pb-apply-preset" disabled><?php esc_html_e( 'Apply preset', 'tickloom-notification-promo-bars' ); ?></button>
                <button class="button" type="button" id="tickloom-pb-delete-preset" disabled><?php esc_html_e( 'Delete preset', 'tickloom-notification-promo-bars' ); ?></button>
            </div>
            <p class="description"><?php esc_html_e( 'Saved presets reuse the bar message, button and appearance. They do not change placement, schedules, display rules or integrations.', 'tickloom-notification-promo-bars' ); ?></p>
            <p id="tickloom-pb-preset-status" class="tickloom-pb-preset-status" role="status"></p>
        </div>
        <?php
    }

    private static function preview_panel(): void {
        ?>
        <div class="tickloom-pb-admin-card">
            <?php Design_Preview::panel( 'tickloom-pb-editor', array( array( 'action', 'tickloom_pb_design_preview' ) ), array(
                'tickloom_preview_variant' => array( __( 'Variant', 'tickloom-notification-promo-bars' ), array(
                    'a' => __( 'Variant A', 'tickloom-notification-promo-bars' ),
                    'b' => __( 'Variant B', 'tickloom-notification-promo-bars' ),
                ) ),
            ) ); ?>
        </div>
        <?php
    }

    private static function alignment_settings( array $config ): void {
        $current = Campaign::alignment( $config );
        if ( 'start' === $current || 'end' === $current ) {
            $current = ( 'end' === $current ) !== is_rtl() ? 'right' : 'left';
        }
        $choices = array(
            'left' => __( 'Left', 'tickloom-notification-promo-bars' ),
            'center' => __( 'Center', 'tickloom-notification-promo-bars' ),
            'right' => __( 'Right', 'tickloom-notification-promo-bars' ),
        );
        ?>
        <fieldset class="tickloom-pb-alignment" <?php self::field_state( 'alignment' ); ?>>
            <legend><?php esc_html_e( 'Align text, timer and CTA', 'tickloom-notification-promo-bars' ); ?></legend>
            <?php foreach ( $choices as $value => $label ) : ?>
                <label><input type="radio" name="alignment" value="<?php echo esc_attr( $value ); ?>" <?php checked( self::value( 'alignment', $current ), $value ); ?>> <?php echo esc_html( $label ); ?></label>
            <?php endforeach; ?>
            <?php self::field_error( 'alignment' ); ?>
        </fieldset>
        <?php
    }

    private static function color_settings( array $config ): void {
        $preset = self::value( 'preset', $config['preset'] ?? 'midnight' );
        list( $background, $foreground ) = Campaign::PALETTES[ $preset ] ?? Campaign::PALETTES['midnight'];
        $custom = ! empty( $config['background'] ) || ! empty( $config['foreground'] );
        ?>
        <fieldset class="tickloom-pb-color-pickers" data-palettes="<?php echo esc_attr( wp_json_encode( Campaign::PALETTES ) ); ?>">
            <legend><?php esc_html_e( 'Colors', 'tickloom-notification-promo-bars' ); ?></legend>
            <input type="hidden" name="color_pickers" value="1">
            <label><input type="checkbox" name="use_custom_colors" value="1" <?php checked( '1', self::value( 'use_custom_colors', $custom ? '1' : '' ) ); ?>> <?php esc_html_e( 'Use custom colors', 'tickloom-notification-promo-bars' ); ?></label>
            <div class="tickloom-pb-fields">
                <?php self::color_picker( 'background', __( 'Background color', 'tickloom-notification-promo-bars' ), $config['background'] ?? '', $background ); ?>
                <?php self::color_picker( 'foreground', __( 'Text color', 'tickloom-notification-promo-bars' ), $config['foreground'] ?? '', $foreground ); ?>
            </div>
        </fieldset>
        <?php
        if ( $custom && Campaign::contrast( ( $config['background'] ?? '' ) ?: $background, ( $config['foreground'] ?? '' ) ?: $foreground ) < 4.5 ) :
            ?>
            <div class="notice notice-warning inline"><p><?php esc_html_e( 'Text contrast is below 4.5:1. Choose a darker or lighter color for easier reading.', 'tickloom-notification-promo-bars' ); ?></p></div>
            <?php
        endif;
    }

    private static function color_picker( string $key, string $label, string $saved, string $fallback ): void {
        $id = 'tickloom-pb-color-' . $key;
        $color = self::value( $key, '' === $saved ? $fallback : $saved );
        ?>
        <div class="tickloom-pb-color-control" data-tickloom-color>
            <label for="<?php echo esc_attr( $id ); ?>"><span><?php
                /* translators: %s: color role, such as Background color. */
                echo esc_html( sprintf( __( '%s HEX', 'tickloom-notification-promo-bars' ), $label ) );
            ?></span></label>
            <input type="text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $color ); ?>" spellcheck="false" <?php self::field_state( $key ); ?>>
            <label hidden data-tickloom-picker>
                <span class="screen-reader-text"><?php
                    /* translators: %s: color role, such as Background color. */
                    echo esc_html( sprintf( __( 'Choose %s', 'tickloom-notification-promo-bars' ), $label ) );
                ?></span>
                <input type="color" value="#000000">
            </label>
            <?php self::field_error( $key ); ?>
        </div>
        <?php
    }

    private static function button_settings( array $config ): void {
        $preset = self::value( 'preset', $config['preset'] ?? 'midnight' );
        $fonts = array(
            '' => __( 'Use bar font', 'tickloom-notification-promo-bars' ),
            'system' => __( 'System font', 'tickloom-notification-promo-bars' ),
            'arial' => 'Arial',
            'georgia' => 'Georgia',
            'mono' => __( 'Monospace', 'tickloom-notification-promo-bars' ),
        );
        $sizes = array( '' => __( 'Default', 'tickloom-notification-promo-bars' ) );
        foreach ( Campaign::BUTTON_TYPOGRAPHY['size'] as $size ) {
            $sizes[ $size ] = $size . ' px';
        }
        $weights = array( '' => __( 'Default', 'tickloom-notification-promo-bars' ) );
        foreach ( Campaign::BUTTON_TYPOGRAPHY['weight'] as $weight ) {
            $weights[ $weight ] = $weight;
        }
        $borders = array();
        foreach ( Campaign::CTA_BORDER_WIDTHS as $width ) {
            $borders[ $width ] = $width . ' px';
        }
        $spacing = array(
            'padding_block' => __( 'Vertical padding (px)', 'tickloom-notification-promo-bars' ),
            'padding_inline' => __( 'Horizontal padding (px)', 'tickloom-notification-promo-bars' ),
            'radius' => __( 'Corner radius (px)', 'tickloom-notification-promo-bars' ),
        );
        $headings = array(
            'cta' => __( 'CTA button', 'tickloom-notification-promo-bars' ),
            'close' => __( 'Close button', 'tickloom-notification-promo-bars' ),
        );
        ?>
        <input type="hidden" name="button_style_controls" value="1">
        <?php foreach ( $headings as $button => $heading ) :
            $style = Campaign::button_style( $config[ $button . '_style' ] ?? array() );
            if ( 'cta' === $button ) {
                list( $fill, $ink ) = Campaign::CTA_PALETTES[ $preset ] ?? Campaign::CTA_PALETTES['midnight'];
            } else {
                list( $fill, $ink ) = Campaign::PALETTES[ $preset ] ?? Campaign::PALETTES['midnight'];
                $fill = sanitize_hex_color( self::value( 'background', $config['background'] ?? '' ) ) ?: $fill;
                $ink = sanitize_hex_color( self::value( 'foreground', $config['foreground'] ?? '' ) ) ?: $ink;
            }
            ?>
            <fieldset class="tickloom-pb-button-styles">
                <legend><?php echo esc_html( $heading ); ?></legend>
                <?php if ( 'cta' === $button ) : ?>
                    <div class="tickloom-pb-cta-presets" data-tickloom-cta-presets="<?php echo esc_attr( wp_json_encode( Campaign::cta_presets() ) ); ?>">
                        <?php self::select( 'cta_style_preset', __( 'CTA button template', 'tickloom-notification-promo-bars' ), Campaign::cta_preset_for( $style ), array(
                            '' => __( 'Custom (use the values below)', 'tickloom-notification-promo-bars' ),
                            'solid-blue' => __( 'Solid blue', 'tickloom-notification-promo-bars' ),
                            'white-outline' => __( 'White with a navy outline', 'tickloom-notification-promo-bars' ),
                            'berry-pill' => __( 'Berry pill', 'tickloom-notification-promo-bars' ),
                            'checkout-green' => __( 'Checkout green', 'tickloom-notification-promo-bars' ),
                        ) ); ?>
                        <p class="description"><?php esc_html_e( 'The template fills the appearance controls only. It does not change the button text or its destination. Choose Custom to keep your own settings.', 'tickloom-notification-promo-bars' ); ?></p>
                    </div>
                <?php endif; ?>
                <div class="tickloom-pb-fields">
                    <?php
                    self::button_color( $button . '_color', __( 'Label color', 'tickloom-notification-promo-bars' ), $style['color'] ?? '', $ink );
                    self::button_color( $button . '_background', __( 'Fill color', 'tickloom-notification-promo-bars' ), $style['background'] ?? '', $fill );
                    self::select( $button . '_font', __( 'Font family', 'tickloom-notification-promo-bars' ), $style['font'] ?? '', $fonts );
                    self::select( $button . '_size', __( 'Font size', 'tickloom-notification-promo-bars' ), $style['size'] ?? '', $sizes );
                    self::select( $button . '_weight', __( 'Font weight', 'tickloom-notification-promo-bars' ), $style['weight'] ?? '', $weights );
                    if ( 'cta' === $button ) {
                        self::select( 'cta_border_width', __( 'Border thickness', 'tickloom-notification-promo-bars' ), $style['border_width'] ?? '0', $borders );
                        self::color_picker( 'cta_border_color', __( 'Border color', 'tickloom-notification-promo-bars' ), $style['border_color'] ?? '', $style['color'] ?? $ink );
                        foreach ( $spacing as $key => $label ) {
                            self::field( 'cta_' . $key, $label, $style[ $key ] ?? '', 'number', 0, Campaign::CTA_SPACING[ $key ] );
                        }
                    } else {
                        self::field( 'close_symbol', __( 'Close character', 'tickloom-notification-promo-bars' ),
                            Campaign::close_symbol( $config['close_symbol'] ?? '' ) ?? Campaign::DEFAULT_CLOSE_SYMBOL, 'text', 32 );
                        $close = Campaign::close_position( $config );
                        self::select( 'close_x', __( 'Close button horizontal position', 'tickloom-notification-promo-bars' ), $close['close_x'], array(
                            'left' => __( 'Left', 'tickloom-notification-promo-bars' ), 'center' => __( 'Center', 'tickloom-notification-promo-bars' ), 'right' => __( 'Right', 'tickloom-notification-promo-bars' ),
                        ) );
                        self::select( 'close_y', __( 'Close button vertical position', 'tickloom-notification-promo-bars' ), $close['close_y'], array(
                            'top' => __( 'Top', 'tickloom-notification-promo-bars' ), 'bottom' => __( 'Bottom', 'tickloom-notification-promo-bars' ),
                        ) );
                        ?>
                        <input type="hidden" name="close_controls" value="1">
                        <label><input type="checkbox" name="hide_close" value="1" <?php checked( '1', self::value( 'hide_close', ! empty( $config['hide_close'] ) ? '1' : '' ) ); ?>> <?php esc_html_e( 'Hide close button', 'tickloom-notification-promo-bars' ); ?></label>
                        <?php
                    }
                    ?>
                </div>
            </fieldset>
        <?php endforeach;
    }

    private static function button_color( string $key, string $label, string $saved, string $fallback ): void {
        $toggle = $key . '_custom';
        ?>
        <div data-tickloom-button-color>
            <?php self::color_picker( $key, $label, $saved, $fallback ); ?>
            <label><input type="checkbox" name="<?php echo esc_attr( $toggle ); ?>" value="1" <?php checked( '1', self::value( $toggle, '' !== $saved ? '1' : '' ) ); ?>> <?php esc_html_e( 'Use this color', 'tickloom-notification-promo-bars' ); ?></label>
        </div>
        <?php
    }

    private static function device_settings( array $config ): void {
        $devices = Campaign::devices( $config );
        $labels = array(
            'mobile' => __( 'Mobile', 'tickloom-notification-promo-bars' ),
            'tablet' => __( 'Tablet', 'tickloom-notification-promo-bars' ),
            'desktop' => __( 'Desktop', 'tickloom-notification-promo-bars' ),
        );
        ?>
        <fieldset>
            <legend><?php esc_html_e( 'Devices', 'tickloom-notification-promo-bars' ); ?></legend>
            <input type="hidden" name="device_controls" value="1">
            <?php foreach ( $labels as $device => $label ) : ?>
                <label class="tickloom-pb-day"><input name="<?php echo esc_attr( 'device_' . $device ); ?>" type="checkbox" value="1" <?php checked( '1', self::value( 'device_' . $device, in_array( $device, $devices, true ) ? '1' : '' ) ); ?>> <?php echo esc_html( $label ); ?></label>
            <?php endforeach; ?>
            <p class="description"><?php esc_html_e( 'Device types use viewport width. Leaving all boxes unchecked shows the bar on all devices.', 'tickloom-notification-promo-bars' ); ?></p>
        </fieldset>
        <?php
    }

    private static function date_boundary( string $key, string $label, int $saved, DateTimeZone $zone ): void {
        $field = 'start' === $key ? 'starts_at' : 'ends_at';
        $local = $saved ? ( new DateTimeImmutable( '@' . $saved ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i' ) : '';
        $earlier = $saved ? Campaign::local_timestamp( $local, $zone, 'earlier' ) : 0;
        $later = $saved ? Campaign::local_timestamp( $local, $zone, 'later' ) : 0;
        $fold = $earlier === $later ? '' : ( $saved === $earlier ? 'earlier' : 'later' );
        $choices = array(
            '' => __( 'Use the first occurrence by default', 'tickloom-notification-promo-bars' ),
            'earlier' => __( 'First occurrence', 'tickloom-notification-promo-bars' ),
            'later' => __( 'Second occurrence', 'tickloom-notification-promo-bars' ),
        );
        $displayed = self::value( $field, $local );
        if ( '' !== $displayed ) {
            try {
                $first = Campaign::local_timestamp( $displayed, $zone, 'earlier' );
                $second = Campaign::local_timestamp( $displayed, $zone, 'later' );
                if ( $first !== $second ) {
                    $choices['earlier'] .= ' (UTC' . wp_date( 'P', $first, $zone ) . ')';
                    $choices['later'] .= ' (UTC' . wp_date( 'P', $second, $zone ) . ')';
                }
            } catch ( InvalidArgumentException $error ) {
                // Validation already reports invalid or nonexistent local times beside the field.
            }
        }
        self::field( $field, $label, $local, 'datetime-local' );
        self::select(
            $key . '_fold',
            'start' === $key ? __( 'Start if the hour repeats', 'tickloom-notification-promo-bars' ) : __( 'End if the hour repeats', 'tickloom-notification-promo-bars' ),
            $fold,
            $choices
        );
    }

    private static function weekly_preview( array $config, DateTimeZone $zone ): void {
        $windows = Campaign::upcoming_weekly_windows( $config, time() );
        ?>
        <h3><?php esc_html_e( 'Upcoming windows in the saved schedule', 'tickloom-notification-promo-bars' ); ?></h3>
        <?php if ( $windows ) : ?>
            <ul class="ul-disc">
                <?php foreach ( $windows as list( $start, $end ) ) : ?>
                    <li><?php
                        echo esc_html( sprintf(
                            /* translators: 1: local start date and time, 2: local end date and time. */
                            __( '%1$s to %2$s', 'tickloom-notification-promo-bars' ),
                            wp_date( 'Y-m-d H:i P', $start, $zone ),
                            wp_date( 'Y-m-d H:i P', $end, $zone )
                        ) );
                    ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else : ?>
            <p><?php esc_html_e( 'There are no more windows in this schedule.', 'tickloom-notification-promo-bars' ); ?></p>
        <?php endif;
    }

    private static function countdown_fields( string $current ): void {
        $available = Countdown::available();
        $checked = '' !== $current ? '1' : '';
        if ( $available ) {
            $checked = self::value( 'include_countdown', $checked );
        }
        $choices = Countdown::choices();
        if ( $current && ! isset( $choices[ $current ] ) && $available ) {
            $choices[ $current ] = __( 'Previously selected timer is unavailable', 'tickloom-notification-promo-bars' );
        }
        ?>
        <fieldset class="tickloom-pb-countdown-fields" <?php disabled( ! $available ); ?>>
            <legend><?php esc_html_e( 'Tickloom Countdown Timers', 'tickloom-notification-promo-bars' ); ?></legend>
            <label><input type="checkbox" name="include_countdown" value="1" <?php checked( '1', $checked ); ?>> <?php esc_html_e( 'Show a Tickloom countdown on this bar', 'tickloom-notification-promo-bars' ); ?></label>
            <div class="tickloom-pb-fields"><?php self::select( 'countdown_id', __( 'Countdown timer', 'tickloom-notification-promo-bars' ), $current, array( '' => __( 'Select a timer', 'tickloom-notification-promo-bars' ) ) + $choices ); ?></div>
        </fieldset>
        <?php if ( ! $available ) : ?>
            <p class="description"><?php esc_html_e( 'Install and activate Tickloom Countdown Timers to use a countdown on this bar.', 'tickloom-notification-promo-bars' ); ?></p>
        <?php elseif ( ! $choices ) : ?>
            <p class="description"><?php esc_html_e( 'Create an active timer in Tickloom Countdown Timers first.', 'tickloom-notification-promo-bars' ); ?></p>
        <?php endif;
    }

    private static function cross_sell_picker( array $config ): void {
        $products = Woo_Cross_Sell::choices();
        $saved = Woo_Cross_Sell::id( $config['cart_cross_sell_product'] ?? 0 );
        $options = array( '' => __( 'None', 'tickloom-notification-promo-bars' ) );
        $current = $saved ? (string) $saved : '';
        if ( ! $saved && ! empty( $config['cart_cross_sell'] ) ) {
            $current = 'auto';
            $options['auto'] = __( 'Automatic (existing campaign)', 'tickloom-notification-promo-bars' );
        }
        if ( $saved && ! isset( $products[ $saved ] ) ) {
            $options[ $saved ] = sprintf(
                /* translators: %d: Saved WooCommerce product ID. */
                __( 'Previously selected product (#%d) is no longer listed', 'tickloom-notification-promo-bars' ),
                $saved
            );
        }
        self::select( 'cart_cross_sell_product', __( 'Choose one complementary product', 'tickloom-notification-promo-bars' ), $current, $options + $products );
        ?>
        <p class="description"><?php esc_html_e( 'Add cross-sells under Linked Products in WooCommerce. The chosen product appears only when it is a cross-sell for the current cart and is available. The link opens its product page without adding it to the cart.', 'tickloom-notification-promo-bars' ); ?></p>
        <?php if ( ! $products ) : ?>
            <p class="description"><?php esc_html_e( 'No published products are linked as cross-sells yet.', 'tickloom-notification-promo-bars' ); ?></p>
        <?php endif;
    }

    private static function value( string $key, string $default = '' ): string {
        return null === self::$submitted ? $default : ( self::$submitted[ $key ] ?? '' );
    }

    private static function has_field_error( string $key ): bool {
        return self::$save_error instanceof Campaign_Field_Error && self::$save_error->field === $key;
    }

    private static function field_state( string $key, string $description = '' ): void {
        if ( self::has_field_error( $key ) ) {
            echo 'aria-invalid="true" ';
            $description = trim( $description . ' tickloom-pb-error-' . $key );
        }
        if ( '' !== $description ) {
            printf( 'aria-describedby="%s"', esc_attr( $description ) );
        }
    }

    private static function field_error( string $key ): void {
        if ( self::has_field_error( $key ) ) {
            printf( '<p class="tickloom-pb-field-error" id="%s">%s</p>', esc_attr( 'tickloom-pb-error-' . $key ), esc_html( self::$save_error->getMessage() ) );
        }
    }

    private static function field( string $key, string $label, string $value, string $type, int $limit = 0, ?int $maximum = null ): void {
        ?>
        <div><label>
            <span><?php echo esc_html( $label ); ?></span>
            <input name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( self::value( $key, $value ) ); ?>" type="<?php echo esc_attr( $type ); ?>"
                <?php self::field_state( $key ); ?>
                <?php if ( $limit ) : ?>maxlength="<?php echo esc_attr( (string) $limit ); ?>"<?php endif; ?>
                <?php if ( null !== $maximum ) : ?>min="0" max="<?php echo esc_attr( (string) $maximum ); ?>" step="1"<?php endif; ?>>
        </label><?php self::field_error( $key ); ?></div>
        <?php
    }

    private static function select( string $key, string $label, string $current, array $choices ): void {
        ?>
        <div><label><span><?php echo esc_html( $label ); ?></span>
            <select name="<?php echo esc_attr( $key ); ?>" <?php self::field_state( $key ); ?>>
                <?php foreach ( $choices as $value => $name ) : ?>
                    <option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( self::value( $key, $current ), (string) $value ); ?>><?php echo esc_html( $name ); ?></option>
                <?php endforeach; ?>
            </select>
        </label><?php self::field_error( $key ); ?></div>
        <?php
    }
}
