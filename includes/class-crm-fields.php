<?php
/**
 * My_IAPSNJ_Crm_Fields
 *
 * Membership custom fields and the Member Status ↔ tag mapping.
 *
 * One-time work (group merge, field removal, historical backfill) is a
 * WP-CLI command with a dry run by default. Ongoing work (join date when
 * empty, member type from the latest paid order, status/tag reconcile)
 * runs from payment hooks and the daily job.
 *
 * Direct table writes are used for backfills so FluentCRM automations,
 * funnels and emails do not fire.
 */

defined( 'ABSPATH' ) || exit;

use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Models\Tag;

class My_IAPSNJ_Crm_Fields {

    /** @var bool Guard against status ↔ tag sync looping. */
    private static bool $syncing = false;

    /** @var string Last PMPro join-date SQL error, '' when the last lookup succeeded. */
    private static string $join_sql_error = '';

    const TAG_OBJECT = 'FluentCrm\\App\\Models\\Tag';

    public static function register_hooks(): void {
        add_action( 'fluent_crm/contact_updated', [ self::class, 'on_contact_saved' ], 40 );
        add_action( 'fluentcrm_contact_updated', [ self::class, 'on_contact_saved' ], 40 );
        add_action( 'fluent_crm/contact_custom_data_updated', [ self::class, 'on_contact_saved' ], 40 );
        add_action( 'fluentcrm_contact_custom_data_updated', [ self::class, 'on_contact_saved' ], 40 );
        add_action( 'fluent_crm/contact_added_to_tags', [ self::class, 'on_tags_added' ], 20, 2 );
        add_action( 'fluent_crm/contact_removed_from_tags', [ self::class, 'on_tags_removed' ], 20, 2 );
        add_action( 'fluentcrm_contact_added_to_tags', [ self::class, 'on_tags_added_legacy' ], 20, 2 );
        add_action( 'fluentcrm_contact_removed_from_tags', [ self::class, 'on_tags_removed_legacy' ], 20, 2 );
    }

    /**
     * @param mixed $tag_ids
     * @param mixed $subscriber
     */
    public static function on_tags_added_legacy( $tag_ids, $subscriber ): void {
        self::on_tags_added( $subscriber, $tag_ids );
    }

    /**
     * @param mixed $tag_ids
     * @param mixed $subscriber
     */
    public static function on_tags_removed_legacy( $tag_ids, $subscriber ): void {
        self::on_tags_removed( $subscriber, $tag_ids );
    }

    // -----------------------------------------------------------------------
    // Silent custom-field storage
    // -----------------------------------------------------------------------

