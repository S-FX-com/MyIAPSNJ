<?php
/**
 * My_IAPSNJ_Payments
 *
 * The Payments screen's data (Membership → Payments):
 *
 *  - the ways a payment can be entered by hand (check, cash in person,
 *    Venmo) and how each one reads on an order and in the emails;
 *  - manual(): the log of payments entered by hand (check, cash, Venmo),
 *    including checks marked paid from Open Invoices;
 *  - stripe(): every payment taken by Stripe through FluentCart's own
 *    checkout, newest first, read straight from FluentCart's tables.
 *
 * Reading only: nothing here writes to FluentCart, FluentCRM or WordPress.
 * Entering a payment is My_IAPSNJ_Checks::record_payment(); marking an open
 * check invoice paid is My_IAPSNJ_Checks::mark_paid().
 */

defined( 'ABSPATH' ) || exit;

final class My_IAPSNJ_Payments {

    const METHOD_CHECK = 'check';
    const METHOD_CASH  = 'cash';
    const METHOD_VENMO = 'venmo';

    const PER_PAGE = 50;

    /**
     * Manual payment methods, in the order the form lists them.
     *
     * label           how the method reads on the order, the staff email and in lists
     * reference_label the form's label for the reference field
     * date_label      the form's label for the date the payment counts from
     *
     * @return array<string,array{label:string,reference_label:string,date_label:string}>
     */
    public static function methods(): array {
        return [
            self::METHOD_CHECK => [
                'label'           => __( 'Check', 'my-iapsnj' ),
                'reference_label' => __( 'Check number', 'my-iapsnj' ),
                'date_label'      => __( 'Deposit date', 'my-iapsnj' ),
            ],
            self::METHOD_CASH  => [
                'label'           => __( 'Cash (in person)', 'my-iapsnj' ),
                'reference_label' => __( 'Receipt number', 'my-iapsnj' ),
                'date_label'      => __( 'Date received', 'my-iapsnj' ),
            ],
            self::METHOD_VENMO => [
                'label'           => __( 'Venmo', 'my-iapsnj' ),
                'reference_label' => __( 'Venmo transaction ID', 'my-iapsnj' ),
                'date_label'      => __( 'Date received', 'my-iapsnj' ),
            ],
        ];
    }

    /**
     * A method slug the plugin knows; check (the only offline method before
     * 4.39) for anything else, including an order that predates the meta.
     */
    public static function normalize_method( string $method ): string {
        $method = sanitize_key( $method );
        return isset( self::methods()[ $method ] ) ? $method : self::METHOD_CHECK;
    }

    /**
     * Label of an order's payment method: a manual method, 'card', or any
     * other FluentCart gateway slug.
     */
    public static function label( string $method ): string {
        $methods = self::methods();
        if ( isset( $methods[ $method ] ) ) {
            return $methods[ $method ]['label'];
        }
        if ( $method === 'card' || $method === 'stripe' ) {
            return __( 'Card', 'my-iapsnj' );
        }
        if ( $method === 'paypal' ) {
            return __( 'PayPal', 'my-iapsnj' );
        }
        return $method !== '' ? ucwords( str_replace( '_', ' ', $method ) ) : '';
    }

    // -----------------------------------------------------------------------
    // Manual payment log
    // -----------------------------------------------------------------------

