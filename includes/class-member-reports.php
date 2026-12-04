<?php
/**
 * My_IAPSNJ_Member_Reports
 *
 * Reports → Generate: one screen that shows the size of the full current
 * membership, builds a member list from three filters, and exports it as a
 * CSV or Avery 5160 address labels.
 *
 * Everything is read from FluentCRM through the same rules as Membership →
 * Overview → Active (My_IAPSNJ_Members::active_sql()), so "current" has one
 * definition on the site:
 *
 *   full current membership = Lifetime / Honorary, OR paid_through on or after
 *              today minus the grace period. Members whose term ends Dec 31
 *              and who have not renewed yet are in it until that day passes.
 *   renewed    = current, not Lifetime / Honorary, paid_through on or after
 *              Dec 31 of the dues year. A payment before the renewal cutover
 *              (Config → Membership Terms, default Oct 1) pays through Dec 31
 *              of its own year; on or after it, through Dec 31 of the next
 *              year (My_IAPSNJ_Dates::membership_term()). So during the 2026
 *              renewal season the dues year is 2027.
 *   not renewed yet = current, not Lifetime / Honorary, paid_through before
 *              Dec 31 of the dues year.
 *
 * Lifetime and Honorary members never renew: they are in "All" and in neither
 * of the other two renewal choices.
 *
 * Filters: renewal (renewed / not renewed yet / all), membership types, and
 * Freshly paid (a payment applied in the last 14 days, My_IAPSNJ_Freshly_Paid).
 *
 * The one write: "Mark selected as card sent" adds the YYYYcards tag to the
 * selected contacts of the list (CLAUDE.md lists it as an exception).
 */

defined( 'ABSPATH' ) || exit;

final class My_IAPSNJ_Member_Reports {

    const PAGE = 'my-iapsnj-generate';

    const RENEWAL_ALL     = 'all';
    const RENEWAL_RENEWED = 'renewed';
    const RENEWAL_PENDING = 'pending';

    /** Rows drawn on screen; the CSV and the labels have every member. */
    const SCREEN_LIMIT = 500;
    const CHUNK        = 500;

    // -----------------------------------------------------------------------
    // Hooks
    // -----------------------------------------------------------------------

    public static function register_hooks(): void {
        add_action( 'wp_ajax_my_iapsnj_member_report_csv', static function () {
            self::handle_csv();
        } );
        add_action( 'wp_ajax_my_iapsnj_member_report_labels', static function () {
            self::handle_labels();
        } );
        add_action( 'wp_ajax_my_iapsnj_member_report_tag_cards', static function () {
            self::handle_tag_cards();
        } );
    }

    // -----------------------------------------------------------------------
    // Arguments
    // -----------------------------------------------------------------------

    /**
     * The dues year a payment made today pays through (2027 during the 2026
     * renewal season): the year "renewed" is measured against.
     */
    public static function dues_year(): int {
        $term = My_IAPSNJ_Dates::membership_term( My_IAPSNJ_Dates::today(), My_IAPSNJ_Membership::renewal_cutover() );
        return (int) $term['base_year'];
    }

    /**
     * @return array<string,string> renewal choice => label
     */
    public static function renewal_labels( int $year ): array {
        return [
            /* translators: %d: dues year */
            self::RENEWAL_RENEWED => sprintf( __( 'Renewed for %d', 'my-iapsnj' ), $year ),
            self::RENEWAL_PENDING => __( 'Not renewed yet', 'my-iapsnj' ),
            self::RENEWAL_ALL     => __( 'All', 'my-iapsnj' ),
        ];
    }

    /**
     * Validate the request (every value against a whitelist).
     *
     * @param array<string,mixed> $src
     * @return array{year:int,renewal:string,types:string[],fresh:bool}
     */
    public static function args( array $src ): array {
        $year    = self::dues_year();
        $renewal = isset( $src['renewal'] ) && is_scalar( $src['renewal'] ) ? (string) $src['renewal'] : '';
        if ( ! isset( self::renewal_labels( $year )[ $renewal ] ) ) {
            $renewal = self::RENEWAL_ALL;
        }
        $raw   = isset( $src['types'] ) && is_array( $src['types'] ) ? array_map( 'strval', $src['types'] ) : [];
        $types = array_values( array_intersect( My_IAPSNJ_Schema::member_types(), $raw ) );
        if ( count( $types ) === count( My_IAPSNJ_Schema::member_types() ) ) {
            $types = []; // every type: no filter (so a member_type outside the list is not hidden)
        }
        return [
            'year'    => $year,
            'renewal' => $renewal,
            'types'   => $types,
            'fresh'   => isset( $src['fresh'] ) && (string) $src['fresh'] === '1',
        ];
    }

