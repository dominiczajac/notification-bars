<?php
/**
 * Plugin Name: Tickloom Notification & Promo Bars
 * Description: Put offers, alerts and free-shipping goals where visitors will see them. Schedule targeted promo bars and add live countdowns without editing your theme.
 * Version: 0.10.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * License: GPL-3.0-only
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: tickloom-notification-promo-bars
 */

namespace Tickloom\PromoBars;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const VERSION = '0.10.0';
const FILE = __FILE__;
const SLUG = 'tickloom-notification-promo-bars';
const CAPABILITY = 'manage_tickloom_bars';

require_once __DIR__ . '/includes/campaign.php';
require_once __DIR__ . '/includes/countdown.php';
require_once __DIR__ . '/includes/shared-campaign.php';
require_once __DIR__ . '/includes/repository.php';
require_once __DIR__ . '/includes/statistics.php';
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/frontend.php';
require_once __DIR__ . '/includes/woo-shipping.php';
require_once __DIR__ . '/includes/woo-coupon.php';

register_activation_hook( __FILE__, static function ( bool $network_wide ): void {
    if ( $network_wide ) {
        wp_die( esc_html__( 'Activate Tickloom Notification & Promo Bars separately on each site.', 'tickloom-notification-promo-bars' ), '', array( 'back_link' => true ) );
    }
    $role = get_role( 'administrator' );
    if ( $role ) {
        $role->add_cap( CAPABILITY );
    }
} );

add_action( 'init', array( Repository::class, 'register' ) );
if ( is_dir( __DIR__ . '/languages' ) ) {
    add_action( 'init', static function (): void {
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Standalone ZIPs have bundled translations; the directory ZIP uses the standard WordPress language path.
        load_plugin_textdomain( SLUG, false, dirname( plugin_basename( FILE ) ) . '/languages' );
    }, 0 );
}
Frontend::register();
Woo_Shipping::register();
Forms::register();

if ( is_admin() ) {
    require_once __DIR__ . '/includes/admin.php';
    Admin::register();
}
