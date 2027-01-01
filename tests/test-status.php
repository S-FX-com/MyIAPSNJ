<?php
/**
 * Status derivation and expiry state, without WordPress or FluentCRM.
 * Run: php tests/test-status.php
 */

define( 'ABSPATH', sys_get_temp_dir() . '/' );

if ( ! function_exists( 'wp_date' ) ) {
    function wp_date( $format, $ts = null ) {
        return gmdate( $format, $ts ?? time() );
    }
}

class My_IAPSNJ_Plugin {
    public static function settings(): array {
        return [ 'expiry_grace_days' => 0 ];
    }
}

require dirname( __DIR__ ) . '/includes/class-dates.php';
require dirname( __DIR__ ) . '/includes/class-schema.php';
require dirname( __DIR__ ) . '/includes/class-crm-fields.php';
require dirname( __DIR__ ) . '/includes/class-membership.php';

$fail = 0;
function expect( $got, $want, $label ) {
    global $fail;
    if ( $got !== $want ) {
        fwrite( STDERR, "FAIL {$label}: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n" );
        $fail++;
    }
}

$today = My_IAPSNJ_Dates::today();
$past  = '2020-12-31';

// Mapping: Deceased > Lifetime > good standing > Inactive. Member-Active does not override a lapsed paid_through.
expect(
    My_IAPSNJ_Crm_Fields::derive_status(
        [ 'member_status' => 'Deceased', 'member_type' => 'Regular', 'paid_through' => $today ],
        [ 'member-active' ]
    ),
    'Deceased',
    'deceased status wins'
);
expect(
    My_IAPSNJ_Crm_Fields::derive_status(
        [ 'member_type' => 'Regular', 'paid_through' => $past ],
        [ 'lifetime-member', 'member-active' ]
    ),
    'Lifetime',
    'legacy lifetime tag wins over lapsed type'
);
expect(
    My_IAPSNJ_Crm_Fields::derive_status(
        [ 'member_type' => 'Regular', 'paid_through' => $today ],
        []
    ),
    'Active',
    'paid through today is active'
);
expect(
    My_IAPSNJ_Crm_Fields::derive_status(
        [ 'member_type' => 'Honorary', 'paid_through' => '' ],
        []
    ),
    'Active',
    'honorary is active'
);
expect(
    My_IAPSNJ_Crm_Fields::derive_status(
        [ 'member_type' => 'Regular', 'paid_through' => $past, 'member_status' => 'Active' ],
        [ 'member-active' ]
    ),
    'Inactive',
    'lapsed member stays inactive even with Member-Active'
);
expect(
    My_IAPSNJ_Crm_Fields::derive_status(
        [ 'member_type' => '', 'member_status' => 'Active' ],
        []
    ),
    '',
    'refunded non-member has no derived status'
);

// Expiry state must agree with Lifetime tags so the daily job is idempotent.
expect(
    My_IAPSNJ_Membership::state_of(
        [ 'member_type' => 'Regular', 'paid_through' => $past ],
        [ 'lifetime' ]
    ),
    'active',
    'lifetime tag keeps expiry state active'
);
expect(
    My_IAPSNJ_Membership::state_of(
        [ 'member_type' => 'Regular', 'paid_through' => $past ],
        [ 'lifetime-member' ]
    ),
    'active',
    'lifetime-member tag keeps expiry state active'
);
expect(
    My_IAPSNJ_Membership::state_of(
        [ 'member_type' => 'Regular', 'paid_through' => $past ],
        [ 'member-active' ]
    ),
    'expired',
    'lapsed regular without lifetime tag expires'
);

if ( $fail ) {
    fwrite( STDERR, "{$fail} failure(s)\n" );
    exit( 1 );
}
echo "ok\n";
