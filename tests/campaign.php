<?php

define( 'ABSPATH', __DIR__ . '/' );
function esc_html__( string $message, string $domain ): string {
    return $message;
}

require __DIR__ . '/../includes/campaign.php';
require_once __DIR__ . '/../includes/forms.php';

use Tickloom\PromoBars\Campaign;
use Tickloom\PromoBars\Campaign_Field_Error;

function check( bool $value, string $description ): void {
    if ( ! $value ) {
        throw new RuntimeException( $description );
    }
}

$zone = new DateTimeZone( 'Europe/Warsaw' );
check( Campaign::valid_name( str_repeat( 'ż', 160 ) ) && ! Campaign::valid_name( str_repeat( 'ż', 161 ) ),
    'Localized names use the same character limit in the shared draft flow and in the editor.' );
check( 0 === Campaign::scroll_after( '' ) && 0 === Campaign::scroll_after( '0' )
    && 600 === Campaign::scroll_after( '600' ) && 99999 === Campaign::scroll_after( '99999' ), 'Scroll settings accept an immediate default and whole-pixel thresholds.' );
foreach ( array( '-1', '1.5', '100000', '1e3' ) as $bad_scroll ) {
    try {
        Campaign::scroll_after( $bad_scroll );
        throw new RuntimeException( 'Invalid scroll depth should be rejected.' );
    } catch ( Campaign_Field_Error $expected ) {
        check( 'scroll_after' === $expected->field, 'Invalid scroll depth is attached to the scroll field.' );
    }
}
check( '↗' === Campaign::close_symbol( '↗' ) && '👩‍💻' === Campaign::close_symbol( '👩‍💻' ), 'Symbols and joined emoji can be used as one close character.' );
check( '0' === Campaign::close_symbol( '0' ) && null === Campaign::close_symbol( 'AB' ) && null === Campaign::close_symbol( "\n" ), 'The close character retains zero and rejects several characters or invisible controls.' );
check( array( 'padding_block' => '0', 'radius' => '48' ) === Campaign::button_style( array( 'padding_block' => '0', 'padding_inline' => '49', 'radius' => '48' ) ),
    'CTA dimensions preserve zero and discard values outside the supported range.' );
$first = Campaign::local_timestamp( '2026-10-25T02:30', $zone, 'earlier' );
$second = Campaign::local_timestamp( '2026-10-25T02:30', $zone, 'later' );
check( 3600 === $second - $first, 'The repeated Warsaw hour has two separate UTC instants.' );
try {
    Campaign::local_timestamp( '2026-03-29T02:30', $zone, 'earlier' );
    throw new RuntimeException( 'A spring time gap must be rejected.' );
} catch ( InvalidArgumentException $expected ) {
    // The wall time has no UTC representation in this zone.
}
$half = new DateTimeZone( 'Australia/Lord_Howe' );
check( 1800 === Campaign::local_timestamp( '2026-04-05T01:45', $half, 'later' ) - Campaign::local_timestamp( '2026-04-05T01:45', $half, 'earlier' ), 'DST folds may last 30 minutes.' );
check( strtotime( '2026-12-01T06:15Z' ) === Campaign::local_timestamp( '2026-12-01T12:00', new DateTimeZone( 'Asia/Kathmandu' ), 'earlier' ), 'Quarter-hour offsets are explicit.' );
check( strtotime( '2026-12-01T11:00Z' ) === Campaign::local_timestamp( '2026-12-01T12:00', new DateTimeZone( '+01:00' ), 'earlier' ), 'A fixed offset has no DST rules.' );

$always = array( 'schedule' => 'always', 'paused' => false, 'priority' => 0 );
$once = array( 'schedule' => 'once', 'paused' => false, 'priority' => 9, 'start' => 120, 'end' => 140 );
check( array( null, 159000 ) === Campaign::resolve( array(), 99000 ), 'An empty decision also expires.' );
list( $winner, $until ) = Campaign::resolve( array( 44 => $always, 41 => $always, 16 => $once ), 119500 );
check( 41 === $winner['id'] && 120000 === $until, 'Ties favor the earlier ID and an upcoming start bounds the result.' );
list( $winner, $until ) = Campaign::resolve( array( 41 => $always, 16 => $once ), 120000 );
check( 16 === $winner['id'] && 140000 === $until, 'The start boundary is inclusive.' );
list( $winner ) = Campaign::resolve( array( 41 => $always, 16 => $once ), 140000 );
check( 41 === $winner['id'], 'The end boundary is exclusive.' );
list( $winner ) = Campaign::resolve( array( 41 => $always, 16 => array_replace( $once, array( 'paused' => true ) ) ), 122000 );
check( 41 === $winner['id'], 'Paused campaigns never win.' );
$audience = $once + array( 'visit_audience' => 'returning', 'referrer_host' => 'example.test' );
check( 16 === Campaign::resolve( array( 41 => $always, 16 => $audience ), 124000, '/', 0, '', false, 'returning', 'mail.example.test' )[0]['id'],
    'A returning browser from a matching subdomain qualifies.' );
check( 41 === Campaign::resolve( array( 41 => $always, 16 => $audience ), 124000, '/', 0, '', false, 'returning', 'notexample.test' )[0]['id']
    && 41 === Campaign::resolve( array( 41 => $always, 16 => $audience ), 124000, '/', 0, '', false, 'new', 'mail.example.test' )[0]['id'],
    'A suffix without a domain boundary or the wrong audience does not qualify.' );
