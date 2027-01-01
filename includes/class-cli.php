<?php
/**
 * My_IAPSNJ_CLI
 *
 * WP-CLI front end for the migration toolkit and schema helpers.
 *
 *   wp iapsnj census [--level-map=<map>]
 *   wp iapsnj migrate <step|all> [--dry-run] [--level-map=<map>] [--from-year=<y>]
 *                    [--order-statuses=<list>] [--order-tz=<utc|site>]
 *                    [--address-mode=<mode>] [--pmpro-fresh-days=<n>]
 *                    [--limit=<n>] [--report=<file>] [--no-create-contacts]
 *   wp iapsnj export-orders --file=<path>
 *   wp iapsnj verify-logins [--expected=<n>]
 *   wp iapsnj reconcile
 *   wp iapsnj crm-schema [--years=<from-to>]
 *   wp iapsnj expire [--dry-run] [--limit=<n>]
 *   wp iapsnj membership_schema [--apply] [--dir=<path>]
 *   wp iapsnj membership_backfill [--apply] [--dir=<path>] [--level-map=<map>]
 *   wp iapsnj membership_rollback --file=<path> [--apply]
 *   wp iapsnj offline-label --label=<text> [--instructions=<html>]
 *
 * Every migrate step supports --dry-run and prints a reviewable report; the
 * same steps are available from My IAPSNJ → Migration in wp-admin for sites
 * without shell access.
 */

defined( 'ABSPATH' ) || exit;

class My_IAPSNJ_CLI {