    /**
     * The filters of a request, sanitized.
     *
     * @param array<string,mixed> $raw $_GET or $_POST, already unslashed
     * @return array<string,mixed>
     */
    private static function pick( array $raw ): array {
        $out = [];
        foreach ( [ 'renewal', 'fresh' ] as $key ) {
            if ( isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ) {
                $out[ $key ] = sanitize_text_field( (string) $raw[ $key ] );
            }
        }
        if ( isset( $raw['types'] ) && is_array( $raw['types'] ) ) {
            $out['types'] = array_map( 'sanitize_text_field', array_map( 'strval', $raw['types'] ) );
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Data
    // -----------------------------------------------------------------------

    /**
     * FROM and WHERE (prepared). $with_renewal = false leaves out the renewed /
     * not renewed yet rule, for the counts of all three choices.
     *
     * @return array{0:string,1:string}
     */
    private static function from_where( array $a, bool $with_renewal ): array {
        global $wpdb;
        $t      = My_IAPSNJ_Members::tables();
        $comped = My_IAPSNJ_Members::comped_sql();
        $valid  = My_IAPSNJ_Members::valid_date_sql();
        $target = $a['year'] . '-12-31';

        $from  = '(' . My_IAPSNJ_Members::derived_sql() . ") m INNER JOIN {$t['subs']} s ON s.id = m.subscriber_id";
        $where = [ My_IAPSNJ_Members::is_member_sql(), My_IAPSNJ_Members::active_sql() ];

        if ( $a['types'] ) {
            $where[] = $wpdb->prepare( 'BINARY m.member_type IN (' . implode( ', ', array_fill( 0, count( $a['types'] ), '%s' ) ) . ')', $a['types'] );
        }
        if ( $with_renewal && $a['renewal'] === self::RENEWAL_RENEWED ) {
            $where[] = "NOT {$comped}";
            $where[] = $valid;
            $where[] = $wpdb->prepare( 'm.paid_through >= %s', $target );
        } elseif ( $with_renewal && $a['renewal'] === self::RENEWAL_PENDING ) {
            $where[] = "NOT {$comped}";
            $where[] = $valid;
            $where[] = $wpdb->prepare( 'm.paid_through < %s', $target );
        }
        if ( $a['fresh'] ) {
            $ids     = My_IAPSNJ_Freshly_Paid::paid_contact_ids( My_IAPSNJ_Freshly_Paid::DAYS );
            $where[] = $ids ? 's.id IN (' . implode( ', ', array_map( 'intval', $ids ) ) . ')' : '(1 = 0)';
        }
        return [ $from, implode( ' AND ', $where ) ];
    }

    /**
     * How the members split, with every filter but the renewal choice applied.
     *
     * @return array{all:int,renewed:int,pending:int,comped:int}
     */
    public static function counts( array $a ): array {
        global $wpdb;
        [ $from, $where ] = self::from_where( $a, false );
        $comped_sql       = My_IAPSNJ_Members::comped_sql();
        $renewed_sql      = '(NOT ' . $comped_sql . ' AND ' . My_IAPSNJ_Members::valid_date_sql() . ' AND m.paid_through >= ' . $wpdb->prepare( '%s', $a['year'] . '-12-31' ) . ')';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments are prepared
        $row = $wpdb->get_row(
            "SELECT COUNT(*) AS n,
                    SUM(CASE WHEN {$comped_sql} THEN 1 ELSE 0 END) AS comped,
                    SUM(CASE WHEN {$renewed_sql} THEN 1 ELSE 0 END) AS renewed
             FROM {$from} WHERE {$where}",
            ARRAY_A
        );
        $total   = $row ? (int) $row['n'] : 0;
        $comped  = $row ? (int) $row['comped'] : 0;
        $renewed = $row ? (int) $row['renewed'] : 0;
        return [
            'all'     => $total,
            'renewed' => $renewed,
            'pending' => max( 0, $total - $comped - $renewed ),
            'comped'  => $comped,
        ];
    }

    /** Members of the list without a street address (they are left off the labels). */
    private static function count_without_street( array $a ): int {
        global $wpdb;
        [ $from, $where ] = self::from_where( $a, true );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments are prepared
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$from} WHERE {$where} AND TRIM(COALESCE(s.address_line_1, '')) = ''" );
    }

    /**
     * Contact ids of the list.
     *
     * @return int[]
     */
    private static function member_ids( array $a ): array {
        global $wpdb;
        [ $from, $where ] = self::from_where( $a, true );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments are prepared
        return array_map( 'intval', (array) $wpdb->get_col( "SELECT s.id FROM {$from} WHERE {$where}" ) );
    }

    /**
     * Members of the list by last name, one chunk, with the mailing address
     * (My_IAPSNJ_Members::enrich() row shape) and card_sent.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function fetch( array $a, int $limit, int $offset ): array {
        global $wpdb;
        [ $from, $where ] = self::from_where( $a, true );
        $active           = My_IAPSNJ_Members::active_sql();
        $member           = My_IAPSNJ_Members::is_member_sql();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments are prepared
        $rows = (array) $wpdb->get_results(
            "SELECT s.id, s.first_name, s.last_name, s.email, s.phone, s.user_id, s.status,
                    m.member_type, m.paid_through,
                    CASE WHEN {$member} THEN 1 ELSE 0 END AS is_member,
                    CASE WHEN {$active} THEN 1 ELSE 0 END AS is_active,
                    s.address_line_1, s.address_line_2, s.city, s.state, s.postal_code, s.country
             FROM {$from}
             WHERE {$where}
             ORDER BY s.last_name ASC, s.first_name ASC, s.id ASC "
            . $wpdb->prepare( 'LIMIT %d OFFSET %d', $limit, $offset ),
            ARRAY_A
        );
        if ( ! $rows ) {
            return [];
        }
        $rows = My_IAPSNJ_Members::enrich( $rows, true );
        $sent = My_IAPSNJ_Members::ids_with_tag( array_column( $rows, 'id' ), My_IAPSNJ_Members::card_tag_id( My_IAPSNJ_Schema::card_year() ) );
        foreach ( $rows as $i => $row ) {
            $rows[ $i ]['card_sent'] = isset( $sent[ (int) $row['id'] ] );
        }
        return $rows;
    }

    /**
     * What a screen / CSV / label row shows.
     *
     * @param array<string,mixed> $r My_IAPSNJ_Members::enrich() row
     * @return array<string,string>
     */
    public static function present( array $r, int $year, string $date_format ): array {
        $pt      = (string) $r['paid_through'];
        $comped  = ! empty( $r['is_comped'] );
        $country = (string) ( $r['addr_country'] ?? '' );
        $paid_ts = is_array( $r['last_order'] ) ? My_IAPSNJ_Dates::mysql_utc_to_ts( (string) $r['last_order']['date'] ) : 0;

        if ( $comped ) {
            $expires = __( 'Never', 'my-iapsnj' );
            $status  = __( 'No renewal needed', 'my-iapsnj' );
        } else {
            $expires = My_IAPSNJ_Dates::ymd_display( $pt, $date_format );
            $expires = $expires !== '' ? $expires : $pt;
            $status  = ! empty( $r['paid_through_valid'] ) && strcmp( $pt, $year . '-12-31' ) >= 0
                /* translators: %d: dues year */
                ? sprintf( __( 'Renewed for %d', 'my-iapsnj' ), $year )
                : __( 'Not renewed yet', 'my-iapsnj' );
        }

        $zip = trim( (string) ( $r['addr_postal_code'] ?? '' ) );
        if ( preg_match( '/^\d{4}$/', $zip ) ) {
            $zip = '0' . $zip; // a US zip that lost its leading zero (NJ is all 0xxxx)
        }
        $street = trim( (string) ( $r['addr_address_line_1'] ?? '' ) . ' ' . (string) ( $r['addr_address_line_2'] ?? '' ) );
        $city   = trim( (string) ( $r['addr_city'] ?? '' ) );
        $state  = My_IAPSNJ_States::code( (string) ( $r['addr_state'] ?? '' ), $country );
        return [
            'first_name'    => trim( (string) $r['first_name'] ),
            'last_name'     => trim( (string) $r['last_name'] ),
            'member_type'   => (string) $r['member_type'],
            'member_number' => (string) $r['member_number'],
            'joined'        => My_IAPSNJ_Dates::ymd_display( My_IAPSNJ_Dates::ymd( (string) $r['join_date'] ), $date_format ),
            'last_payment'  => $paid_ts > 0 ? wp_date( $date_format, $paid_ts ) : '',
            'expires'       => $expires,
            'status'        => $status,
            'card'          => ! empty( $r['card_sent'] ) ? __( 'Sent', 'my-iapsnj' ) : __( 'Not sent', 'my-iapsnj' ),
            'card_sent'     => ! empty( $r['card_sent'] ) ? '1' : '',
            'street'        => $street,
            'city'          => $city,
            'state'         => $state,
            'zip'           => $zip,
            'address'       => implode( ', ', array_filter( [ $street, $city, trim( $state . ' ' . $zip ) ], 'strlen' ) ),
            'crm_url'       => (string) $r['crm_url'],
            'email'         => (string) $r['email'],
            'id'            => (string) $r['id'],
        ];
    }

    // -----------------------------------------------------------------------
    // URLs and file names
    // -----------------------------------------------------------------------

    /**
     * Filters as query arguments (defaults left out except the renewal choice).
     *
     * @return array<string,mixed>
     */
    private static function query_args( array $a ): array {
        $q = [ 'renewal' => $a['renewal'] ];
        if ( $a['types'] ) {
            $q['types'] = $a['types'];
        }
        if ( $a['fresh'] ) {
            $q['fresh'] = '1';
        }
        return $q;
    }

    private static function download_url( string $action, array $a ): string {
        return add_query_arg(
            array_merge( self::query_args( $a ), [
                'action' => $action,
                'nonce'  => wp_create_nonce( 'my_iapsnj_nonce' ),
            ] ),
            admin_url( 'admin-ajax.php' )
        );
    }

    /**
     * What every download is called after: the membership types, the renewal
     * choice, the Freshly paid filter, then the date and time (site time).
     * e.g. regular-associate-renewed-for-2027-20261204-1530
     */
    public static function file_stem( array $a, int $ts = 0 ): string {
        $types   = $a['types'] ? implode( '-', array_map( 'strtolower', $a['types'] ) ) : 'all-types';
        $renewal = [
            self::RENEWAL_RENEWED => 'renewed-for-' . $a['year'],
            self::RENEWAL_PENDING => 'not-renewed-yet',
            self::RENEWAL_ALL     => 'all-renewals',
        ][ $a['renewal'] ];
        $parts   = [ $types, $renewal ];
        if ( $a['fresh'] ) {
            $parts[] = 'freshly-paid-' . My_IAPSNJ_Freshly_Paid::DAYS . 'd';
        }
        $parts[] = wp_date( 'Ymd-Hi', $ts > 0 ? $ts : time() );
        return implode( '-', $parts );
    }

    // -----------------------------------------------------------------------
    // Screen
    // -----------------------------------------------------------------------

    /**
     * Page body (below the page title).
     */
    public static function render(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters and result notice
        $raw       = wp_unslash( $_GET );
        $generated = isset( $_GET['generate'] ) || isset( $_GET['carded'] );
        $carded    = isset( $_GET['carded'] ) ? max( 0, (int) $_GET['carded'] ) : -1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $a       = self::args( self::pick( is_array( $raw ) ? $raw : [] ) );
        $year    = $a['year'];
        $labels  = self::renewal_labels( $year );
        $overall = self::counts( self::args( [] ) );
        $tag     = My_IAPSNJ_Schema::card_tag_slug( My_IAPSNJ_Schema::card_year() );

        self::styles();
        echo '<div class="iapsnj-gen">';

        if ( $carded >= 0 ) {
            echo '<div class="notice notice-' . ( $carded > 0 ? 'success' : 'warning' ) . ' is-dismissible"><p>'
                . esc_html( $carded > 0
                    ? sprintf( /* translators: 1: number of members, 2: tag slug */ _n( '%1$s member marked card sent (tag %2$s).', '%1$s members marked card sent (tag %2$s).', $carded, 'my-iapsnj' ), number_format_i18n( $carded ), $tag )
                    : __( 'No members were selected.', 'my-iapsnj' ) )
                . '</p></div>';
        }

        // ---- Full current membership ------------------------------------------
        echo '<div class="iapsnj-card iapsnj-total">';
        echo '<div class="iapsnj-total-main"><span class="iapsnj-total-n">' . esc_html( number_format_i18n( $overall['all'] ) ) . '</span>'
            . '<span class="iapsnj-total-l">' . esc_html__( 'Full current membership', 'my-iapsnj' ) . '</span></div>';
        echo '<div class="iapsnj-parts">';
        $parts = [
            /* translators: %d: dues year */
            sprintf( __( 'Renewed for %d', 'my-iapsnj' ), $year ) => $overall['renewed'],
            __( 'Not renewed yet', 'my-iapsnj' )                  => $overall['pending'],
            __( 'Lifetime & Honorary', 'my-iapsnj' )              => $overall['comped'],
        ];
        $n = 0;
        foreach ( $parts as $label => $count ) {
            echo ( $n++ ? '<span class="iapsnj-plus" aria-hidden="true">+</span>' : '' )
                . '<span class="iapsnj-part"><b>' . esc_html( number_format_i18n( $count ) ) . '</b>' . esc_html( $label ) . '</span>';
        }
        echo '</div>';
        echo '<p class="description">' . esc_html( sprintf(
            /* translators: %d: dues year */
            __( 'Members from the previous dues year who have not renewed yet, plus those already renewed for %d, plus Lifetime and Honorary members.', 'my-iapsnj' ),
            $year
        ) ) . '</p>';
        echo '</div>';

        // ---- Filters ------------------------------------------------------------
        echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="iapsnj-card">';
        echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
        echo '<input type="hidden" name="generate" value="1" />';

        echo '<fieldset class="iapsnj-field"><legend>' . esc_html__( 'Renewal', 'my-iapsnj' ) . '</legend><div class="iapsnj-choices">';
        foreach ( $labels as $value => $label ) {
            echo '<label><input type="radio" name="renewal" value="' . esc_attr( $value ) . '"' . checked( $a['renewal'], $value, false ) . ' /> ' . esc_html( $label ) . '</label>';
        }
        echo '</div></fieldset>';

        echo '<fieldset class="iapsnj-field"><legend>' . esc_html__( 'Membership type', 'my-iapsnj' ) . '</legend><div class="iapsnj-choices">';
        foreach ( My_IAPSNJ_Schema::member_types() as $type ) {
            $on = ! $a['types'] || in_array( $type, $a['types'], true );
            echo '<label><input type="checkbox" name="types[]" value="' . esc_attr( $type ) . '"' . checked( $on, true, false ) . ' /> ' . esc_html( $type ) . '</label>';
        }
        echo '</div></fieldset>';

        echo '<fieldset class="iapsnj-field"><legend>' . esc_html__( 'Freshly paid', 'my-iapsnj' ) . '</legend><div class="iapsnj-choices">'
            . '<label><input type="checkbox" name="fresh" value="1"' . checked( $a['fresh'], true, false ) . ' /> '
            . esc_html( sprintf( /* translators: %d: number of days */ __( 'Only members who paid in the last %d days', 'my-iapsnj' ), My_IAPSNJ_Freshly_Paid::DAYS ) )
            . '</label></div></fieldset>';

        echo '<p class="iapsnj-actions"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Generate', 'my-iapsnj' ) . '</button> '
            . '<a class="button button-large" href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Reset', 'my-iapsnj' ) . '</a></p>';
        echo '<p class="description">' . esc_html__( 'Lifetime and Honorary members never renew, so they only appear under All.', 'my-iapsnj' ) . '</p>';
        echo '</form>';

