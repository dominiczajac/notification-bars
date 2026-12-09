<?php

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Countdown {
    public static function available(): bool {
        return class_exists( '\\Email_Countdown_Timer_Frame', false ) && class_exists( '\\Email_Countdown_Timer_Config', false )
            && is_callable( array( '\\Email_Countdown_Timer_Frame', 'url' ) );
    }

    private static function timers(): array {
        if ( ! self::available() ) {
            return array();
        }
        $timers = get_option( 'easy_countdown_timers', array() );
        return is_array( $timers ) ? $timers : array();
    }

    public static function eligible( string $id, $timer ): bool {
        return '' !== $id && strlen( $id ) <= 200 && is_array( $timer ) && true !== ( $timer['archived'] ?? false )
            && ! in_array( $timer['schedule_mode'] ?? '', array( 'evergreen', 'shipping' ), true )
            && \Email_Countdown_Timer_Config::id( $id ) === $id;
    }

    public static function choices(): array {
        $choices = array();
        foreach ( self::timers() as $id => $timer ) {
            $id = (string) $id;
            if ( self::eligible( $id, $timer ) ) {
                $name = $timer['campaign_name'] ?? '';
                $choices[ $id ] = is_string( $name ) && '' !== $name ? $name : $id;
            }
        }
        return $choices;
    }

    public static function url( string $id, bool $snapshot = false ): string {
        return self::embed( $id, $snapshot )['url'] ?? '';
    }

    public static function shared_deadline( string $id ): int {
        return is_callable( array( '\\Email_Countdown_Timer_Campaign', 'deadline' ) )
            ? \Email_Countdown_Timer_Campaign::deadline( $id ) : 0;
    }

    public static function embed( string $id, bool $snapshot = false ): array {
        if ( '' === $id ) {
            return array();
        }
        $timer = self::timers()[ $id ] ?? null;
        if ( ! self::eligible( $id, $timer ) ) {
            return array();
        }
        $frame = '\\Email_Countdown_Timer_Frame';
        $transparent = is_callable( array( $frame, 'transparent_url' ) );
        if ( $snapshot ) {
            $args = array( 'ecd_action' => 'render', 'ecd' => $id, 'mode' => 'static' );
            if ( $transparent ) {
                $args['transparent'] = '1';
            }
            $url = add_query_arg( $args, home_url( '/' ) );
        } else {
            $url = $transparent ? $frame::transparent_url( $id ) : $frame::url( $id );
        }
        $embed = array( 'url' => esc_url_raw( $url, array( 'http', 'https' ) ) );
        // Use the same bounded canvas dimensions as the iframe, before it loads.
        try {
            $config = \Email_Countdown_Timer_Config::normalize( $timer );
            $box = ( new \Email_Countdown_Timer_Renderer() )->measure( $config, \Email_Countdown_Timer_Config::deadline( $config ), time() );
            $embed['size'] = array( 'width' => $box['width'], 'height' => $box['height'] );
        } catch ( \Throwable $error ) {
            // A missing renderer or invalid legacy geometry keeps the fallback frame size.
        }
        return $embed;
    }

    public static function validated_id( array $input, array $previous ): string {
        if ( ! self::available() ) {
            return $previous['countdown_id'] ?? '';
        }
        if ( '1' !== Campaign::text( $input, 'include_countdown' ) ) {
            return '';
        }
        $id = Campaign::text( $input, 'countdown_id' );
        if ( '' !== $id && $id !== ( $previous['countdown_id'] ?? '' ) && '' === self::url( $id ) ) {
            throw new Campaign_Field_Error( 'countdown_id', esc_html__( 'Choose an available Tickloom timer for the bar.', 'tickloom-notification-promo-bars' ) );
        }
        return $id;
    }
}