    /**
     * All custom-field rows for one slug, keyed by subscriber id.
     * Each value is a list of [ id, value ] so duplicates can be cleaned.
     *
     * @return array<int,array<int,array{id:int,value:string}>>
     */
    public static function meta_rows( string $slug ): array {
        global $wpdb;
        $meta = $wpdb->prefix . 'fc_subscriber_meta';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, subscriber_id, `value` FROM {$meta} WHERE object_type = 'custom_field' AND `key` = %s ORDER BY id ASC",
            $slug
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $out[ (int) $r['subscriber_id'] ][] = [
                'id'    => (int) $r['id'],
                'value' => (string) $r['value'],
            ];
        }
        return $out;
    }

    /**
     * First stored value of a slug on a contact ('' when none).
     */
    public static function meta_value( int $subscriber_id, string $slug ): string {
        global $wpdb;
        $meta = $wpdb->prefix . 'fc_subscriber_meta';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $v = $wpdb->get_var( $wpdb->prepare(
            "SELECT `value` FROM {$meta} WHERE subscriber_id = %d AND object_type = 'custom_field' AND `key` = %s ORDER BY id ASC LIMIT 1",
            $subscriber_id,
            $slug
        ) );
        return $v === null ? '' : (string) $v;
    }

    /**
     * Write one custom field with a direct table write (no FluentCRM events).
     * Empty string deletes every row for that slug. Duplicate rows are
     * collapsed to one.
     *
     * @return array{old:string,wrote:bool,dupes:int}
     */
    public static function write_meta( int $subscriber_id, string $slug, string $value ): array {
        global $wpdb;
        $meta = $wpdb->prefix . 'fc_subscriber_meta';
        $now  = current_time( 'mysql', true );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id, `value` FROM {$meta} WHERE subscriber_id = %d AND object_type = 'custom_field' AND `key` = %s ORDER BY id ASC",
            $subscriber_id,
            $slug
        ) );
        $old   = $rows ? trim( (string) $rows[0]->value ) : '';
        $dupes = max( 0, count( $rows ) - 1 );
        $value = trim( $value );
        if ( $value === '' ) {
            foreach ( $rows as $row ) {
                $wpdb->delete( $meta, [ 'id' => (int) $row->id ] );
            }
            return [ 'old' => $old, 'wrote' => (bool) $rows, 'dupes' => $dupes ];
        }
        if ( ! $rows ) {
            $wpdb->insert( $meta, [
                'subscriber_id' => $subscriber_id,
                'created_by'    => 0,
                'object_type'   => 'custom_field',
                'key'           => $slug,
                'value'         => $value,
                'created_at'    => $now,
                'updated_at'    => $now,
            ] );
            return [ 'old' => '', 'wrote' => true, 'dupes' => 0 ];
        }
        $changed = $old !== $value || $dupes > 0;
        if ( $old !== $value ) {
            $wpdb->update( $meta, [ 'value' => $value, 'updated_at' => $now ], [ 'id' => (int) $rows[0]->id ] );
        }
        foreach ( array_slice( $rows, 1 ) as $dupe ) {
            $wpdb->delete( $meta, [ 'id' => (int) $dupe->id ] );
        }
        // phpcs:enable
        return [ 'old' => $old, 'wrote' => $changed, 'dupes' => $dupes ];
    }

    // -----------------------------------------------------------------------
    // Member Status ↔ tags
    // -----------------------------------------------------------------------

    /**
     * Status / tag mapping implemented by this plugin:
     *
     *   Deceased  status Deceased + tag Deceased. Wins over everything.
     *             Set only by hand (status or tag); the other is kept in
     *             sync. Automation never overwrites it, never reactivates
     *             and never expires the contact.
     *   Lifetime  member_type Lifetime (or Lifetime tag): status Lifetime,
     *             Lifetime tag, Member-Active. Never expires.
     *   Active    in good standing (paid_through, or Honorary): status
     *             Active, Member-Active, Former Member removed.
     *   Inactive  lapsed member, or Former Member tag: status Inactive,
     *             Former Member, Member-Active removed.
     *
     * Honorary has no status of its own: a living Honorary member is Active.
     *
     * @param array<string,mixed> $custom
     * @param string[]            $tags canonical managed slugs
     */
    public static function derive_status( array $custom, array $tags ): string {
        $status = self::scalar( $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS ] ?? '' );
        if ( $status === My_IAPSNJ_Schema::STATUS_DECEASED || in_array( My_IAPSNJ_Schema::TAG_DECEASED, $tags, true ) ) {
            return My_IAPSNJ_Schema::STATUS_DECEASED;
        }
        $type = self::scalar( $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_TYPE ] ?? '' );
        if ( $type === My_IAPSNJ_Schema::TYPE_LIFETIME || My_IAPSNJ_Schema::has_lifetime_tag( $tags ) ) {
            return My_IAPSNJ_Schema::STATUS_LIFETIME;
        }
        $pt = self::scalar( $custom[ My_IAPSNJ_Schema::FIELD_PAID_THROUGH ] ?? '' );
        // Same good-standing test as the daily expiry job:
        // My_IAPSNJ_Schema::is_active_state() (paid_through >= today minus
        // expiry_grace_days, or Honorary). A leftover Member-Active tag
        // does not keep a lapsed member Active.
        if ( $type !== '' && My_IAPSNJ_Schema::is_active_state( $type, $pt ) ) {
            return My_IAPSNJ_Schema::STATUS_ACTIVE;
        }
        if ( $type !== '' || in_array( My_IAPSNJ_Schema::TAG_FORMER, $tags, true ) ) {
            return My_IAPSNJ_Schema::STATUS_INACTIVE;
        }
        return '';
    }

    /**
     * The one-time backfill must not expire anyone. A contact still tagged
     * Member-Active whose derived status is Inactive is left for the daily
     * expiry job (grace handling and the Member-Active tag-removed events).
     *
     * @param string[] $tags
     */
    public static function backfill_defers_expiry( array $tags, string $want_status ): bool {
        return $want_status === My_IAPSNJ_Schema::STATUS_INACTIVE
            && in_array( My_IAPSNJ_Schema::TAG_ACTIVE, $tags, true );
    }

    public static function is_deceased( Subscriber $subscriber, ?array $custom = null, ?array $tags = null ): bool {
        if ( $custom === null ) {
            $custom = $subscriber->custom_fields();
        }
        if ( $tags === null ) {
            $tags = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
        }
        return self::derive_status( $custom, $tags ) === My_IAPSNJ_Schema::STATUS_DECEASED;
    }

    /**
     * Tags that belong with a derived status. Empty when status is ''
     * (not a member and not Former Member / Deceased).
     *
     * @return array{add:string[],remove:string[]}
     */
    public static function tags_for_status( string $status ): array {
        if ( $status === My_IAPSNJ_Schema::STATUS_DECEASED ) {
            return [
                'add'    => [ My_IAPSNJ_Schema::TAG_DECEASED ],
                'remove' => [ My_IAPSNJ_Schema::TAG_ACTIVE ],
            ];
        }
        if ( $status === My_IAPSNJ_Schema::STATUS_LIFETIME ) {
            return [
                'add'    => [ My_IAPSNJ_Schema::TAG_LIFETIME, My_IAPSNJ_Schema::TAG_ACTIVE ],
                'remove' => [ My_IAPSNJ_Schema::TAG_FORMER, My_IAPSNJ_Schema::TAG_DECEASED ],
            ];
        }
        if ( $status === My_IAPSNJ_Schema::STATUS_ACTIVE ) {
            return [
                'add'    => [ My_IAPSNJ_Schema::TAG_ACTIVE ],
                'remove' => [ My_IAPSNJ_Schema::TAG_FORMER, My_IAPSNJ_Schema::TAG_DECEASED ],
            ];
        }
        if ( $status === My_IAPSNJ_Schema::STATUS_INACTIVE ) {
            return [
                'add'    => [ My_IAPSNJ_Schema::TAG_FORMER ],
                'remove' => [ My_IAPSNJ_Schema::TAG_ACTIVE, My_IAPSNJ_Schema::TAG_DECEASED ],
            ];
        }
        return [ 'add' => [], 'remove' => [] ];
    }

    /**
     * Make status and tags match the derived mapping. Deceased contacts
     * only get the Deceased tag and lose Member-Active; they are never
     * given Former Member by this path and never reactivated.
     *
     * @param bool $silent Direct pivot writes, no tag events (backfill).
     * @return array{status:string,status_changed:bool,tags_added:string[],tags_removed:string[]}
     */
    public static function sync_status( Subscriber $subscriber, bool $silent = false ): array {
        $out = [ 'status' => '', 'status_changed' => false, 'tags_added' => [], 'tags_removed' => [] ];
        if ( self::$syncing ) {
            return $out;
        }
        self::$syncing = true;
        try {
            $custom = $subscriber->custom_fields();
            $tags   = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
            $want   = self::derive_status( $custom, $tags );
            $out['status'] = $want;
            $have = self::scalar( $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS ] ?? '' );
            if ( $want === '' ) {
                // Refund of a first payment restores an empty member_type.
                // Clear a derived status the payment wrote; never clear Deceased.
                if ( in_array( $have, [ My_IAPSNJ_Schema::STATUS_ACTIVE, My_IAPSNJ_Schema::STATUS_INACTIVE, My_IAPSNJ_Schema::STATUS_LIFETIME ], true ) ) {
                    if ( $silent ) {
                        self::write_meta( (int) $subscriber->id, My_IAPSNJ_Schema::FIELD_MEMBER_STATUS, '' );
                    } else {
                        My_IAPSNJ_Schema::set_fields( $subscriber, [ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS => '' ] );
                    }
                    $out['status_changed'] = true;
                }
                foreach ( [ My_IAPSNJ_Schema::TAG_ACTIVE, My_IAPSNJ_Schema::TAG_FORMER, My_IAPSNJ_Schema::TAG_LIFETIME ] as $slug ) {
                    if ( in_array( $slug, $tags, true ) ) {
                        self::remove_tag( $subscriber, $slug, $silent );
                        $out['tags_removed'][] = $slug;
                    }
                }
                return $out;
            }
            if ( $have !== $want ) {
                if ( $silent ) {
                    self::write_meta( (int) $subscriber->id, My_IAPSNJ_Schema::FIELD_MEMBER_STATUS, $want );
                } else {
                    My_IAPSNJ_Schema::set_fields( $subscriber, [ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS => $want ] );
                }
                $out['status_changed'] = true;
            }
            $plan = self::tags_for_status( $want );
            foreach ( $plan['add'] as $slug ) {
                if ( ! in_array( $slug, $tags, true ) ) {
                    self::add_tag( $subscriber, $slug, $silent );
                    $out['tags_added'][] = $slug;
                }
            }
            foreach ( $plan['remove'] as $slug ) {
                if ( in_array( $slug, $tags, true ) ) {
                    self::remove_tag( $subscriber, $slug, $silent );
                    $out['tags_removed'][] = $slug;
                }
            }
            return $out;
        } finally {
            self::$syncing = false;
        }
    }

    /**
     * Daily / CLI reconcile of every contact whose status or tags drift.
     *
     * @return array{checked:int,changed:int,deceased:int,samples:string[],rows:array}
     */
    public static function reconcile_statuses( bool $dry = false, bool $silent = false, bool $defer_expiry = false ): array {
        $report = [ 'checked' => 0, 'changed' => 0, 'deceased' => 0, 'samples' => [], 'rows' => [] ];
        $ids    = self::status_candidate_ids();
        foreach ( $ids as $sid ) {
            $subscriber = Subscriber::where( 'id', $sid )->first();
            if ( ! $subscriber instanceof Subscriber ) {
                continue;
            }
            $report['checked']++;
            $custom = $subscriber->custom_fields();
            $tags   = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
            $want   = self::derive_status( $custom, $tags );
            $have = self::scalar( $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS ] ?? '' );
            if ( $defer_expiry && self::backfill_defers_expiry( $tags, $want ) ) {
                continue;
            }
            if ( $want === '' ) {
                $stale = in_array( $have, [ My_IAPSNJ_Schema::STATUS_ACTIVE, My_IAPSNJ_Schema::STATUS_INACTIVE, My_IAPSNJ_Schema::STATUS_LIFETIME ], true );
                $drop  = array_values( array_intersect( [ My_IAPSNJ_Schema::TAG_ACTIVE, My_IAPSNJ_Schema::TAG_FORMER, My_IAPSNJ_Schema::TAG_LIFETIME ], $tags ) );
                if ( ! $stale && ! $drop ) {
                    continue;
                }
                $report['changed']++;
                $report['rows'][] = [
                    'contact_id' => $sid,
                    'email'      => (string) $subscriber->email,
                    'field'      => My_IAPSNJ_Schema::FIELD_MEMBER_STATUS,
                    'old'        => $have,
                    'new'        => '',
                    'reason'     => 'no longer a member; clear derived status',
                    'tags_add'   => '',
                    'tags_drop'  => implode( ',', $drop ),
                ];
                if ( ! $dry ) {
                    self::sync_status( $subscriber, $silent );
                }
                continue;
            }
            if ( $want === My_IAPSNJ_Schema::STATUS_DECEASED ) {
                $report['deceased']++;
            }
            $plan = self::tags_for_status( $want );
            $add  = array_values( array_diff( $plan['add'], $tags ) );
            $drop = array_values( array_intersect( $plan['remove'], $tags ) );
            if ( $have === $want && ! $add && ! $drop ) {
                continue;
            }
            $report['changed']++;
            $row = [
                'contact_id' => $sid,
                'email'      => (string) $subscriber->email,
                'field'      => My_IAPSNJ_Schema::FIELD_MEMBER_STATUS,
                'old'        => $have,
                'new'        => $want,
                'reason'     => 'status/tag reconcile',
                'tags_add'   => implode( ',', $add ),
                'tags_drop'  => implode( ',', $drop ),
            ];
            $report['rows'][] = $row;
            if ( count( $report['samples'] ) < 40 ) {
                $report['samples'][] = sprintf( '#%d %s: %s → %s', $sid, $subscriber->email, $have !== '' ? $have : '(empty)', $want );
            }
            if ( ! $dry ) {
                self::sync_status( $subscriber, $silent );
            }
        }
        return $report;
    }

    /**
     * Manual Deceased: setting the status or the tag keeps the other in
     * sync. Registered from Membership.
     */
    public static function on_contact_saved( $subscriber ): void {
        if ( self::$syncing || ! $subscriber instanceof Subscriber ) {
            return;
        }
        $custom = $subscriber->custom_fields();
        $status = self::scalar( $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS ] ?? '' );
        $tags   = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
        $tagged = in_array( My_IAPSNJ_Schema::TAG_DECEASED, $tags, true );
        if ( $status === My_IAPSNJ_Schema::STATUS_DECEASED || $tagged ) {
            self::sync_status( $subscriber, false );
        }
    }

    /**
     * @param int[] $tag_ids
     */
    public static function on_tags_added( $subscriber, $tag_ids ): void {
        if ( self::$syncing || ! $subscriber instanceof Subscriber ) {
            return;
        }
        $want = My_IAPSNJ_Schema::tag_ids( [ My_IAPSNJ_Schema::TAG_DECEASED ] );
        $id   = (int) ( $want[ My_IAPSNJ_Schema::TAG_DECEASED ] ?? 0 );
        if ( $id && in_array( $id, array_map( 'intval', (array) $tag_ids ), true ) ) {
            self::sync_status( $subscriber, false );
        }
    }

    /**
     * Removing the Deceased tag by hand clears a Deceased status and
     * re-derives from membership. Automation never removes that tag.
     *
     * @param int[] $tag_ids
     */
    public static function on_tags_removed( $subscriber, $tag_ids ): void {
        if ( self::$syncing || ! $subscriber instanceof Subscriber ) {
            return;
        }
        $want = My_IAPSNJ_Schema::tag_ids( [ My_IAPSNJ_Schema::TAG_DECEASED ] );
        $id   = (int) ( $want[ My_IAPSNJ_Schema::TAG_DECEASED ] ?? 0 );
        if ( ! $id || ! in_array( $id, array_map( 'intval', (array) $tag_ids ), true ) ) {
            return;
        }
        $status = My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_MEMBER_STATUS );
        if ( $status === My_IAPSNJ_Schema::STATUS_DECEASED ) {
            My_IAPSNJ_Schema::set_fields( $subscriber, [ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS => '' ] );
        }
        self::sync_status( $subscriber, false );
    }

    private static function add_tag( Subscriber $subscriber, string $slug, bool $silent ): void {
        $ids = My_IAPSNJ_Schema::tag_ids( [ $slug ] );
        $id  = (int) ( $ids[ $slug ] ?? 0 );
        if ( $id < 1 ) {
            return;
        }
        if ( ! $silent ) {
            $subscriber->attachTags( [ $id ] );
            return;
        }
        self::pivot_insert( (int) $subscriber->id, $id );
    }

    private static function remove_tag( Subscriber $subscriber, string $slug, bool $silent ): void {
        $ids = My_IAPSNJ_Schema::tag_ids( [ $slug ] );
        $id  = (int) ( $ids[ $slug ] ?? 0 );
        if ( $id < 1 ) {
            return;
        }
        if ( ! $silent ) {
            $subscriber->detachTags( [ $id ] );
            return;
        }
        global $wpdb;
        $pivot = $wpdb->prefix . 'fc_subscriber_pivot';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->delete( $pivot, [
            'subscriber_id' => (int) $subscriber->id,
            'object_id'     => $id,
            'object_type'   => self::TAG_OBJECT,
        ] );
    }

    private static function pivot_insert( int $subscriber_id, int $tag_id ): void {
        global $wpdb;
        $pivot = $wpdb->prefix . 'fc_subscriber_pivot';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $has = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$pivot} WHERE subscriber_id = %d AND object_id = %d AND object_type = %s LIMIT 1",
            $subscriber_id,
            $tag_id,
            self::TAG_OBJECT
        ) );
        if ( $has ) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->insert( $pivot, [
            'subscriber_id' => $subscriber_id,
            'object_id'     => $tag_id,
            'object_type'   => self::TAG_OBJECT,
            'created_at'    => current_time( 'mysql', true ),
            'updated_at'    => current_time( 'mysql', true ),
        ] );
    }

    /**
     * Contacts that have a member_type, member_status, or a status tag.
     *
     * @return int[]
     */
    private static function status_candidate_ids(): array {
        global $wpdb;
        $meta  = $wpdb->prefix . 'fc_subscriber_meta';
        $pivot = $wpdb->prefix . 'fc_subscriber_pivot';
        $ids   = [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        foreach ( (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT subscriber_id FROM {$meta} WHERE object_type = 'custom_field' AND `key` IN (%s, %s, %s)",
            My_IAPSNJ_Schema::FIELD_MEMBER_TYPE,
            My_IAPSNJ_Schema::FIELD_MEMBER_STATUS,
            My_IAPSNJ_Schema::FIELD_PAID_THROUGH
        ) ) as $id ) {
            $ids[ (int) $id ] = true;
        }
        $tag_ids = array_values( My_IAPSNJ_Schema::tag_ids( [
            My_IAPSNJ_Schema::TAG_ACTIVE,
            My_IAPSNJ_Schema::TAG_FORMER,
            My_IAPSNJ_Schema::TAG_LIFETIME,
            My_IAPSNJ_Schema::TAG_DECEASED,
            My_IAPSNJ_Schema::TAG_HONORARY,
        ] ) );
        $legacy_lifetime = \FluentCrm\App\Models\Tag::where( 'slug', My_IAPSNJ_Schema::TAG_LIFETIME_MEMBER )->first();
        if ( $legacy_lifetime ) {
            $tag_ids[] = (int) $legacy_lifetime->id;
        }
        if ( $tag_ids ) {
            $in = implode( ',', array_map( 'intval', $tag_ids ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            foreach ( (array) $wpdb->get_col( "SELECT DISTINCT subscriber_id FROM {$pivot} WHERE object_type = '" . esc_sql( self::TAG_OBJECT ) . "' AND object_id IN ({$in})" ) as $id ) {
                $ids[ (int) $id ] = true;
            }
        }
        return array_map( 'intval', array_keys( $ids ) );
    }

    // -----------------------------------------------------------------------
    // Join date
    // -----------------------------------------------------------------------

    /**
     * Join date to store when the field is empty: earliest PMPro start,
     * else earliest successful PMPro order, else first paid FluentCart
     * membership order, else $fallback (the payment being applied).
     *
     * @return array{date:string,source:string}
     */
    public static function proposed_join_date( Subscriber $subscriber, string $fallback = '' ): array {
        $user_id = (int) $subscriber->user_id;
        $pmpro   = self::pmpro_join_date( $user_id );
        if ( ! empty( $pmpro['error'] ) ) {
            return [ 'date' => '', 'source' => '', 'error' => $pmpro['error'] ];
        }
        if ( $pmpro['date'] !== '' ) {
            return $pmpro;
        }
        $fc = self::fluentcart_first_paid_date( $subscriber );
        if ( $fc !== '' ) {
            return [ 'date' => $fc, 'source' => 'fluentcart' ];
        }
        $fallback = My_IAPSNJ_Dates::ymd( $fallback );
        return [ 'date' => $fallback, 'source' => $fallback !== '' ? 'payment' : '' ];
    }

    /**
     * Fill join_date when empty; normalise M/D/YYYY; collapse duplicates.
     * Never overwrites a valid stored date (only reformats it).
     *
     * @return array{action:string,old:string,new:string,source:string}
     */
    public static function plan_join_date( Subscriber $subscriber ): array {
        $rows = [];
        global $wpdb;
        $meta = $wpdb->prefix . 'fc_subscriber_meta';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $raw = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id, `value` FROM {$meta} WHERE subscriber_id = %d AND object_type = 'custom_field' AND `key` = %s ORDER BY id ASC",
            (int) $subscriber->id,
            My_IAPSNJ_Schema::FIELD_JOIN_DATE
        ) );
        foreach ( $raw as $r ) {
            $rows[] = trim( (string) $r->value );
        }
        $old        = $rows ? $rows[0] : '';
        $normalized = My_IAPSNJ_Dates::normalize_join_date( $old );
        $dupes      = count( $rows ) > 1;
        if ( $normalized !== '' ) {
            if ( $normalized !== $old || $dupes ) {
                return [ 'action' => 'normalize', 'old' => $old, 'new' => $normalized, 'source' => 'stored' ];
            }
            return [ 'action' => '', 'old' => $old, 'new' => $normalized, 'source' => 'stored' ];
        }
        $proposed = self::proposed_join_date( $subscriber );
        if ( ! empty( $proposed['error'] ) ) {
            return [ 'action' => 'error', 'old' => $old, 'new' => '', 'source' => '', 'error' => $proposed['error'] ];
        }
        if ( $proposed['date'] === '' ) {
            return [ 'action' => $dupes ? 'dedupe' : '', 'old' => $old, 'new' => '', 'source' => '' ];
        }
        return [ 'action' => 'fill', 'old' => $old, 'new' => $proposed['date'], 'source' => $proposed['source'] ];
    }

    /**
     * Strict-mode-safe predicate for a PMPro DATETIME column. Comparing a
     * DATETIME with '' raises "Incorrect DATETIME value" and the query
     * returns nothing.
     */
    public static function pmpro_date_predicate( string $column ): string {
        $column = preg_replace( '/[^a-zA-Z0-9_]/', '', $column );
        return "`{$column}` IS NOT NULL AND `{$column}` > '1000-01-01'";
    }

    public static function join_sql_error(): string {
        return self::$join_sql_error;
    }

    /**
     * Earliest pmpro_memberships_users.startdate, else earliest successful
     * pmpro_membership_orders.timestamp. Does not pick the earlier of the two
     * when a start date exists.
     *
     * @return array{date:string,source:string,error:string}
     */
    public static function pmpro_join_date( int $user_id ): array {
        self::$join_sql_error = '';
        $empty = [ 'date' => '', 'source' => '', 'error' => '' ];
        if ( $user_id <= 0 || ! My_IAPSNJ_Migration::tables_exist() ) {
            return $empty;
        }
        global $wpdb;
        $t = My_IAPSNJ_Migration::tables();
        $start_ok = self::pmpro_date_predicate( 'startdate' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $start = $wpdb->get_var( $wpdb->prepare(
            "SELECT MIN(startdate) FROM `{$t['mu']}` WHERE user_id = %d AND {$start_ok}",
            $user_id
        ) );
        if ( $wpdb->last_error !== '' ) {
            self::$join_sql_error = $wpdb->last_error;
            error_log( 'My IAPSNJ: PMPro start-date lookup failed: ' . $wpdb->last_error );
            $empty['error'] = self::$join_sql_error;
            return $empty;
        }
        $start_ymd = self::pmpro_datetime_ymd( (string) $start );
        if ( $start_ymd !== '' ) {
            return [ 'date' => $start_ymd, 'source' => 'pmpro_start', 'error' => '' ];
        }
        $order_ok = self::pmpro_date_predicate( 'timestamp' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $order = $wpdb->get_var( $wpdb->prepare(
            "SELECT MIN(`timestamp`) FROM `{$t['orders']}` WHERE user_id = %d AND status = 'success' AND {$order_ok}",
            $user_id
        ) );
        if ( $wpdb->last_error !== '' ) {
            self::$join_sql_error = $wpdb->last_error;
            error_log( 'My IAPSNJ: PMPro order-date lookup failed: ' . $wpdb->last_error );
            $empty['error'] = self::$join_sql_error;
            return $empty;
        }
        $order_ymd = self::pmpro_datetime_ymd( (string) $order );
        if ( $order_ymd !== '' ) {
            return [ 'date' => $order_ymd, 'source' => 'pmpro_order', 'error' => '' ];
        }
        return $empty;
    }

    public static function fluentcart_first_paid_date( Subscriber $subscriber ): string {
        if ( ! My_IAPSNJ_Membership::is_available() ) {
            return '';
        }
        global $wpdb;
        $p     = $wpdb->prefix;
        $email = strtolower( (string) $subscriber->email );
        $vids  = array_map( 'intval', array_keys( My_IAPSNJ_Membership::products_config() ) );
        $sql   = "SELECT MIN(o.created_at) FROM {$p}fct_orders o
                  INNER JOIN {$p}fct_customers c ON c.id = o.customer_id
                  WHERE o.payment_status IN ('paid', 'partially_refunded')
                    AND (LOWER(c.email) = %s" . ( (int) $subscriber->user_id > 0 ? ' OR c.user_id = %d' : '' ) . ')';
        $args  = [ $email ];
        if ( (int) $subscriber->user_id > 0 ) {
            $args[] = (int) $subscriber->user_id;
        }
        if ( $vids ) {
            $sql .= ' AND EXISTS (SELECT 1 FROM ' . $p . 'fct_order_items i WHERE i.order_id = o.id AND i.object_id IN (' . implode( ',', $vids ) . '))';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $created = (string) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
        return My_IAPSNJ_Dates::mysql_to_ymd( $created, true );
    }

    private static function pmpro_datetime_ymd( string $mysql ): string {
        $mysql = trim( $mysql );
        if ( $mysql === '' ) {
            return '';
        }
        // PMPro 2.x stores UTC.
        return My_IAPSNJ_Dates::mysql_to_ymd( $mysql, true );
    }

    // -----------------------------------------------------------------------
    // Member type
    // -----------------------------------------------------------------------

    /**
     * Type granted by the contact's latest paid FluentCart membership order.
     *
     * @return array{type:string,order_id:int}
     */
    public static function type_from_latest_order( Subscriber $subscriber ): array {
        $none = [ 'type' => '', 'order_id' => 0 ];
        if ( ! My_IAPSNJ_Membership::is_available() ) {
            return $none;
        }
        $config = My_IAPSNJ_Membership::products_config();
        if ( ! $config ) {
            return $none;
        }
        global $wpdb;
        $p     = $wpdb->prefix;
        $email = strtolower( (string) $subscriber->email );
        $vids  = array_map( 'intval', array_keys( $config ) );
        $in    = implode( ',', $vids );
        $sql   = "SELECT o.id, i.object_id FROM {$p}fct_orders o
                  INNER JOIN {$p}fct_customers c ON c.id = o.customer_id
                  INNER JOIN {$p}fct_order_items i ON i.order_id = o.id
                  WHERE o.payment_status IN ('paid', 'partially_refunded')
                    AND i.object_id IN ({$in})
                    AND (LOWER(c.email) = %s" . ( (int) $subscriber->user_id > 0 ? ' OR c.user_id = %d' : '' ) . ')
                  ORDER BY o.id DESC';
        $args = [ $email ];
        if ( (int) $subscriber->user_id > 0 ) {
            $args[] = (int) $subscriber->user_id;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
        if ( ! $rows ) {
            return $none;
        }
        $latest = (int) $rows[0]->id;
        $type   = '';
        foreach ( $rows as $r ) {
            if ( (int) $r->id !== $latest ) {
                break;
            }
            $cfg = $config[ (int) $r->object_id ] ?? null;
            if ( ! $cfg ) {
                continue;
            }
            if ( My_IAPSNJ_Schema::member_type_rank( $cfg['member_type'] ) > My_IAPSNJ_Schema::member_type_rank( $type ) ) {
                $type = $cfg['member_type'];
            }
        }
        return [ 'type' => $type, 'order_id' => $latest ];
    }

    /**
     * Apply the never-lower rule: Lifetime / Honorary stay; a purchase
     * never lowers any type.
     */
    public static function kept_member_type( string $current, string $incoming ): string {
        if ( $incoming === '' ) {
            return $current;
        }
        if ( My_IAPSNJ_Schema::member_type_rank( $current ) > My_IAPSNJ_Schema::member_type_rank( $incoming ) ) {
            return $current;
        }
        return $incoming;
    }

    /**
     * Last PMPro membership level for a user (latest memberships_users row).
     *
     * @return array{level_id:int,level_name:string,type:string,unmapped:bool}
     */
    public static function last_pmpro_level( int $user_id, array $level_map ): array {
        $out = [ 'level_id' => 0, 'level_name' => '', 'type' => '', 'unmapped' => false ];
        if ( $user_id <= 0 || ! My_IAPSNJ_Migration::tables_exist() ) {
            return $out;
        }
        global $wpdb;
        $t = My_IAPSNJ_Migration::tables();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT membership_id FROM `{$t['mu']}` WHERE user_id = %d ORDER BY id DESC LIMIT 1",
            $user_id
        ) );
        if ( ! $row ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT membership_id FROM `{$t['orders']}` WHERE user_id = %d AND status = 'success' ORDER BY id DESC LIMIT 1",
                $user_id
            ) );
        }
        if ( ! $row ) {
            return $out;
        }
        $lid             = (int) $row->membership_id;
        $levels          = My_IAPSNJ_Migration::levels();
        $out['level_id'] = $lid;
        $out['level_name'] = $levels[ $lid ] ?? '';
        if ( isset( $level_map[ $lid ] ) && $level_map[ $lid ] !== '' ) {
            $out['type'] = $level_map[ $lid ];
            return $out;
        }
        $out['unmapped'] = true;
        return $out;
    }

    /**
     * Daily: set member_type from the latest paid membership order, never
     * lowering Lifetime / Honorary (or any higher type).
     *
     * @return array{checked:int,changed:int,samples:string[]}
     */
    public static function reconcile_member_types( bool $dry = false ): array {
        $report = [ 'checked' => 0, 'changed' => 0, 'samples' => [] ];
        if ( ! My_IAPSNJ_Membership::is_available() ) {
            return $report;
        }
        $subs = Subscriber::where( 'id', '>', 0 )->get();
        foreach ( $subs as $subscriber ) {
            if ( ! $subscriber instanceof Subscriber ) {
                continue;
            }
            $from = self::type_from_latest_order( $subscriber );
            if ( $from['type'] === '' ) {
                continue;
            }
            $report['checked']++;
            $current = My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_MEMBER_TYPE );
            $want    = self::kept_member_type( $current, $from['type'] );
            if ( $want === $current ) {
                continue;
            }
            $report['changed']++;
            if ( count( $report['samples'] ) < 40 ) {
                $report['samples'][] = sprintf( '#%d %s: %s → %s (order %d)', (int) $subscriber->id, $subscriber->email, $current !== '' ? $current : '(empty)', $want, $from['order_id'] );
            }
            if ( ! $dry ) {
                self::write_meta( (int) $subscriber->id, My_IAPSNJ_Schema::FIELD_MEMBER_TYPE, $want );
            }
        }
        return $report;
    }

    // -----------------------------------------------------------------------
    // Schema: one Membership group; export then remove retired fields
    // -----------------------------------------------------------------------

    /**
     * @return array<string,mixed>
     */
    public static function run_schema( bool $apply, string $dir ): array {
        $dir = self::ensure_dir( $dir );
        $fields = fluentcrm_get_option( 'contact_custom_fields', [] );
        if ( ! is_array( $fields ) ) {
            $fields = [];
        }
        $wanted = My_IAPSNJ_Schema::membership_field_slugs();
        $retire = My_IAPSNJ_Schema::retired_membership_fields();

        $export_files = [];
        foreach ( $retire as $slug ) {
            $export_files[ $slug ] = self::export_field_values( $slug, $dir . '/export-' . $slug . '.csv' );
        }
        $defs_path = $dir . '/export-contact-custom-fields.json';
        file_put_contents( $defs_path, wp_json_encode( $fields, JSON_PRETTY_PRINT ) );

        $changes = [];
        $by_slug = [];
        foreach ( $fields as $i => $f ) {
            if ( is_array( $f ) && ! empty( $f['slug'] ) ) {
                $by_slug[ $f['slug'] ] = $i;
            }
        }
        foreach ( $wanted as $slug ) {
            if ( ! isset( $by_slug[ $slug ] ) ) {
                $changes[] = [ 'contact_id' => '', 'email' => '', 'field' => $slug, 'old' => '(missing)', 'new' => 'create in Membership', 'reason' => 'membership field missing' ];
                continue;
            }
            $cur = (string) ( $fields[ $by_slug[ $slug ] ]['group'] ?? '' );
            if ( $cur !== My_IAPSNJ_Schema::GROUP_MEMBERSHIP ) {
                $changes[] = [ 'contact_id' => '', 'email' => '', 'field' => $slug, 'old' => 'group:' . $cur, 'new' => 'group:' . My_IAPSNJ_Schema::GROUP_MEMBERSHIP, 'reason' => 'merge into Membership' ];
            }
        }
        foreach ( $retire as $slug ) {
            if ( isset( $by_slug[ $slug ] ) ) {
                $changes[] = [ 'contact_id' => '', 'email' => '', 'field' => $slug, 'old' => 'defined', 'new' => '(removed)', 'reason' => 'retire field definition' ];
            }
            foreach ( self::meta_rows( $slug ) as $sid => $rows ) {
                foreach ( $rows as $row ) {
                    $changes[] = [
                        'contact_id' => $sid,
                        'email'      => '',
                        'field'      => $slug,
                        'old'        => $row['value'],
                        'new'        => '(deleted)',
                        'reason'     => 'retire field values after export',
                    ];
                }
            }
        }

        $csv = $dir . '/schema-changes.csv';
        self::write_csv( $csv, $changes );

        $report = [
            'dry'          => ! $apply,
            'changes'      => count( $changes ),
            'csv'          => $csv,
            'exports'      => $export_files,
            'defs'         => $defs_path,
            'rollback'     => '',
            'group_moves'  => 0,
            'removed_defs' => 0,
            'removed_meta' => 0,
        ];
        foreach ( $changes as $c ) {
            if ( strpos( $c['reason'], 'merge' ) !== false ) {
                $report['group_moves']++;
            }
            if ( $c['reason'] === 'retire field definition' ) {
                $report['removed_defs']++;
            }
            if ( $c['reason'] === 'retire field values after export' ) {
                $report['removed_meta']++;
            }
        }
        if ( ! $apply ) {
            return $report;
        }

        foreach ( $export_files as $slug => $path ) {
            if ( ! is_readable( $path ) ) {
                $report['error'] = 'Export missing for ' . $slug . '; nothing removed.';
                return $report;
            }
        }

        $rollback = [
            'kind'    => 'membership-schema',
            'at'      => My_IAPSNJ_Dates::now_utc(),
            'fields'  => $fields,
            'meta'    => [],
        ];
        foreach ( $retire as $slug ) {
            $rollback['meta'][ $slug ] = self::meta_rows( $slug );
        }
        $rb_path = $dir . '/schema-rollback.json';
        file_put_contents( $rb_path, wp_json_encode( $rollback, JSON_PRETTY_PRINT ) );
        $report['rollback'] = $rb_path;

        My_IAPSNJ_Schema::ensure_custom_fields();
        $fields = fluentcrm_get_option( 'contact_custom_fields', [] );
        if ( ! is_array( $fields ) ) {
            $fields = [];
        }
        $kept     = [];
        $grouped  = [];
        foreach ( $fields as $f ) {
            if ( ! is_array( $f ) || empty( $f['slug'] ) ) {
                $kept[] = $f;
                continue;
            }
            $slug = (string) $f['slug'];
            if ( in_array( $slug, $retire, true ) ) {
                continue;
            }
            if ( in_array( $slug, $wanted, true ) ) {
                $f['group']     = My_IAPSNJ_Schema::GROUP_MEMBERSHIP;
                $grouped[ $slug ] = $f;
                continue;
            }
            $kept[] = $f;
        }
        $ordered = [];
        foreach ( $wanted as $slug ) {
            if ( isset( $grouped[ $slug ] ) ) {
                $ordered[] = $grouped[ $slug ];
            }
        }
        fluentcrm_update_option( 'contact_custom_fields', array_merge( $ordered, $kept ) );

        global $wpdb;
        $meta = $wpdb->prefix . 'fc_subscriber_meta';
        foreach ( $retire as $slug ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$meta} WHERE object_type = 'custom_field' AND `key` = %s",
                $slug
            ) );
        }
        return $report;
    }

    /**
     * @return string path written
     */
    public static function export_field_values( string $slug, string $path ): string {
        global $wpdb;
        $subs = $wpdb->prefix . 'fc_subscribers';
        $meta = $wpdb->prefix . 'fc_subscriber_meta';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT s.id AS contact_id, s.email, m.`value`
             FROM {$meta} m INNER JOIN {$subs} s ON s.id = m.subscriber_id
             WHERE m.object_type = 'custom_field' AND m.`key` = %s
             ORDER BY s.id ASC, m.id ASC",
            $slug
        ), ARRAY_A );
        $fh = fopen( $path, 'w' );
        if ( ! $fh ) {
            return '';
        }
        fputcsv( $fh, [ 'contact_id', 'email', 'value' ] );
        foreach ( (array) $rows as $r ) {
            fputcsv( $fh, [ $r['contact_id'], $r['email'], $r['value'] ] );
        }
        fclose( $fh );
        $json = preg_replace( '/\.csv$/', '.json', $path );
        file_put_contents( $json, wp_json_encode( $rows, JSON_PRETTY_PRINT ) );
        return $path;
    }

    // -----------------------------------------------------------------------
    // Historical backfill
    // -----------------------------------------------------------------------

    /**
     * @param array{level_map?:array} $args
     * @return array<string,mixed>
     */
    public static function run_backfill( bool $apply, string $dir, array $args = [] ): array {
        $dir = self::ensure_dir( $dir );
        if ( $apply ) {
            My_IAPSNJ_Schema::ensure_custom_fields();
            My_IAPSNJ_Schema::tag_ids( [
                My_IAPSNJ_Schema::TAG_FORMER,
                My_IAPSNJ_Schema::TAG_DECEASED,
                My_IAPSNJ_Schema::TAG_ACTIVE,
                My_IAPSNJ_Schema::TAG_LIFETIME,
            ] );
        }

        $level_map = My_IAPSNJ_Schema::default_pmpro_level_map();
        foreach ( (array) ( $args['level_map'] ?? [] ) as $id => $type ) {
            $type = My_IAPSNJ_Migration::normalize_type( (string) $type );
            if ( (int) $id > 0 && $type !== '' ) {
                $level_map[ (int) $id ] = $type;
            }
        }
        $changes   = [];
        $counts    = [
            'member_number'   => 0,
            'join_date'       => 0,
            'join_normalize'  => 0,
            'member_type'     => 0,
            'member_type_pmpro' => 0,
            'member_status'   => 0,
            'left_to_expiry'  => 0,
            'unmapped_levels' => 0,
            'no_join_source'  => 0,
        ];
        $unmapped = [];

        $numbers = My_IAPSNJ_Engine::backfill_member_numbers( true );
        if ( ! empty( $numbers['error'] ) ) {
            return [ 'error' => $numbers['error'], 'dry' => ! $apply ];
        }

        $subscribers = Subscriber::where( 'id', '>', 0 )->get();
        foreach ( $subscribers as $subscriber ) {
            if ( ! $subscriber instanceof Subscriber ) {
                continue;
            }
            $sid   = (int) $subscriber->id;
            $email = (string) $subscriber->email;
            $uid   = (int) $subscriber->user_id;

            if ( $uid > 0 && get_userdata( $uid ) ) {
                $have = trim( self::meta_value( $sid, My_IAPSNJ_Schema::FIELD_MEMBER_NUMBER ) );
                $want = (string) $uid;
                if ( $have !== $want ) {
                    $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'member_number', 'old' => $have, 'new' => $want, 'reason' => $have === '' ? 'fill from user id' : 'replace with user id' ];
                    $counts['member_number']++;
                }
            }

            $join = self::plan_join_date( $subscriber );
            if ( $join['action'] === 'error' ) {
                return [ 'error' => 'Join Date PMPro lookup failed: ' . ( $join['error'] ?? self::join_sql_error() ), 'dry' => ! $apply ];
            }
            if ( $join['action'] === 'fill' ) {
                $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'join_date', 'old' => $join['old'], 'new' => $join['new'], 'reason' => 'fill from ' . $join['source'] ];
                $counts['join_date']++;
            } elseif ( $join['action'] === 'normalize' || $join['action'] === 'dedupe' ) {
                $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'join_date', 'old' => $join['old'], 'new' => $join['new'], 'reason' => $join['action'] ];
                $counts['join_normalize']++;
            } elseif ( $join['old'] === '' && $join['new'] === '' ) {
                $type = My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_MEMBER_TYPE );
                if ( $type !== '' ) {
                    $counts['no_join_source']++;
                }
            }

            $current_type = My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_MEMBER_TYPE );
            $from_order   = self::type_from_latest_order( $subscriber );
            if ( $from_order['type'] !== '' ) {
                $want = self::kept_member_type( $current_type, $from_order['type'] );
                if ( $want !== $current_type ) {
                    $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'member_type', 'old' => $current_type, 'new' => $want, 'reason' => 'latest paid order ' . $from_order['order_id'] ];
                    $counts['member_type']++;
                    $current_type = $want;
                }
            } elseif ( $current_type === '' && $uid > 0 ) {
                $pmpro = self::last_pmpro_level( $uid, $level_map );
                if ( $pmpro['unmapped'] ) {
                    $counts['unmapped_levels']++;
                    $unmapped[ $pmpro['level_id'] ] = ( $unmapped[ $pmpro['level_id'] ] ?? 0 ) + 1;
                    $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'member_type', 'old' => '', 'new' => '', 'reason' => 'unmapped PMPro level ' . $pmpro['level_id'] . ( $pmpro['level_name'] !== '' ? ' (' . $pmpro['level_name'] . ')' : '' ) ];
                } elseif ( $pmpro['type'] !== '' ) {
                    $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'member_type', 'old' => '', 'new' => $pmpro['type'], 'reason' => 'last PMPro level ' . $pmpro['level_id'] ];
                    $counts['member_type_pmpro']++;
                    $current_type = $pmpro['type'];
                }
            }

            $custom = $subscriber->custom_fields();
            if ( $current_type !== '' ) {
                $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_TYPE ] = $current_type;
            }
            $tags = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
            $want_status = self::derive_status( $custom, $tags );
            $have_status = self::scalar( $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS ] ?? '' );
            if ( self::backfill_defers_expiry( $tags, $want_status ) ) {
                $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'member_status', 'old' => $have_status, 'new' => $have_status, 'reason' => 'left to expiry job' ];
                $counts['left_to_expiry']++;
                continue;
            }
            $plan        = $want_status !== '' ? self::tags_for_status( $want_status ) : [ 'add' => [], 'remove' => [] ];
            $tag_add     = array_values( array_diff( $plan['add'], $tags ) );
            $tag_drop    = array_values( array_intersect( $plan['remove'], $tags ) );
            if ( $want_status !== '' && ( $have_status !== $want_status || $tag_add || $tag_drop ) ) {
                $reason = 'derive from tags + paid_through + member_type';
                if ( $tag_add || $tag_drop ) {
                    $reason .= '; tags +' . implode( ',', $tag_add ) . ' -' . implode( ',', $tag_drop );
                }
                $changes[] = [ 'contact_id' => $sid, 'email' => $email, 'field' => 'member_status', 'old' => $have_status, 'new' => $want_status, 'reason' => $reason ];
                $counts['member_status']++;
            }
        }

        $csv = $dir . '/backfill-changes.csv';
        self::write_csv( $csv, $changes );
        $map_path = $dir . '/pmpro-level-map.json';
        file_put_contents( $map_path, wp_json_encode( [
            'level_map' => $level_map,
            'levels'    => My_IAPSNJ_Migration::tables_exist() ? My_IAPSNJ_Migration::levels() : [],
            'unmapped'  => $unmapped,
            'note'      => 'Built-in map 1:Regular, 2:Lifetime, 4:Associate, 6:Honorary unless --level-map overrides an id. Unmapped ids are levels outside that map.',
        ], JSON_PRETTY_PRINT ) );

        $report = [
            'dry'       => ! $apply,
            'counts'    => $counts,
            'numbers'   => $numbers,
            'csv'       => $csv,
            'level_map' => $map_path,
            'unmapped'  => $unmapped,
            'changes'   => count( $changes ),
            'rollback'  => '',
        ];
        if ( ! $apply ) {
            return $report;
        }

        $rollback = [ 'kind' => 'membership-backfill', 'at' => My_IAPSNJ_Dates::now_utc(), 'fields' => [], 'tags' => [] ];
        $tag_seen = [];
        foreach ( $changes as $c ) {
            if ( $c['new'] === '' && strpos( $c['reason'], 'unmapped' ) === 0 ) {
                continue;
            }
            if ( (string) $c['reason'] === 'left to expiry job' ) {
                continue;
            }
            $sid = (int) $c['contact_id'];
            $rollback['fields'][] = [
                'subscriber_id' => $sid,
                'key'           => $c['field'],
                'old'           => $c['old'],
                'new'           => $c['new'],
            ];
            if ( $c['field'] === 'member_status' && empty( $tag_seen[ $sid ] ) ) {
                $sub = Subscriber::where( 'id', $sid )->first();
                if ( $sub instanceof Subscriber ) {
                    $rollback['tags'][ $sid ] = My_IAPSNJ_Schema::managed_tag_slugs( $sub );
                }
                $tag_seen[ $sid ] = true;
            }
        }
        $rb = $dir . '/backfill-rollback.json';
        file_put_contents( $rb, wp_json_encode( $rollback, JSON_PRETTY_PRINT ) );
        $report['rollback'] = $rb;

        My_IAPSNJ_Engine::backfill_member_numbers( false );
        foreach ( $changes as $c ) {
            $sid = (int) $c['contact_id'];
            if ( $c['field'] === 'member_number' ) {
                continue;
            }
            if ( $c['new'] === '' && strpos( (string) $c['reason'], 'unmapped' ) === 0 ) {
                continue;
            }
            if ( (string) $c['reason'] === 'left to expiry job' ) {
                continue;
            }
            if ( $c['field'] === 'join_date' && $c['new'] === '' ) {
                self::write_meta( $sid, 'join_date', '' );
                continue;
            }
            self::write_meta( $sid, (string) $c['field'], (string) $c['new'] );
        }
        // Status/tag drift: silent so Former Member automations do not fire.
        $status = self::reconcile_statuses( false, true, true );
        $report['status_reconcile'] = [ 'changed' => $status['changed'], 'deceased' => $status['deceased'] ];
        return $report;
    }

    /**
     * Restore field values (and schema definitions) from a rollback file.
     *
     * @return array<string,mixed>
     */
    public static function run_rollback( string $file, bool $apply ): array {
        if ( ! is_readable( $file ) ) {
            return [ 'error' => 'Rollback file not readable: ' . $file ];
        }
        $data = json_decode( (string) file_get_contents( $file ), true );
        if ( ! is_array( $data ) || empty( $data['kind'] ) ) {
            return [ 'error' => 'Not a membership rollback file.' ];
        }
        $report = [ 'kind' => $data['kind'], 'dry' => ! $apply, 'restored' => 0 ];
        if ( $data['kind'] === 'membership-schema' ) {
            $report['restored'] = 1;
            if ( $apply ) {
                if ( isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
                    fluentcrm_update_option( 'contact_custom_fields', $data['fields'] );
                }
                foreach ( (array) ( $data['meta'] ?? [] ) as $slug => $by_sub ) {
                    foreach ( (array) $by_sub as $sid => $rows ) {
                        foreach ( (array) $rows as $row ) {
                            self::write_meta( (int) $sid, (string) $slug, (string) ( $row['value'] ?? '' ) );
                        }
                    }
                }
            }
            return $report;
        }
        if ( $data['kind'] === 'membership-backfill' ) {
            foreach ( (array) ( $data['fields'] ?? [] ) as $row ) {
                $report['restored']++;
                if ( $apply ) {
                    self::write_meta( (int) $row['subscriber_id'], (string) $row['key'], (string) $row['old'] );
                }
            }
            foreach ( (array) ( $data['tags'] ?? [] ) as $sid => $want ) {
                $report['restored']++;
                if ( ! $apply ) {
                    continue;
                }
                $sub = Subscriber::where( 'id', (int) $sid )->first();
                if ( ! $sub instanceof Subscriber ) {
                    continue;
                }
                $have = My_IAPSNJ_Schema::managed_tag_slugs( $sub );
                $want = array_values( array_map( 'strval', (array) $want ) );
                foreach ( array_diff( $want, $have ) as $slug ) {
                    self::add_tag( $sub, $slug, true );
                }
                foreach ( array_diff( $have, $want ) as $slug ) {
                    if ( in_array( $slug, [ My_IAPSNJ_Schema::TAG_ACTIVE, My_IAPSNJ_Schema::TAG_FORMER, My_IAPSNJ_Schema::TAG_LIFETIME, My_IAPSNJ_Schema::TAG_DECEASED, My_IAPSNJ_Schema::TAG_HONORARY ], true ) ) {
                        self::remove_tag( $sub, $slug, true );
                    }
                }
            }
            return $report;
        }
        return [ 'error' => 'Unknown rollback kind: ' . $data['kind'] ];
    }

    // -----------------------------------------------------------------------
    // Files
    // -----------------------------------------------------------------------

    public static function default_dir( string $kind ): string {
        $stamp = gmdate( 'Ymd-His' );
        return rtrim( getcwd() ?: '.', '/' ) . '/iapsnj-' . $kind . '-' . $stamp;
    }

    private static function ensure_dir( string $dir ): string {
        if ( $dir === '' ) {
            $dir = self::default_dir( 'membership' );
        }
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        return rtrim( $dir, '/' );
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     */
    public static function write_csv( string $path, array $rows ): void {
        $fh = fopen( $path, 'w' );
        if ( ! $fh ) {
            return;
        }
        fputcsv( $fh, [ 'contact_id', 'email', 'field', 'old', 'new', 'reason' ] );
        foreach ( $rows as $r ) {
            fputcsv( $fh, [
                $r['contact_id'] ?? '',
                $r['email'] ?? '',
                $r['field'] ?? '',
                $r['old'] ?? '',
                $r['new'] ?? '',
                $r['reason'] ?? '',
            ] );
        }
        fclose( $fh );
    }

    /**
     * @param mixed $v
     */
    private static function scalar( $v ): string {
        if ( is_array( $v ) ) {
            $v = reset( $v );
        }
        return trim( (string) $v );
    }
}
