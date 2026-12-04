<?php
/**
 * My_IAPSNJ_Freshly_Paid
 *
 * Reports → Freshly Paid: the members whose membership payment was
 * applied in the last 7, 15 or 30 days, with a CSV of their mailing address
 * for a label mail merge.
 *
 * A "payment" is a membership order the plugin applied to the CRM (the
 * _my_iapsnj_applied order meta, written by My_IAPSNJ_Membership), whatever
 * the method: card, check, cash, Venmo. The moment that counts is applied_at
 * (when the payment was confirmed on the site, not a back-dated deposit date),
 * so a payment entered today is on the list today. Fully refunded orders are
 * left out. One row per member (their newest payment in the window); the
 * name and address are read from the member's FluentCRM contact.
 *
 * The window starts at midnight (site time) N days ago, so a report run on
 * Monday for 7 days includes last Monday's payments.
 *
 * Card sent: the one write on this screen. Selected members get the tag
 * YYYYcards (My_IAPSNJ_Schema::card_tag_slug(), the current year) on their
 * FluentCRM contact so the mailing of the membership cards can be tracked;
 * only members on the list shown can be tagged, and nothing is ever removed
 * (remove a tag in FluentCRM). The Card column and the Sent / Not sent filter
 * read it; the CSV and the labels follow the filter.
 *
 * CSV (freshlypaid-YYYYMMDDHHMM.csv): First Name, Last Name, Street Address,
 * City, State, Zip. State is the USPS two-letter code for a US address.
 * Generate Labels: the same members as an Avery 5160 label PDF
 * (My_IAPSNJ_Label_Pdf, lines as in My_IAPSNJ_Member_Reports::label_lines()).
 */

defined( 'ABSPATH' ) || exit;

final class My_IAPSNJ_Freshly_Paid {

    const WINDOWS        = [ 7, 15, 30 ];
    const DEFAULT_WINDOW = 7;
    const SCREEN_LIMIT   = 500;
    /** Orders older than this are never scanned (a check can wait weeks for its deposit). */
    const SCAN_DAYS      = 400;
    const SCAN_LIMIT     = 20000;

    // -----------------------------------------------------------------------
    // Hooks
    // -----------------------------------------------------------------------

    public static function register_hooks(): void {
        add_action( 'wp_ajax_my_iapsnj_freshly_paid_csv', static function () {
            self::handle_csv();
        } );
        add_action( 'wp_ajax_my_iapsnj_freshly_paid_labels', static function () {
            self::handle_labels();
        } );
        add_action( 'wp_ajax_my_iapsnj_freshly_paid_tag_cards', static function () {
            self::handle_tag_cards();
        } );
    }

    // -----------------------------------------------------------------------
    // Data
    // -----------------------------------------------------------------------

    /**
     * 7, 15 or 30 (anything else is 7).
     *
     * @param mixed $value
     */
    public static function normalize_window( $value ): int {
        $days = (int) $value;
        return in_array( $days, self::WINDOWS, true ) ? $days : self::DEFAULT_WINDOW;
    }

    /**
     * 'sent', 'not_sent' or '' (all).
     *
     * @param mixed $value
     */
    public static function normalize_card( $value ): string {
        $value = is_scalar( $value ) ? (string) $value : '';
        return in_array( $value, [ 'sent', 'not_sent' ], true ) ? $value : '';
    }

