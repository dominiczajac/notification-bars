<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

function tickloom_pb_uninstall_site(): void {
    if ( '1' !== get_option( 'tickloom_pb_clean_uninstall', '0' ) ) {
        return;
    }

    global $wpdb;
    require_once __DIR__ . '/includes/admin-review-state.php';
    Review_State::clean( 'tickloom-notification-promo-bars' );
    delete_option( 'tickloom_pb_presets' );
    delete_option( 'tickloom_pb_datalayer' );
    $type = 'tickloom_pb';
    register_post_type( $type, array( 'public' => false ) );
    $last = 0;
    do {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the next owned ID batch during opt-in cleanup; cached results would be stale.
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT 100", $type, $last ) );
        foreach ( $ids as $id ) {
            $last = (int) $id;
            wp_delete_post( $last, true );
        }
    } while ( count( $ids ) === 100 );
    unregister_post_type( $type );

    foreach ( wp_roles()->role_objects as $role ) {
        $role->remove_cap( 'manage_tickloom_bars' );
    }
    delete_option( 'tickloom_pb_clean_uninstall' );
}

( static function (): void {
    if ( ! is_multisite() ) {
        tickloom_pb_uninstall_site();
        return;
    }

    for ( $offset = 0; ; $offset += 100 ) {
        $sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ) );
        foreach ( $sites as $site ) {
            switch_to_blog( (int) $site );
            try {
                tickloom_pb_uninstall_site();
            } finally {
                restore_current_blog();
            }
        }
        if ( count( $sites ) < 100 ) {
            break;
        }
    }
} )();