    /**
     * One page of the payments that did not go through a card: every paid
     * order of FluentCart's offline method (a check marked paid from Open
     * Invoices, or a payment entered under Record Payment), newest payment
     * date first. The payment date is the date the term counts from (a
     * check's deposit date, the day cash / Venmo was received), else the
     * order date for an order that predates it.
     *
     * $args: method (check | cash | venmo | ''), from / to (Y-m-d, inclusive),
     * s (name, email, check number or reference), paged, per_page.
     *
     * @return array{rows:array<int,array>,total:int,pages:int,paged:int,sum_cents:int,currency:string}
     */
    public static function manual( array $args = [] ): array {
        $out = [ 'rows' => [], 'total' => 0, 'pages' => 1, 'paged' => 1, 'sum_cents' => 0, 'currency' => '' ];
        if ( ! My_IAPSNJ_Membership::is_available() ) {
            return $out;
        }
        global $wpdb;
        $p        = $wpdb->prefix;
        $per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? self::PER_PAGE ) ) );
        $from     = My_IAPSNJ_Dates::ymd( $args['from'] ?? '' );
        $to       = My_IAPSNJ_Dates::ymd( $args['to'] ?? '' );
        $search   = trim( (string) ( $args['s'] ?? '' ) );
        $method   = isset( self::methods()[ (string) ( $args['method'] ?? '' ) ] ) ? (string) $args['method'] : '';
        $meta     = "{$p}fct_order_meta";
        $when     = "COALESCE(NULLIF(d.meta_value, ''), DATE(o.created_at))";

        $where  = [ 'o.payment_method = %s', "o.payment_status IN ('paid', 'partially_refunded', 'refunded')" ];
        $params = [ My_IAPSNJ_Membership::META_DEPOSIT_DATE, My_IAPSNJ_Membership::OFFLINE_METHOD ];
        if ( $from !== '' ) {
            $where[]  = "{$when} >= %s";
            $params[] = $from;
        }
        if ( $to !== '' ) {
            $where[]  = "{$when} <= %s";
            $params[] = $to;
        }
        if ( $method === self::METHOD_CHECK ) {
            // A check is the default: orders from before the method was recorded have no meta.
            $where[]  = "NOT EXISTS (SELECT 1 FROM {$meta} mm WHERE mm.order_id = o.id AND mm.meta_key = %s AND mm.meta_value IN (%s, %s, %s, %s))";
            array_push( $params, My_IAPSNJ_Membership::META_PAY_METHOD, self::METHOD_CASH, self::METHOD_VENMO, '"' . self::METHOD_CASH . '"', '"' . self::METHOD_VENMO . '"' );
        } elseif ( $method !== '' ) {
            $where[]  = "EXISTS (SELECT 1 FROM {$meta} mm WHERE mm.order_id = o.id AND mm.meta_key = %s AND mm.meta_value IN (%s, %s))";
            array_push( $params, My_IAPSNJ_Membership::META_PAY_METHOD, $method, '"' . $method . '"' );
        }
        if ( $search !== '' ) {
            $like    = '%' . $wpdb->esc_like( $search ) . '%';
            $where[] = "( c.email LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR CONCAT( c.first_name, ' ', c.last_name ) LIKE %s
                OR EXISTS (SELECT 1 FROM {$meta} mr WHERE mr.order_id = o.id AND mr.meta_key IN (%s, %s) AND mr.meta_value LIKE %s) )";
            array_push( $params, $like, $like, $like, $like, My_IAPSNJ_Membership::META_CHECK_NUMBER, My_IAPSNJ_Membership::META_PAY_REF, $like );
        }
        $from_sql = "{$p}fct_orders o
             LEFT JOIN {$p}fct_customers c ON c.id = o.customer_id
             LEFT JOIN {$meta} d ON d.order_id = o.id AND d.meta_key = %s
             WHERE " . implode( ' AND ', $where );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- identifiers are the plugin's own, values are prepared
        $totals = $wpdb->get_row(
            $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(o.total_amount), 0) AS sum_cents, MAX(o.currency) AS currency FROM {$from_sql}", $params ),
            ARRAY_A
        );
        $out['total']     = (int) ( $totals['n'] ?? 0 );
        $out['sum_cents'] = (int) ( $totals['sum_cents'] ?? 0 );
        $out['currency']  = (string) ( $totals['currency'] ?? '' );
        $out['pages']     = max( 1, (int) ceil( $out['total'] / $per_page ) );
        $out['paged']     = min( max( 1, (int) ( $args['paged'] ?? 1 ) ), $out['pages'] );
        if ( $out['total'] === 0 ) {
            return $out;
        }

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT o.id, o.total_amount, o.currency, o.payment_status, o.note, o.created_at,
                    c.first_name, c.last_name, c.email, d.meta_value AS paid_on
             FROM {$from_sql}
             ORDER BY {$when} DESC, o.id DESC
             LIMIT %d OFFSET %d",
            array_merge( $params, [ $per_page, ( $out['paged'] - 1 ) * $per_page ] )
        ), ARRAY_A );
        // phpcs:enable

        $rows      = (array) $rows;
        $order_ids = array_values( array_unique( array_map( 'intval', array_column( $rows, 'id' ) ) ) );
        $items     = self::order_items( $order_ids );
        $metas     = self::order_meta( $order_ids, [
            My_IAPSNJ_Membership::META_PAY_METHOD,
            My_IAPSNJ_Membership::META_CHECK_NUMBER,
            My_IAPSNJ_Membership::META_PAY_REF,
            My_IAPSNJ_Membership::META_SOURCE,
            My_IAPSNJ_Membership::META_APPLIED,
            My_IAPSNJ_Membership::META_SKIPPED,
            My_IAPSNJ_Membership::META_REFUNDED,
        ] );
        $statuses = self::membership_statuses( $order_ids, $metas );
        foreach ( $rows as $r ) {
            $oid    = (int) $r['id'];
            $m      = $metas[ $oid ] ?? [];
            $paid   = My_IAPSNJ_Dates::ymd( (string) $r['paid_on'] );
            $source = (string) ( $m[ My_IAPSNJ_Membership::META_SOURCE ] ?? '' );
            $out['rows'][] = [
                'order_id'  => $oid,
                'order_url' => My_IAPSNJ_Members::order_url( $oid ),
                'day'       => $paid !== '' ? $paid : My_IAPSNJ_Dates::mysql_utc_display( (string) $r['created_at'], 'Y-m-d' ),
                'cents'     => (int) $r['total_amount'],
                'currency'  => (string) $r['currency'],
                'payment_status' => (string) $r['payment_status'],
                'paid_on'   => $paid !== '' ? My_IAPSNJ_Dates::ymd_display( $paid ) : My_IAPSNJ_Dates::mysql_utc_display( (string) $r['created_at'] ),
                'method'    => self::label( self::normalize_method( (string) ( $m[ My_IAPSNJ_Membership::META_PAY_METHOD ] ?? '' ) ) ),
                'reference' => (string) ( ( $m[ My_IAPSNJ_Membership::META_CHECK_NUMBER ] ?? '' ) ?: ( $m[ My_IAPSNJ_Membership::META_PAY_REF ] ?? '' ) ),
                'name'      => trim( (string) $r['first_name'] . ' ' . (string) $r['last_name'] ),
                'email'     => (string) $r['email'],
                'items'     => $items[ $oid ] ?? [],
                'amount'    => My_IAPSNJ_Membership::format_money( (int) $r['total_amount'], (string) $r['currency'] ),
                'status'    => self::status_label( (string) $r['payment_status'] ),
                'refunded'  => in_array( (string) $r['payment_status'], [ 'refunded', 'partially_refunded' ], true ),
                'entered'   => My_IAPSNJ_Membership::is_manual_source( $source ),
                'note'      => (string) $r['note'],
                'membership' => $statuses[ $oid ],
            ];
        }
        return $out;
    }

    /**
     * What a paid order did to the member, read from the order meta the
     * membership update leaves behind (see My_IAPSNJ_Membership::apply_paid_order),
     * and checked against the contact's tags as they are now.
     *
     * state: 'applied' (member type / paid_through set, tags on the contact),
     * 'reverted' (applied, then fully refunded), 'skipped' (not a membership
     * product: nothing wrong) or 'warn' (paid, but the CRM was not updated,
     * nothing is on record, or a tag the payment added is not on the contact).
     *
     * action: what the Retry button of the row does: 'retry' (run the whole
     * update again), 'retag' (re-attach the missing tags) or '' (no button).
     *
     * @param array<string,string> $m    order meta by key (see order_meta())
     * @param string[]|null        $live Which of the payment's tags the contact has now;
     *                                   null = not looked up (the tags the update recorded as missing are used)
     * @return array{state:string,text:string,detail:string,action:string}
     */
    public static function membership_status( array $m, ?array $live = null ): array {
        $applied = self::applied_meta( $m );
        if ( is_array( $applied ) ) {
            $type = (string) ( $applied['member_type'] ?? '' );
            $pt   = My_IAPSNJ_Dates::ymd( (string) ( $applied['paid_through'] ?? '' ) );
            $text = $type . ( $pt !== ''
                ? ' · ' . sprintf( /* translators: %s: date */ __( 'through %s', 'my-iapsnj' ), My_IAPSNJ_Dates::ymd_display( $pt ) )
                : ' · ' . __( 'no expiry', 'my-iapsnj' ) );
            if ( ! empty( $m[ My_IAPSNJ_Membership::META_REFUNDED ] ) ) {
                return [ 'state' => 'reverted', 'text' => __( 'Reverted by a full refund', 'my-iapsnj' ), 'detail' => $text, 'action' => '' ];
            }
            $expected = My_IAPSNJ_Schema::payment_tag_slugs( (array) ( $applied['years'] ?? [] ), $type );
            $missing  = $live !== null
                ? array_values( array_diff( $expected, $live ) )
                : array_values( array_map( 'strval', (array) ( $applied['tags_missing'] ?? [] ) ) );
            if ( $missing ) {
                return [
                    'state'  => 'warn',
                    'text'   => __( 'Tag missing', 'my-iapsnj' ),
                    'detail' => sprintf( /* translators: %s: tag names */ __( 'Not on the contact: %s', 'my-iapsnj' ), implode( ', ', array_map( [ 'My_IAPSNJ_Schema', 'tag_title' ], $missing ) ) ),
                    'action' => 'retag',
                ];
            }
            $titles = array_map( [ 'My_IAPSNJ_Schema', 'tag_title' ], array_map( 'strval', (array) ( $applied['tags_added'] ?? [] ) ) );
            $detail = $titles
                ? sprintf( /* translators: %s: tag names */ __( 'Tags added: %s', 'my-iapsnj' ), implode( ', ', $titles ) )
                : __( 'No new tags (already on the contact)', 'my-iapsnj' );
            return [ 'state' => 'applied', 'text' => $text, 'detail' => $detail, 'action' => '' ];
        }
        $reason = My_IAPSNJ_Membership::not_applied_reason( (string) ( $m[ My_IAPSNJ_Membership::META_SKIPPED ] ?? '' ) );
        if ( $reason['expected'] ) {
            return [ 'state' => 'skipped', 'text' => $reason['text'], 'detail' => '', 'action' => '' ];
        }
        return [
            'state'  => 'warn',
            'text'   => __( 'Not applied', 'my-iapsnj' ),
            'detail' => ucfirst( $reason['text'] ),
            'action' => 'retry',
        ];
    }

    /**
     * The order's META_APPLIED as an array (it is stored as JSON), or null.
     *
     * @param array<string,string> $m
     */
    private static function applied_meta( array $m ): ?array {
        $raw     = (string) ( $m[ My_IAPSNJ_Membership::META_APPLIED ] ?? '' );
        $applied = $raw !== '' ? json_decode( $raw, true ) : null;
        if ( $raw !== '' && ! is_array( $applied ) ) {
            $applied = maybe_unserialize( $raw );
        }
        return is_array( $applied ) ? $applied : null;
    }

    /**
     * membership_status() of many orders, with the contacts' tags read in
     * one query for the whole list.
     *
     * @param int[]                            $order_ids
     * @param array<int,array<string,string>>  $metas     order_meta() of these orders
     * @return array<int,array{state:string,text:string,detail:string,action:string}>
     */
    private static function membership_statuses( array $order_ids, array $metas ): array {
        $wanted = []; // order id => [ contact id, tags the payment should have put on it ]
        foreach ( $order_ids as $oid ) {
            $m       = $metas[ $oid ] ?? [];
            $applied = self::applied_meta( $m );
            if ( ! $applied || ! empty( $m[ My_IAPSNJ_Membership::META_REFUNDED ] ) ) {
                continue;
            }
            $sid   = (int) ( $applied['subscriber_id'] ?? 0 );
            $slugs = My_IAPSNJ_Schema::payment_tag_slugs( (array) ( $applied['years'] ?? [] ), (string) ( $applied['member_type'] ?? '' ) );
            if ( $sid > 0 && $slugs ) {
                $wanted[ (int) $oid ] = [ $sid, $slugs ];
            }
        }
        $live = self::contact_tags( $wanted );
        $out  = [];
        foreach ( $order_ids as $oid ) {
            $oid         = (int) $oid;
            $out[ $oid ] = self::membership_status( $metas[ $oid ] ?? [], $live[ $oid ] ?? null );
        }
        return $out;
    }

    /**
     * Which of the wanted tags each order's contact has right now.
     *
     * @param array<int,array{0:int,1:string[]}> $wanted order id => [ contact id, tag slugs ]
     * @return array<int,string[]> order id => the slugs the contact has; an order is left out
     *                             when the lookup failed (the caller then relies on what the update recorded)
     */
    private static function contact_tags( array $wanted ): array {
        if ( ! $wanted ) {
            return [];
        }
        try {
            global $wpdb;
            $subscriber_ids = array_values( array_unique( array_column( $wanted, 0 ) ) );
            $slugs          = array_values( array_unique( array_merge( ...array_column( $wanted, 1 ) ) ) );

            $tag_slug = []; // tag id => slug; a tag that does not exist is simply on nobody
            foreach ( \FluentCrm\App\Models\Tag::whereIn( 'slug', $slugs )->get() as $tag ) {
                $tag_slug[ (int) $tag->id ] = (string) $tag->slug;
            }
            $have = []; // contact id => [ slug => true ]
            if ( $tag_slug ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT subscriber_id, object_id FROM {$wpdb->prefix}fc_subscriber_pivot
                     WHERE object_type = %s
                     AND subscriber_id IN (" . implode( ', ', array_fill( 0, count( $subscriber_ids ), '%d' ) ) . ')
                     AND object_id IN (' . implode( ', ', array_fill( 0, count( $tag_slug ), '%d' ) ) . ')',
                    array_merge( [ 'FluentCrm\App\Models\Tag' ], $subscriber_ids, array_keys( $tag_slug ) )
                ), ARRAY_A );
                foreach ( (array) $rows as $r ) {
                    $slug = $tag_slug[ (int) $r['object_id'] ] ?? '';
                    if ( $slug !== '' ) {
                        $have[ (int) $r['subscriber_id'] ][ $slug ] = true;
                    }
                }
            }
            $out = [];
            foreach ( $wanted as $oid => [ $sid, $order_slugs ] ) {
                $out[ $oid ] = array_values( array_filter( $order_slugs, static function ( $slug ) use ( $have, $sid ) {
                    return isset( $have[ $sid ][ $slug ] );
                } ) );
            }
            return $out;
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: could not read contact tags for the payment list: ' . $e->getMessage() );
            return [];
        }
    }

    /**
     * Order meta of many orders in one query (first row per order and key).
     * Plain strings are stored as they are; a JSON-quoted one is unquoted.
     *
     * @param int[]    $order_ids
     * @param string[] $keys
     * @return array<int,array<string,string>>
     */
    private static function order_meta( array $order_ids, array $keys ): array {
        if ( ! $order_ids || ! $keys ) {
            return [];
        }
        global $wpdb;
        $p = $wpdb->prefix;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT order_id, meta_key, meta_value FROM {$p}fct_order_meta
             WHERE meta_key IN (" . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')
             AND order_id IN (' . implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) ) . ') ORDER BY id ASC',
            array_merge( $keys, $order_ids )
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $oid = (int) $r['order_id'];
            $key = (string) $r['meta_key'];
            if ( isset( $out[ $oid ][ $key ] ) ) {
                continue;
            }
            $v = (string) $r['meta_value'];
            if ( strlen( $v ) > 1 && $v[0] === '"' ) {
                $decoded = json_decode( $v );
                $v       = is_string( $decoded ) ? $decoded : $v;
            }
            $out[ $oid ][ $key ] = $v;
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Stripe payments
    // -----------------------------------------------------------------------

    /**
     * One page of the successful Stripe charges, newest first. Each row is a
     * charge (a renewal is a charge on its own order), with the order's
     * current payment status so a refund still shows.
     *
     * $args: from / to (site-timezone Y-m-d, inclusive), s (name or email),
     * paged (≥ 1), per_page, gateway ('stripe' by default; 'any' = every
     * gateway except the offline method, for the Recent Activity tab),
     * membership (true = add each row's 'membership' status, one extra query; the Stripe Payments and Recent Activity tabs).
     *
     * @return array{rows:array<int,array>,total:int,pages:int,paged:int,sum_cents:int,currency:string}
     */
    public static function stripe( array $args = [] ): array {
        $out = [ 'rows' => [], 'total' => 0, 'pages' => 1, 'paged' => 1, 'sum_cents' => 0, 'currency' => '' ];
        if ( ! My_IAPSNJ_Membership::is_available() ) {
            return $out;
        }
        global $wpdb;
        $p        = $wpdb->prefix;
        $per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? self::PER_PAGE ) ) );
        $from     = My_IAPSNJ_Dates::ymd( $args['from'] ?? '' );
        $to       = My_IAPSNJ_Dates::ymd( $args['to'] ?? '' );
        $search   = trim( (string) ( $args['s'] ?? '' ) );

        $any    = ( $args['gateway'] ?? 'stripe' ) === 'any';
        $where  = [ $any ? 't.payment_method <> %s' : "t.payment_method = 'stripe'", "t.transaction_type = 'charge'", "t.status = 'succeeded'" ];
        $params = $any ? [ My_IAPSNJ_Membership::OFFLINE_METHOD ] : [];
        if ( $from !== '' ) {
            $where[]  = 't.created_at >= %s';
            $params[] = get_gmt_from_date( $from . ' 00:00:00' );
        }
        if ( $to !== '' ) {
            $where[]  = 't.created_at <= %s';
            $params[] = get_gmt_from_date( $to . ' 23:59:59' );
        }
        if ( $search !== '' ) {
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = "( c.email LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR CONCAT( c.first_name, ' ', c.last_name ) LIKE %s )";
            array_push( $params, $like, $like, $like, $like );
        }
        $from_sql = "{$p}fct_order_transactions t
             INNER JOIN {$p}fct_orders o ON o.id = t.order_id
             LEFT JOIN {$p}fct_customers c ON c.id = o.customer_id
             WHERE " . implode( ' AND ', $where );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- identifiers are the plugin's own, values are prepared
        $totals = $wpdb->get_row(
            $params
                ? $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(t.total), 0) AS sum_cents, MAX(t.currency) AS currency FROM {$from_sql}", $params )
                : "SELECT COUNT(*) AS n, COALESCE(SUM(t.total), 0) AS sum_cents, MAX(t.currency) AS currency FROM {$from_sql}",
            ARRAY_A
        );
        $out['total']     = (int) ( $totals['n'] ?? 0 );
        $out['sum_cents'] = (int) ( $totals['sum_cents'] ?? 0 );
        $out['currency']  = (string) ( $totals['currency'] ?? '' );
        $out['pages']     = max( 1, (int) ceil( $out['total'] / $per_page ) );
        $out['paged']     = min( max( 1, (int) ( $args['paged'] ?? 1 ) ), $out['pages'] );
        if ( $out['total'] === 0 ) {
            return $out;
        }

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT t.id AS transaction_id, t.order_id, t.vendor_charge_id, t.total, t.currency, t.created_at, t.payment_method,
                    o.payment_status, o.type AS order_type, o.mode,
                    c.first_name, c.last_name, c.email
             FROM {$from_sql}
             ORDER BY t.created_at DESC, t.id DESC
             LIMIT %d OFFSET %d",
            array_merge( $params, [ $per_page, ( $out['paged'] - 1 ) * $per_page ] )
        ), ARRAY_A );
        // phpcs:enable

        $rows      = (array) $rows;
        $order_ids = array_values( array_unique( array_map( 'intval', array_column( $rows, 'order_id' ) ) ) );
        $items     = self::order_items( $order_ids );
        $metas     = ! empty( $args['membership'] )
            ? self::order_meta( $order_ids, [ My_IAPSNJ_Membership::META_APPLIED, My_IAPSNJ_Membership::META_SKIPPED, My_IAPSNJ_Membership::META_REFUNDED ] )
            : null;
        $statuses  = $metas !== null ? self::membership_statuses( $order_ids, $metas ) : [];
        foreach ( $rows as $r ) {
            $oid   = (int) $r['order_id'];
            $name  = trim( (string) $r['first_name'] . ' ' . (string) $r['last_name'] );
            $charge = (string) $r['vendor_charge_id'];
            $out['rows'][] = [
                'order_id'     => $oid,
                'order_url'    => My_IAPSNJ_Members::order_url( $oid ),
                'date'         => My_IAPSNJ_Dates::mysql_utc_display( (string) $r['created_at'], 'M j, Y g:i a' ),
                'day'          => My_IAPSNJ_Dates::mysql_utc_display( (string) $r['created_at'], 'Y-m-d' ),
                'ts'           => My_IAPSNJ_Dates::mysql_utc_to_ts( (string) $r['created_at'] ),
                'cents'        => (int) $r['total'],
                'currency'     => (string) $r['currency'],
                'gateway'      => (string) $r['payment_method'],
                'payment_status' => (string) $r['payment_status'],
                'name'         => $name,
                'email'        => (string) $r['email'],
                'items'        => $items[ $oid ] ?? [],
                'amount'       => My_IAPSNJ_Membership::format_money( (int) $r['total'], (string) $r['currency'] ),
                'status'       => self::status_label( (string) $r['payment_status'] ),
                'refunded'     => in_array( (string) $r['payment_status'], [ 'refunded', 'partially_refunded' ], true ),
                'renewal'      => (string) $r['order_type'] === 'renewal',
                'charge_id'    => $charge,
                'stripe_url'   => self::stripe_url( $charge, (string) $r['mode'] ),
            ] + ( $metas !== null ? [ 'membership' => $statuses[ $oid ] ] : [] );
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Recent activity
    // -----------------------------------------------------------------------

    /** Days the Recent Activity tab looks back. */
    const RECENT_DAYS = 30;

    /** Pages of 200 read from each source before the list is cut off (a month of a membership society is far below this). */
    const RECENT_MAX_PAGES = 5;

    /**
     * Every payment of the last $days days, whatever the method: card (any
     * gateway) and checks, cash and Venmo, newest first. A payment's date is
     * the one the Stripe and Manual Payments tabs show: the charge time of a
     * card, the deposit / received date of a manual payment. The window starts
     * at midnight (site time) $days days ago and has no upper bound, so a
     * payment dated ahead is not hidden. Refunded payments are listed with
     * their status; a fully refunded one is left out of the total.
     *
     * @return array{rows:array<int,array>,count:int,sum_cents:int,currency:string,refunded:int,by_method:array<string,array{n:int,cents:int}>,since:string,days:int,truncated:bool}
     */
    public static function recent( int $days = self::RECENT_DAYS ): array {
        $days  = max( 1, $days );
        $since = wp_date( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
        $out   = [ 'rows' => [], 'count' => 0, 'sum_cents' => 0, 'currency' => '', 'refunded' => 0, 'by_method' => [], 'since' => $since, 'days' => $days, 'truncated' => false ];
        if ( ! My_IAPSNJ_Membership::is_available() ) {
            return $out;
        }

        $rows = [];
        $sources = [
            [ 'card',   static function ( int $page ) use ( $since ) { return self::stripe( [ 'gateway' => 'any', 'membership' => true, 'from' => $since, 'per_page' => 200, 'paged' => $page ] ); } ],
            [ 'manual', static function ( int $page ) use ( $since ) { return self::manual( [ 'from' => $since, 'per_page' => 200, 'paged' => $page ] ); } ],
        ];
        foreach ( $sources as [ $kind, $fetch ] ) {
            for ( $page = 1; ; $page++ ) {
                $result = $fetch( $page );
                foreach ( $result['rows'] as $r ) {
                    $r['kind'] = $kind;
                    $rows[]    = $r;
                }
                if ( $result['paged'] >= $result['pages'] ) {
                    break;
                }
                if ( $page >= self::RECENT_MAX_PAGES ) {
                    $out['truncated'] = true;
                    break;
                }
            }
        }

        usort( $rows, static function ( array $a, array $b ): int {
            return [ $b['day'], (int) ( $b['ts'] ?? 0 ), $b['order_id'] ] <=> [ $a['day'], (int) ( $a['ts'] ?? 0 ), $a['order_id'] ];
        } );

        foreach ( $rows as $r ) {
            $is_card = $r['kind'] === 'card';
            $gateway = $is_card ? (string) ( $r['gateway'] ?? '' ) : '';
            $method  = $is_card ? self::label( $gateway !== '' ? $gateway : 'card' ) : (string) $r['method'];
            $out['rows'][] = [
                'order_id'       => (int) $r['order_id'],
                'order_url'      => (string) $r['order_url'],
                'date'           => $is_card ? (string) $r['date'] : (string) $r['paid_on'],
                'name'           => (string) $r['name'],
                'email'          => (string) $r['email'],
                'items'          => (array) $r['items'],
                'method'         => $method,
                'reference'      => $is_card ? (string) $r['charge_id'] : (string) $r['reference'],
                'reference_url'  => $is_card ? (string) $r['stripe_url'] : '',
                'amount'         => (string) $r['amount'],
                'status'         => (string) $r['status'],
                'refunded'       => (bool) $r['refunded'],
                'renewal'        => $is_card && ! empty( $r['renewal'] ),
                'entered'        => ! $is_card && ! empty( $r['entered'] ),
                'membership'     => $r['membership'] ?? self::membership_status( [] ),
            ];
            $out['currency'] = $out['currency'] !== '' ? $out['currency'] : (string) $r['currency'];
            if ( (string) $r['payment_status'] === 'refunded' ) {
                $out['refunded']++;
                continue;
            }
            $out['count']++;
            $out['sum_cents'] += (int) $r['cents'];
            $out['by_method'][ $method ]['n']     = ( $out['by_method'][ $method ]['n'] ?? 0 ) + 1;
            $out['by_method'][ $method ]['cents'] = ( $out['by_method'][ $method ]['cents'] ?? 0 ) + (int) $r['cents'];
        }
        return $out;
    }

    /**
     * Product lines of orders, in one query.
     *
     * @param int[] $order_ids
     * @return array<int,string[]>
     */
    private static function order_items( array $order_ids ): array {
        if ( ! $order_ids ) {
            return [];
        }
        global $wpdb;
        $p = $wpdb->prefix;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT order_id, post_title, title FROM {$p}fct_order_items
             WHERE order_id IN (" . implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) ) . ') ORDER BY id ASC',
            $order_ids
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $label = trim( (string) $r['post_title'] . ' ' . (string) $r['title'] );
            if ( $label !== '' ) {
                $out[ (int) $r['order_id'] ][] = $label;
            }
        }
        return $out;
    }

    private static function status_label( string $status ): string {
        switch ( $status ) {
            case 'paid':
                return __( 'Paid', 'my-iapsnj' );
            case 'refunded':
                return __( 'Refunded', 'my-iapsnj' );
            case 'partially_refunded':
                return __( 'Partially refunded', 'my-iapsnj' );
            case 'partially_paid':
                return __( 'Partially paid', 'my-iapsnj' );
        }
        return $status !== '' ? ucwords( str_replace( '_', ' ', $status ) ) : '';
    }

    /**
     * The charge in the Stripe dashboard ('' unless the id looks like a Stripe
     * charge / payment intent).
     */
    private static function stripe_url( string $charge_id, string $mode ): string {
        if ( ! preg_match( '/^(ch|pi)_[A-Za-z0-9]+$/', $charge_id ) ) {
            return '';
        }
        return 'https://dashboard.stripe.com/' . ( $mode === 'test' ? 'test/' : '' ) . 'payments/' . $charge_id;
    }
}
