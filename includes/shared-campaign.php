<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Optional capability-checked companion API for the Countdown editor. */
final class Shared_Campaign {
    public static function can_create(): bool {
        return current_user_can( CAPABILITY ) && current_user_can( 'manage_options' );
    }

    public static function draft( string $timer, string $name, int $popup = 0 ): int {
        $name = sanitize_text_field( $name );
        if ( ! self::can_create() || Countdown::shared_deadline( $timer ) <= time() || '' === $name || strlen( $name ) > 160 ) {
            throw new \InvalidArgumentException();
        }
        return Repository::save( 0, 0, $name, 'draft', array(
            'include_countdown' => '1',
            'countdown_id' => $timer,
            'paused' => '1',
            'shared_timer' => '1',
            'shared_popup_id' => (string) $popup,
        ) );
    }

    public static function popup_url( int $popup, string $timer ): string {
        return $popup > 0 && is_callable( array( '\\Tickloom\\Popups\\Shared_Campaign', 'offer_url' ) )
            ? \Tickloom\Popups\Shared_Campaign::offer_url( $popup, $timer ) : '';
    }

    public static function edit_url( int $id ): string {
        return self::can_create() && Repository::get( $id ) ? add_query_arg( array( 'page' => SLUG, 'edit' => $id ), admin_url( 'admin.php' ) ) : '';
    }
}