    /**
     * First day of the window, Y-m-d in the site timezone.
     */
    public static function since_ymd( int $days ): string {
        return wp_date( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
    }

    /**
     * Members who paid in the window, by last name.
     *
     * Each row: id (contact), first_name, last_name, email, street, city,
     * state (USPS code for a US address), zip, has_address, member_type,
     * member_number, paid_on (Y-m-d, site time), method (label), amount,
     * order_id, order_url, crm_url, card_sent (this year's card tag).
     *
     * @param string $card '' (all), 'sent' or 'not_sent'
     * @return array<int,array<string,mixed>>
     */
    public static function rows( int $days, string $card = '' ): array {
        if ( ! My_IAPSNJ_Membership::is_available() ) {
            return [];
        }
        $days     = self::normalize_window( $days );
        $midnight = ( new DateTimeImmutable( self::since_ymd( $days ) . ' 00:00:00', wp_timezone() ) )->getTimestamp();
        $latest   = self::latest_payments( $midnight );
        if ( ! $latest ) {
            return [];
        }

        $contacts = self::contacts( array_keys( $latest ) );
        $fields   = My_IAPSNJ_Members::lookup_fields( array_keys( $contacts ) );
        $sent     = My_IAPSNJ_Members::ids_with_tag( array_keys( $contacts ), My_IAPSNJ_Members::card_tag_id( My_IAPSNJ_Schema::card_year() ) );
        $card     = self::normalize_card( $card );
        $rows     = [];
        foreach ( $latest as $subscriber_id => $pay ) {
            $c = $contacts[ $subscriber_id ] ?? null;
            if ( ! $c ) {
                continue; // contact deleted since
            }
            $country = (string) $c['country'];
            $street  = trim( (string) $c['address_line_1'] . ' ' . (string) $c['address_line_2'] );
            $city    = trim( (string) $c['city'] );
            $zip     = trim( (string) $c['postal_code'] );
            $is_sent = isset( $sent[ (int) $subscriber_id ] );
            if ( ( $card === 'sent' && ! $is_sent ) || ( $card === 'not_sent' && $is_sent ) ) {
                continue;
            }
            $rows[]  = [
                'id'            => (int) $subscriber_id,
                'first_name'    => trim( (string) $c['first_name'] ),
                'last_name'     => trim( (string) $c['last_name'] ),
                'email'         => (string) $c['email'],
                'street'        => $street,
                'city'          => $city,
                'state'         => My_IAPSNJ_States::code( (string) $c['state'], $country ),
                'zip'           => $zip,
                'has_address'   => $street !== '' && $city !== '' && $zip !== '',
                'member_type'   => (string) $pay['member_type'],
                'member_number' => (string) ( $fields[ $subscriber_id ][ My_IAPSNJ_Schema::FIELD_MEMBER_NUMBER ] ?? '' ),
                'paid_on'       => wp_date( 'Y-m-d', $pay['ts'] ),
                'method'        => My_IAPSNJ_Payments::label( (string) $pay['payment'] ),
                'amount'        => My_IAPSNJ_Membership::format_money( (int) $pay['total_cents'], (string) $pay['currency'] ),
                'order_id'      => (int) $pay['order_id'],
                'order_url'     => My_IAPSNJ_Members::order_url( (int) $pay['order_id'] ),
                'crm_url'       => My_IAPSNJ_Members::crm_url( (int) $subscriber_id ),
                'card_sent'     => $is_sent,
            ];
        }
        usort( $rows, static function ( array $a, array $b ): int {
            return strcasecmp( $a['last_name'] . ' ' . $a['first_name'], $b['last_name'] . ' ' . $b['first_name'] );
        } );
        return $rows;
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

    /**
     * Name and address of contacts.
     *
     * @param int[] $ids
     * @return array<int,array<string,string>>
     */
    private static function contacts( array $ids ): array {
        global $wpdb;
        $ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
        if ( ! $ids ) {
            return [];
        }
        $t   = My_IAPSNJ_Members::tables();
        $out = [];
        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, first_name, last_name, email, address_line_1, address_line_2, city, state, postal_code, country
                 FROM {$t['subs']} WHERE id IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
                $chunk
            ), ARRAY_A );
            foreach ( (array) $rows as $r ) {
                $out[ (int) $r['id'] ] = array_map( 'strval', $r );
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Screen
    // -----------------------------------------------------------------------

    /**
     * Page body (below the page title).
     */
    public static function render(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter and result notice
        $days = self::normalize_window( isset( $_GET['days'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['days'] ) ) : '' );
        $card = self::normalize_card( isset( $_GET['card'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['card'] ) ) : '' );
        $done = isset( $_GET['carded'] ) ? max( 0, (int) $_GET['carded'] ) : -1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $base  = admin_url( 'admin.php?page=my-iapsnj-freshly-paid' );
        $since = My_IAPSNJ_Dates::ymd_display( self::since_ymd( $days ) );
        $tag   = My_IAPSNJ_Schema::card_tag_slug( My_IAPSNJ_Schema::card_year() );

        if ( ! My_IAPSNJ_Membership::is_available() ) {
            echo '<div class="fcrm-section"><p>' . esc_html__( 'FluentCart is not active, so there are no payments to list.', 'my-iapsnj' ) . '</p></div>';
            return;
        }
        if ( $done >= 0 ) {
            echo '<div class="notice notice-' . ( $done > 0 ? 'success' : 'warning' ) . ' is-dismissible"><p>'
                . esc_html( $done > 0
                    ? sprintf( /* translators: 1: number of members, 2: tag slug */ _n( '%1$s member marked card sent (tag %2$s).', '%1$s members marked card sent (tag %2$s).', $done, 'my-iapsnj' ), number_format_i18n( $done ), $tag )
                    : __( 'No members were selected.', 'my-iapsnj' ) )
                . '</p></div>';
        }
        $rows    = self::rows( $days, $card );
        $missing = count( array_filter( $rows, static function ( array $r ): bool {
            return ! $r['has_address'];
        } ) );

        echo '<p class="description">' . esc_html__( 'Members whose membership payment (card, check, cash or Venmo) reached the site in the last 7, 15 or 30 days. Export the mailing addresses as a CSV or print them as labels for a mailing.', 'my-iapsnj' ) . '</p>';
        echo '<ul class="subsubsub">';
        foreach ( self::WINDOWS as $i => $window ) {
            echo '<li><a href="' . esc_url( self::screen_url( $window, $card ) ) . '"' . ( $window === $days ? ' class="current" aria-current="page"' : '' ) . '>'
                . esc_html( sprintf( /* translators: %d: number of days */ _n( 'Last %d day', 'Last %d days', $window, 'my-iapsnj' ), $window ) )
                . '</a>' . ( $i < count( self::WINDOWS ) - 1 ? ' |' : '' ) . '</li> ';
        }
        echo '</ul><br class="clear" />';
        echo '<ul class="subsubsub">';
        $cards = [ '' => __( 'All', 'my-iapsnj' ), 'sent' => __( 'Card sent', 'my-iapsnj' ), 'not_sent' => __( 'Card not sent', 'my-iapsnj' ) ];
        $n     = 0;
        foreach ( $cards as $value => $label ) {
            echo '<li><a href="' . esc_url( self::screen_url( $days, $value ) ) . '"' . ( $value === $card ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>' . ( ++$n < count( $cards ) ? ' |' : '' ) . '</li> ';
        }
        echo '</ul><br class="clear" />';

        echo '<div class="fcrm-section">';
        echo '<p><strong>' . esc_html( sprintf( /* translators: 1: number of members, 2: first day of the window */ _n( '%1$s member paid since %2$s.', '%1$s members paid since %2$s.', count( $rows ), 'my-iapsnj' ), number_format_i18n( count( $rows ) ), $since ) ) . '</strong> ';
        if ( $rows ) {
            echo '<a class="button button-primary" href="' . esc_url( self::export_url( $days, 'my_iapsnj_freshly_paid_csv', $card ) ) . '">' . esc_html__( 'Export CSV', 'my-iapsnj' ) . '</a> '
                . '<a class="button" target="_blank" rel="noopener" href="' . esc_url( self::export_url( $days, 'my_iapsnj_freshly_paid_labels', $card ) ) . '">' . esc_html__( 'Generate Labels', 'my-iapsnj' ) . '</a>';
        }
        echo '</p>';
        if ( $missing ) {
            echo '<p class="fcrm-error">' . esc_html( sprintf( /* translators: %d: number of members */ _n( '%d member has no complete mailing address (street, city and zip). Their label row in the CSV will be incomplete; add the address in FluentCRM first.', '%d members have no complete mailing address (street, city and zip). Their label rows in the CSV will be incomplete; add the addresses in FluentCRM first.', $missing, 'my-iapsnj' ), $missing ) ) . '</p>';
        }
        if ( ! $rows ) {
            echo '<p class="fcrm-muted">' . esc_html__( 'No membership payments in this period.', 'my-iapsnj' ) . '</p></div>';
            return;
        }

        $shown = array_slice( $rows, 0, self::SCREEN_LIMIT );
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" id="my-iapsnj-card-form">';
        echo '<input type="hidden" name="action" value="my_iapsnj_freshly_paid_tag_cards" />'
            . '<input type="hidden" name="nonce" value="' . esc_attr( wp_create_nonce( 'my_iapsnj_nonce' ) ) . '" />'
            . '<input type="hidden" name="days" value="' . esc_attr( (string) $days ) . '" />'
            . '<input type="hidden" name="card" value="' . esc_attr( $card ) . '" />';
        echo '<p><button type="submit" class="button" id="my-iapsnj-card-submit" disabled>' . esc_html( sprintf( /* translators: %s: tag slug */ __( 'Mark selected as card sent (tag %s)', 'my-iapsnj' ), $tag ) ) . '</button> '
            . '<span class="description">' . esc_html__( 'Adds the tag to the selected members in FluentCRM. To undo, remove the tag there.', 'my-iapsnj' ) . '</span></p>';

        echo '<table class="widefat striped"><thead><tr>';
        echo '<td class="check-column"><input type="checkbox" id="my-iapsnj-card-all" aria-label="' . esc_attr__( 'Select all', 'my-iapsnj' ) . '" /></td>';
        foreach ( [ __( 'Name', 'my-iapsnj' ), __( 'Member #', 'my-iapsnj' ), __( 'Type', 'my-iapsnj' ), __( 'Paid', 'my-iapsnj' ), __( 'Method', 'my-iapsnj' ), __( 'Amount', 'my-iapsnj' ), __( 'Card', 'my-iapsnj' ), __( 'Mailing address', 'my-iapsnj' ) ] as $head ) {
            echo '<th>' . esc_html( $head ) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ( $shown as $r ) {
            $address = trim( $r['street'] . ', ' . $r['city'] . ', ' . trim( $r['state'] . ' ' . $r['zip'] ), ' ,' );
            echo '<tr>'
                . '<th scope="row" class="check-column"><input type="checkbox" class="my-iapsnj-card-pick" name="ids[]" value="' . esc_attr( (string) $r['id'] ) . '" /></th>'
                . '<td><a href="' . esc_url( $r['crm_url'] ) . '">' . esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ?: $r['email'] ) . '</a></td>'
                . '<td>' . esc_html( $r['member_number'] !== '' ? $r['member_number'] : '—' ) . '</td>'
                . '<td>' . esc_html( $r['member_type'] ) . '</td>'
                . '<td><a href="' . esc_url( $r['order_url'] ) . '">' . esc_html( My_IAPSNJ_Dates::ymd_display( $r['paid_on'] ) ) . '</a></td>'
                . '<td>' . esc_html( $r['method'] ) . '</td>'
                . '<td>' . esc_html( html_entity_decode( $r['amount'], ENT_QUOTES, 'UTF-8' ) ) . '</td>'
                . '<td>' . ( $r['card_sent'] ? '<span class="fcrm-badge">' . esc_html__( 'Sent', 'my-iapsnj' ) . '</span>' : '<span class="fcrm-muted">' . esc_html__( 'Not sent', 'my-iapsnj' ) . '</span>' ) . '</td>'
                . '<td>' . ( $r['has_address'] ? esc_html( $address ) : '<span class="fcrm-badge fcrm-badge-warn">' . esc_html__( 'Incomplete', 'my-iapsnj' ) . '</span> ' . esc_html( $address ) ) . '</td>'
                . '</tr>';
        }
        echo '</tbody></table></form>';
        if ( count( $rows ) > self::SCREEN_LIMIT ) {
            echo '<p class="description">' . esc_html( sprintf( /* translators: 1: rows shown, 2: total rows */ __( 'Showing the first %1$d of %2$d. The CSV and the labels have every member.', 'my-iapsnj' ), self::SCREEN_LIMIT, count( $rows ) ) ) . '</p>';
        }
        echo '</div>';
        echo '<script>(function(){var f=document.getElementById("my-iapsnj-card-form");if(!f){return;}var all=document.getElementById("my-iapsnj-card-all"),b=document.getElementById("my-iapsnj-card-submit"),p=f.querySelectorAll(".my-iapsnj-card-pick");function u(){var n=0;for(var i=0;i<p.length;i++){if(p[i].checked){n++;}}b.disabled=n===0;}all.addEventListener("change",function(){for(var i=0;i<p.length;i++){p[i].checked=all.checked;}u();});for(var i=0;i<p.length;i++){p[i].addEventListener("change",u);}}());</script>';
    }

    /**
     * Screen URL for a window and card filter.
     */
    private static function screen_url( int $days, string $card ): string {
        return add_query_arg( array_filter( [ 'days' => $days, 'card' => $card ] ), admin_url( 'admin.php?page=my-iapsnj-freshly-paid' ) );
    }

    // -----------------------------------------------------------------------
    // CSV
    // -----------------------------------------------------------------------

    private static function export_url( int $days, string $action = 'my_iapsnj_freshly_paid_csv', string $card = '' ): string {
        return add_query_arg(
            array_filter( [
                'action' => $action,
                'nonce'  => wp_create_nonce( 'my_iapsnj_nonce' ),
                'days'   => $days,
                'card'   => $card,
            ] ),
            admin_url( 'admin-ajax.php' )
        );
    }

    /**
     * freshlypaid-YYYYMMDDHHMM.csv (site time).
     */
    public static function csv_filename(): string {
        return 'freshlypaid-' . wp_date( 'YmdHi' ) . '.csv';
    }

    /**
     * @return string[]
     */
    public static function csv_header(): array {
        return [
            __( 'First Name', 'my-iapsnj' ),
            __( 'Last Name', 'my-iapsnj' ),
            __( 'Street Address', 'my-iapsnj' ),
            __( 'City', 'my-iapsnj' ),
            __( 'State', 'my-iapsnj' ),
            __( 'Zip', 'my-iapsnj' ),
        ];
    }

    /**
     * @param array<string,mixed> $row a rows() row
     * @return string[]
     */
    public static function csv_row( array $row ): array {
        return [ $row['first_name'], $row['last_name'], $row['street'], $row['city'], $row['state'], $row['zip'] ];
    }

    /**
     * Give the selected members this year's card tag, then back to the screen.
     * Only members on the list for the window (and filter) being viewed are
     * accepted; anything else posted is ignored.
     */
    private static function handle_tag_cards(): void {
        check_ajax_referer( 'my_iapsnj_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'my-iapsnj' ), '', [ 'response' => 403 ] );
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above
        $days = self::normalize_window( isset( $_POST['days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['days'] ) ) : '' );
        $card = self::normalize_card( isset( $_POST['card'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['card'] ) ) : '' );
        $ids  = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_values( array_unique( array_filter( array_map( 'intval', wp_unslash( $_POST['ids'] ) ) ) ) ) : [];
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $done = 0;
        if ( $ids ) {
            $allowed = array_flip( array_map( static function ( array $r ): int {
                return (int) $r['id'];
            }, self::rows( $days ) ) );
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
        wp_safe_redirect( add_query_arg( array_filter( [ 'days' => $days, 'card' => $card, 'carded' => $done ], static function ( $v ) {
            return $v !== '';
        } ), admin_url( 'admin.php?page=my-iapsnj-freshly-paid' ) ) );
        exit;
    }

    private static function handle_labels(): void {
        check_ajax_referer( 'my_iapsnj_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'my-iapsnj' ), '', [ 'response' => 403 ] );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above
        $days = self::normalize_window( isset( $_GET['days'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['days'] ) ) : '' );
        $card = self::normalize_card( isset( $_GET['card'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['card'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above
        $pdf  = new My_IAPSNJ_Label_Pdf();
        foreach ( self::rows( $days, $card ) as $row ) {
            $pdf->add_label( My_IAPSNJ_Member_Reports::label_lines( $row ) );
        }
        $pdf->send( 'freshlypaid-labels-' . wp_date( 'YmdHi' ) . '.pdf' );
    }

    private static function handle_csv(): void {
        check_ajax_referer( 'my_iapsnj_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'my-iapsnj' ), '', [ 'response' => 403 ] );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above
        $days = self::normalize_window( isset( $_GET['days'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['days'] ) ) : '' );
        $card = self::normalize_card( isset( $_GET['card'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['card'] ) ) : '' );
        $rows = self::rows( $days, $card );

        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="' . self::csv_filename() . '"' );
        header( 'X-Content-Type-Options: nosniff' );

        $fh = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ( ! $fh ) {
            exit;
        }
        fwrite( $fh, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 byte order mark, so Excel reads accents
        fputcsv( $fh, self::csv_header(), ',', '"', '' );
        foreach ( $rows as $row ) {
            fputcsv( $fh, array_map( [ 'My_IAPSNJ_Members', 'csv_cell' ], self::csv_row( $row ) ), ',', '"', '' );
        }
        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }
}