        if ( ! $generated ) {
            echo '</div>';
            return;
        }

        // ---- Result ---------------------------------------------------------------
        $c     = self::counts( $a );
        $total = $c[ $a['renewal'] === self::RENEWAL_ALL ? 'all' : $a['renewal'] ];
        $rows  = $total > 0 ? self::fetch( $a, self::SCREEN_LIMIT, 0 ) : [];

        echo '<div class="iapsnj-card">';
        echo '<div class="iapsnj-result-head"><div>'
            . '<strong class="iapsnj-result-n">' . esc_html( sprintf( /* translators: %s: number of members */ _n( '%s member', '%s members', $total, 'my-iapsnj' ), number_format_i18n( $total ) ) ) . '</strong>'
            . '<span class="description"> ' . esc_html( self::summary( $a ) ) . '</span></div>';
        if ( $total > 0 ) {
            echo '<div class="iapsnj-downloads"><a class="button button-primary" href="' . esc_url( self::download_url( 'my_iapsnj_member_report_csv', $a ) ) . '">' . esc_html__( 'Export CSV', 'my-iapsnj' ) . '</a> '
                . '<a class="button" target="_blank" rel="noopener" href="' . esc_url( self::download_url( 'my_iapsnj_member_report_labels', $a ) ) . '">' . esc_html__( 'Generate Labels', 'my-iapsnj' ) . '</a></div>';
        }
        echo '</div>';
        if ( $total === 0 ) {
            echo '<p class="fcrm-muted">' . esc_html__( 'No members match these filters.', 'my-iapsnj' ) . '</p></div></div>';
            return;
        }
        $no_street = self::count_without_street( $a );
        if ( $no_street > 0 ) {
            echo '<p class="description">' . esc_html( sprintf(
                /* translators: %d: number of members */
                _n( '%d member has no street address: they are in the CSV but left off the labels.', '%d members have no street address: they are in the CSV but left off the labels.', $no_street, 'my-iapsnj' ),
                $no_street
            ) ) . '</p>';
        }