    public static function register(): void {
        if ( class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'iapsnj', self::class );
        }
    }

    /**
     * Phase 1 census: levels, orphaned level IDs, Honorary / Lifetime counts.
     *
     * ## OPTIONS
     *
     * [--level-map=<map>]
     * : PMPro level id → member type, e.g. "1:Regular,4:Associate,2:Lifetime,6:Honorary".
     *
     * [--format=<format>]
     * : table (default) or json.
     */
    public function census( $args, $assoc ) {
        $report = My_IAPSNJ_Migration::run( 'census', true, 0, 0, self::parse_args( $assoc ) );
        $this->print_report( $report, $assoc );
    }

    /**
     * Run a migration step (or all of them) with paging.
     *
     * ## OPTIONS
     *
     * <step>
     * : census | link_subscribers | consolidate_addresses | backfill_year_tags | migrate_comped | set_member_state | verify_logins | reconciliation | all
     *
     * [--dry-run]
     * : Report what would change without writing anything.
     *
     * [--level-map=<map>]
     * [--from-year=<year>]
     * [--order-statuses=<list>]
     * [--order-tz=<tz>]
     * [--address-mode=<mode>]
     * : prefer_recent (default) | prefer_acf | prefer_pmpro | fill_empty
     * [--pmpro-fresh-days=<n>]
     * [--include-zero]
     * [--no-create-contacts]
     * [--limit=<n>]
     * : Rows per page (default 200).
     * [--report=<file>]
     * : Write the full row-level report as JSON to this file.
     * [--format=<format>]
     */
    public function migrate( $args, $assoc ) {
        $step  = (string) ( $args[0] ?? '' );
        $steps = $step === 'all' ? My_IAPSNJ_Migration::STEPS : [ $step ];
        foreach ( $steps as $s ) {
            if ( ! in_array( $s, My_IAPSNJ_Migration::STEPS, true ) ) {
                WP_CLI::error( 'Unknown step: ' . $s . '. Valid: ' . implode( ', ', My_IAPSNJ_Migration::STEPS ) . ', all' );
            }
        }
        $dry     = ! empty( $assoc['dry-run'] );
        $limit   = max( 1, (int) ( $assoc['limit'] ?? 200 ) );
        $margs   = self::parse_args( $assoc );
        $reports = [];

        foreach ( $steps as $s ) {
            WP_CLI::log( sprintf( '== %s %s', $s, $dry ? '(dry run)' : '(APPLY)' ) );
            $agg = null;
            $offset = 0;
            do {
                $page = My_IAPSNJ_Migration::run( $s, $dry, $offset, $limit, $margs );
                if ( ! empty( $page['fatal'] ) ) {
                    WP_CLI::error( $page['fatal'] );
                }
                $agg    = My_IAPSNJ_Migration::merge_reports( $agg, $page );
                $offset = (int) $page['next_offset'];
                if ( ! empty( $page['total'] ) ) {
                    WP_CLI::log( sprintf( '   … %d / %d', min( $offset, (int) $page['total'] ), (int) $page['total'] ) );
                }
            } while ( ! empty( $page['has_more'] ) );
            $reports[ $s ] = $agg;
            $this->print_report( $agg, $assoc );
        }

        if ( ! empty( $assoc['report'] ) ) {
            file_put_contents( (string) $assoc['report'], wp_json_encode( $reports, JSON_PRETTY_PRINT ) );
            WP_CLI::success( 'Report written to ' . $assoc['report'] );
        }
    }

    /**
     * Export the full PMPro order history to CSV (the treasurer's record).
     *
     * ## OPTIONS
     *
     * --file=<path>
     * : Destination CSV path.
     */
    public function export_orders( $args, $assoc ) {
        $file = (string) ( $assoc['file'] ?? '' );
        if ( $file === '' ) {
            WP_CLI::error( '--file=<path> is required.' );
        }
        $result = My_IAPSNJ_Migration::export_orders_csv( $file );
        if ( is_wp_error( $result ) ) {
            WP_CLI::error( $result->get_error_message() );
        }
        WP_CLI::success( sprintf( '%d orders written to %s', (int) $result['rows'], $result['path'] ) );
    }

    /**
     * Verify every WordPress login survived: user_login, user_email, hashed password.
     *
     * ## OPTIONS
     *
     * [--expected=<n>]
     * : Expected user count (e.g. the production count at clone time).
     */
    public function verify_logins( $args, $assoc ) {
        $agg = null;
        $offset = 0;
        $margs = self::parse_args( $assoc );
        do {
            $page   = My_IAPSNJ_Migration::run( 'verify_logins', true, $offset, 500, $margs );
            $agg    = My_IAPSNJ_Migration::merge_reports( $agg, $page );
            $offset = (int) $page['next_offset'];
        } while ( ! empty( $page['has_more'] ) );
        $this->print_report( $agg, $assoc );
        $c = $agg['counts'];
        $bad = (int) $c['missing_login'] + (int) $c['invalid_email'] + (int) $c['unhashed_password'];
        if ( $bad > 0 ) {
            WP_CLI::error( sprintf( '%d login problem(s) found.', $bad ) );
        }
        if ( ! empty( $assoc['expected'] ) && (int) $assoc['expected'] !== (int) $c['users'] ) {
            WP_CLI::error( sprintf( 'Expected %d users, found %d.', (int) $assoc['expected'], (int) $c['users'] ) );
        }
        WP_CLI::success( sprintf( 'All %d logins intact.', (int) $c['users'] ) );
    }

    /**
     * Before/after reconciliation totals.
     */
    public function reconcile( $args, $assoc ) {
        $this->print_report( My_IAPSNJ_Migration::run( 'reconciliation', true, 0, 0, self::parse_args( $assoc ) ), $assoc );
    }

    /**
     * Create missing FluentCRM tags and custom fields.
     *
     * ## OPTIONS
     *
     * [--years=<range>]
     * : Paid-YYYY tags to create, e.g. 2024-2031 (default 2024 to current year + 5).
     */
    public function crm_schema( $args, $assoc ) {
        $range = (string) ( $assoc['years'] ?? ( '2024-' . ( (int) wp_date( 'Y' ) + 5 ) ) );
        $years = self::parse_year_range( $range );
        $r     = My_IAPSNJ_Schema::ensure_crm_schema( $years );
        WP_CLI::log( 'Tags created:   ' . ( $r['tags_created'] ? implode( ', ', $r['tags_created'] ) : '(none, all present)' ) );
        WP_CLI::log( 'Fields created: ' . ( $r['fields_created'] ? implode( ', ', $r['fields_created'] ) : '(none, all present)' ) );
        WP_CLI::success( 'CRM schema is complete.' );
    }

    /**
     * Format the phone numbers already in the CRM: contact Phone to E.164
     * (+19084152478), Work / Alternate phone to "+1 908-415-2478". Numbers
     * that cannot be read are listed and left alone.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Report what would change without writing anything.
     */
    public function phones( $args, $assoc ) {
        $dry = ! empty( $assoc['dry-run'] );
        $r   = My_IAPSNJ_Phone::normalize_contacts( $dry, PHP_INT_MAX );
        WP_CLI::log( sprintf( 'Checked: %d · To change: %d · Unreadable (left alone): %d', $r['checked'], $r['to_change'], $r['unreadable'] ) );
        foreach ( $r['samples'] as $s ) {
            WP_CLI::log( '  ' . $s );
        }
        foreach ( $r['unreadable_samples'] as $s ) {
            WP_CLI::log( '  ? ' . $s );
        }
        if ( $dry ) {
            WP_CLI::success( 'Dry run, nothing written.' );
        } else {
            WP_CLI::success( sprintf( 'Changed %d.', $r['changed'] ) );
        }
    }

    /**
     * Capitalise the names and addresses already in the CRM (first name,
     * last name, street, city, state) with the checkout's rule: "JOHN
     * MCDONALD, 12 MAIN ST APT 4B" → "John McDonald, 12 Main St Apt 4B".
     * Words typed in mixed case are kept. No automations fire.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Report what would change without writing anything.
     */
    public function capitalize( $args, $assoc ) {
        $dry = ! empty( $assoc['dry-run'] );
        $r   = My_IAPSNJ_Capitalization::normalize_contacts( $dry, PHP_INT_MAX );
        WP_CLI::log( sprintf( 'Checked: %d · To change: %d', $r['checked'], $r['to_change'] ) );
        foreach ( $r['samples'] as $s ) {
            WP_CLI::log( '  ' . $s );
        }
        if ( $dry ) {
            WP_CLI::success( 'Dry run, nothing written.' );
        } else {
            WP_CLI::success( sprintf( 'Changed %d.', $r['changed'] ) );
        }
    }

    /**
     * Expire lapsed memberships (Member-Active tag + WordPress role) and
     * activate members in good standing who lack them. The same job runs
     * daily by WP-Cron.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Report what would change without writing anything.
     *
     * [--limit=<n>]
     * : Change at most n contacts.
     */
    public function expire( $args, $assoc ) {
        $r = My_IAPSNJ_Membership::run_expirations( ! empty( $assoc['dry-run'] ), (int) ( $assoc['limit'] ?? 0 ) );
        WP_CLI::log( sprintf( 'Active: %d · Expired: %d · To expire: %d · To activate: %d', $r['active'], $r['expired'], $r['to_expire'], $r['to_activate'] ) );
        foreach ( $r['samples'] as $s ) {
            WP_CLI::log( '  ' . $s );
        }
        if ( $r['dry'] ) {
            WP_CLI::success( 'Dry run, nothing written.' );
        } else {
            WP_CLI::success( sprintf( 'Expired %d, activated %d, roles changed %d.', $r['expired_now'], $r['activated'], $r['roles_changed'] ) );
        }
    }

    /**
     * Set every linked contact's Member Number to its WordPress user ID
     * (fills empty values, replaces differing ones; replaced values are kept
     * in the my_iapsnj_member_number_legacy option).
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Report what would change without writing anything.
     */
    public function member_numbers( $args, $assoc ) {
        $r = My_IAPSNJ_Engine::backfill_member_numbers( ! empty( $assoc['dry-run'] ) );
        if ( ! empty( $r['error'] ) ) {
            WP_CLI::error( 'Member-number query failed: ' . $r['error'] );
        }
        WP_CLI::log( sprintf( 'Empty, to fill: %d · Different, to replace: %d · Contacts with no WordPress user (left empty): %d', $r['filled'], $r['corrected'], $r['unlinked'] ) );
        if ( $r['dry'] ) {
            WP_CLI::success( 'Dry run, nothing written.' );
        } else {
            WP_CLI::success( sprintf( 'Filled %d, replaced %d.', $r['filled'], $r['corrected'] ) );
        }
    }

    /**
     * Merge membership custom fields into the "Membership" group and retire
     * expiration_date and legacy_pmpro_level. Dry run by default. Apply
     * exports every retired value first and writes a rollback file.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Write the group merge and field removals. Without this flag the
     * command is a dry run.
     *
     * [--dir=<path>]
     * : Directory for the CSV of proposed changes, the expiration_date /
     * legacy_pmpro_level exports, and (on apply) the rollback file.
     */
    public function membership_schema( $args, $assoc ) {
        $apply = ! empty( $assoc['apply'] );
        $dir   = (string) ( $assoc['dir'] ?? My_IAPSNJ_Crm_Fields::default_dir( 'membership-schema' ) );
        $r     = My_IAPSNJ_Crm_Fields::run_schema( $apply, $dir );
        if ( ! empty( $r['error'] ) ) {
            WP_CLI::error( $r['error'] );
        }
        WP_CLI::log( sprintf(
            'Proposed changes: %d · Group moves: %d · Field definitions to remove: %d · Meta rows to remove: %d',
            (int) $r['changes'],
            (int) $r['group_moves'],
            (int) $r['removed_defs'],
            (int) $r['removed_meta']
        ) );
        WP_CLI::log( 'Changes CSV: ' . $r['csv'] );
        WP_CLI::log( 'Field definitions export: ' . $r['defs'] );
        foreach ( (array) $r['exports'] as $slug => $path ) {
            WP_CLI::log( 'Exported ' . $slug . ': ' . $path );
        }
        if ( ! $apply ) {
            WP_CLI::success( 'Dry run, nothing written to the CRM. Re-run with --apply to merge the group and remove the retired fields.' );
            return;
        }
        WP_CLI::log( 'Rollback file: ' . $r['rollback'] );
        WP_CLI::success( 'Membership group merged; expiration_date and legacy_pmpro_level removed.' );
    }

    /**
     * Backfill member_number, join_date, member_type and member_status.
     * Dry run by default. Writes a CSV of every proposed change. Apply
     * writes a rollback file of prior values. No emails or automations.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Write the backfill. Without this flag the command is a dry run.
     *
     * [--dir=<path>]
     * : Directory for the changes CSV, the PMPro level map, and (on apply)
     * the rollback file.
     *
     * [--level-map=<map>]
     * : Optional override of the built-in PMPro map
     * 1:Regular,2:Lifetime,4:Associate,6:Honorary.
     */
    public function membership_backfill( $args, $assoc ) {
        $apply = ! empty( $assoc['apply'] );
        $dir   = (string) ( $assoc['dir'] ?? My_IAPSNJ_Crm_Fields::default_dir( 'membership-backfill' ) );
        $margs = [];
        if ( ! empty( $assoc['level-map'] ) ) {
            $margs['level_map'] = My_IAPSNJ_Migration::parse_level_map( (string) $assoc['level-map'] );
        }
        $r = My_IAPSNJ_Crm_Fields::run_backfill( $apply, $dir, $margs );
        if ( ! empty( $r['error'] ) ) {
            WP_CLI::error( $r['error'] );
        }
        $c = $r['counts'];
        WP_CLI::log( sprintf(
            'Member numbers: %d · Join dates to fill: %d · Join dates to normalise: %d · Member types from FluentCart: %d · Member types from PMPro: %d · Member statuses: %d · Unmapped PMPro levels: %d · Members with no join-date source: %d',
            (int) $c['member_number'],
            (int) $c['join_date'],
            (int) $c['join_normalize'],
            (int) $c['member_type'],
            (int) $c['member_type_pmpro'],
            (int) $c['member_status'],
            (int) $c['unmapped_levels'],
            (int) $c['no_join_source']
        ) );
        WP_CLI::log( sprintf( 'Left to expiry job (still Member-Active, not expired by this backfill): %d', (int) ( $c['left_to_expiry'] ?? 0 ) ) );
        WP_CLI::log( sprintf(
            'Member-number dry count: fill %d, replace %d, unlinked %d',
            (int) $r['numbers']['filled'],
            (int) $r['numbers']['corrected'],
            (int) $r['numbers']['unlinked']
        ) );
        WP_CLI::log( 'Changes CSV: ' . $r['csv'] );
        WP_CLI::log( 'PMPro level map: ' . $r['level_map'] );
        if ( ! empty( $r['unmapped'] ) ) {
            WP_CLI::warning( 'Unmapped PMPro level ids: ' . wp_json_encode( $r['unmapped'] ) );
        }
        if ( ! $apply ) {
            WP_CLI::success( 'Dry run, nothing written. Re-run with --apply after reviewing the CSV.' );
            return;
        }
        WP_CLI::log( 'Rollback file: ' . $r['rollback'] );
        WP_CLI::success( sprintf( 'Applied %d field change(s).', (int) $r['changes'] ) );
    }

    /**
     * Restore values from a membership-schema or membership-backfill
     * rollback file. Dry run by default.
     *
     * ## OPTIONS
     *
     * --file=<path>
     * : Rollback JSON written by --apply.
     *
     * [--apply]
     * : Write the restored values.
     */
    public function membership_rollback( $args, $assoc ) {
        $file = (string) ( $assoc['file'] ?? '' );
        if ( $file === '' ) {
            WP_CLI::error( '--file=<path> is required.' );
        }
        $r = My_IAPSNJ_Crm_Fields::run_rollback( $file, ! empty( $assoc['apply'] ) );
        if ( ! empty( $r['error'] ) ) {
            WP_CLI::error( $r['error'] );
        }
        WP_CLI::log( sprintf( 'Kind: %s · Rows: %d', $r['kind'], (int) $r['restored'] ) );
        if ( ! empty( $r['dry'] ) ) {
            WP_CLI::success( 'Dry run, nothing written.' );
            return;
        }
        WP_CLI::success( 'Rollback applied.' );
    }

    /**
     * Rename FluentCart's offline payment method at checkout.
     *
     * ## OPTIONS
     *
     * --label=<text>
     * : e.g. "Pay by Check"
     *
     * [--instructions=<html>]
     * : Customer-facing instructions (mailing address, "write your member number on the memo line").
     */
    public function offline_label( $args, $assoc ) {
        $label = (string) ( $assoc['label'] ?? '' );
        if ( $label === '' ) {
            WP_CLI::error( '--label is required.' );
        }
        $r = My_IAPSNJ_Membership::apply_offline_labels( $label, (string) ( $assoc['instructions'] ?? '' ) );
        if ( is_wp_error( $r ) ) {
            WP_CLI::error( $r->get_error_message() );
        }
        WP_CLI::success( 'Offline payment method now labelled "' . $label . '".' );
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private static function parse_args( array $assoc ): array {
        $out = [];
        if ( ! empty( $assoc['level-map'] ) ) {
            $out['level_map'] = My_IAPSNJ_Migration::parse_level_map( (string) $assoc['level-map'] );
        }
        if ( ! empty( $assoc['from-year'] ) ) {
            $out['from_year'] = (int) $assoc['from-year'];
        }
        if ( ! empty( $assoc['order-statuses'] ) ) {
            $out['order_statuses'] = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['order-statuses'] ) ) ) );
        }
        if ( ! empty( $assoc['order-tz'] ) ) {
            $out['order_tz'] = (string) $assoc['order-tz'];
        }
        if ( ! empty( $assoc['address-mode'] ) ) {
            $out['address_mode'] = (string) $assoc['address-mode'];
        }
        if ( ! empty( $assoc['pmpro-fresh-days'] ) ) {
            $out['pmpro_fresh_days'] = (int) $assoc['pmpro-fresh-days'];
        }
        if ( isset( $assoc['include-zero'] ) ) {
            $out['include_zero'] = true;
        }
        if ( isset( $assoc['no-create-contacts'] ) ) {
            $out['create_missing_contacts'] = false;
        }
        if ( ! empty( $assoc['expected'] ) ) {
            $out['expected'] = (int) $assoc['expected'];
        }
        return $out;
    }

    private static function parse_year_range( string $range ): array {
        if ( preg_match( '/^(\d{4})\s*-\s*(\d{4})$/', trim( $range ), $m ) ) {
            return range( (int) $m[1], (int) $m[2] );
        }
        return array_values( array_filter( array_map( 'intval', explode( ',', $range ) ) ) );
    }

    private function print_report( array $report, array $assoc ): void {
        if ( ( $assoc['format'] ?? 'table' ) === 'json' ) {
            WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT ) );
            return;
        }
        $rows = [];
        foreach ( (array) ( $report['counts'] ?? [] ) as $k => $v ) {
            $rows[] = [ 'metric' => $k, 'value' => is_array( $v ) ? wp_json_encode( $v ) : (string) $v ];
        }
        if ( $rows ) {
            WP_CLI\Utils\format_items( 'table', $rows, [ 'metric', 'value' ] );
        }
        foreach ( (array) ( $report['sections'] ?? [] ) as $title => $table ) {
            if ( ! is_array( $table ) || ! $table ) {
                continue;
            }
            WP_CLI::log( '-- ' . $title );
            $first = reset( $table );
            if ( is_array( $first ) ) {
                WP_CLI\Utils\format_items( 'table', array_values( $table ), array_keys( $first ) );
            } else {
                foreach ( $table as $k => $v ) {
                    WP_CLI::log( sprintf( '   %s: %s', $k, is_array( $v ) ? wp_json_encode( $v ) : (string) $v ) );
                }
            }
        }
        $sample = (array) ( $report['rows'] ?? [] );
        if ( $sample ) {
            WP_CLI::log( sprintf( '-- sample rows (%d shown)', count( $sample ) ) );
            $first = reset( $sample );
            if ( is_array( $first ) ) {
                $flat = array_map( function ( $r ) {
                    foreach ( $r as $k => $v ) {
                        if ( is_array( $v ) ) {
                            $r[ $k ] = wp_json_encode( $v );
                        }
                    }
                    return $r;
                }, array_values( $sample ) );
                WP_CLI\Utils\format_items( 'table', $flat, array_keys( $first ) );
            }
        }
        foreach ( (array) ( $report['warnings'] ?? [] ) as $w ) {
            WP_CLI::warning( $w );
        }
        foreach ( (array) ( $report['errors'] ?? [] ) as $e ) {
            WP_CLI::warning( 'ERROR: ' . $e );
        }
    }
}
