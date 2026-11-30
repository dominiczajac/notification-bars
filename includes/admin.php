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

    public static function save(): void {
        self::require_access();
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( esc_html__( 'Use the campaign form to save changes.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 405 ) );
        }
        check_admin_referer( 'tickloom_pb_save' );
        $input = wp_unslash( $_POST );
        try {
            $id = filter_var( Campaign::text( $input, 'campaign_id' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            $revision = filter_var( Campaign::text( $input, 'config_revision' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            $name = sanitize_text_field( Campaign::text( $input, 'campaign_name' ) );
            $status = Campaign::text( $input, 'campaign_status' );
            if ( false === $id || false === $revision || '' === $name || strlen( $name ) > 160 || ! in_array( $status, array( 'draft', 'publish' ), true ) ) {
                throw new InvalidArgumentException( __( 'Enter a campaign name of up to 160 bytes and choose a valid status.', 'tickloom-notification-promo-bars' ) );
            }
            $id = Repository::save( $id, $revision, $name, $status, $input );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
        }
        wp_safe_redirect( self::url( array( 'edit' => $id, 'saved' => '1' ) ) );
        exit;
    }

    public static function render(): void {
        self::require_access();
        $edit = isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) ? filter_var( wp_unslash( $_GET['edit'] ), FILTER_VALIDATE_INT ) : 0;
        $post = $edit ? Repository::get( $edit ) : null;
        if ( $edit && ! $post ) {
            wp_die( esc_html__( 'The campaign is unavailable.', 'tickloom-notification-promo-bars' ), '', array( 'response' => 404 ) );
        }
        ?>
        <div class="wrap tickloom-pb-admin">
            <h1><?php esc_html_e( 'Tickloom Notification & Promo Bars', 'tickloom-notification-promo-bars' ); ?></h1>
            <div class="tickloom-pb-admin-grid">
                <div><?php self::editor( $post ); ?></div>
                <aside><?php self::list_campaigns(); ?></aside>
            </div>
        </div>
        <?php
    }

    private static function list_campaigns(): void {
        $page = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
        $query = new \WP_Query( array( 'post_type' => Repository::TYPE, 'post_status' => array( 'draft', 'publish' ), 'posts_per_page' => 20, 'paged' => $page, 'update_post_term_cache' => false ) );
        $labels = array(
            'draft' => __( 'Draft', 'tickloom-notification-promo-bars' ),
            'active' => __( 'Active', 'tickloom-notification-promo-bars' ),
            'paused' => __( 'Paused', 'tickloom-notification-promo-bars' ),
            'scheduled' => __( 'Scheduled', 'tickloom-notification-promo-bars' ),
            'ended' => __( 'Ended', 'tickloom-notification-promo-bars' ),
        );
        ?>
        <section class="tickloom-pb-admin-card">
            <h2><?php esc_html_e( 'Campaigns', 'tickloom-notification-promo-bars' ); ?></h2>
            <?php if ( $query->posts ) : ?>
                <ul class="tickloom-pb-campaign-list">
                    <?php foreach ( $query->posts as $campaign ) :
                        $config = Repository::config( $campaign->ID );
                        $state = 'publish' === $campaign->post_status && $config ? Campaign::state( $config, time() ) : 'draft';
                        ?>
                        <li>
                            <a href="<?php echo esc_url( self::url( array( 'edit' => $campaign->ID ) ) ); ?>"><?php echo esc_html( $campaign->post_title ); ?></a>
                            <span><?php echo esc_html( $labels[ $state ] ); ?></span>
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
            <?php if ( isset( $_GET['saved'] ) && '1' === $_GET['saved'] ) : ?>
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
            </section>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Appearance and order', 'tickloom-notification-promo-bars' ); ?></h2>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'position', __( 'Position', 'tickloom-notification-promo-bars' ), $config['position'] ?? 'bottom', array( 'bottom' => __( 'Bottom', 'tickloom-notification-promo-bars' ), 'top' => __( 'Top', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <?php self::select( 'preset', __( 'Color preset', 'tickloom-notification-promo-bars' ), $config['preset'] ?? 'midnight', array( 'midnight' => __( 'Midnight', 'tickloom-notification-promo-bars' ), 'mist' => __( 'Mist', 'tickloom-notification-promo-bars' ), 'coral' => __( 'Coral', 'tickloom-notification-promo-bars' ) ) ); ?>
                    <?php self::field( 'priority', __( 'Priority', 'tickloom-notification-promo-bars' ), (string) ( $config['priority'] ?? 0 ), 'number' ); ?>
                </div>
                <p class="description"><?php esc_html_e( 'The highest priority wins. If priorities match, the earliest campaign wins.', 'tickloom-notification-promo-bars' ); ?></p>
                <label><input type="checkbox" name="hide_small" value="1" <?php checked( $config['hide_small'] ?? false ); ?>> <?php esc_html_e( 'Hide below 768 pixels', 'tickloom-notification-promo-bars' ); ?></label>
            </section>
            <section class="tickloom-pb-admin-card">
                <h2><?php esc_html_e( 'Schedule and status', 'tickloom-notification-promo-bars' ); ?></h2>
                <div class="tickloom-pb-fields">
                    <?php self::select( 'schedule', __( 'Schedule', 'tickloom-notification-promo-bars' ), $config['schedule'] ?? 'always', array( 'always' => __( 'Always', 'tickloom-notification-promo-bars' ), 'once' => __( 'One date range', 'tickloom-notification-promo-bars' ) ) ); ?>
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
                <p class="description"><?php esc_html_e( 'Dates apply to a single date range. Choose which occurrence to use if the local clock repeats an hour.', 'tickloom-notification-promo-bars' ); ?></p>
                <label><input type="checkbox" name="paused" value="1" <?php checked( $config['paused'] ?? false ); ?>> <?php esc_html_e( 'Pause this campaign', 'tickloom-notification-promo-bars' ); ?></label>
            </section>
            <?php submit_button( __( 'Save campaign', 'tickloom-notification-promo-bars' ) ); ?>
        </form>
        <?php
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
