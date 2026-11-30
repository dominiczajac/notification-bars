<?php

namespace Tickloom\PromoBars;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Admin {
    public static function register(): void {
        add_action( 'admin_menu', array( self::class, 'menu' ) );
        add_action( 'admin_post_tickloom_pb_save', array( self::class, 'save' ) );
        add_action( 'admin_post_tickloom_pb_manage', array( self::class, 'manage' ) );
        add_action( 'admin_post_tickloom_pb_cleanup_setting', array( self::class, 'cleanup_setting' ) );
        add_action( 'admin_init', array( self::class, 'privacy' ) );
    }

    public static function menu(): void {
        $screen = add_menu_page(
            __( 'Tickloom Notification & Promo Bars', 'tickloom-notification-promo-bars' ),
            __( 'Tickloom Bars', 'tickloom-notification-promo-bars' ),
            CAPABILITY,
            SLUG,
            array( self::class, 'render' ),
            'dashicons-megaphone'
        );
        add_action( 'load-' . $screen, static function (): void {
            wp_enqueue_style( SLUG . '-admin', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
            $editor = wp_enqueue_code_editor( array( 'type' => 'text/css', 'codemirror' => array( 'lint' => false ) ) );
            if ( $editor ) {
                wp_add_inline_script( 'code-editor', 'document.addEventListener("DOMContentLoaded", function () { if (document.getElementById("tickloom-pb-css")) wp.codeEditor.initialize("tickloom-pb-css", ' . wp_json_encode( $editor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '); });' );
            }
        } );
    }

    private static function url( array $args = array() ): string {
        return add_query_arg( array( 'page' => SLUG ) + $args, admin_url( 'admin.php' ) );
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
            wpautop( esc_html__( 'Promo bars are selected using a same-site request. Dismissing a bar stores a key for that campaign in session storage or local storage for the configured time. The plugin does not record impressions or clicks. Browser storage is cleared by the browser or expires according to the configured time.', 'tickloom-notification-promo-bars' ) )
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
        wp_safe_redirect( self::url( $edit ? array( 'edit' => $edit ) : array() ) );
        exit;
    }

    public static function cleanup_setting(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( '', '', array( 'response' => 403 ) );
        }
        self::require_post();
        check_admin_referer( 'tickloom_pb_cleanup_setting' );
        update_option( 'tickloom_pb_clean_uninstall', isset( $_POST['clean_uninstall'] ) && '1' === $_POST['clean_uninstall'] ? '1' : '0', false );
        wp_safe_redirect( self::url() );
        exit;
    }

    public static function save(): void {
        self::require_access();
        self::require_post();
        try {
            $input = self::form_values();
            $id = filter_var( Campaign::text( $input, 'campaign_id' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            $revision = filter_var( Campaign::text( $input, 'config_revision' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            $name = sanitize_text_field( Campaign::text( $input, 'campaign_name' ) );
            $status = Campaign::text( $input, 'campaign_status' );
            if ( false === $id || false === $revision || '' === $name || strlen( $name ) > 160 || ! in_array( $status, array( 'draft', 'publish' ), true ) ) {
                throw new InvalidArgumentException( esc_html__( 'Enter a campaign name of up to 160 bytes and choose a valid status.', 'tickloom-notification-promo-bars' ) );
            }
            if ( '1' === ( $input['preview_campaign'] ?? '' ) ) {
                if ( $id && ! Repository::get( $id ) ) {
                    throw new InvalidArgumentException( esc_html__( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ) );
                }
                self::preview( Campaign::validate( $input, $id ? Repository::config( $id ) : array() ) );
                exit;
            }
            $id = Repository::save( $id, $revision, $name, $status, $input );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
        }
        wp_safe_redirect( self::url( array( 'edit' => $id, 'saved' => '1' ) ) );
        exit;
    }

    private static function form_values(): array {
        check_admin_referer( 'tickloom_pb_save' );
        $fields = array( 'campaign_id', 'config_revision', 'campaign_name', 'campaign_status', 'preview_campaign',
            'message_html', 'cta_label', 'cta_url', 'position', 'preset', 'background', 'foreground', 'priority', 'hide_small', 'paused',
            'schedule', 'starts_at', 'ends_at', 'start_fold', 'end_fold', 'weekly_from', 'weekly_to',
            'target_posts', 'include_paths', 'exclude_paths', 'new_tab', 'dismissal', 'ttl_hours',
            'custom_css', 'include_countdown', 'countdown_id' );
        $input = array();
        foreach ( array_merge( $fields, array_map( static fn( $day ) => 'day_' . $day, range( 1, 7 ) ) ) as $key ) {
            if ( isset( $_POST[ $key ] ) ) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reject arrays and bound raw bytes before processing.
                if ( ! is_string( $_POST[ $key ] ) || strlen( $_POST[ $key ] ) > 8192 ) {
                    throw new InvalidArgumentException( esc_html__( 'A campaign field has an invalid type or is too long.', 'tickloom-notification-promo-bars' ) );
                }
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Campaign validates per type (HTML, URL, color, date or exact enum) before use.
                $input[ $key ] = wp_unslash( $_POST[ $key ] );
            }
        }
        return $input;
    }

    private static function preview( array $config ): void {
        nocache_headers();
        header( 'Content-Type: text/html; charset=UTF-8' );
        header( 'Content-Security-Policy: default-src \'none\'; script-src \'self\'; style-src \'self\' \'unsafe-inline\'; frame-src \'self\'; frame-ancestors \'self\'; base-uri \'none\'' );
        $preview = Frontend::presentation( $config + array( 'id' => 1, 'display_revision' => 1 ) );
        wp_enqueue_style( SLUG . '-preview', plugins_url( 'assets/bar.css', FILE ), array(), VERSION );
        wp_enqueue_script( SLUG . '-preview', plugins_url( 'assets/bar.js', FILE ), array(), VERSION, true );
        ?>
        <!doctype html><html <?php language_attributes(); ?>><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php esc_html_e( 'Unsaved preview', 'tickloom-notification-promo-bars' ); ?></title>
        <?php wp_print_styles( array( SLUG . '-preview' ) ); ?></head>
        <body><div id="tickloom-pb-slot" hidden data-label="<?php esc_attr_e( 'Unsaved preview', 'tickloom-notification-promo-bars' ); ?>"
         data-close="<?php esc_attr_e( 'Dismiss announcement', 'tickloom-notification-promo-bars' ); ?>" data-preview="<?php echo esc_attr( wp_json_encode( $preview ) ); ?>"></div>
         <?php wp_print_scripts( array( SLUG . '-preview' ) ); ?></body></html>
        <?php
    }

    public static function render(): void {
        self::require_access();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation after capability check.
        $edit = isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) ? filter_var( wp_unslash( $_GET['edit'] ), FILTER_VALIDATE_INT ) : 0;
        $post = $edit ? Repository::get( $edit ) : null;
        if ( $edit && ! $post ) {
            wp_die( esc_html__( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 404 ) );
        }
        ?>
        <div class="wrap tickloom-pb-admin">
            <header class="tickloom-pb-header">
                <div><h1><?php esc_html_e( 'Tickloom Notification & Promo Bars', 'tickloom-notification-promo-bars' ); ?></h1>
                    <p><?php esc_html_e( 'Manage scheduled announcements and offers for your website.', 'tickloom-notification-promo-bars' ); ?></p></div>
                <nav aria-label="<?php esc_attr_e( 'Campaign navigation', 'tickloom-notification-promo-bars' ); ?>">
                    <a href="<?php echo esc_url( self::url( array() ) . '#tickloom-pb-campaigns' ); ?>"><?php esc_html_e( 'Campaigns', 'tickloom-notification-promo-bars' ); ?></a>
                    <a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'New campaign', 'tickloom-notification-promo-bars' ); ?></a>
                </nav>
            </header>
            <div class="tickloom-pb-admin-grid">
                <div><?php self::editor( $post ); ?></div>
                <aside><?php self::list_campaigns(); self::cleanup_panel(); ?></aside>
            </div>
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

    private static function list_campaigns(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination after capability check.
        $page = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
        $query = new \WP_Query( array( 'post_type' => Repository::TYPE, 'post_status' => array( 'draft', 'publish', 'trash' ), 'posts_per_page' => 20, 'paged' => $page, 'update_post_term_cache' => false ) );
        $labels = array(
            'draft' => __( 'Draft', 'tickloom-notification-promo-bars' ),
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
                        $state = 'publish' === $campaign->post_status && $config ? Campaign::state( $config, time() ) : ( 'trash' === $campaign->post_status ? 'trash' : 'draft' );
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
                                    <button class="button button-small" name="operation" value="restore"><?php esc_html_e( 'Restore as draft', 'tickloom-notification-promo-bars' ); ?></button>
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
        <form class="tickloom-pb-admin-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'tickloom_pb_save' ); ?>
            <input type="hidden" name="action" value="tickloom_pb_save">
            <input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $id ); ?>">
            <input type="hidden" name="config_revision" value="<?php echo esc_attr( (string) ( $config['config_revision'] ?? 0 ) ); ?>">
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Exact literal controls a read-only notice.
            if ( isset( $_GET['saved'] ) && '1' === $_GET['saved'] ) : ?>
                <div class="notice notice-success inline"><p><?php esc_html_e( 'Campaign saved.', 'tickloom-notification-promo-bars' ); ?></p></div>
            <?php endif; ?>
            <section class="tickloom-pb-admin-card">
                <h2><?php echo esc_html( $post ? __( 'Edit campaign', 'tickloom-notification-promo-bars' ) : __( 'New campaign', 'tickloom-notification-promo-bars' ) ); ?></h2>
                <?php self::field( 'campaign_name', __( 'Campaign name', 'tickloom-notification-promo-bars' ), $post->post_title ?? '', 'text', 160, true ); ?>
                <p class="description"><?php esc_html_e( 'The name appears only in the administration area.', 'tickloom-notification-promo-bars' ); ?></p>
                <p><label for="tickloom_pb_message"><?php esc_html_e( 'Bar message', 'tickloom-notification-promo-bars' ); ?></label></p>
                <?php
                wp_editor(
                    Campaign::message_html( $config['message_html'] ?? '' ),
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
                ?>
                <div class="tickloom-pb-fields">
                    <?php self::field( 'cta_label', __( 'Button label', 'tickloom-notification-promo-bars' ), $config['cta_label'] ?? '', 'text', 120 ); ?>
                    <?php self::field( 'cta_url', __( 'Button URL', 'tickloom-notification-promo-bars' ), $config['cta_url'] ?? '', 'text', 2048 ); ?>
                </div>
                <p class="description"><?php esc_html_e( 'The optional button accepts an HTTP or HTTPS URL, a site-relative path beginning with /, or a fragment.', 'tickloom-notification-promo-bars' ); ?></p>
                <label><input type="checkbox" name="new_tab" value="1" <?php checked( $config['new_tab'] ?? false ); ?>> <?php esc_html_e( 'Open the button link in a new tab', 'tickloom-notification-promo-bars' ); ?></label>
                <?php self::countdown_fields( $config['countdown_id'] ?? '' ); ?>
            </section>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Appearance and order', 'tickloom-notification-promo-bars' ); ?></h2>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'position', __( 'Position', 'tickloom-notification-promo-bars' ), $config['position'] ?? 'bottom', array( 'bottom' => __( 'Bottom', 'tickloom-notification-promo-bars' ), 'top' => __( 'Top', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <?php self::select( 'preset', __( 'Color preset', 'tickloom-notification-promo-bars' ), $config['preset'] ?? 'midnight', array( 'midnight' => __( 'Midnight', 'tickloom-notification-promo-bars' ), 'mist' => __( 'Mist', 'tickloom-notification-promo-bars' ), 'coral' => __( 'Coral', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <?php self::field( 'priority', __( 'Priority', 'tickloom-notification-promo-bars' ), (string) ( $config['priority'] ?? 0 ), 'number' ); ?>
                </div>
                <p class="description"><?php esc_html_e( 'The highest priority wins. If priorities match, the earliest campaign wins.', 'tickloom-notification-promo-bars' ); ?></p>
                <div class="tickloom-pb-fields">
                    <?php self::field( 'background', __( 'Custom background color', 'tickloom-notification-promo-bars' ), $config['background'] ?? '', 'text', 7 ); ?>
                    <?php self::field( 'foreground', __( 'Custom text color', 'tickloom-notification-promo-bars' ), $config['foreground'] ?? '', 'text', 7 ); ?>
                </div>
                <?php if ( ! empty( $config['background'] ) && ! empty( $config['foreground'] ) && Campaign::contrast( $config['background'], $config['foreground'] ) < 4.5 ) : ?>
                    <div class="notice notice-warning inline"><p><?php esc_html_e( 'Text contrast is below 4.5:1. Choose a darker or lighter color for easier reading.', 'tickloom-notification-promo-bars' ); ?></p></div>
                <?php endif; ?>
                <label><input type="checkbox" name="hide_small" value="1" <?php checked( $config['hide_small'] ?? false ); ?>> <?php esc_html_e( 'Hide below 768 pixels', 'tickloom-notification-promo-bars' ); ?></label>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'dismissal', __( 'Remember dismissal', 'tickloom-notification-promo-bars' ), $config['dismissal'] ?? 'session', array( 'session' => __( 'This tab session', 'tickloom-notification-promo-bars' ), 'ttl' => __( 'For a set number of hours', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <?php self::field( 'ttl_hours', __( 'Hours remembered in this browser', 'tickloom-notification-promo-bars' ), (string) ( ( $config['ttl_hours'] ?? 0 ) ?: 24 ), 'number' ); ?>
                </div>
                <h3><?php esc_html_e( 'Custom CSS', 'tickloom-notification-promo-bars' ); ?></h3>
                <label for="tickloom-pb-css"><?php esc_html_e( 'Bar style declarations', 'tickloom-notification-promo-bars' ); ?></label>
                <textarea id="tickloom-pb-css" name="custom_css" rows="5" maxlength="2048" class="large-text code" aria-describedby="tickloom-pb-css-help"><?php
                    echo esc_textarea( Campaign::css_text( $config['custom_css'] ?? array() ) );
                ?></textarea>
                <p id="tickloom-pb-css-help" class="description"><?php esc_html_e( 'Enter declarations for this bar, such as border-radius: 12px; or font-weight: 700;. Use one per line.', 'tickloom-notification-promo-bars' ); ?>
                    <code><?php echo esc_html( implode( ', ', Campaign::css_properties() ) ); ?></code></p>
            </section>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Display rules', 'tickloom-notification-promo-bars' ); ?></h2>
                <?php self::field( 'target_posts', __( 'Public post or page IDs', 'tickloom-notification-promo-bars' ), implode( ', ', $config['target_posts'] ?? array() ), 'text', 2048 ); ?>
                <?php foreach ( array( 'include_paths' => __( 'Include paths', 'tickloom-notification-promo-bars' ), 'exclude_paths' => __( 'Exclude paths', 'tickloom-notification-promo-bars' ) ) as $rule_field => $label ) : ?>
                    <p><label><span><?php echo esc_html( $label ); ?></span><textarea name="<?php echo esc_attr( $rule_field ); ?>" rows="3" class="large-text" maxlength="4096"><?php
                        echo esc_textarea( implode( "\n", array_map( static fn( $rule ) => $rule[0] . ' ' . str_replace( '%', '%25', $rule[1] ), $config[ $rule_field ] ?? array() ) ) );
                    ?></textarea></label></p>
                <?php endforeach; ?>
                <p class="description"><?php esc_html_e( 'Use one rule per line, for example exact /offers or prefix /shop. Exclusions win. With no include rules or IDs, the bar can appear throughout the site.', 'tickloom-notification-promo-bars' ); ?></p>
            </section>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Schedule and status', 'tickloom-notification-promo-bars' ); ?></h2>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'schedule', __( 'Schedule', 'tickloom-notification-promo-bars' ), $config['schedule'] ?? 'always', array( 'always' => __( 'Always', 'tickloom-notification-promo-bars' ), 'once' => __( 'One date range', 'tickloom-notification-promo-bars' ), 'weekly' => __( 'Weekly', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <?php self::select( 'campaign_status', __( 'Campaign status', 'tickloom-notification-promo-bars' ), $post->post_status ?? 'draft', array( 'draft' => __( 'Draft', 'tickloom-notification-promo-bars' ), 'publish' => __( 'Published', 'tickloom-notification-promo-bars' ) ) ); ?>
                </div>
                <p><?php echo esc_html( sprintf( /* translators: %s: the saved time zone. */ __( 'Date range time zone: %s', 'tickloom-notification-promo-bars' ), $zone->getName() ) ); ?></p>
                <div class="tickloom-pb-fields">
                    <?php
                    $folds = array( 'earlier' => __( 'First occurrence', 'tickloom-notification-promo-bars' ), 'later' => __( 'Second occurrence', 'tickloom-notification-promo-bars' ) );
                    foreach ( array( 'start' => __( 'Start', 'tickloom-notification-promo-bars' ), 'end' => __( 'End', 'tickloom-notification-promo-bars' ) ) as $key => $label ) {
                        $saved = $config[ $key ] ?? 0;
                        $local = $saved ? ( new DateTimeImmutable( '@' . $saved ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i' ) : '';
                        $fold = $saved && Campaign::local_timestamp( $local, $zone, 'earlier' ) !== $saved ? 'later' : 'earlier';
                        self::field( 'start' === $key ? 'starts_at' : 'ends_at', $label, $local, 'datetime-local' );
                        self::select(
                            $key . '_fold',
                            'start' === $key ? __( 'Start if the hour repeats', 'tickloom-notification-promo-bars' ) : __( 'End if the hour repeats', 'tickloom-notification-promo-bars' ),
                            $fold,
                            $folds
                        );
                    }
                    ?>
                </div>
                <p class="description"><?php esc_html_e( 'Dates are required for a single date range and optional for a weekly schedule. Choose which occurrence to use if the local clock repeats an hour.', 'tickloom-notification-promo-bars' ); ?></p>
                <fieldset>
                    <legend><?php esc_html_e( 'Weekdays for a weekly schedule', 'tickloom-notification-promo-bars' ); ?></legend>
                    <?php
                    $days = array( __( 'Monday', 'tickloom-notification-promo-bars' ), __( 'Tuesday', 'tickloom-notification-promo-bars' ), __( 'Wednesday', 'tickloom-notification-promo-bars' ), __( 'Thursday', 'tickloom-notification-promo-bars' ), __( 'Friday', 'tickloom-notification-promo-bars' ), __( 'Saturday', 'tickloom-notification-promo-bars' ), __( 'Sunday', 'tickloom-notification-promo-bars' ) );
                    foreach ( $days as $index => $day ) :
                        $number = $index + 1;
                        ?>
                        <label class="tickloom-pb-day"><input type="checkbox" name="<?php echo esc_attr( 'day_' . $number ); ?>" value="1" <?php checked( in_array( $number, $config['weekly']['days'] ?? array(), true ) ); ?>> <?php echo esc_html( $day ); ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="tickloom-pb-fields">
                    <?php self::field( 'weekly_from', __( 'Weekly start', 'tickloom-notification-promo-bars' ), $config['weekly']['from'] ?? '', 'time' ); ?>
                    <?php self::field( 'weekly_to', __( 'Weekly end', 'tickloom-notification-promo-bars' ), $config['weekly']['to'] ?? '', 'time' ); ?>
                </div>
                <p class="description"><?php esc_html_e( 'An end time earlier than the start ends on the following day. Fixed UTC offsets do not follow daylight saving time.', 'tickloom-notification-promo-bars' ); ?></p>
                <label><input type="checkbox" name="paused" value="1" <?php checked( $config['paused'] ?? false ); ?>> <?php esc_html_e( 'Pause this campaign', 'tickloom-notification-promo-bars' ); ?></label>
            </section>
            <?php submit_button( __( 'Save campaign', 'tickloom-notification-promo-bars' ) ); ?>
            <section class="tickloom-pb-admin-card tickloom-pb-preview">
                <h2><?php esc_html_e( 'Unsaved preview', 'tickloom-notification-promo-bars' ); ?></h2>
                <p><button class="button" type="submit" name="preview_campaign" value="1" formtarget="tickloom_pb_preview"><?php esc_html_e( 'Refresh preview', 'tickloom-notification-promo-bars' ); ?></button></p>
                <?php foreach ( array( 320, 768, 1280 ) as $width ) : ?>
                    <label><input type="radio" class="<?php echo esc_attr( 'tickloom-pb-preview-' . $width ); ?>" name="tickloom_pb_preview_width" value="<?php echo esc_attr( (string) $width ); ?>" <?php checked( 320, $width ); ?>> <?php echo esc_html( $width . ' px' ); ?></label>
                <?php endforeach; ?>
                <iframe name="tickloom_pb_preview" sandbox="allow-scripts" title="<?php esc_attr_e( 'Unsaved preview', 'tickloom-notification-promo-bars' ); ?>"></iframe>
            </section>
        </form>
        <?php
    }

    private static function countdown_fields( string $current ): void {
        $available = Countdown::available();
        $choices = Countdown::choices();
        if ( $current && ! isset( $choices[ $current ] ) && $available ) {
            $choices[ $current ] = __( 'Previously selected timer is unavailable', 'tickloom-notification-promo-bars' );
        }
        ?>
        <fieldset class="tickloom-pb-countdown-fields" <?php disabled( ! $available ); ?>>
            <legend><?php esc_html_e( 'Tickloom Countdown Timers', 'tickloom-notification-promo-bars' ); ?></legend>
            <label><input type="checkbox" name="include_countdown" value="1" <?php checked( '' !== $current ); ?>> <?php esc_html_e( 'Show a Tickloom countdown on this bar', 'tickloom-notification-promo-bars' ); ?></label>
            <div class="tickloom-pb-fields"><?php self::select( 'countdown_id', __( 'Countdown timer', 'tickloom-notification-promo-bars' ), $current, array( '' => __( 'Select a timer', 'tickloom-notification-promo-bars' ) ) + $choices ); ?></div>
        </fieldset>
        <?php if ( ! $available ) : ?>
            <p class="description"><?php esc_html_e( 'Install and activate Tickloom Countdown Timers to use a countdown on this bar.', 'tickloom-notification-promo-bars' ); ?></p>
        <?php elseif ( ! $choices ) : ?>
            <p class="description"><?php esc_html_e( 'Create an active timer in Tickloom Countdown Timers first.', 'tickloom-notification-promo-bars' ); ?></p>
        <?php endif;
    }

    private static function field( string $key, string $label, string $value, string $type, int $limit = 0, bool $required = false ): void {
        ?>
        <label>
            <span><?php echo esc_html( $label ); ?></span>
            <input name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>" type="<?php echo esc_attr( $type ); ?>" <?php if ( $limit ) : ?>maxlength="<?php echo esc_attr( (string) $limit ); ?>"<?php endif; ?> <?php if ( $required ) : ?>required<?php endif; ?>>
        </label>
        <?php
    }

    private static function select( string $key, string $label, string $current, array $choices ): void {
        ?>
        <label><span><?php echo esc_html( $label ); ?></span>
            <select name="<?php echo esc_attr( $key ); ?>">
                <?php foreach ( $choices as $value => $name ) : ?>
                    <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $name ); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php
    }
}
