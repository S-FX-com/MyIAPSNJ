<?php
/**
 * My_IAPSNJ_Member_Reports
 *
 * Reports → Members and Reports → Lifetime Members: mailing-list style
 * reports of the membership, with a CSV and Avery 5160 address labels.
 *
 * Everything is read from FluentCRM through the same rules as Membership →
 * Overview → Active (My_IAPSNJ_Members::active_sql()), so "current" has one
 * definition on the site:
 *
 *   current  = Lifetime / Honorary, OR paid_through on or after today minus
 *              the grace period. Members whose term ends Dec 31 and who have
 *              not renewed yet ARE current until that day passes.
 *   renewed  = current, not Lifetime / Honorary, and paid_through on or after
 *              Dec 31 of the renewal year. A payment made before the renewal
 *              cutover (Config → Membership Terms, default Oct 1) pays through
 *              Dec 31 of its own year; on or after it, through Dec 31 of the
 *              next year (My_IAPSNJ_Dates::membership_term()). So "renewed for
 *              2027" is paid_through >= 2027-12-31, and during the 2026 renewal
 *              season the renewal year defaults to 2027.
 *   not yet renewed = current, not Lifetime / Honorary, paid_through before
 *              Dec 31 of the renewal year (the complement of renewed).
 *
 * Lifetime and Honorary members never renew; they are in "current" (labelled
 * "No renewal needed") and never in "renewed" or "not yet renewed".
 *
 * Nothing here writes anywhere (CLAUDE.md: no WordPress → CRM write path).
 */

defined( 'ABSPATH' ) || exit;

final class My_IAPSNJ_Member_Reports {

    const REPORT_MEMBERS  = 'members';
    const REPORT_LIFETIME = 'lifetime';

    const PAGE_MEMBERS  = 'my-iapsnj-member-reports';
    const PAGE_LIFETIME = 'my-iapsnj-lifetime-reports';