check( 'example.test' === Campaign::referrer_host( 'Example.TEST.' ) && '' === Campaign::referrer_host( 'https://example.test/a' ),
    'Only canonical domains are stored for referrer matching.' );
$night = array( 'schedule' => 'weekly', 'paused' => false, 'priority' => 1, 'start' => 0, 'end' => 0,
    'timezone' => 'Europe/Warsaw', 'weekly' => array( 'days' => array( 5 ), 'from' => '22:00', 'to' => '02:00' ) );
check( 'active' === Campaign::state( $night, strtotime( '2026-12-05T00:30Z' ) ), 'Friday can end on Saturday.' );
check( 'scheduled' === Campaign::state( $night, strtotime( '2026-12-05T01:00Z' ) ), 'The weekly end boundary is exclusive.' );
$spring = array_replace( $night, array( 'weekly' => array( 'days' => array( 7 ), 'from' => '02:30', 'to' => '04:00' ) ) );
check( 'active' === Campaign::state( $spring, strtotime( '2026-03-29T01:00Z' ) ), 'A weekly DST gap advances to the first valid instant.' );
$upcoming = Campaign::upcoming_weekly_windows( $spring, strtotime( '2026-03-28T08:00Z' ) );
check( count( $upcoming ) === 3 && array( strtotime( '2026-03-29T01:00Z' ), strtotime( '2026-03-29T02:00Z' ) ) === $upcoming[0],
    'The panel uses the same DST adjustment and lists up to three windows.' );
$bounded = array_replace( $night, array( 'start' => strtotime( '2026-12-05T00:00Z' ), 'end' => strtotime( '2026-12-05T00:45Z' ) ) );
check( array( array( $bounded['start'], $bounded['end'] ) ) === Campaign::upcoming_weekly_windows( $bounded, strtotime( '2026-10-01T00:00Z' ) ),
    'A future campaign can begin and end inside an overnight window.' );
$targeted = $always + array( 'include_paths' => array( array( 'prefix', '/shop' ) ), 'exclude_paths' => array( array( 'exact', '/shop/private' ) ) );
check( null === Campaign::resolve( array( 1 => $targeted ), 120000, '/shopping' )[0], 'Prefix matching uses path segment boundaries.' );
check( null === Campaign::resolve( array( 1 => $targeted ), 120000, '/shop/private' )[0], 'Exclusion wins over inclusion.' );
check( 1 === Campaign::resolve( array( 1 => $targeted ), 120000, '/shop/item' )[0]['id'], 'A child path satisfies a prefix.' );
$post_scope = $always + array(
    'display_scope' => 'posts',
    'include_paths' => array( array( 'id', 60 ) ),
    'exclude_paths' => array( array( 'id', 30 ), array( 'id', 60 ) ),
);
check( 1 === Campaign::resolve( array( 1 => $post_scope ), 120000, '/', 31, 'post' )[0]['id'], 'A posts scope matches singular posts.' );
check( null === Campaign::resolve( array( 1 => $post_scope ), 120000, '/', 30, 'post' )[0], 'An excluded ID overrides a scope match.' );
check( null === Campaign::resolve( array( 1 => $post_scope ), 120000, '/', 60, 'page' )[0], 'An excluded ID also overrides an included ID.' );
$legacy = $always + array( 'target_posts' => array( 60 ), 'hide_small' => true );
check( 1 === Campaign::resolve( array( 1 => $legacy ), 120000, '/', 60 )[0]['id']
    && null === Campaign::resolve( array( 1 => $legacy ), 120000, '/', 61 )[0]
    && array( 'tablet', 'desktop' ) === Campaign::devices( $legacy ), 'Legacy targeting and mobile visibility still work.' );
check( '/żółć' === Campaign::path( '/%C5%BC%C3%B3%C5%82%C4%87/' ) && null === Campaign::path( '/shop?source=foo' ), 'Paths accept UTF-8 encoding and reject queries.' );
check( array( 'border-radius' => '12px' ) === Campaign::safe_css( array( 'border-radius' => '12px', 'background-image' => 'url(/anything)', 'position' => 'fixed' ) ), 'Style output is limited to supported scoped declarations.' );
$utm = Campaign::utm_input( array( 'utm_source' => 'Google', 'utm_medium' => 'CPC' ), array() );
check( $utm === array( 'utm_source' => 'google', 'utm_medium' => 'cpc' ), 'UTM matching normalizes letter case.' );
check( Campaign::matches_utm( $utm, array( 'utm_source' => 'GOOGLE', 'utm_medium' => 'cpc' ) ) && ! Campaign::matches_utm( $utm, array( 'utm_source' => 'google' ) ), 'Every configured UTM is required.' );
check( ! Campaign::matches_utm( $utm, array( 'utm_source' => array( 'google' ), 'utm_medium' => 'cpc' ) ), 'Array parameters cannot match a UTM.' );
$inline = $always + array( 'position' => 'block', 'utm' => $utm );
check( null === Campaign::resolve( array( 7 => $inline ), 120000, '/', 0, '', false, '', '', $utm )[0], 'No inline promotion without a matching block.' );
check( 7 === Campaign::resolve( array( 7 => $inline ), 120000, '/', 0, '', false, '', '', $utm, array( 'blocks' => array( 7 ) ) )[0]['id'], 'A matching block makes the promotion eligible.' );
echo "PASS explicit time, offset, DST, boundaries, paused state and deterministic ranking\n";
