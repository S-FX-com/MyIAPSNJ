<?php
/**
 * Standalone checks for date helpers that do not need WordPress.
 * Run: php tests/test-dates.php
 */

define( 'ABSPATH', sys_get_temp_dir() . '/' );

if ( ! function_exists( 'wp_date' ) ) {
    function wp_date( $format, $ts = null ) {
        return gmdate( $format, $ts ?? time() );
    }
}

require dirname( __DIR__ ) . '/includes/class-dates.php';

$fail = 0;
function expect( $got, $want, $label ) {
    global $fail;
    if ( $got !== $want ) {
        fwrite( STDERR, "FAIL {$label}: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n" );
        $fail++;
    }
}

expect( My_IAPSNJ_Dates::normalize_join_date( '1992-02-05' ), '1992-02-05', 'ymd stays' );
expect( My_IAPSNJ_Dates::normalize_join_date( '2/5/1992' ), '1992-02-05', 'M/D/YYYY' );
expect( My_IAPSNJ_Dates::normalize_join_date( '12/28/2024' ), '2024-12-28', 'MM/DD/YYYY' );
expect( My_IAPSNJ_Dates::normalize_join_date( '13/01/2020' ), '', 'invalid month' );
expect( My_IAPSNJ_Dates::normalize_join_date( '' ), '', 'empty' );
expect( My_IAPSNJ_Dates::ymd( '2027-12-31' ), '2027-12-31', 'ymd strict' );

if ( $fail ) {
    fwrite( STDERR, "{$fail} failure(s)\n" );
    exit( 1 );
}
echo "ok\n";
