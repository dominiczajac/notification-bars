<?php

define( 'ABSPATH', __DIR__ . '/' );
function __( string $message, string $domain ): string {
    return $message;
}

require __DIR__ . '/../includes/campaign.php';

use Tickloom\PromoBars\Campaign;

function check( bool $value, string $description ): void {
    if ( ! $value ) {
        throw new RuntimeException( $description );
    }
}

$zone = new DateTimeZone( 'Europe/Warsaw' );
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
echo "PASS explicit time, offset, DST, boundaries, paused state and deterministic ranking\n";
