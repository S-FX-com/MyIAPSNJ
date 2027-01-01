<?php
/**
 * My_IAPSNJ_Dates
 *
 * Every date helper the plugin uses, in one place, so the timezone rules
 * (audit item P1-4) are applied consistently:
 *
 *  - A calendar date *string* (paid_through = "2027-12-31") has no timezone.
 *    Round-trip it through UTC (strtotime + gmdate) so 12/31 stays 12/31 in
 *    every timezone. Never wp_date() it and never date() it.
 *  - A real instant (FluentCart created_at, a WP-Cron timestamp) is rendered
 *    in the site timezone with wp_date().
 *  - Bare date() is never used: it formats in the UTC process timezone and
 *    silently rolls a 12/31 expiration back to 12/30 west of Greenwich.
 */

defined( 'ABSPATH' ) || exit;

final class My_IAPSNJ_Dates {

    /**
     * Validate a Y-m-d string. Returns the canonical string or '' if invalid.
     */
    public static function ymd( $value ): string {
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return '';
        }
        $dt = \DateTime::createFromFormat( 'Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
        if ( $dt && $dt->format( 'Y-m-d' ) === $value ) {
            return $value;
        }
        $ts = strtotime( $value . ' UTC' );
        return $ts !== false ? gmdate( 'Y-m-d', $ts ) : '';
    }

    /**
     * A stored join date as Y-m-d. Accepts Y-m-d and US M/D/YYYY (with or
     * without leading zeros). Returns '' when the value cannot be read as a
     * real calendar date. Does not use strtotime(): "2/5/1992" must stay
     * 5 February, never 2 May.
     */
    public static function normalize_join_date( $value ): string {
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return '';
        }
        $strict = \DateTime::createFromFormat( 'Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
        if ( $strict && $strict->format( 'Y-m-d' ) === $value ) {
            return $value;
        }
        if ( preg_match( '/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $value, $m ) ) {
            $mo = (int) $m[1];
            $d  = (int) $m[2];
            $y  = (int) $m[3];
            if ( checkdate( $mo, $d, $y ) ) {
                return sprintf( '%04d-%02d-%02d', $y, $mo, $d );
            }
        }
        return '';
    }

    /**
     * Calendar date (site timezone) of a UTC MySQL DATETIME, or of a date
     * string that already starts with Y-m-d. '' when unreadable.
     */
    public static function mysql_to_ymd( $mysql, bool $utc = true ): string {
        $mysql = trim( (string) $mysql );
        if ( $mysql === '' || strpos( $mysql, '0000-00-00' ) === 0 ) {
            return '';
        }
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $mysql, $m ) && ! $utc ) {
            return self::ymd( $m[1] );
        }
        $ts = self::mysql_utc_to_ts( $mysql );
        if ( $ts <= 0 && preg_match( '/^(\d{4}-\d{2}-\d{2})/', $mysql, $m ) ) {
            return self::ymd( $m[1] );
        }
        return $ts > 0 ? wp_date( 'Y-m-d', $ts ) : '';
    }

    /**
     * Format a calendar date string for display. No timezone shift.
     */
    public static function ymd_display( $ymd, string $format = 'M j, Y' ): string {
        $ymd = self::ymd( $ymd );
        if ( $ymd === '' ) {
            return '';
        }
        $ts = strtotime( $ymd . ' 00:00:00 UTC' );
        return $ts !== false ? gmdate( $format, $ts ) : $ymd;
    }

    /**
     * Later of two Y-m-d strings ('' counts as "no date").
     */
    public static function ymd_max( $a, $b ): string {
        $a = self::ymd( $a );
        $b = self::ymd( $b );
        if ( $a === '' ) {
            return $b;
        }
        if ( $b === '' ) {
            return $a;
        }
        return strcmp( $a, $b ) >= 0 ? $a : $b;
    }

    /**
     * Convert a MySQL DATETIME stored in UTC (FluentCart convention) to a
     * Unix timestamp. Returns 0 when unparseable.
     */
    public static function mysql_utc_to_ts( $mysql ): int {
        $mysql = trim( (string) $mysql );
        if ( $mysql === '' || $mysql === '0000-00-00 00:00:00' ) {
            return 0;
        }
        $ts = strtotime( $mysql . ' UTC' );
        return $ts !== false ? (int) $ts : 0;
    }

    /**
     * Render a UTC MySQL DATETIME in the site timezone.
     */
    public static function mysql_utc_display( $mysql, string $format = 'M j, Y' ): string {
        $ts = self::mysql_utc_to_ts( $mysql );
        return $ts > 0 ? wp_date( $format, $ts ) : '';
    }

    /**
     * Whole days elapsed since a UTC MySQL DATETIME.
     */
    public static function days_since_utc( $mysql ): int {
        $ts = self::mysql_utc_to_ts( $mysql );
        if ( $ts <= 0 ) {
            return 0;
        }
        return (int) floor( ( time() - $ts ) / DAY_IN_SECONDS );
    }

    /**
     * Calendar year (site timezone) of a Unix timestamp.
     */
    public static function year_of_ts( int $ts ): int {
        return (int) wp_date( 'Y', $ts );
    }

    /**
     * Current date in the site timezone as Y-m-d.
     */
    public static function today(): string {
        return wp_date( 'Y-m-d' );
    }

    /**
     * Current UTC MySQL DATETIME (for our own table columns).
     */
    public static function now_utc(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    /**
     * True when the calendar date is strictly before today (site timezone).
     */
    public static function is_past( $ymd ): bool {
        $ymd = self::ymd( $ymd );
        return $ymd !== '' && strcmp( $ymd, self::today() ) < 0;
    }

    /**
     * Normalise a "MM-DD" renewal-season cutover ('10-01' when invalid).
     */
    public static function month_day( $value, string $default = '10-01' ): string {
        $value = trim( (string) $value );
        if ( preg_match( '/^(\d{1,2})-(\d{1,2})$/', $value, $m ) ) {
            $mo = (int) $m[1];
            $d  = (int) $m[2];
            if ( $mo >= 1 && $mo <= 12 && $d >= 1 && $d <= 31 ) {
                return sprintf( '%02d-%02d', $mo, $d );
            }
        }
        return $default;
    }

    /**
     * The one-year membership term a payment buys (the client's rule):
     *
     *   paid before the renewal-season cutover (default Oct 1) → through
     *   Dec 31 of the payment year; paid on/after it → through Dec 31 of the
     *   NEXT year.
     *
     *   2026-09-24 → 2026-12-31 (Paid-2026)
     *   2026-10-01 → 2027-12-31 (Paid-2027)
     *
     * @param string $as_of   Payment date, Y-m-d in the site timezone ('' = today)
     * @param string $cutover "MM-DD"
     * @return array{base_year:int, years:int[], paid_through:string}
     */
    public static function membership_term( string $as_of, string $cutover = '10-01' ): array {
        $as_of = self::ymd( $as_of ) ?: self::today();
        $year  = (int) substr( $as_of, 0, 4 );
        if ( strcmp( substr( $as_of, 5 ), self::month_day( $cutover ) ) >= 0 ) {
            $year++;
        }
        return [
            'base_year'    => $year,
            'years'        => [ $year ],
            'paid_through' => $year . '-12-31',
        ];
    }
}