    const VIEW_CURRENT = 'current';
    const VIEW_RENEWED = 'renewed';
    const VIEW_PENDING = 'pending';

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
    }

    // -----------------------------------------------------------------------
    // Arguments
    // -----------------------------------------------------------------------

    /**
     * The year a payment made today pays through: the renewal year the
     * reports compare paid_through with (2027 during the 2026 renewal season).
     */
    public static function default_year(): int {
        $term = My_IAPSNJ_Dates::membership_term( My_IAPSNJ_Dates::today(), My_IAPSNJ_Membership::renewal_cutover() );
        return (int) $term['base_year'];
    }

    /**
     * @return array<string,string> view => label
     */
    public static function view_labels( int $year ): array {
        return [
            self::VIEW_CURRENT => __( 'All current members', 'my-iapsnj' ),
            /* translators: %d: year */
            self::VIEW_RENEWED => sprintf( __( 'Renewed for %d', 'my-iapsnj' ), $year ),
            self::VIEW_PENDING => __( 'Not yet renewed', 'my-iapsnj' ),
        ];
    }

    /**
     * Validate the request (every value against a whitelist).
     *
     * @param array<string,mixed> $src usually $_GET
     * @return array{report:string,view:string,year:int,types:string[],exp_from:string,exp_to:string,join_from:string,join_to:string,address:bool,card:string}
     */
    public static function args( string $report, array $src ): array {
        $report = $report === self::REPORT_LIFETIME ? self::REPORT_LIFETIME : self::REPORT_MEMBERS;
        $get    = static function ( string $key ) use ( $src ): string {
            return isset( $src[ $key ] ) && is_scalar( $src[ $key ] ) ? trim( (string) $src[ $key ] ) : '';
        };

        $year = (int) $get( 'year' );
        if ( $year < 2000 || $year > 2100 ) {
            $year = self::default_year();
        }

        $view = $get( 'view' );
        if ( $report === self::REPORT_LIFETIME || ! isset( self::view_labels( $year )[ $view ] ) ) {
            $view = self::VIEW_CURRENT;
        }

        if ( $report === self::REPORT_LIFETIME ) {
            $types = [ My_IAPSNJ_Schema::TYPE_LIFETIME ];
        } else {
            $raw   = isset( $src['types'] ) && is_array( $src['types'] ) ? array_map( 'strval', $src['types'] ) : [];
            $types = array_values( array_intersect( My_IAPSNJ_Schema::member_types(), $raw ) );
            if ( count( $types ) === count( My_IAPSNJ_Schema::member_types() ) ) {
                $types = []; // all of them: no filter (also keeps unknown member_type values in)
            }
        }

        return [
            'report'    => $report,
            'view'      => $view,
            'year'      => $year,
            'types'     => $types,
            'exp_from'  => $report === self::REPORT_LIFETIME ? '' : self::ymd_arg( $get( 'exp_from' ) ),
            'exp_to'    => $report === self::REPORT_LIFETIME ? '' : self::ymd_arg( $get( 'exp_to' ) ),
            'join_from' => self::ymd_arg( $get( 'join_from' ) ),
            'join_to'   => self::ymd_arg( $get( 'join_to' ) ),
            'address'   => $get( 'address' ) === '1',
            'card'      => in_array( $get( 'card' ), [ 'sent', 'not_sent' ], true ) ? $get( 'card' ) : '',
        ];
    }

    /** A real calendar date typed as YYYY-MM-DD (date input), else ''. */
    private static function ymd_arg( string $value ): string {
        if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            return $value;
        }
        return '';
    }

    /**
     * @return array<string,mixed> the request as filters, from $_GET
     */
    private static function request(): array {
        $out = [];
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report filters
        foreach ( [ 'view', 'year', 'exp_from', 'exp_to', 'join_from', 'join_to', 'address', 'card' ] as $key ) {
            if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) {
                $out[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) );
            }
        }
        if ( isset( $_GET['types'] ) && is_array( $_GET['types'] ) ) {
            $out['types'] = array_map( 'sanitize_text_field', array_map( 'strval', wp_unslash( $_GET['types'] ) ) );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return $out;
    }

    // -----------------------------------------------------------------------
    // Data
    // -----------------------------------------------------------------------

    /**
     * FROM and WHERE (prepared). $with_view = false leaves out the renewed /
     * not yet renewed rule, for the counts of all three views.
     *
     * @return array{0:string,1:string}
     */
    private static function from_where( array $a, bool $with_view ): array {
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
        if ( $with_view && $a['view'] === self::VIEW_RENEWED ) {
            $where[] = "NOT {$comped}";
            $where[] = $valid;
            $where[] = $wpdb->prepare( 'm.paid_through >= %s', $target );
        } elseif ( $with_view && $a['view'] === self::VIEW_PENDING ) {
            $where[] = "NOT {$comped}";
            $where[] = $valid;
            $where[] = $wpdb->prepare( 'm.paid_through < %s', $target );
        }
        if ( $a['exp_from'] !== '' ) {
            $where[] = $valid;
            $where[] = $wpdb->prepare( 'm.paid_through >= %s', $a['exp_from'] );
        }
        if ( $a['exp_to'] !== '' ) {
            $where[] = $valid;
            $where[] = $wpdb->prepare( 'm.paid_through <= %s', $a['exp_to'] );
        }
        foreach ( [ 'join_from' => '>=', 'join_to' => '<=' ] as $key => $op ) {
            if ( $a[ $key ] !== '' ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $op is a literal from the loop above
                $where[] = $wpdb->prepare(
                    "EXISTS (SELECT 1 FROM {$t['meta']} j WHERE j.subscriber_id = s.id AND j.object_type = 'custom_field' AND j.`key` = %s AND j.`value` REGEXP %s AND j.`value` {$op} %s)",
                    My_IAPSNJ_Schema::FIELD_JOIN_DATE,
                    My_IAPSNJ_Members::YMD_REGEX,
                    $a[ $key ]
                );
            }
        }
        if ( $a['card'] !== '' ) {
            // This year's card tag (Reports → Freshly Paid marks it); no tag yet = nobody has been sent one.
            $sent    = My_IAPSNJ_Members::has_tag_sql( [ My_IAPSNJ_Members::card_tag_id( My_IAPSNJ_Schema::card_year() ) ] );
            $where[] = $a['card'] === 'sent' ? $sent : "NOT {$sent}";
        }
        if ( $a['address'] ) {
            // A street and at least one of city / state / zip (a mailable address).
            $where[] = "(TRIM(COALESCE(s.address_line_1, '')) <> '' AND (TRIM(COALESCE(s.city, '')) <> '' OR TRIM(COALESCE(s.state, '')) <> '' OR TRIM(COALESCE(s.postal_code, '')) <> ''))";
        }
        return [ $from, implode( ' AND ', $where ) ];
    }

    /**
     * How the current members split, with every filter but the view applied.
     *
     * @return array{current:int,renewed:int,pending:int,comped:int}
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
            'current' => $total,
            'renewed' => $renewed,
            'pending' => max( 0, $total - $comped - $renewed ),
            'comped'  => $comped,
        ];
    }

    /**
     * Members of the report by last name, one chunk, with the mailing
     * address (My_IAPSNJ_Members::enrich() row shape).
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
            /* translators: %d: year */
            $status = ! empty( $r['paid_through_valid'] ) && strcmp( $pt, $year . '-12-31' ) >= 0
                ? sprintf( __( 'Renewed for %d', 'my-iapsnj' ), $year )
                : __( 'Not yet renewed', 'my-iapsnj' );
        }

        $zip = trim( (string) ( $r['addr_postal_code'] ?? '' ) );
        if ( preg_match( '/^\d{4}$/', $zip ) ) {
            $zip = '0' . $zip; // a US zip that lost its leading zero (NJ is all 0xxxx)
        }
        return [
            'first_name'   => trim( (string) $r['first_name'] ),
            'last_name'    => trim( (string) $r['last_name'] ),
            'member_type'  => (string) $r['member_type'],
            'member_number' => (string) $r['member_number'],
            'joined'       => My_IAPSNJ_Dates::ymd_display( My_IAPSNJ_Dates::ymd( (string) $r['join_date'] ), $date_format ),
            'last_payment' => $paid_ts > 0 ? wp_date( $date_format, $paid_ts ) : '',
            'expires'      => $expires,
            'status'       => $status,
            'card'         => ! empty( $r['card_sent'] ) ? __( 'Sent', 'my-iapsnj' ) : __( 'Not sent', 'my-iapsnj' ),
            'street'       => trim( (string) ( $r['addr_address_line_1'] ?? '' ) . ' ' . (string) ( $r['addr_address_line_2'] ?? '' ) ),
            'city'         => trim( (string) ( $r['addr_city'] ?? '' ) ),
            'state'        => My_IAPSNJ_States::code( (string) ( $r['addr_state'] ?? '' ), $country ),
            'zip'          => $zip,
            'crm_url'      => (string) $r['crm_url'],
            'email'        => (string) $r['email'],
        ];
    }

    // -----------------------------------------------------------------------
    // URLs
    // -----------------------------------------------------------------------

    public static function page_slug( string $report ): string {
        return $report === self::REPORT_LIFETIME ? self::PAGE_LIFETIME : self::PAGE_MEMBERS;
    }

    /**
     * Filters as query arguments (defaults left out).
     *
     * @return array<string,mixed>
     */
    private static function query_args( array $a ): array {
        $q = [ 'year' => $a['year'] ];
        if ( $a['view'] !== self::VIEW_CURRENT ) {
            $q['view'] = $a['view'];
        }
        if ( $a['types'] && $a['report'] === self::REPORT_MEMBERS ) {
            $q['types'] = $a['types'];
        }
        foreach ( [ 'exp_from', 'exp_to', 'join_from', 'join_to' ] as $key ) {
            if ( $a[ $key ] !== '' ) {
                $q[ $key ] = $a[ $key ];
            }
        }
        if ( $a['address'] ) {
            $q['address'] = '1';
        }
        if ( $a['card'] !== '' ) {
            $q['card'] = $a['card'];
        }
        return $q;
    }

    private static function screen_url( array $a, array $override = [] ): string {
        return add_query_arg( array_merge( self::query_args( $a ), $override ), admin_url( 'admin.php?page=' . self::page_slug( $a['report'] ) ) );
    }

    private static function download_url( string $action, array $a ): string {
        return add_query_arg(
            array_merge( self::query_args( $a ), [
                'action' => $action,
                'nonce'  => wp_create_nonce( 'my_iapsnj_nonce' ),
                'report' => $a['report'],
            ] ),
            admin_url( 'admin-ajax.php' )
        );
    }

    // -----------------------------------------------------------------------
    // Screen
    // -----------------------------------------------------------------------

    /**
     * Page body (below the page title).
     */
    public static function render( string $report ): void {
        $a        = self::args( $report, self::request() );
        $lifetime = $a['report'] === self::REPORT_LIFETIME;
        $year     = $a['year'];
        $counts   = self::counts( $a );
        $total    = $lifetime ? $counts['current'] : $counts[ $a['view'] ];
        $rows     = $total > 0 ? self::fetch( $a, self::SCREEN_LIMIT, 0 ) : [];
        $labels   = self::view_labels( $year );

        if ( $lifetime ) {
            echo '<p class="description">' . esc_html__( 'Lifetime members: no renewal, no expiration date.', 'my-iapsnj' ) . '</p>';
        } else {
            $descriptions = [
                self::VIEW_CURRENT => __( 'Everyone whose membership is in force today, including members whose term ends Dec 31 and who have not renewed yet, plus Lifetime and Honorary members. The Renewal column tells the two groups apart.', 'my-iapsnj' ),
                /* translators: %d: year */
                self::VIEW_RENEWED => sprintf( __( 'Members who have paid through Dec 31, %d or later. Lifetime and Honorary members never renew and are not listed here.', 'my-iapsnj' ), $year ),
                /* translators: %d: year */
                self::VIEW_PENDING => sprintf( __( 'Current members whose term ends before Dec 31, %d: they have not renewed yet. Lifetime and Honorary members are not listed here.', 'my-iapsnj' ), $year ),
            ];
            echo '<p class="description">' . esc_html( $descriptions[ $a['view'] ] ) . '</p>';
            echo '<ul class="subsubsub">';
            $views = array_keys( $labels );
            foreach ( $views as $i => $view ) {
                echo '<li><a href="' . esc_url( self::screen_url( $a, [ 'view' => $view ] ) ) . '"' . ( $view === $a['view'] ? ' class="current" aria-current="page"' : '' ) . '>'
                    . esc_html( $labels[ $view ] ) . ' <span class="count">(' . esc_html( number_format_i18n( $counts[ $view ] ) ) . ')</span></a>'
                    . ( $i < count( $views ) - 1 ? ' |' : '' ) . '</li> ';
            }
            echo '</ul><br class="clear" />';
        }

        self::render_filters( $a );

        echo '<div class="fcrm-section">';
        echo '<p><strong>' . esc_html( sprintf( /* translators: %s: number of members */ _n( '%s member', '%s members', $total, 'my-iapsnj' ), number_format_i18n( $total ) ) ) . '</strong>';
        if ( ! $lifetime && $a['view'] === self::VIEW_CURRENT ) {
            echo ' <span class="fcrm-muted">' . esc_html( sprintf(
                /* translators: 1: number renewed, 2: year, 3: number not yet renewed, 4: number of Lifetime / Honorary */
                __( '— %1$s renewed for %2$d, %3$s not yet renewed, %4$s Lifetime / Honorary', 'my-iapsnj' ),
                number_format_i18n( $counts['renewed'] ),
                $year,
                number_format_i18n( $counts['pending'] ),
                number_format_i18n( $counts['comped'] )
            ) ) . '</span>';
        }
        echo '</p>';
        if ( $total > 0 ) {
            echo '<p><a class="button button-primary" href="' . esc_url( self::download_url( 'my_iapsnj_member_report_csv', $a ) ) . '">' . esc_html__( 'Export CSV', 'my-iapsnj' ) . '</a> '
                . '<a class="button" target="_blank" rel="noopener" href="' . esc_url( self::download_url( 'my_iapsnj_member_report_labels', $a ) ) . '">' . esc_html__( 'Generate Labels', 'my-iapsnj' ) . '</a></p>';
        } else {
            echo '<p class="fcrm-muted">' . esc_html__( 'No members match these filters.', 'my-iapsnj' ) . '</p></div>';
            return;
        }

        $heads = [ __( 'First Name', 'my-iapsnj' ), __( 'Last Name', 'my-iapsnj' ), __( 'Type', 'my-iapsnj' ), __( 'Joined', 'my-iapsnj' ), __( 'Last Payment', 'my-iapsnj' ) ];
        if ( ! $lifetime ) {
            $heads[] = __( 'Expires', 'my-iapsnj' );
            $heads[] = __( 'Renewal', 'my-iapsnj' );
        }
        $heads[] = __( 'Card', 'my-iapsnj' );
        $heads = array_merge( $heads, [ __( 'Street Address', 'my-iapsnj' ), __( 'City', 'my-iapsnj' ), __( 'State', 'my-iapsnj' ), __( 'Zip', 'my-iapsnj' ) ] );
        echo '<table class="widefat striped"><thead><tr>';
        foreach ( $heads as $head ) {
            echo '<th>' . esc_html( $head ) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ( $rows as $r ) {
            $p     = self::present( $r, $year, 'M j, Y' );
            $name  = static function ( string $value ) use ( $p ): string {
                return '<a href="' . esc_url( $p['crm_url'] ) . '">' . esc_html( $value !== '' ? $value : '—' ) . '</a>';
            };
            echo '<tr>'
                . '<td>' . $name( $p['first_name'] ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $name
                . '<td>' . $name( $p['last_name'] ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                . '<td>' . esc_html( $p['member_type'] ) . '</td>'
                . '<td>' . esc_html( $p['joined'] ) . '</td>'
                . '<td>' . esc_html( $p['last_payment'] ) . '</td>';
            if ( ! $lifetime ) {
                echo '<td>' . esc_html( $p['expires'] ) . '</td><td>' . esc_html( $p['status'] ) . '</td>';
            }
            echo '<td>' . esc_html( $p['card'] ) . '</td>'
                . '<td>' . esc_html( $p['street'] ) . '</td>'
                . '<td>' . esc_html( $p['city'] ) . '</td>'
                . '<td>' . esc_html( $p['state'] ) . '</td>'
                . '<td>' . esc_html( $p['zip'] ) . '</td>'
                . '</tr>';
        }
        echo '</tbody></table>';
        if ( $total > self::SCREEN_LIMIT ) {
            echo '<p class="description">' . esc_html( sprintf( /* translators: 1: rows shown, 2: total rows */ __( 'Showing the first %1$d of %2$d. The CSV and the labels have every member.', 'my-iapsnj' ), self::SCREEN_LIMIT, $total ) ) . '</p>';
        }
        echo '</div>';
    }

    private static function render_filters( array $a ): void {
        $lifetime = $a['report'] === self::REPORT_LIFETIME;
        $default  = self::default_year();
        $years    = array_unique( array_merge( [ $default - 1, $default, $default + 1 ], [ $a['year'] ] ) );
        sort( $years );
        ?>
        <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fcrm-section my-iapsnj-report-filters">
            <input type="hidden" name="page" value="<?php echo esc_attr( self::page_slug( $a['report'] ) ); ?>" />
            <?php if ( $a['view'] !== self::VIEW_CURRENT ) : ?>
                <input type="hidden" name="view" value="<?php echo esc_attr( $a['view'] ); ?>" />
            <?php endif; ?>
            <p>
                <?php if ( ! $lifetime ) : ?>
                    <label>
                        <?php esc_html_e( 'Renewal year', 'my-iapsnj' ); ?>
                        <select name="year">
                            <?php foreach ( $years as $y ) : ?>
                                <option value="<?php echo esc_attr( (string) $y ); ?>"<?php selected( $a['year'], $y ); ?>><?php echo esc_html( (string) $y ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    &nbsp;
                    <label><?php esc_html_e( 'Expires between', 'my-iapsnj' ); ?>
                        <input type="date" name="exp_from" value="<?php echo esc_attr( $a['exp_from'] ); ?>" />
                    </label>
                    <label><?php esc_html_e( 'and', 'my-iapsnj' ); ?>
                        <input type="date" name="exp_to" value="<?php echo esc_attr( $a['exp_to'] ); ?>" />
                    </label>
                    &nbsp;
                <?php endif; ?>
                <label><?php esc_html_e( 'Joined between', 'my-iapsnj' ); ?>
                    <input type="date" name="join_from" value="<?php echo esc_attr( $a['join_from'] ); ?>" />
                </label>
                <label><?php esc_html_e( 'and', 'my-iapsnj' ); ?>
                    <input type="date" name="join_to" value="<?php echo esc_attr( $a['join_to'] ); ?>" />
                </label>
            </p>
            <?php if ( ! $lifetime ) : ?>
                <p>
                    <strong><?php esc_html_e( 'Member types', 'my-iapsnj' ); ?></strong>
                    <?php foreach ( My_IAPSNJ_Schema::member_types() as $type ) : ?>
                        <label style="margin-left:12px">
                            <input type="checkbox" name="types[]" value="<?php echo esc_attr( $type ); ?>"<?php checked( ! $a['types'] || in_array( $type, $a['types'], true ) ); ?> />
                            <?php echo esc_html( $type ); ?>
                        </label>
                    <?php endforeach; ?>
                </p>
            <?php endif; ?>
            <p>
                <label><?php
                /* translators: %s: card tag slug, e.g. 2026cards */
                echo esc_html( sprintf( __( 'Membership card (tag %s)', 'my-iapsnj' ), My_IAPSNJ_Schema::card_tag_slug( My_IAPSNJ_Schema::card_year() ) ) ); ?>
                    <select name="card">
                        <option value=""><?php esc_html_e( 'All', 'my-iapsnj' ); ?></option>
                        <option value="sent"<?php selected( $a['card'], 'sent' ); ?>><?php esc_html_e( 'Sent', 'my-iapsnj' ); ?></option>
                        <option value="not_sent"<?php selected( $a['card'], 'not_sent' ); ?>><?php esc_html_e( 'Not sent', 'my-iapsnj' ); ?></option>
                    </select>
                </label>
            </p>
            <p>
                <label>
                    <input type="checkbox" name="address" value="1"<?php checked( $a['address'] ); ?> />
                    <?php esc_html_e( 'Hide members without a mailing address', 'my-iapsnj' ); ?>
                </label>
            </p>
            <p>
                <button type="submit" class="button button-primary"><?php esc_html_e( 'Apply Filters', 'my-iapsnj' ); ?></button>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::page_slug( $a['report'] ) ) ); ?>"><?php esc_html_e( 'Reset', 'my-iapsnj' ); ?></a>
            </p>
        </form>
        <?php
    }

    // -----------------------------------------------------------------------
    // Downloads
    // -----------------------------------------------------------------------

    /**
     * Nonce and capability check shared by both downloads; returns the
     * validated arguments of the report asked for.
     *
     * @return array<string,mixed>
     */
    private static function download_args(): array {
        check_ajax_referer( 'my_iapsnj_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'my-iapsnj' ), '', [ 'response' => 403 ] );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above
        $report = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( (string) $_GET['report'] ) ) : '';
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        return self::args( $report, self::request() );
    }

    /**
     * @return string[]
     */
    public static function csv_header( bool $lifetime ): array {
        $h = [
            __( 'First Name', 'my-iapsnj' ),
            __( 'Last Name', 'my-iapsnj' ),
            __( 'Membership Type', 'my-iapsnj' ),
            __( 'Member Number', 'my-iapsnj' ),
            __( 'Join Date', 'my-iapsnj' ),
            __( 'Last Payment Date', 'my-iapsnj' ),
        ];
        if ( ! $lifetime ) {
            $h[] = __( 'Expiration Date', 'my-iapsnj' );
            $h[] = __( 'Renewal', 'my-iapsnj' );
        }
        $h[] = __( 'Card', 'my-iapsnj' );
        return array_merge( $h, [
            __( 'Street Address', 'my-iapsnj' ),
            __( 'City', 'my-iapsnj' ),
            __( 'State', 'my-iapsnj' ),
            __( 'Zip', 'my-iapsnj' ),
        ] );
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
    public static function csv_row( array $p, bool $lifetime ): array {
        $cells = [ $p['first_name'], $p['last_name'], $p['member_type'], $p['member_number'], $p['joined'], $p['last_payment'] ];
        if ( ! $lifetime ) {
            $cells[] = $p['expires'];
            $cells[] = $p['status'];
        }
        $cells = array_merge( $cells, [ $p['card'], $p['street'], $p['city'], $p['state'] ] );
        $cells = array_map( [ 'My_IAPSNJ_Members', 'csv_cell' ], $cells );
        $cells[] = self::csv_zip( $p['zip'] );
        return $cells;
    }

    private static function handle_csv(): void {
        $a        = self::download_args();
        $lifetime = $a['report'] === self::REPORT_LIFETIME;

        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="iapsnj-' . $a['report'] . ( $lifetime ? '' : '-' . $a['view'] ) . '-' . wp_date( 'Ymd' ) . '.csv"' );
        header( 'X-Content-Type-Options: nosniff' );

        $fh = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ( ! $fh ) {
            exit;
        }
        fwrite( $fh, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 byte order mark, so Excel reads accents
        fputcsv( $fh, self::csv_header( $lifetime ), ',', '"', '' );
        $offset = 0;
        do {
            $rows = self::fetch( $a, self::CHUNK, $offset );
            foreach ( $rows as $r ) {
                fputcsv( $fh, self::csv_row( self::present( $r, $a['year'], 'm/d/Y' ), $lifetime ), ',', '"', '' );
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
                $pdf->add_label( self::label_lines( self::present( $r, $a['year'], 'm/d/Y' ) ) );
            }
            $off += self::CHUNK;
        } while ( count( $rows ) === self::CHUNK );
        $pdf->send( 'member-labels-' . wp_date( 'Ymd' ) . '.pdf' );
    }
}
