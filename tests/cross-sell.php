<?php
/** Contract for narrowing the real WooCommerce cart projection. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../includes/woo-cross-sell.php';
require __DIR__ . '/../includes/woo-shipping.php';

use Tickloom\PromoBars\Woo_Cross_Sell;
use Tickloom\PromoBars\Woo_Shipping;

final class WP_REST_Request {
    public function __construct( private array $headers, private string $route ) {}
    public function get_header( $key ) { return $this->headers[ $key ] ?? null; }
    public function get_route() { return $this->route; }
    public function get_method() { return 'GET'; }
}
final class WP_REST_Response {
    public array $headers = array();
    public function __construct( private array $body ) {}
    public function get_status() { return 200; }
    public function get_data() { return $this->body; }
    public function set_data( $body ) { $this->body = $body; }
    public function header( $key, $value ) { $this->headers[ $key ] = $value; }
}
function wp_strip_all_tags( $value, $unused ) { return strip_tags( $value ); }
function esc_url_raw( $value, $unused ) { return $value; }
if ( ! function_exists( 'mb_substr' ) ) {
    function mb_substr( $value, $start, $length, $encoding ) { return substr( $value, $start, $length ); }
}
function check( bool $value, string $reason ): void {
    if ( ! $value ) { throw new RuntimeException( $reason ); }
}

$products = array();
foreach ( range( 100, 124 ) as $id ) {
    $products[] = array( 'id' => $id, 'name' => 'This &amp; That', 'permalink' => "https://shop.example.test/p/$id", 'is_in_stock' => 123 !== $id, 'is_purchasable' => true,
        'description' => 'Not part of the cart projection', 'type' => 'simple', 'prices' => (object) array( 'price' => '100', 'currency_code' => 'USD', 'currency_minor_unit' => 2 ), );
}
$read = static function ( $selection = null, array $markers = array( 'x_tickloom_cart' => '1', 'x_tickloom_cross_sell' => '1' ), string $route = '/wc/store/v1/cart' ) use ( $products ) {
    if ( null !== $selection ) { $markers['x_tickloom_cross_sell_product'] = $selection; }
    return Woo_Shipping::cart_response( new WP_REST_Response( array( 'cross_sells' => $products, 'items_count' => 1 ) ), null, new WP_REST_Request( $markers, $route ) );
};

check( 124 === Woo_Cross_Sell::id( '124' ) && 124 === Woo_Cross_Sell::id( 124 ) && 0 === Woo_Cross_Sell::id( '9007199254740992' ) && 0 === Woo_Cross_Sell::id( '124.0' ), 'Product IDs are bounded canonical integers.' );
$selected = $read( '124' );
$item = $selected->get_data()['cross_sells'];
check( count( $item ) === 1 && 124 === $item[0]['id'] && 'This & That' === $item[0]['name'] && ! isset( $item[0]['description'] ), 'A chosen item after the automatic cap survives without unrelated product data.' );
check( 'private, no-store, max-age=0' === $selected->headers['Cache-Control'], 'The chosen recommendation is not cacheable.' );
check( array() === $read( '99' )->get_data()['cross_sells'] && array() === $read( '123' )->get_data()['cross_sells'], 'Missing or unavailable chosen products do not fall back.' );
check( array() === $read( '' )->get_data()['cross_sells'], 'A malformed selection does not enable automatic recommendations.' );
$legacy = $read()->get_data()['cross_sells'];
check( 20 === count( $legacy ) && ! isset( $legacy[0]['id'] ) && str_ends_with( $legacy[0]['permalink'], '/100' ), 'Existing automatic campaigns keep their prior response and order.' );
check( $products === $read( null, array( 'x_tickloom_cart' => '1' ) )->get_data()['cross_sells']
    && $products === $read( '124', route: '/wc/store/v1/products' )->get_data()['cross_sells'], 'Other cart modes and product routes are untouched.' );
echo "PASS WooCommerce fixed cross-sell selection and legacy cart projection\n";