        echo '<form method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" id="iapsnj-card-form">';
        echo '<input type="hidden" name="action" value="my_iapsnj_member_report_tag_cards" />'
            . '<input type="hidden" name="nonce" value="' . esc_attr( wp_create_nonce( 'my_iapsnj_nonce' ) ) . '" />'
            . '<input type="hidden" name="renewal" value="' . esc_attr( $a['renewal'] ) . '" />'
            . ( $a['fresh'] ? '<input type="hidden" name="fresh" value="1" />' : '' );
        foreach ( $a['types'] as $type ) {
            echo '<input type="hidden" name="types[]" value="' . esc_attr( $type ) . '" />';
        }
        echo '<p class="iapsnj-tagbar"><button type="submit" class="button" id="iapsnj-card-submit" disabled>' . esc_html( sprintf( /* translators: %s: tag slug */ __( 'Mark selected as card sent (tag %s)', 'my-iapsnj' ), $tag ) ) . '</button> '
            . '<span class="description">' . esc_html__( 'Adds the tag to the selected members in FluentCRM. To undo, remove the tag there.', 'my-iapsnj' ) . '</span></p>';

        echo '<table class="widefat striped iapsnj-table"><thead><tr>'
            . '<td class="check-column"><input type="checkbox" id="iapsnj-card-all" aria-label="' . esc_attr__( 'Select all', 'my-iapsnj' ) . '" /></td>';
        foreach ( [ __( 'Name', 'my-iapsnj' ), __( 'Type', 'my-iapsnj' ), __( 'Renewal', 'my-iapsnj' ), __( 'Card', 'my-iapsnj' ), __( 'Mailing address', 'my-iapsnj' ) ] as $head ) {
            echo '<th>' . esc_html( $head ) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ( $rows as $r ) {
            $p    = self::present( $r, $year, 'M j, Y' );
            $name = trim( $p['last_name'] . ', ' . $p['first_name'], ' ,' );
            echo '<tr>'
                . '<th scope="row" class="check-column"><input type="checkbox" class="iapsnj-card-pick" name="ids[]" value="' . esc_attr( $p['id'] ) . '" /></th>'
                . '<td><a href="' . esc_url( $p['crm_url'] ) . '">' . esc_html( $name !== '' ? $name : $p['email'] ) . '</a></td>'
                . '<td>' . esc_html( $p['member_type'] ) . '</td>'
                . '<td>' . esc_html( $p['status'] ) . ( ! empty( $r['is_comped'] ) ? '' : ' <span class="fcrm-muted">· ' . esc_html( sprintf( /* translators: %s: date */ __( 'ends %s', 'my-iapsnj' ), $p['expires'] ) ) . '</span>' ) . '</td>'
                . '<td>' . ( $p['card_sent'] !== '' ? '<span class="fcrm-badge">' . esc_html__( 'Sent', 'my-iapsnj' ) . '</span>' : '<span class="fcrm-muted">' . esc_html__( 'Not sent', 'my-iapsnj' ) . '</span>' ) . '</td>'
                . '<td>' . ( $p['street'] !== '' ? esc_html( $p['address'] ) : '<span class="fcrm-muted">' . esc_html( $p['address'] !== '' ? $p['address'] : __( 'No address', 'my-iapsnj' ) ) . '</span>' ) . '</td>'
                . '</tr>';
        }
        echo '</tbody></table></form>';
        if ( $total > self::SCREEN_LIMIT ) {
            echo '<p class="description">' . esc_html( sprintf( /* translators: 1: rows shown, 2: total rows */ __( 'Showing the first %1$d of %2$d. The CSV and the labels have every member.', 'my-iapsnj' ), self::SCREEN_LIMIT, $total ) ) . '</p>';
        }
        echo '</div></div>';
        echo '<script>(function(){var f=document.getElementById("iapsnj-card-form");if(!f){return;}var all=document.getElementById("iapsnj-card-all"),b=document.getElementById("iapsnj-card-submit"),p=f.querySelectorAll(".iapsnj-card-pick");function u(){var n=0;for(var i=0;i<p.length;i++){if(p[i].checked){n++;}}b.disabled=n===0;}all.addEventListener("change",function(){for(var i=0;i<p.length;i++){p[i].checked=all.checked;}u();});for(var i=0;i<p.length;i++){p[i].addEventListener("change",u);}}());</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script
    }

