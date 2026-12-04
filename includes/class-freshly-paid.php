<?php
/**
 * My_IAPSNJ_Freshly_Paid
 *
 * The "freshly paid" lookup behind the Freshly paid filter of Reports →
 * Generate (My_IAPSNJ_Member_Reports): the contacts whose membership payment
 * was applied in the last N days. It has no screen of its own any more.
 *
 * A "payment" is a membership order the plugin applied to the CRM (the
 * _my_iapsnj_applied order meta, written by My_IAPSNJ_Membership), whatever
 * the method: card, check, cash, Venmo. The moment that counts is applied_at
 * (when the payment was confirmed on the site, not a back-dated deposit date),
 * so a payment entered today counts today. Fully refunded orders are left
 * out. The window starts at midnight (site time) N days ago.
 *
 * Nothing here writes anywhere.
 */

defined( 'ABSPATH' ) || exit;

final class My_IAPSNJ_Freshly_Paid {

    /** Days of the "freshly paid" filter. */
    const DAYS = 14;

    /** Orders older than this are never scanned (a check can wait weeks for its deposit). */
    const SCAN_DAYS  = 400;
    const SCAN_LIMIT = 20000;

    /** @var array<int,int[]> days => contact ids, per request (downloads read the list in chunks) */
    private static array $cache = [];

    /**
     * First day of the window, Y-m-d in the site timezone.
     */
    public static function since_ymd( int $days ): string {
        return wp_date( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
    }

    /**
     * Contacts that paid in the last $days days (from midnight, site time).
     *
     * @return int[]
     */
    public static function paid_contact_ids( int $days = self::DAYS ): array {
        $days = max( 1, $days );
        if ( isset( self::$cache[ $days ] ) ) {
            return self::$cache[ $days ];
        }
        $ids = [];
        if ( My_IAPSNJ_Membership::is_available() ) {
            $midnight = ( new DateTimeImmutable( self::since_ymd( $days ) . ' 00:00:00', wp_timezone() ) )->getTimestamp();
            $ids      = array_map( 'intval', array_keys( self::latest_payments( $midnight ) ) );
        }
        self::$cache[ $days ] = $ids;
        return $ids;
    }

    /**
     * The newest applied payment per member since $since_ts.
     *
     * @return array<int,array{ts:int,order_id:int,member_type:string,payment:string,total_cents:int,currency:string}>
     */
    private static function latest_payments( int $since_ts ): array {
        global $wpdb;
        $p = $wpdb->prefix;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $found = $wpdb->get_results( $wpdb->prepare(
            "SELECT om.order_id, om.meta_value, o.total_amount, o.currency
             FROM {$p}fct_order_meta om
             INNER JOIN {$p}fct_orders o ON o.id = om.order_id
             WHERE om.meta_key = %s
             AND o.payment_status IN ('paid', 'partially_paid', 'partially_refunded')
             AND o.created_at >= %s
             ORDER BY om.order_id DESC
             LIMIT %d",
            My_IAPSNJ_Membership::META_APPLIED,
            gmdate( 'Y-m-d H:i:s', $since_ts - self::SCAN_DAYS * DAY_IN_SECONDS ),
            self::SCAN_LIMIT
        ), ARRAY_A );

        $out = [];
        foreach ( (array) $found as $r ) {
            $applied = json_decode( (string) $r['meta_value'], true );
            if ( ! is_array( $applied ) ) {
                $applied = maybe_unserialize( (string) $r['meta_value'] );
            }
            if ( ! is_array( $applied ) ) {
                continue;
            }
            $subscriber_id = (int) ( $applied['subscriber_id'] ?? 0 );
            $ts            = My_IAPSNJ_Dates::mysql_utc_to_ts( (string) ( $applied['applied_at'] ?? '' ) );
            if ( $subscriber_id <= 0 || $ts < $since_ts ) {
                continue;
            }
            if ( isset( $out[ $subscriber_id ] ) && $out[ $subscriber_id ]['ts'] >= $ts ) {
                continue;
            }
            $out[ $subscriber_id ] = [
                'ts'          => $ts,
                'order_id'    => (int) $r['order_id'],
                'member_type' => (string) ( $applied['member_type'] ?? '' ),
                'payment'     => (string) ( $applied['payment'] ?? '' ),
                'total_cents' => (int) $r['total_amount'],
                'currency'    => (string) $r['currency'],
            ];
        }
        return $out;
    }
}