    /**
     * "Regular + Associate · Renewed for 2027 · paid in the last 14 days".
     */
    private static function summary( array $a ): string {
        $parts   = [];
        $parts[] = $a['types'] ? implode( ' + ', $a['types'] ) : __( 'All types', 'my-iapsnj' );
        $parts[] = self::renewal_labels( $a['year'] )[ $a['renewal'] ];
        if ( $a['fresh'] ) {
            $parts[] = sprintf( /* translators: %d: number of days */ __( 'paid in the last %d days', 'my-iapsnj' ), My_IAPSNJ_Freshly_Paid::DAYS );
        }
        return '— ' . implode( ' · ', $parts );
    }

    private static function styles(): void {
        echo '<style>
.iapsnj-gen{max-width:1100px}
.iapsnj-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:18px 22px;margin:16px 0}
.iapsnj-total-main{display:flex;align-items:baseline;gap:12px;flex-wrap:wrap}
.iapsnj-total-n{font-size:44px;line-height:1;font-weight:600;color:#1d2327}
.iapsnj-total-l{font-size:16px;color:#50575e}
.iapsnj-parts{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:14px 0 6px}
.iapsnj-part{display:inline-flex;flex-direction:column;font-size:12px;color:#50575e;background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:8px 14px;min-width:120px}
.iapsnj-part b{font-size:20px;color:#1d2327}
.iapsnj-plus{color:#8c8f94;font-size:18px}
.iapsnj-field{border:0;margin:0 0 18px;padding:0}
.iapsnj-field legend{font-weight:600;margin-bottom:8px;padding:0}
.iapsnj-choices{display:flex;flex-wrap:wrap;gap:10px}
.iapsnj-choices label{display:inline-flex;align-items:center;gap:6px;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:4px;padding:7px 14px;cursor:pointer}
.iapsnj-choices label:hover{border-color:#2271b1}
.iapsnj-actions{margin:4px 0 8px}
.iapsnj-result-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.iapsnj-result-n{font-size:18px}
.iapsnj-tagbar{margin:14px 0 8px}
.iapsnj-table td,.iapsnj-table th{vertical-align:middle}
</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS
    }

    // -----------------------------------------------------------------------
    // Downloads
    // -----------------------------------------------------------------------

    /**
     * Nonce and capability check shared by the downloads; returns the
     * validated filters of the request.
     *
     * @return array{year:int,renewal:string,types:string[],fresh:bool}
     */
    private static function download_args(): array {
        check_ajax_referer( 'my_iapsnj_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'my-iapsnj' ), '', [ 'response' => 403 ] );
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above
        return self::args( self::pick( (array) wp_unslash( $_GET ) ) );
    }

    /**
     * @return string[]
     */
    public static function csv_header(): array {
        return [
            __( 'First Name', 'my-iapsnj' ),
            __( 'Last Name', 'my-iapsnj' ),
            __( 'Membership Type', 'my-iapsnj' ),
            __( 'Member Number', 'my-iapsnj' ),
            __( 'Join Date', 'my-iapsnj' ),
            __( 'Last Payment Date', 'my-iapsnj' ),
            __( 'Expiration Date', 'my-iapsnj' ),
            __( 'Renewal', 'my-iapsnj' ),
            __( 'Card', 'my-iapsnj' ),
            __( 'Street Address', 'my-iapsnj' ),
            __( 'City', 'my-iapsnj' ),
            __( 'State', 'my-iapsnj' ),
            __( 'Zip', 'my-iapsnj' ),
        ];
    }

    /**
     * A zip as a spreadsheet text cell (="07102") so Excel keeps the leading
     * zero every New Jersey zip starts with; anything else is left as typed.
     */
    public static function csv_zip( string $zip ): string {
        if ( preg_match( '/^\d{5}(-\d{4})?$/', $zip ) ) {
            return '="' . $zip . '"';
        }
        return My_IAPSNJ_Members::csv_cell( $zip );
    }

    /**
     * @param array<string,string> $p present() row
     * @return string[]
     */
    public static function csv_row( array $p ): array {
        $cells   = [
            $p['first_name'], $p['last_name'], $p['member_type'], $p['member_number'], $p['joined'], $p['last_payment'],
            $p['expires'], $p['status'], $p['card'], $p['street'], $p['city'], $p['state'],
        ];
        $cells   = array_map( [ 'My_IAPSNJ_Members', 'csv_cell' ], $cells );
        $cells[] = self::csv_zip( $p['zip'] );
        return $cells;
    }

    private static function handle_csv(): void {
        $a = self::download_args();

        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="iapsnj-members-' . self::file_stem( $a ) . '.csv"' );
        header( 'X-Content-Type-Options: nosniff' );

        $fh = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ( ! $fh ) {
            exit;
        }
        fwrite( $fh, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 byte order mark, so Excel reads accents
        fputcsv( $fh, self::csv_header(), ',', '"', '' );
        $offset = 0;
        do {
            $rows = self::fetch( $a, self::CHUNK, $offset );
            foreach ( $rows as $r ) {
                fputcsv( $fh, self::csv_row( self::present( $r, $a['year'], 'm/d/Y' ) ), ',', '"', '' );
            }
            $offset += self::CHUNK;
            flush();
        } while ( count( $rows ) === self::CHUNK );
        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * The four lines of an Avery 5160 label.
     *
     * @param array<string,string> $p present() row
     * @return string[] type, name, street, "City, ST ZIP"
     */
    public static function label_lines( array $p ): array {
        $type = $p['member_type'] === My_IAPSNJ_Schema::TYPE_REGULAR ? __( 'Member', 'my-iapsnj' ) : $p['member_type'];
        $tail = trim( $p['state'] . ' ' . $p['zip'] );
        return [
            $type,
            trim( $p['first_name'] . ' ' . $p['last_name'] ),
            $p['street'],
            implode( ', ', array_filter( [ $p['city'], $tail ], 'strlen' ) ),
        ];
    }

    private static function handle_labels(): void {
        $a   = self::download_args();
        $pdf = new My_IAPSNJ_Label_Pdf();
        $off = 0;
        do {
            $rows = self::fetch( $a, self::CHUNK, $off );
            foreach ( $rows as $r ) {
                $p = self::present( $r, $a['year'], 'm/d/Y' );
                if ( $p['street'] === '' ) {
                    continue; // nothing to mail to
                }
                $pdf->add_label( self::label_lines( $p ) );
            }
            $off += self::CHUNK;
        } while ( count( $rows ) === self::CHUNK );
        $pdf->send( 'iapsnj-labels-' . self::file_stem( $a ) . '.pdf' );
    }

    /**
     * Give the selected members this year's card tag, then back to the list.
     * Only members of the list being viewed (same filters) are accepted;
     * anything else posted is ignored.
     */
    private static function handle_tag_cards(): void {
        check_ajax_referer( 'my_iapsnj_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'my-iapsnj' ), '', [ 'response' => 403 ] );
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above
        $post = (array) wp_unslash( $_POST );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $a   = self::args( self::pick( $post ) );
        $ids = isset( $post['ids'] ) && is_array( $post['ids'] ) ? array_values( array_unique( array_filter( array_map( 'intval', $post['ids'] ) ) ) ) : [];

        $done = 0;
        if ( $ids ) {
            $allowed = array_flip( self::member_ids( $a ) );
            $ids     = array_values( array_filter( $ids, static function ( int $id ) use ( $allowed ): bool {
                return isset( $allowed[ $id ] );
            } ) );
            if ( $ids ) {
                $slug   = My_IAPSNJ_Schema::card_tag_slug( My_IAPSNJ_Schema::card_year() );
                $tag_id = (int) ( My_IAPSNJ_Schema::tag_ids( [ $slug ] )[ $slug ] ?? 0 );
                if ( $tag_id > 0 ) {
                    foreach ( \FluentCrm\App\Models\Subscriber::whereIn( 'id', $ids )->get() as $subscriber ) {
                        $subscriber->attachTags( [ $tag_id ] );
                        $done++;
                    }
                }
            }
        }
        wp_safe_redirect( add_query_arg(
            array_merge( self::query_args( $a ), [ 'generate' => 1, 'carded' => $done ] ),
            admin_url( 'admin.php?page=' . self::PAGE )
        ) );
        exit;
    }
}
