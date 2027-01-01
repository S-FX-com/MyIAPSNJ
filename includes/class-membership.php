<?php
/**
 * My_IAPSNJ_Membership
 *
 * FluentCart → FluentCRM membership state. This is the single code path for
 * "a member paid", whatever the payment method:
 *
 *   card at checkout          → Stripe/PayPal webhook → fluent_cart/order_paid
 *   subscription renewal      → renewal order paid    → fluent_cart/renewal_paid (+ order_paid)
 *   check, marked paid later  → Payments → Open Invoices → fluent_cart/order_paid
 *   payment without the website → Payments → Record Payment → fluent_cart/order_paid
 *
 * The term a payment buys is computed from the payment date, not from the
 * product (My_IAPSNJ_Dates::membership_term): through Dec 31 of the payment
 * year, or of the next year when paid on/after the renewal-season cutover
 * (default Oct 1). Every payment covers one year; a product only says which
 * member type it grants, and Lifetime has no term.
 *
 * On order_paid the handler applies Paid-YYYY tags, sets member_type and
 * paid_through (never shortened), removes the pending tags, copies the
 * application fields collected at checkout onto the contact, creates the
 * WordPress user if none exists, resolves the application, and sends the
 * payment emails (My_IAPSNJ_Notifications: the President, the Membership
 * Committee and, if switched on, the member; once per order, on paid only).
 *
 * fluent_cart/order_paid is dispatched synchronously by FluentCart's
 * StatusHelper::syncOrderStatuses() for every path above (verified against
 * FluentCart 1.6.3 source). fluent_cart/order_paid_done is the async variant;
 * it is not used here because the Open Invoices batch needs the result
 * immediately.
 */

defined( 'ABSPATH' ) || exit;

use FluentCrm\App\Models\Subscriber;

class My_IAPSNJ_Membership {

    /** @var self|null */
    private static ?self $instance = null;

    // Order meta keys (fct_order_meta).
    const META_APPLIED      = '_my_iapsnj_applied';
    const META_SNAPSHOT     = '_my_iapsnj_snapshot';
    const META_SKIPPED      = '_my_iapsnj_skipped';
    const META_PENDING      = '_my_iapsnj_pending_check';
    const META_REFUNDED     = '_my_iapsnj_refunded';
    const META_SOURCE       = '_my_iapsnj_source';       // 'checkout' | 'manual_check' | 'manual_cash' | 'manual_venmo'
    const META_CHECK_NUMBER = '_my_iapsnj_check_number';
    /** The date a payment counts from: a check's deposit date, the day cash / Venmo was received. */
    const META_DEPOSIT_DATE = '_my_iapsnj_deposit_date';
    /** How an offline order was paid: check | cash | venmo (see My_IAPSNJ_Payments). */
    const META_PAY_METHOD   = '_my_iapsnj_pay_method';
    /** Venmo transaction id / receipt number of a payment that is not a check. */
    const META_PAY_REF      = '_my_iapsnj_pay_ref';

    // FluentCart's built-in offline method (labelled "Cash" until renamed).
    const OFFLINE_METHOD = 'offline_payment';
    const OFFLINE_SETTINGS_KEY = 'fluent_cart_payment_settings_offline_payment';

    const OPTION_PRODUCTS = 'my_iapsnj_products';

    /** @var bool Suppress FluentCart's "order placed (offline)" mail while Record Payment runs. */
    private static bool $suppress_offline_mail = false;

    /** @var string Payment date (Y-m-d) a retry counts the term from; '' outside a retry. */
    private static string $as_of_override = '';

    public static function get_instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** Daily WP-Cron event: expire lapsed memberships (tag + role). */
    const CRON_HOOK = 'my_iapsnj_daily';

    private function __construct() {
        add_action( self::CRON_HOOK, [ $this, 'on_daily_cron' ] );
        add_action( 'fluent_cart/order_paid',            [ $this, 'on_order_paid' ], 10, 1 );
        // Store-billed renewals (manual / system invoices) fire renewal_paid;
        // gateway-billed renewals (Stripe auto-charge) only fire
        // subscription_renewed. Both carry ['order' => renewal Order]. The
        // handler is idempotent per order (verified in FluentCart 1.6.5:
        // StatusHelper::syncOrderStatuses, SubscriptionService).
        add_action( 'fluent_cart/renewal_paid',          [ $this, 'on_order_paid' ], 10, 1 );
        add_action( 'fluent_cart/subscription_renewed',  [ $this, 'on_order_paid' ], 10, 1 );
        add_action( 'fluent_cart/order_placed_offline',  [ $this, 'on_order_placed_offline' ], 10, 1 );
        add_action( 'fluent_cart/order_fully_refunded',  [ $this, 'on_order_fully_refunded' ], 10, 1 );

        add_filter( 'fluent_cart/should_send_email_notification', [ $this, 'filter_email_notification' ], 10, 2 );
    }

    /**
     * FluentCart present?
     */
    public static function is_available(): bool {
        return class_exists( '\FluentCart\App\Models\Order' )
            && class_exists( '\FluentCart\App\Helpers\StatusHelper' );
    }

    // -----------------------------------------------------------------------
    // Product configuration
    // -----------------------------------------------------------------------

    /**
     * Renewal-season cutover ("MM-DD"): a payment on/after this date buys the
     * following year. Default Oct 1.
     */
    public static function renewal_cutover(): string {
        return My_IAPSNJ_Dates::month_day( My_IAPSNJ_Plugin::settings()['renewal_cutover'] ?? '10-01' );
    }

    /**
     * variation id → [ label, member_type, lifetime ]
     *
     * Every payment covers one year. A "years covered" value saved before
     * 4.15 (multi-year products) is ignored.
     *
     * @return array<int,array>
     */
    public static function products_config(): array {
        $raw = get_option( self::OPTION_PRODUCTS, [] );
        if ( ! is_array( $raw ) ) {
            return [];
        }
        $out = [];
        foreach ( $raw as $vid => $cfg ) {
            $vid = (int) $vid;
            if ( $vid <= 0 || ! is_array( $cfg ) || empty( $cfg['enabled'] ) ) {
                continue;
            }
            $type = (string) ( $cfg['member_type'] ?? '' );
            if ( ! in_array( $type, My_IAPSNJ_Schema::member_types(), true ) ) {
                continue;
            }
            $out[ $vid ] = [
                'label'       => (string) ( $cfg['label'] ?? '' ),
                'member_type' => $type,
                'lifetime'    => $type === My_IAPSNJ_Schema::TYPE_LIFETIME,
            ];
        }
        return $out;
    }

    /**
     * Price (cents) an Associate membership costs with the family discount.
     */
    public static function family_associate_cents(): int {
        $cents = (int) ( My_IAPSNJ_Plugin::settings()['family_associate_cents'] ?? 3000 );
        return $cents > 0 ? $cents : 3000; // a family price is always above zero
    }

    /**
     * What the family discount charges for a product costing $regular_cents:
     * the family price, never more than the regular price.
     */
    public static function family_price_for( int $regular_cents ): int {
        return min( $regular_cents, self::family_associate_cents() );
    }

    /**
     * Does the family discount apply to this product? Associate memberships only.
     */
    public static function family_discount_applies( ?array $cfg ): bool {
        return is_array( $cfg ) && ( $cfg['member_type'] ?? '' ) === My_IAPSNJ_Schema::TYPE_ASSOCIATE;
    }

    public static function product_config( int $variation_id ): ?array {
        return self::products_config()[ $variation_id ] ?? null;
    }

    /**
     * Human label for what a product grants ("Regular · 1 year", "Lifetime").
     */
    public static function product_grant_label( array $cfg ): string {
        if ( ! empty( $cfg['lifetime'] ) ) {
            return My_IAPSNJ_Schema::TYPE_LIFETIME;
        }
        return (string) $cfg['member_type'] . ' · ' . __( '1 year', 'my-iapsnj' );
    }

    /**
     * Persist the product configuration (admin screen). Unknown keys dropped.
     *
     * @param array<int,array> $config vid => ['label','enabled','member_type']
     */
    public static function save_products_config( array $config ): void {
        $clean = [];
        foreach ( $config as $vid => $cfg ) {
            $vid = (int) $vid;
            if ( $vid <= 0 || ! is_array( $cfg ) ) {
                continue;
            }
            $clean[ $vid ] = [
                'label'       => sanitize_text_field( (string) ( $cfg['label'] ?? '' ) ),
                'enabled'     => ! empty( $cfg['enabled'] ),
                'member_type' => sanitize_text_field( (string) ( $cfg['member_type'] ?? '' ) ),
            ];
        }
        update_option( self::OPTION_PRODUCTS, $clean );
    }

    /**
     * Every FluentCart product variation, for the configuration screen.
     *
     * @return array<int,array{id:int,post_id:int,title:string,price_cents:int,payment_type:string,status:string}>
     */
    public static function all_variations(): array {
        if ( ! class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
            return [];
        }
        $out = [];
        try {
            $variations = \FluentCart\App\Models\ProductVariation::query()->with( 'product' )->orderBy( 'post_id' )->get();
            foreach ( $variations as $v ) {
                $product_title = '';
                if ( isset( $v->product ) && is_object( $v->product ) ) {
                    $product_title = (string) ( $v->product->post_title ?? '' );
                }
                $title = trim( $product_title . ( $v->variation_title ? ' — ' . $v->variation_title : '' ) );
                $out[ (int) $v->id ] = [
                    'id'           => (int) $v->id,
                    'post_id'      => (int) $v->post_id,
                    'title'        => $title !== '' ? $title : ( 'Variation #' . (int) $v->id ),
                    'price_cents'  => (int) $v->item_price,
                    'payment_type' => (string) $v->payment_type,
                    'status'       => (string) ( $v->item_status ?? '' ),
                ];
            }
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: could not list FluentCart variations: ' . $e->getMessage() );
        }
        return $out;
    }

    /**
     * Instant-checkout URL for a variation (FluentCart 1.6 format, verified in
     * WebRoutes::registerRoutes). These are the Join-page buttons; the
     * application fields are collected on the checkout page itself.
     */
    public static function checkout_url( int $variation_id, array $extra = [] ): string {
        $url = site_url( '?fluent-cart=instant_checkout&item_id=' . $variation_id . '&quantity=1' );
        return $extra ? add_query_arg( $extra, $url ) : $url;
    }

    // -----------------------------------------------------------------------
    // Order → membership plan
    // -----------------------------------------------------------------------

    /**
     * Combine the configured items of an order into one membership outcome,
     * with the term computed from the payment date.
     *
     * @param object $order FluentCart Order (order_items loaded)
     * @param string $as_of Payment date Y-m-d (site timezone); '' = today
     * @return array{member_type:string,paid_through:string,years:int[],items:array,lifetime:bool,as_of:string}|null
     */
    public static function plan_for_order( $order, string $as_of = '' ): ?array {
        $config = self::products_config();
        if ( ! $config ) {
            return null;
        }
        $items = [];
        try {
            $items = $order->order_items ?? [];
        } catch ( \Throwable $e ) {
            $items = [];
        }

        $plan = [
            'member_type'  => '',
            'paid_through' => '',
            'years'        => [],
            'items'        => [],
            'lifetime'     => false,
            'as_of'        => My_IAPSNJ_Dates::ymd( $as_of ) ?: My_IAPSNJ_Dates::today(),
        ];
        foreach ( $items as $item ) {
            $vid = (int) ( $item->object_id ?? 0 );
            if ( ! isset( $config[ $vid ] ) ) {
                continue;
            }
            $cfg = $config[ $vid ];
            $plan['items'][] = [
                'variation_id' => $vid,
                'title'        => trim( (string) ( $item->post_title ?? '' ) . ' ' . (string) ( $item->title ?? '' ) ),
                'quantity'     => (int) ( $item->quantity ?? 1 ),
                'member_type'  => $cfg['member_type'],
            ];
            if ( My_IAPSNJ_Schema::member_type_rank( $cfg['member_type'] ) > My_IAPSNJ_Schema::member_type_rank( $plan['member_type'] ) ) {
                $plan['member_type'] = $cfg['member_type'];
            }
            if ( ! empty( $cfg['lifetime'] ) ) {
                $plan['lifetime'] = true;
            }
        }
        if ( ! $plan['items'] ) {
            return null;
        }
        if ( $plan['lifetime'] ) {
            $plan['paid_through'] = '';
            $plan['years']        = [];
            return $plan;
        }
        $term                 = My_IAPSNJ_Dates::membership_term( $plan['as_of'], self::renewal_cutover() );
        $plan['paid_through'] = $term['paid_through'];
        $plan['years']        = $term['years'];
        return $plan;
    }

    /**
     * The date a paid order counts from: the deposit date recorded for a
     * check, else (during a retry) the original payment date, else today
     * (order_paid fires at payment time).
     */
    public static function paid_as_of( $order ): string {
        try {
            $deposit = My_IAPSNJ_Dates::ymd( (string) $order->getMeta( self::META_DEPOSIT_DATE, '' ) );
            if ( $deposit !== '' ) {
                return $deposit;
            }
        } catch ( \Throwable $e ) {
            // fall through
        }
        // A retry of a payment taken earlier counts from when it was taken,
        // not from the day somebody pressed Retry (it could be the other side
        // of the renewal-season cutover).
        if ( self::$as_of_override !== '' ) {
            return self::$as_of_override;
        }
        return My_IAPSNJ_Dates::today();
    }

    // -----------------------------------------------------------------------
    // Hook: order paid
    // -----------------------------------------------------------------------

    /**
     * fluent_cart/order_paid and fluent_cart/renewal_paid.
     *
     * @param mixed $data ['order' => Order, …] or the Order itself (renewal_paid)
     */
    public function on_order_paid( $data ): void {
        $order = is_array( $data ) ? ( $data['order'] ?? null ) : $data;
        if ( ! is_object( $order ) || empty( $order->id ) ) {
            return;
        }
        try {
            $this->apply_paid_order( $order );
        } catch ( \Throwable $e ) {
            $this->record_failure( $order, $e );
        }
    }

    /**
     * An exception inside the membership update: log it (PHP log and the
     * order's activity log) and leave a mark the payment screens can read;
     * the order itself stays paid.
     */
    private function record_failure( $order, \Throwable $e ): void {
        error_log( 'My IAPSNJ: order_paid handler failed for order ' . (int) $order->id . ': ' . $e->getMessage() );
        $this->order_log( $order, 'My IAPSNJ: membership update FAILED', $e->getMessage(), 'error' );
        try {
            if ( ! $order->getMeta( self::META_APPLIED ) ) {
                $order->updateMeta( self::META_SKIPPED, 'update_failed' );
            }
        } catch ( \Throwable $ignored ) {
            // logging must never break the payment path
        }
    }

    /**
     * Retry the membership update of a paid order that was not applied (the
     * Retry button of the payment tabs). Runs exactly what order_paid runs,
     * so it is idempotent. An order that is already applied is not run
     * again: only a tag that is missing from its contact is re-attached.
     * The term counts from the original payment date: a check's deposit
     * date, else the card charge time, else today.
     *
     * @return array{ok:bool,message:string,as_of:string,status:?array} status: the Membership cell of the result
     */
    public static function retry_order( int $order_id ): array {
        $res = [ 'ok' => false, 'message' => '', 'as_of' => '', 'status' => null ];
        if ( ! self::is_available() ) {
            $res['message'] = __( 'FluentCart is not active.', 'my-iapsnj' );
            return $res;
        }
        $order = \FluentCart\App\Models\Order::query()->find( $order_id );
        if ( ! $order ) {
            $res['message'] = __( 'Order not found.', 'my-iapsnj' );
            return $res;
        }
        if ( (string) $order->payment_status !== 'paid' || $order->getMeta( self::META_REFUNDED ) ) {
            $res['message'] = sprintf(
                /* translators: %s: payment status */
                __( 'The order is not paid (status: %s), so there is nothing to apply.', 'my-iapsnj' ),
                (string) $order->payment_status
            );
            return $res;
        }
        $done = self::meta_array( $order, self::META_APPLIED );
        if ( is_array( $done ) ) {
            // Already applied: the only thing left to repair is a tag that is not on the contact.
            return self::retag_order( $order, $done );
        }

        $self           = self::get_instance();
        $res['as_of']   = self::original_payment_date( $order );
        self::$as_of_override = $res['as_of'];
        try {
            $self->apply_paid_order( $order );
        } catch ( \Throwable $e ) {
            $self->record_failure( $order, $e );
            $res['message'] = sprintf(
                /* translators: %s: error message */
                __( 'The membership update failed again: %s', 'my-iapsnj' ),
                $e->getMessage()
            );
            return $res;
        } finally {
            self::$as_of_override = '';
        }

        $fresh   = \FluentCart\App\Models\Order::query()->find( $order_id ) ?: $order;
        $applied = self::meta_array( $fresh, self::META_APPLIED );
        if ( ! is_array( $applied ) ) {
            $reason         = self::not_applied_reason( (string) $fresh->getMeta( self::META_SKIPPED, '' ) );
            $res['message'] = $reason['expected']
                ? __( 'This is not a membership product, so there is nothing to apply.', 'my-iapsnj' )
                : sprintf(
                    /* translators: %s: reason, e.g. "the order has no customer email" */
                    __( 'Still not applied: %s.', 'my-iapsnj' ),
                    $reason['text']
                );
            return $res;
        }
        My_IAPSNJ_Reports::flush_summary();
        $self->order_log(
            $fresh,
            'My IAPSNJ: membership applied on retry',
            sprintf( 'Applied by %s; the term was counted from %s.', wp_get_current_user()->user_login ?: 'system', $res['as_of'] !== '' ? $res['as_of'] : My_IAPSNJ_Dates::today() )
        );
        $res['ok']      = true;
        $res['status']  = My_IAPSNJ_Payments::membership_status( [ self::META_APPLIED => wp_json_encode( $applied ) ] );
        $res['message'] = sprintf(
            /* translators: 1: member type, 2: paid-through date */
            __( 'Membership applied: %1$s, paid through %2$s.', 'my-iapsnj' ),
            (string) $applied['member_type'],
            (string) $applied['paid_through'] !== '' ? My_IAPSNJ_Dates::ymd_display( (string) $applied['paid_through'] ) : '—'
        );
        return $res;
    }

    /**
     * Re-attach the tags an applied payment should have put on its contact
     * and that are not there now (a tag that failed to attach, or was
     * removed since). Changes nothing else: no member fields, no emails.
     *
     * @param array<string,mixed> $applied the order's META_APPLIED
     * @return array{ok:bool,message:string,as_of:string,status:?array}
     */
    private static function retag_order( $order, array $applied ): array {
        $res        = [ 'ok' => false, 'message' => '', 'as_of' => '', 'status' => null ];
        $subscriber = Subscriber::where( 'id', (int) ( $applied['subscriber_id'] ?? 0 ) )->first();
        if ( ! $subscriber instanceof Subscriber ) {
            $res['message'] = __( 'The member\'s CRM contact no longer exists.', 'my-iapsnj' );
            return $res;
        }
        $self     = self::get_instance();
        $expected = My_IAPSNJ_Schema::payment_tag_slugs( (array) ( $applied['years'] ?? [] ), (string) ( $applied['member_type'] ?? '' ) );
        $absent   = array_values( array_diff( $expected, My_IAPSNJ_Schema::managed_tag_slugs( $subscriber ) ) );
        $still    = $absent ? My_IAPSNJ_Schema::attach_verified( $subscriber, $absent ) : [];
        $fixed    = array_values( array_diff( $absent, $still ) );

        if ( $fixed || (array) ( $applied['tags_missing'] ?? [] ) !== $still ) {
            if ( $fixed ) {
                $applied['tags_added'] = array_values( array_unique( array_merge( (array) ( $applied['tags_added'] ?? [] ), $fixed ) ) );
            }
            $applied['tags_missing'] = $still;
            $order->updateMeta( self::META_APPLIED, $applied );
        }
        $res['status'] = My_IAPSNJ_Payments::membership_status( [ self::META_APPLIED => wp_json_encode( $applied ) ] );

        $titles = static function ( array $slugs ): string {
            return implode( ', ', array_map( [ 'My_IAPSNJ_Schema', 'tag_title' ], $slugs ) );
        };
        if ( $still ) {
            $self->order_log( $order, 'My IAPSNJ: tags could not be re-attached', 'Still not on the contact: ' . $titles( $still ) . '.', 'error' );
            $res['message'] = sprintf(
                /* translators: %s: tag names */
                __( 'Could not attach: %s. See the order\'s activity log.', 'my-iapsnj' ),
                $titles( $still )
            );
            return $res;
        }
        $res['ok'] = true;
        if ( ! $fixed ) {
            $res['message'] = __( 'Every tag is already on the contact: nothing to do.', 'my-iapsnj' );
            return $res;
        }
        My_IAPSNJ_Reports::flush_summary();
        $self->order_log(
            $order,
            'My IAPSNJ: tags re-attached',
            sprintf( 'Re-attached %s by %s.', $titles( $fixed ), wp_get_current_user()->user_login ?: 'system' )
        );
        $res['message'] = sprintf(
            /* translators: %s: tag names */
            __( 'Tags re-attached: %s.', 'my-iapsnj' ),
            $titles( $fixed )
        );
        return $res;
    }

    /**
     * When a paid order was actually paid, for a retry: the deposit date a
     * check carries, else the time of its latest successful charge (site
     * timezone), else '' (paid_as_of() then falls back to today).
     */
    private static function original_payment_date( $order ): string {
        try {
            $deposit = My_IAPSNJ_Dates::ymd( (string) $order->getMeta( self::META_DEPOSIT_DATE, '' ) );
            if ( $deposit !== '' ) {
                return $deposit;
            }
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $at = $wpdb->get_var( $wpdb->prepare(
                "SELECT MAX(created_at) FROM {$wpdb->prefix}fct_order_transactions WHERE order_id = %d AND transaction_type = 'charge' AND status = 'succeeded'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                (int) $order->id
            ) );
            return $at ? My_IAPSNJ_Dates::mysql_utc_display( (string) $at, 'Y-m-d' ) : '';
        } catch ( \Throwable $e ) {
            return '';
        }
    }

    /**
     * Why a paid order did not update the CRM, in words.
     *
     * @param string $code The order's META_SKIPPED value ('' = nothing on record).
     * @return array{text:string,expected:bool} expected: nothing is wrong (not a membership order)
     */
    public static function not_applied_reason( string $code ): array {
        switch ( $code ) {
            case 'no_configured_membership_product':
                return [ 'text' => __( 'Not a membership product', 'my-iapsnj' ), 'expected' => true ];
            case 'no_customer_email':
                return [ 'text' => __( 'the order has no customer email', 'my-iapsnj' ), 'expected' => false ];
            case 'contact_upsert_failed':
                return [ 'text' => __( 'the CRM contact could not be created or updated', 'my-iapsnj' ), 'expected' => false ];
            case 'update_failed':
                return [ 'text' => __( 'the membership update failed', 'my-iapsnj' ), 'expected' => false ];
        }
        return [
            'text'     => $code !== '' ? $code : __( 'no membership update is on record for this order', 'my-iapsnj' ),
            'expected' => false,
        ];
    }

    /**
     * Apply membership state for a paid order. Idempotent per order.
     *
     * @param object $order FluentCart Order
     * @return array|null What was applied, or null when skipped.
     */
    public function apply_paid_order( $order ): ?array {
        if ( (string) $order->payment_status !== 'paid' ) {
            return null;
        }
        if ( $order->getMeta( self::META_APPLIED ) ) {
            return null; // idempotent: order_paid and renewal_paid may both fire
        }

        $order->load( [ 'customer', 'order_items', 'billing_address' ] );

        // Subscription renewals are ordinary orders of type "renewal": same
        // rule, term counted from the renewal payment date.
        $plan = self::plan_for_order( $order, self::paid_as_of( $order ) );
        if ( ! $plan ) {
            $order->updateMeta( self::META_SKIPPED, 'no_configured_membership_product' );
            $this->order_log(
                $order,
                'My IAPSNJ: membership not applied',
                'None of the order items is configured in My IAPSNJ → Settings → Config → Product Mapping (variation ids may have changed). Items: ' . My_IAPSNJ_Checkout_Fields::order_item_ids( $order ),
                'warning'
            );
            return null;
        }

        $email = $this->order_email( $order );
        if ( ! is_email( $email ) ) {
            $order->updateMeta( self::META_SKIPPED, 'no_customer_email' );
            $this->order_log( $order, 'My IAPSNJ: membership not applied', 'Order has no customer email.', 'error' );
            return null;
        }

        // ---- Snapshot before we touch anything (used by refunds) ----------
        $existing = $this->find_subscriber( $email, $order );
        $had_history = $existing instanceof Subscriber && My_IAPSNJ_Schema::has_membership_history( $existing );
        $snapshot = [
            'subscriber_id' => $existing ? (int) $existing->id : 0,
            'member_type'   => $existing ? My_IAPSNJ_Schema::field( $existing, My_IAPSNJ_Schema::FIELD_MEMBER_TYPE ) : '',
            'paid_through'  => $existing ? My_IAPSNJ_Schema::field( $existing, My_IAPSNJ_Schema::FIELD_PAID_THROUGH ) : '',
            'tags'          => $existing ? My_IAPSNJ_Schema::managed_tag_slugs( $existing ) : [],
        ];
        // OrderMeta json-encodes arrays on write and decodes on read; store the
        // array itself and read it back through meta_array().
        $order->updateMeta( self::META_SNAPSHOT, $snapshot );

        // ---- Upsert contact (email, names, address) ------------------------
        $subscriber = $this->upsert_contact_from_order( $order, $existing );
        if ( ! $subscriber instanceof Subscriber ) {
            $order->updateMeta( self::META_SKIPPED, 'contact_upsert_failed' );
            $this->order_log( $order, 'My IAPSNJ: membership not applied', 'FluentCRM contact could not be created or updated.', 'error' );
            return null;
        }

        // ---- Application fields collected at checkout ---------------------
        My_IAPSNJ_Checkout_Fields::apply_to_contact( $order, $subscriber );

        // ---- member_type / paid_through -----------------------------------
        $new_type = $plan['member_type'];
        $old_type = $snapshot['member_type'];
        // A purchase never lowers a member's type (Lifetime / Honorary stay).
        if ( My_IAPSNJ_Schema::member_type_rank( $old_type ) > My_IAPSNJ_Schema::member_type_rank( $new_type ) ) {
            $new_type = $old_type;
        }
        $fields = [ My_IAPSNJ_Schema::FIELD_MEMBER_TYPE => $new_type ];
        if ( My_IAPSNJ_Schema::is_comped_type( $new_type ) ) {
            // Never a far-future date: null (deleted) is the contract.
            $fields[ My_IAPSNJ_Schema::FIELD_PAID_THROUGH ] = '';
        } else {
            $fields[ My_IAPSNJ_Schema::FIELD_PAID_THROUGH ] = My_IAPSNJ_Dates::ymd_max( $snapshot['paid_through'], $plan['paid_through'] );
        }
        My_IAPSNJ_Schema::set_fields( $subscriber, $fields );

        // ---- Tags ----------------------------------------------------------
        $add_slugs = My_IAPSNJ_Schema::payment_tag_slugs( $plan['years'], $new_type );
        // Attach, then read the contact back: a tag that is not on it afterwards
        // is recorded (and flagged on the payment screens), never assumed.
        $tags_missing = My_IAPSNJ_Schema::attach_verified( $subscriber, $add_slugs );
        $tags_added   = array_values( array_diff( $add_slugs, $snapshot['tags'], $tags_missing ) );
        $remove_ids = My_IAPSNJ_Schema::tag_ids( [ My_IAPSNJ_Schema::TAG_PENDING_CHECK, My_IAPSNJ_Schema::TAG_ABANDONED ] );
        $subscriber->detachTags( array_values( $remove_ids ) );

        // ---- WordPress login -----------------------------------------------
        $user_id = $this->ensure_wp_user( $subscriber, $order );

        // ---- Member-Active tag + WordPress role ---------------------------
        self::reconcile_contact( $subscriber );

        // ---- Application ---------------------------------------------------
        $app = My_IAPSNJ_Applications::resolve_for_order( $order );
        if ( $app ) {
            My_IAPSNJ_Applications::mark_paid( $app, (int) $order->id );
        }

        // ---- New member? ---------------------------------------------------
        // Judged on the contact as it was before this payment. Any prior
        // membership on record (see has_membership_history) makes this a
        // renewal, whatever kind the application was stamped with at checkout.
        $is_new = ! $had_history;

        // ---- join_date: whenever empty, never overwrite a valid date ------
        $join_now = My_IAPSNJ_Dates::normalize_join_date( My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_JOIN_DATE ) );
        if ( $join_now === '' ) {
            $proposed = My_IAPSNJ_Crm_Fields::proposed_join_date( $subscriber, $plan['as_of'] );
            if ( $proposed['date'] !== '' ) {
                My_IAPSNJ_Schema::set_fields( $subscriber, [ My_IAPSNJ_Schema::FIELD_JOIN_DATE => $proposed['date'] ] );
            }
        } elseif ( $join_now !== My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_JOIN_DATE ) ) {
            My_IAPSNJ_Schema::set_fields( $subscriber, [ My_IAPSNJ_Schema::FIELD_JOIN_DATE => $join_now ] );
        }

        // ---- member_status (Deceased is never overwritten) ----------------
        if ( ! My_IAPSNJ_Crm_Fields::is_deceased( $subscriber ) ) {
            My_IAPSNJ_Crm_Fields::sync_status( $subscriber, false );
        }

        $applied = [
            'subscriber_id' => (int) $subscriber->id,
            'user_id'       => $user_id,
            'member_type'   => $new_type,
            'paid_through'  => $fields[ My_IAPSNJ_Schema::FIELD_PAID_THROUGH ],
            'years'         => $plan['years'],
            'tags_added'    => $tags_added,
            'tags_missing'  => $tags_missing,
            'items'         => $plan['items'],
            'application'   => $app ? (int) $app->id : 0,
            'as_of'         => $plan['as_of'],
            'order_type'    => (string) $order->type,
            'kind'          => $is_new ? 'join' : 'renewal',
            'source'        => (string) ( $order->getMeta( self::META_SOURCE ) ?: 'checkout' ),
            'payment'       => (string) $order->payment_method === self::OFFLINE_METHOD
                ? My_IAPSNJ_Payments::normalize_method( (string) $order->getMeta( self::META_PAY_METHOD ) )
                : 'card',
            'applied_at'    => My_IAPSNJ_Dates::now_utc(),
        ];
        $order->updateMeta( self::META_APPLIED, $applied );
        $order->deleteMeta( self::META_PENDING );
        $order->deleteMeta( self::META_SKIPPED ); // an earlier run may have been skipped; it is not now

        $this->order_log(
            $order,
            'My IAPSNJ: membership updated',
            sprintf(
                'Contact #%d: member_type=%s, paid_through=%s (paid %s, cutover %s), tags added: %s',
                (int) $subscriber->id,
                $new_type,
                $applied['paid_through'] !== '' ? $applied['paid_through'] : 'null',
                $plan['as_of'],
                self::renewal_cutover(),
                $tags_added ? implode( ', ', $tags_added ) : '(none)'
            )
        );

        if ( $tags_missing ) {
            $titles = implode( ', ', array_map( [ 'My_IAPSNJ_Schema', 'tag_title' ], $tags_missing ) );
            error_log( 'My IAPSNJ: order ' . (int) $order->id . ': tag(s) not on contact #' . (int) $subscriber->id . ' after attaching: ' . $titles );
            $this->order_log(
                $order,
                'My IAPSNJ: tags NOT attached',
                'The membership was updated, but these tags are not on the contact after attaching them: ' . $titles . '. Use Re-attach tags on the Payments screens.',
                'error'
            );
        }

        /**
         * A member's payment has been applied to the CRM.
         *
         * @param Subscriber $subscriber
         * @param object     $order   FluentCart Order
         * @param array      $applied What changed (member_type, paid_through, years, kind …)
         */
        do_action( 'my_iapsnj/membership_paid', $subscriber, $order, $applied );

        // ---- WordPress role ----------------------------------------------
        // FluentCRM fired contact_updated during the upsert above, before the
        // membership fields were set; apply the role again with the final
        // member_type / paid_through.
        self::apply_wp_role( $subscriber );

        // The member's own Welcome / Renewal email and the staff notices
        // (Settings → Emails): once per order, only now that it is paid.
        My_IAPSNJ_Notifications::after_payment( $subscriber, $order, $applied );

        if ( $is_new ) {
            do_action( 'my_iapsnj/new_member', $subscriber, $order, $applied );
        }

        return $applied;
    }

    // -----------------------------------------------------------------------
    // Membership state: Member-Active tag, WordPress role, daily expiry
    // -----------------------------------------------------------------------

    /**
     * 'active' (comped, Lifetime tag, or paid through today or later),
     * 'expired' (paid_through in the past or missing), '' (no member_type
     * and no Lifetime tag: not a member), 'deceased'.
     *
     * Lifetime tags (`lifetime` and the older `lifetime-member`) count as
     * active even when member_type is not Lifetime, so the daily expiry
     * job does not remove Member-Active that status reconcile would add
     * back on the same run.
     *
     * @param array<string,mixed> $custom contact custom fields
     * @param string[]            $tags   managed tag slugs
     */
    public static function state_of( array $custom, array $tags = [] ): string {
        $type = $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_TYPE ] ?? '';
        $type = is_array( $type ) ? (string) reset( $type ) : (string) $type;
        $status = $custom[ My_IAPSNJ_Schema::FIELD_MEMBER_STATUS ] ?? '';
        $status = is_array( $status ) ? (string) reset( $status ) : (string) $status;
        if ( $status === My_IAPSNJ_Schema::STATUS_DECEASED || in_array( My_IAPSNJ_Schema::TAG_DECEASED, $tags, true ) ) {
            return 'deceased';
        }
        if ( $type === My_IAPSNJ_Schema::TYPE_LIFETIME || My_IAPSNJ_Schema::has_lifetime_tag( $tags ) ) {
            return 'active';
        }
        if ( $type === '' ) {
            return '';
        }
        $pt = $custom[ My_IAPSNJ_Schema::FIELD_PAID_THROUGH ] ?? '';
        $pt = is_array( $pt ) ? (string) reset( $pt ) : (string) $pt;
        return My_IAPSNJ_Schema::is_active_state( $type, $pt ) ? 'active' : 'expired';
    }

    /**
     * Make the Member-Active tag and the WordPress role match the contact's
     * state. Fires my_iapsnj/membership_expired when the tag comes off.
     *
     * @param array<string,mixed>|null $custom       pre-loaded custom fields
     * @param string[]|null            $current_tags pre-loaded managed tag slugs
     * @return array{state:string,tag:string,role:string} tag: 'added' | 'removed' | ''
     */
    public static function reconcile_contact( Subscriber $subscriber, ?array $custom = null, ?array $current_tags = null ): array {
        if ( $custom === null ) {
            $custom = $subscriber->custom_fields();
        }
        // Always read the live tags. Callers such as the expiry job pass a
        // partial list (Member-Active only), which would hide a Lifetime tag.
        $current_tags = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
        $state        = self::state_of( $custom, $current_tags );
        $out          = [ 'state' => $state, 'tag' => '', 'role' => '' ];
        if ( $state === 'deceased' || in_array( My_IAPSNJ_Schema::TAG_DECEASED, $current_tags, true ) ) {
            // Never reactivate or expire a deceased contact.
            My_IAPSNJ_Crm_Fields::sync_status( $subscriber, false );
            $out['state'] = 'deceased';
            return $out;
        }
        if ( $state === '' ) {
            $done = self::reconcile_non_member( $subscriber, $current_tags, $out );
            My_IAPSNJ_Crm_Fields::sync_status( $subscriber, false );
            return $done;
        }
        $ids    = My_IAPSNJ_Schema::tag_ids( [ My_IAPSNJ_Schema::TAG_ACTIVE ] );
        $tag_id = (int) ( $ids[ My_IAPSNJ_Schema::TAG_ACTIVE ] ?? 0 );
        if ( $current_tags === null ) {
            $current_tags = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
        }
        $has = in_array( My_IAPSNJ_Schema::TAG_ACTIVE, $current_tags, true );
        if ( $tag_id && $state === 'active' && ! $has ) {
            $subscriber->attachTags( [ $tag_id ] );
            $out['tag'] = 'added';
        } elseif ( $tag_id && $state === 'expired' && $has ) {
            $subscriber->detachTags( [ $tag_id ] );
            $out['tag'] = 'removed';
        }
        if ( ! empty( $subscriber->user_id ) ) {
            try {
                $out['role'] = My_IAPSNJ_Engine::apply_role( $subscriber, (int) $subscriber->user_id, $custom );
            } catch ( \Throwable $e ) {
                error_log( 'My IAPSNJ: role update failed for contact #' . (int) $subscriber->id . ': ' . $e->getMessage() );
            }
        }
        if ( $out['tag'] === 'removed' ) {
            /**
             * A membership lapsed: paid_through is past, Member-Active removed,
             * role dropped.
             *
             * @param Subscriber $subscriber
             * @param array      $custom custom fields at the time
             */
            do_action( 'my_iapsnj/membership_expired', $subscriber, $custom );
        }
        My_IAPSNJ_Crm_Fields::sync_status( $subscriber, false );
        return $out;
    }

    /**
     * A contact with no member_type is not a member: it must not keep the
     * Member-Active tag or a member role. This is the state a full refund of
     * a first-ever payment leaves behind (the refund restores member_type to
     * the pre-payment ''). The tag comes off and a managed member role drops
     * to the expired role. my_iapsnj/membership_expired is not fired: no
     * membership lapsed (the refund fires my_iapsnj/membership_refunded).
     *
     * @param string[]|null                               $current_tags pre-loaded managed tag slugs
     * @param array{state:string,tag:string,role:string} $out
     * @return array{state:string,tag:string,role:string}
     */
    private static function reconcile_non_member( Subscriber $subscriber, ?array $current_tags, array $out ): array {
        if ( $current_tags === null ) {
            $current_tags = My_IAPSNJ_Schema::managed_tag_slugs( $subscriber );
        }
        if ( in_array( My_IAPSNJ_Schema::TAG_ACTIVE, $current_tags, true ) ) {
            $ids    = My_IAPSNJ_Schema::tag_ids( [ My_IAPSNJ_Schema::TAG_ACTIVE ] );
            $tag_id = (int) ( $ids[ My_IAPSNJ_Schema::TAG_ACTIVE ] ?? 0 );
            if ( $tag_id ) {
                $subscriber->detachTags( [ $tag_id ] );
                $out['tag'] = 'removed';
            }
        }
        if ( ! empty( $subscriber->user_id ) ) {
            try {
                $out['role'] = self::drop_member_role( (int) $subscriber->user_id );
            } catch ( \Throwable $e ) {
                error_log( 'My IAPSNJ: role update failed for contact #' . (int) $subscriber->id . ': ' . $e->getMessage() );
            }
        }
        return $out;
    }

    /**
     * Move a user who holds a mapped member role to the expired role, with
     * the managed-role rules of My_IAPSNJ_Engine::apply_role(): only users
     * whose roles are all managed (mapped roles, subscriber, the expired
     * role) are touched, so administrators, editors and any other staff or
     * unmanaged account keep their role. A user holding no mapped role, or
     * a site with no role map, is left alone.
     *
     * @return string the role set, '' when nothing changed
     */
    private static function drop_member_role( int $user_id ): string {
        $map = My_IAPSNJ_Engine::role_map();
        if ( ! $map ) {
            return '';
        }
        $expired = My_IAPSNJ_Engine::expired_role();
        if ( $expired === '' || $expired === 'administrator' || ! get_role( $expired ) ) {
            return '';
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return '';
        }
        $current = (array) $user->roles;
        if ( $current === [ $expired ] ) {
            return '';
        }
        $mapped  = array_values( array_unique( array_values( $map ) ) );
        $managed = array_unique( array_filter( array_merge( $mapped, [ 'subscriber', $expired ] ), 'strlen' ) );
        $holds   = false;
        foreach ( $current as $r ) {
            if ( ! in_array( $r, $managed, true ) ) {
                return ''; // staff account: never touched
            }
            if ( $r !== $expired && in_array( $r, $mapped, true ) ) {
                $holds = true;
            }
        }
        if ( ! $holds ) {
            return '';
        }
        $user->set_role( $expired );
        return $expired;
    }

    /**
     * One Preview / Apply sample line: "email → expire (paid through …)".
     *
     * @param array<string,string> $custom
     */
    private static function expiry_sample( string $email, array $custom, bool $expire ): string {
        $pt = (string) ( $custom[ My_IAPSNJ_Schema::FIELD_PAID_THROUGH ] ?? '' );
        return sprintf(
            '%s → %s (paid through %s)',
            $email,
            $expire ? 'expire' : 'activate',
            $pt !== '' ? My_IAPSNJ_Dates::ymd_display( $pt ) : 'n/a'
        );
    }

    /**
     * Daily expiry / reconciliation: every contact with a member_type whose
     * Member-Active tag disagrees with its state gets the tag added or
     * removed and its WordPress role updated. Idempotent; safe to run any
     * time (also the way migrated members get their tag and role).
     *
     * @param bool $dry   Report only.
     * @param int  $limit Max contacts to change (0 = all).
     * @return array{active:int,expired:int,to_activate:int,to_expire:int,activated:int,expired_now:int,roles_changed:int,samples:string[],dry:bool}
     */
    public static function run_expirations( bool $dry = false, int $limit = 0 ): array {
        global $wpdb;
        $report = [ 'active' => 0, 'expired' => 0, 'to_activate' => 0, 'to_expire' => 0, 'activated' => 0, 'expired_now' => 0, 'roles_changed' => 0, 'samples' => [], 'dry' => $dry ];

        $meta = $wpdb->prefix . 'fc_subscriber_meta';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT subscriber_id, `key`, value FROM {$meta} WHERE object_type = 'custom_field' AND `key` IN (%s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            My_IAPSNJ_Schema::FIELD_MEMBER_TYPE,
            My_IAPSNJ_Schema::FIELD_PAID_THROUGH,
            My_IAPSNJ_Schema::FIELD_MEMBER_STATUS
        ), ARRAY_A );
        $contacts = [];
        foreach ( (array) $rows as $r ) {
            $value = maybe_unserialize( (string) $r['value'] );
            $contacts[ (int) $r['subscriber_id'] ][ (string) $r['key'] ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
        }

        $ids    = My_IAPSNJ_Schema::tag_ids( [ My_IAPSNJ_Schema::TAG_ACTIVE, My_IAPSNJ_Schema::TAG_DECEASED, My_IAPSNJ_Schema::TAG_LIFETIME ] );
        $tag_id = (int) ( $ids[ My_IAPSNJ_Schema::TAG_ACTIVE ] ?? 0 );
        $dead_id = (int) ( $ids[ My_IAPSNJ_Schema::TAG_DECEASED ] ?? 0 );
        $life_id = (int) ( $ids[ My_IAPSNJ_Schema::TAG_LIFETIME ] ?? 0 );
        $legacy_life = \FluentCrm\App\Models\Tag::where( 'slug', My_IAPSNJ_Schema::TAG_LIFETIME_MEMBER )->first();
        $legacy_life_id = $legacy_life ? (int) $legacy_life->id : 0;
        $pivot  = $wpdb->prefix . 'fc_subscriber_pivot';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $tagged = $tag_id ? array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT subscriber_id FROM {$pivot} WHERE object_type = %s AND object_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            'FluentCrm\App\Models\Tag',
            $tag_id
        ) ) ) : [];
        $tagged = array_flip( $tagged );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $deceased = $dead_id ? array_flip( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT subscriber_id FROM {$pivot} WHERE object_type = %s AND object_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            'FluentCrm\App\Models\Tag',
            $dead_id
        ) ) ) ) : [];
        $lifetime_ids = array_values( array_filter( [ $life_id, $legacy_life_id ] ) );
        $lifetime = [];
        if ( $lifetime_ids ) {
            $in = implode( ',', array_map( 'intval', $lifetime_ids ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            $lifetime = array_flip( array_map( 'intval', (array) $wpdb->get_col(
                "SELECT DISTINCT subscriber_id FROM {$pivot} WHERE object_type = 'FluentCrm\\App\\Models\\Tag' AND object_id IN ({$in})"
            ) ) );
        }

        $work = [];
        foreach ( $contacts as $sid => $custom ) {
            if ( isset( $deceased[ $sid ] ) ) {
                continue;
            }
            $contact_tags = isset( $lifetime[ $sid ] ) ? [ My_IAPSNJ_Schema::TAG_LIFETIME ] : [];
            $state = self::state_of( $custom, $contact_tags );
            if ( $state === '' || $state === 'deceased' ) {
                continue;
            }
            $report[ $state ]++;
            $has = isset( $tagged[ $sid ] );
            if ( $state === 'active' && ! $has ) {
                $report['to_activate']++;
                $work[ $sid ] = [ $custom, [] ];
            } elseif ( $state === 'expired' && $has ) {
                $report['to_expire']++;
                $work[ $sid ] = [ $custom, [ My_IAPSNJ_Schema::TAG_ACTIVE ] ];
            }
        }

        if ( $dry ) {
            // Report only: the counts are already known, so load contacts
            // just for the samples shown (the first 50 that exist, within
            // $limit) rather than one query per affected contact.
            $want = $limit > 0 ? min( 50, $limit ) : 50;
            foreach ( array_chunk( array_keys( $work ), 50 ) as $chunk ) {
                if ( count( $report['samples'] ) >= $want ) {
                    break;
                }
                $emails = [];
                foreach ( Subscriber::whereIn( 'id', $chunk )->get() as $sub ) {
                    $emails[ (int) $sub->id ] = (string) $sub->email;
                }
                foreach ( $chunk as $sid ) {
                    if ( count( $report['samples'] ) >= $want ) {
                        break;
                    }
                    if ( isset( $emails[ $sid ] ) ) {
                        $report['samples'][] = self::expiry_sample( $emails[ $sid ], $work[ $sid ][0], ! empty( $work[ $sid ][1] ) );
                    }
                }
            }
            return $report;
        }

        $done = 0;
        foreach ( $work as $sid => [ $custom, $tags ] ) {
            if ( $limit > 0 && $done >= $limit ) {
                break;
            }
            $subscriber = Subscriber::where( 'id', $sid )->first();
            if ( ! $subscriber instanceof Subscriber ) {
                continue;
            }
            if ( count( $report['samples'] ) < 50 ) {
                $report['samples'][] = self::expiry_sample( (string) $subscriber->email, $custom, ! empty( $tags ) );
            }
            $done++;
            try {
                $r = self::reconcile_contact( $subscriber, $custom, $tags );
            } catch ( \Throwable $e ) {
                error_log( 'My IAPSNJ: expiry failed for contact #' . $sid . ': ' . $e->getMessage() );
                continue;
            }
            if ( $r['tag'] === 'added' ) {
                $report['activated']++;
            } elseif ( $r['tag'] === 'removed' ) {
                $report['expired_now']++;
            }
            if ( $r['role'] !== '' ) {
                $report['roles_changed']++;
            }
        }
        if ( ! $dry ) {
            update_option( 'my_iapsnj_last_expiry_run', [ 'at' => My_IAPSNJ_Dates::now_utc(), 'report' => array_diff_key( $report, [ 'samples' => 1 ] ) ], false );
        }
        return $report;
    }

    public function on_daily_cron(): void {
        try {
            self::run_expirations( false );
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: daily expiry run failed: ' . $e->getMessage() );
        }
        // Backstop: any contact whose member_number is not its user ID (edited
        // through a path that fires no event, imported, linked since) is put right.
        try {
            $numbers = My_IAPSNJ_Engine::backfill_member_numbers();
            if ( ! empty( $numbers['error'] ) ) {
                error_log( 'My IAPSNJ: daily member-number run failed: ' . $numbers['error'] );
            } else {
                error_log( sprintf(
                    'My IAPSNJ: daily member-number run filled %d, replaced %d, unlinked %d.',
                    (int) $numbers['filled'],
                    (int) $numbers['corrected'],
                    (int) $numbers['unlinked']
                ) );
            }
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: daily member-number run failed: ' . $e->getMessage() );
        }
        try {
            $types = My_IAPSNJ_Crm_Fields::reconcile_member_types( false );
            error_log( sprintf( 'My IAPSNJ: daily member-type reconcile checked %d, changed %d.', (int) $types['checked'], (int) $types['changed'] ) );
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: daily member-type reconcile failed: ' . $e->getMessage() );
        }
        try {
            $status = My_IAPSNJ_Crm_Fields::reconcile_statuses( false, false );
            error_log( sprintf( 'My IAPSNJ: daily member-status reconcile checked %d, changed %d, deceased %d.', (int) $status['checked'], (int) $status['changed'], (int) $status['deceased'] ) );
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: daily member-status reconcile failed: ' . $e->getMessage() );
        }
    }

    /**
     * Schedule the daily run at 00:30 site time if it is not scheduled.
     */
    public static function ensure_cron(): void {
        if ( wp_next_scheduled( self::CRON_HOOK ) ) {
            return;
        }
        try {
            $first = ( new \DateTime( 'tomorrow 00:30', wp_timezone() ) )->getTimestamp();
        } catch ( \Throwable $e ) {
            $first = time() + DAY_IN_SECONDS;
        }
        wp_schedule_event( $first, 'daily', self::CRON_HOOK );
    }

    /**
     * Give the contact's linked WordPress user the role its membership calls
     * for (Settings → Config → Roles; no-op when the contact
     * has no user yet). Best effort.
     */
    public static function apply_wp_role( Subscriber $subscriber ): void {
        My_IAPSNJ_Engine::get_instance()->sync_role( $subscriber );
    }

    // -----------------------------------------------------------------------
    // Hook: offline order placed (check selected at checkout)
    // -----------------------------------------------------------------------

    /**
     * @param array $data ['order' => Order, 'customer' => Customer, 'transaction' => OrderTransaction]
     */
    public function on_order_placed_offline( $data ): void {
        $order = is_array( $data ) ? ( $data['order'] ?? null ) : null;
        if ( ! is_object( $order ) || empty( $order->id ) ) {
            return;
        }
        try {
            if ( ! self::plan_for_order( $order ) ) {
                return; // not a membership product
            }
            $email = $this->order_email( $order );
            if ( ! is_email( $email ) ) {
                return;
            }
            $subscriber = $this->upsert_contact_from_order( $order, $this->find_subscriber( $email, $order ) );
            if ( $subscriber instanceof Subscriber ) {
                $ids = My_IAPSNJ_Schema::tag_ids( [ My_IAPSNJ_Schema::TAG_PENDING_CHECK, My_IAPSNJ_Schema::TAG_ABANDONED ] );
                $subscriber->attachTags( [ $ids[ My_IAPSNJ_Schema::TAG_PENDING_CHECK ] ] );
                $subscriber->detachTags( [ $ids[ My_IAPSNJ_Schema::TAG_ABANDONED ] ] );
                // Profile data from the application (department, rank …); not membership state.
                My_IAPSNJ_Checkout_Fields::apply_to_contact( $order, $subscriber );
                self::apply_wp_role( $subscriber );
            }
            $app = My_IAPSNJ_Applications::resolve_for_order( $order );
            if ( $app ) {
                My_IAPSNJ_Applications::mark_awaiting_check( $app, (int) $order->id );
            }
            $order->updateMeta( self::META_PENDING, '1' );
            if ( ! $order->getMeta( self::META_SOURCE ) ) {
                $order->updateMeta( self::META_SOURCE, 'checkout' );
            }
            $this->order_log( $order, 'My IAPSNJ: check payment pending', 'Contact tagged Payment-Pending-Check. Mark the order paid from My IAPSNJ → Payments → Open Invoices when the check clears.' );
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: order_placed_offline handler failed for order ' . (int) $order->id . ': ' . $e->getMessage() );
        }
    }

    // -----------------------------------------------------------------------
    // Hook: full refund
    // -----------------------------------------------------------------------

    /**
     * Reverse exactly what this order applied: the tags it added and the
     * member_type / paid_through values it replaced.
     */
    public function on_order_fully_refunded( $data ): void {
        $order = is_array( $data ) ? ( $data['order'] ?? null ) : null;
        if ( ! is_object( $order ) || empty( $order->id ) ) {
            return;
        }
        try {
            $applied  = self::meta_array( $order, self::META_APPLIED );
            $snapshot = self::meta_array( $order, self::META_SNAPSHOT );
            if ( ! is_array( $applied ) || $order->getMeta( self::META_REFUNDED ) ) {
                return;
            }
            $superseded = [];
            $subscriber = Subscriber::where( 'id', (int) ( $applied['subscriber_id'] ?? 0 ) )->first();
            if ( $subscriber instanceof Subscriber ) {
                $added = (array) ( $applied['tags_added'] ?? [] );
                if ( $added ) {
                    $subscriber->detachTags( array_values( My_IAPSNJ_Schema::tag_ids( $added ) ) );
                }
                // Restore a field only if it still holds what this order set.
                // A later, unrelated payment may have moved it since; that
                // order's effect must survive the refund of this one.
                $restore = [];
                if ( is_array( $snapshot ) ) {
                    $current_type = My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_MEMBER_TYPE );
                    $current_pt   = My_IAPSNJ_Dates::ymd( My_IAPSNJ_Schema::field( $subscriber, My_IAPSNJ_Schema::FIELD_PAID_THROUGH ) );
                    if ( $current_type === (string) ( $applied['member_type'] ?? '' ) ) {
                        $restore[ My_IAPSNJ_Schema::FIELD_MEMBER_TYPE ] = (string) ( $snapshot['member_type'] ?? '' );
                    } else {
                        $superseded[] = My_IAPSNJ_Schema::FIELD_MEMBER_TYPE;
                    }
                    if ( $current_pt === My_IAPSNJ_Dates::ymd( $applied['paid_through'] ?? '' ) ) {
                        $restore[ My_IAPSNJ_Schema::FIELD_PAID_THROUGH ] = (string) ( $snapshot['paid_through'] ?? '' );
                    } else {
                        $superseded[] = My_IAPSNJ_Schema::FIELD_PAID_THROUGH;
                    }
                }
                if ( $restore ) {
                    My_IAPSNJ_Schema::set_fields( $subscriber, $restore );
                }
                self::reconcile_contact( $subscriber );
                self::apply_wp_role( $subscriber );
            }
            My_IAPSNJ_Applications::mark_refunded_for_order( (int) $order->id );
            $order->updateMeta( self::META_REFUNDED, My_IAPSNJ_Dates::now_utc() );
            $this->order_log(
                $order,
                'My IAPSNJ: membership reverted',
                'Full refund: tags removed and member_type / paid_through restored from the pre-payment snapshot.'
                . ( $superseded ? ' Left unchanged because a later order superseded them: ' . implode( ', ', $superseded ) . '.' : '' )
            );

            do_action( 'my_iapsnj/membership_refunded', $subscriber, $order, $applied, $snapshot );
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: refund handler failed for order ' . (int) $order->id . ': ' . $e->getMessage() );
        }
    }

    // -----------------------------------------------------------------------
    // Email notification gate
    // -----------------------------------------------------------------------

    /**
     * Record Payment creates an offline order and marks it paid in the same
     * request. The member mailed the check already; FluentCart's "order placed,
     * please pay" email would be nonsense, so it is suppressed. The receipt
     * (order_paid_customer) still goes out.
     */
    public function filter_email_notification( $should, $args ) {
        if ( self::$suppress_offline_mail && is_array( $args ) && ( $args['event'] ?? '' ) === 'order_placed_offline' ) {
            return false;
        }
        return $should;
    }

    /**
     * Was this order entered by hand (Payments → Record Payment)? The source
     * is manual_check on orders recorded before 4.39, manual_{method} since.
     *
     * @param mixed $source META_SOURCE value
     */
    public static function is_manual_source( $source ): bool {
        return is_string( $source ) && strpos( $source, 'manual_' ) === 0;
    }

    public static function suppress_offline_mail( bool $state ): void {
        self::$suppress_offline_mail = $state;
    }

    // -----------------------------------------------------------------------
    // Offline method label ("Cash" → "Pay by Check")
    // -----------------------------------------------------------------------

    /**
     * FluentCart honours `checkout_label` and `checkout_instructions` in a
     * gateway's saved settings (AbstractPaymentGateway::getMeta). Write them
     * for the offline method. Returns WP_Error when the method has never been
     * saved (enable it once in FluentCart → Settings → Payments first).
     *
     * @return true|WP_Error
     */
    public static function apply_offline_labels( string $label, string $instructions ) {
        if ( ! class_exists( '\FluentCart\App\Models\Meta' ) ) {
            return new WP_Error( 'no_fluentcart', __( 'FluentCart is not active.', 'my-iapsnj' ) );
        }
        try {
            $meta = \FluentCart\App\Models\Meta::query()->where( 'meta_key', self::OFFLINE_SETTINGS_KEY )->first();
            if ( ! $meta ) {
                return new WP_Error( 'not_configured', __( 'The offline payment method has not been saved in FluentCart yet. Open FluentCart → Settings → Payments → Cash on Delivery → Manage, enable it and save once, then retry.', 'my-iapsnj' ) );
            }
            $settings = $meta->meta_value;
            if ( ! is_array( $settings ) ) {
                $settings = [];
            }
            $settings['checkout_label']        = sanitize_text_field( $label );
            $settings['checkout_instructions'] = wp_kses_post( $instructions );
            $meta->meta_value                  = $settings;
            $meta->save();
            return true;
        } catch ( \Throwable $e ) {
            return new WP_Error( 'save_failed', $e->getMessage() );
        }
    }

    /**
     * Default instructions FluentCart shows once Pay by Check is picked
     * (and in the order emails).
     */
    public static function default_offline_instructions(): string {
        return "Mail your check payable to IAPSNJ to:\n" . My_IAPSNJ_Checkout_Page::CHECK_ADDRESS . "\nWrite your member number on the memo line. Your membership is activated when the check is deposited.";
    }

    /**
     * Data migration (v12): offline instructions saved from the ≤ 4.16
     * template still read "P.O. Box ____": put the dues address in that
     * line. Anything else an admin wrote is left alone. Idempotent.
     */
    public static function fill_offline_address(): void {
        $current = self::offline_labels();
        if ( ! $current['configured'] || strpos( $current['instructions'], '____' ) === false ) {
            return;
        }
        $fixed = (string) preg_replace( '/[^\n<>]*P\.?\s*O\.?\s*Box\s*_{2,}[^\n<>]*/i', My_IAPSNJ_Checkout_Page::CHECK_ADDRESS, $current['instructions'] );
        if ( $fixed !== $current['instructions'] ) {
            self::apply_offline_labels( $current['label'], $fixed );
        }
    }

    /**
     * Is FluentCart's billing phone field switched on for every checkout?
     * FluentCart ships it OFF (Settings → Checkout Fields → Billing →
     * Phone, option `_fc_checkout_fields`), and the plugin's "Cell phone"
     * label and rule only act on a field FluentCart prints. Null when the
     * setting cannot be read.
     */
    public static function checkout_phone_enabled(): ?bool {
        if ( ! class_exists( '\FluentCart\App\Services\Renderer\CheckoutFieldsSchema' ) ) {
            return null;
        }
        try {
            $fields = \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::getFieldsSettings();
            return ( $fields['billing_address']['phone']['enabled'] ?? 'no' ) === 'yes';
        } catch ( \Throwable $e ) {
            return null;
        }
    }

    /**
     * Switch FluentCart's billing phone on, and required, for every checkout
     * (data migration v16; 4.30, client: "the phone needs to be enabled on
     * all of the FluentCart forms"). Writes FluentCart's own option, as its
     * Checkout Fields screen does. Idempotent.
     *
     * @return bool whether the setting was changed
     */
    public static function enable_checkout_phone(): bool {
        if ( ! class_exists( '\FluentCart\App\Services\Renderer\CheckoutFieldsSchema' ) || ! function_exists( 'fluent_cart_update_option' ) ) {
            return false;
        }
        try {
            $fields  = \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::getFieldsSettings();
            $current = $fields['billing_address']['phone'] ?? [];
            if ( ( $current['enabled'] ?? 'no' ) === 'yes' && ( $current['required'] ?? 'no' ) === 'yes' ) {
                return false;
            }
            $fields['billing_address']['phone'] = array_merge( is_array( $current ) ? $current : [], [ 'enabled' => 'yes', 'required' => 'yes' ] );
            fluent_cart_update_option( '_fc_checkout_fields', $fields );
            if ( method_exists( '\FluentCart\App\Services\Renderer\CheckoutFieldsSchema', 'resetFieldsCache' ) ) {
                \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::resetFieldsCache();
            }
            return true;
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: could not switch on FluentCart\'s billing phone field: ' . $e->getMessage() );
            return false;
        }
    }

    /**
     * Does FluentCart offer Pay by Check on a yearly-membership checkout?
     * Its subscription gateway gate (SubscriptionGatewayGate, FluentCart
     * 1.6.5 builds onwards) hides every gateway without native subscription
     * support — the offline method among them — on a cart holding a
     * subscription, unless the store setting "Manual Fallback" is on (or
     * billing is store-managed, where the offline method is always
     * admitted). Null when FluentCart has no such gate (older builds).
     */
    public static function check_offered_on_subscriptions(): ?bool {
        if ( ! class_exists( '\FluentCart\Api\StoreSettings' ) ) {
            return null;
        }
        if ( ! class_exists( '\FluentCart\App\Modules\Subscriptions\Services\SubscriptionGatewayGate' ) ) {
            return null;
        }
        try {
            $settings = new \FluentCart\Api\StoreSettings();
            if ( (string) $settings->get( 'subscription_management_mode', 'gateway_managed' ) === 'store_managed' ) {
                return true;
            }
            return (string) $settings->get( 'subscription_manual_fallback', 'no' ) === 'yes';
        } catch ( \Throwable $e ) {
            return null;
        }
    }

    /**
     * Switch FluentCart's "Manual Fallback" on so Pay by Check is offered on
     * yearly memberships (data migration v14; 4.19, client: "the pay by
     * check option is missing"). A check converts the subscription to
     * store-billed (manual) renewal, which is what the plugin expects. Nothing
     * is written when the setting is already on, billing is store-managed,
     * or FluentCart has no such setting. Idempotent.
     *
     * @return bool whether the setting was changed
     */
    public static function enable_check_on_subscriptions(): bool {
        if ( self::check_offered_on_subscriptions() !== false ) {
            return false;
        }
        try {
            ( new \FluentCart\Api\StoreSettings() )->set( 'subscription_manual_fallback', 'yes' );
            return true;
        } catch ( \Throwable $e ) {
            error_log( 'My IAPSNJ: could not switch on FluentCart\'s subscription Manual Fallback: ' . $e->getMessage() );
            return false;
        }
    }

    /**
     * Current offline method label/instructions (for the settings screen).
     *
     * @return array{label:string,instructions:string,active:bool,configured:bool}
     */
    public static function offline_labels(): array {
        $out = [ 'label' => '', 'instructions' => '', 'active' => false, 'configured' => false ];
        if ( ! class_exists( '\FluentCart\App\Models\Meta' ) ) {
            return $out;
        }
        try {
            $meta = \FluentCart\App\Models\Meta::query()->where( 'meta_key', self::OFFLINE_SETTINGS_KEY )->first();
            if ( $meta && is_array( $meta->meta_value ) ) {
                $out['configured']   = true;
                $out['label']        = (string) ( $meta->meta_value['checkout_label'] ?? '' );
                $out['instructions'] = (string) ( $meta->meta_value['checkout_instructions'] ?? '' );
                $out['active']       = ( $meta->meta_value['is_active'] ?? 'no' ) === 'yes';
            }
        } catch ( \Throwable $e ) {
            // leave defaults
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Contact helpers
    // -----------------------------------------------------------------------

    private function order_email( $order ): string {
        try {
            if ( isset( $order->customer ) && is_object( $order->customer ) && ! empty( $order->customer->email ) ) {
                return sanitize_email( (string) $order->customer->email );
            }
        } catch ( \Throwable $e ) {
            // fall through
        }
        return '';
    }

    private function find_subscriber( string $email, $order ): ?Subscriber {
        $sub = Subscriber::where( 'email', $email )->first();
        if ( $sub instanceof Subscriber ) {
            return $sub;
        }
        try {
            $uid = isset( $order->customer ) && is_object( $order->customer ) ? (int) $order->customer->user_id : 0;
            if ( $uid > 0 ) {
                $sub = Subscriber::where( 'user_id', $uid )->first();
                if ( $sub instanceof Subscriber ) {
                    return $sub;
                }
            }
        } catch ( \Throwable $e ) {
            // fall through
        }
        return null;
    }

    /**
     * Create or update the CRM contact from the order's customer and billing
     * address. Address fields fill blanks by default; set
     * settings[checkout_fill_address] = 'overwrite' to prefer the checkout
     * address every time.
     */
    private function upsert_contact_from_order( $order, ?Subscriber $existing ): ?Subscriber {
        $email = $this->order_email( $order );
        if ( ! is_email( $email ) ) {
            return null;
        }
        $customer = isset( $order->customer ) && is_object( $order->customer ) ? $order->customer : null;
        $billing  = null;
        try {
            $billing = $order->billing_address ?? null;
        } catch ( \Throwable $e ) {
            $billing = null;
        }

        $first = $customer ? (string) $customer->first_name : '';
        $last  = $customer ? (string) $customer->last_name : '';
        // The First / Last name typed at checkout (FluentCart re-splits them
        // at the last space on its customer record: "Mary Van" / "Dyke").
        $typed = self::meta_array( $order, My_IAPSNJ_Checkout_Fields::META_NAME );
        if ( is_array( $typed ) && ( (string) ( $typed['first'] ?? '' ) !== '' || (string) ( $typed['last'] ?? '' ) !== '' ) ) {
            $first = (string) ( $typed['first'] ?? '' );
            $last  = (string) ( $typed['last'] ?? '' );
        }
        if ( ( $first === '' || $last === '' ) && is_object( $billing ) && ! empty( $billing->name ) ) {
            $parts = preg_split( '/\s+/', trim( (string) $billing->name ) );
            if ( $first === '' ) {
                $first = (string) array_shift( $parts );
            }
            if ( $last === '' && $parts ) {
                $last = (string) implode( ' ', $parts );
            }
        }
        // Stored capitalised for mailing labels (My_IAPSNJ_Capitalization).
        $first = My_IAPSNJ_Capitalization::name( $first );
        $last  = My_IAPSNJ_Capitalization::name( $last );

        $data = [ 'email' => $email ];
        if ( $existing instanceof Subscriber ) {
            $data['id'] = $existing->id;
            if ( $existing->email !== $email ) {
                // createOrUpdate looks up by email; keep the existing contact.
                $data['email'] = $existing->email;
            }
            if ( $first !== '' && trim( (string) $existing->first_name ) === '' ) {
                $data['first_name'] = $first;
            }
            if ( $last !== '' && trim( (string) $existing->last_name ) === '' ) {
                $data['last_name'] = $last;
            }
        } else {
            $data['first_name'] = $first;
            $data['last_name']  = $last;
            $data['status']     = 'subscribed';
            $data['source']     = 'fluentcart';
        }
        if ( $customer && ! empty( $customer->user_id ) ) {
            $data['user_id'] = (int) $customer->user_id;
        }

        $mode    = (string) ( My_IAPSNJ_Plugin::settings()['checkout_fill_address'] ?? 'empty_only' );
        $address = [];
        if ( is_object( $billing ) ) {
            $address = [
                'address_line_1' => My_IAPSNJ_Capitalization::street( (string) ( $billing->address_1 ?? '' ) ),
                'address_line_2' => My_IAPSNJ_Capitalization::street( (string) ( $billing->address_2 ?? '' ) ),
                'city'           => My_IAPSNJ_Capitalization::city( (string) ( $billing->city ?? '' ) ),
                'state'          => My_IAPSNJ_Capitalization::state( (string) ( $billing->state ?? '' ), (string) ( $billing->country ?? '' ) ),
                'postal_code'    => (string) ( $billing->postcode ?? '' ),
                'country'        => (string) ( $billing->country ?? '' ),
            ];
            try {
                $phone = (string) ( $billing->phone ?? '' );
            } catch ( \Throwable $e ) {
                $phone = '';
            }
            if ( $phone !== '' ) {
                // E.164 with +1 for US numbers, as FluentCRM's phone input saves it.
                $address['phone'] = My_IAPSNJ_Phone::e164( $phone );
            }
        }
        foreach ( $address as $key => $value ) {
            $value = trim( $value );
            if ( $value === '' ) {
                continue;
            }
            if ( $existing instanceof Subscriber && $mode !== 'overwrite' && trim( (string) $existing->{ $key } ) !== '' ) {
                continue;
            }
            $data[ $key ] = $value;
        }

        $subscriber = FluentCrmApi( 'contacts' )->createOrUpdate( $data );
        if ( ! $subscriber instanceof Subscriber ) {
            return null;
        }
        return Subscriber::where( 'id', $subscriber->id )->first() ?: $subscriber;
    }

    /**
     * Make sure the member can log in: link or create the WordPress user and
     * point the FluentCart customer and the CRM contact at it.
     */
    private function ensure_wp_user( Subscriber $subscriber, $order ): int {
        $user = null;
        if ( ! empty( $subscriber->user_id ) ) {
            $user = get_userdata( (int) $subscriber->user_id ) ?: null;
        }
        if ( ! $user ) {
            $user = get_user_by( 'email', $subscriber->email ) ?: null;
        }
        $customer = isset( $order->customer ) && is_object( $order->customer ) ? $order->customer : null;
        if ( ! $user && $customer && ! empty( $customer->user_id ) ) {
            $user = get_userdata( (int) $customer->user_id ) ?: null;
        }

        if ( ! $user ) {
            $login   = self::unique_login( (string) $subscriber->email, (string) $subscriber->first_name, (string) $subscriber->last_name );
            $user_id = wp_insert_user( [
                'user_login'   => $login,
                'user_email'   => $subscriber->email,
                'user_pass'    => wp_generate_password( 24, true, true ),
                'first_name'   => (string) $subscriber->first_name,
                'last_name'    => (string) $subscriber->last_name,
                'display_name' => trim( (string) $subscriber->first_name . ' ' . (string) $subscriber->last_name ) ?: $login,
                'role'         => 'subscriber',
            ] );
            if ( is_wp_error( $user_id ) ) {
                error_log( 'My IAPSNJ: could not create WP user for ' . $subscriber->email . ': ' . $user_id->get_error_message() );
                return 0;
            }
            // Password-reset link, not the password itself.
            wp_new_user_notification( (int) $user_id, null, 'user' );
            $user = get_userdata( (int) $user_id );
            $this->order_log( $order, 'My IAPSNJ: WordPress user created', sprintf( 'User #%d (%s) created for %s.', (int) $user_id, $login, $subscriber->email ) );
        }
        if ( ! $user ) {
            return 0;
        }

        if ( (int) $subscriber->user_id !== (int) $user->ID ) {
            $subscriber->user_id = (int) $user->ID;
            $subscriber->save();
        }
        My_IAPSNJ_Engine::remember_subscriber_link( (int) $user->ID, (int) $subscriber->id );
        // The member number is the user ID; set before the welcome email reads it.
        My_IAPSNJ_Engine::sync_member_number( (int) $subscriber->id, (int) $user->ID );

        if ( $customer && empty( $customer->user_id ) ) {
            try {
                $customer->user_id = (int) $user->ID;
                $customer->save();
            } catch ( \Throwable $e ) {
                // non-fatal
            }
        }
        return (int) $user->ID;
    }

    /**
     * first.last, then the email local part, then numbered suffixes.
     */
    public static function unique_login( string $email, string $first = '', string $last = '' ): string {
        $candidates = [];
        $fl = strtolower( trim( $first . '.' . $last, '.' ) );
        if ( $fl !== '' && $fl !== '.' ) {
            $candidates[] = $fl;
        }
        $local = strtolower( (string) strstr( $email, '@', true ) );
        if ( $local !== '' ) {
            $candidates[] = $local;
        }
        $candidates[] = 'member';

        foreach ( $candidates as $base ) {
            $base = sanitize_user( $base, true );
            if ( $base === '' ) {
                continue;
            }
            if ( ! username_exists( $base ) ) {
                return $base;
            }
            for ( $i = 2; $i < 1000; $i++ ) {
                if ( ! username_exists( $base . $i ) ) {
                    return $base . $i;
                }
            }
        }
        return 'member' . wp_generate_password( 6, false );
    }

    // -----------------------------------------------------------------------
    // Misc helpers shared with Checks / Reports
    // -----------------------------------------------------------------------

    /**
     * Cents → "$30.00". Uses FluentCart's formatter when present.
     */
    public static function format_money( int $cents, string $currency = '' ): string {
        if ( class_exists( '\FluentCart\App\Helpers\Helper' ) && method_exists( '\FluentCart\App\Helpers\Helper', 'toDecimal' ) ) {
            try {
                return (string) \FluentCart\App\Helpers\Helper::toDecimal( $cents, true, $currency ?: null );
            } catch ( \Throwable $e ) {
                // fall through
            }
        }
        $symbol = ( $currency === '' || strtoupper( $currency ) === 'USD' ) ? '$' : strtoupper( $currency ) . ' ';
        return $symbol . number_format( $cents / 100, 2 );
    }

    /**
     * Read an array stored in FluentCart order meta. OrderMeta decodes JSON on
     * read, so the value is usually already an array; a raw JSON string (older
     * rows, other writers) is decoded here.
     */
    public static function meta_array( $order, string $key ): ?array {
        if ( ! is_object( $order ) || ! method_exists( $order, 'getMeta' ) ) {
            return null;
        }
        $raw = $order->getMeta( $key, null );
        if ( is_array( $raw ) ) {
            return $raw;
        }
        if ( is_string( $raw ) && $raw !== '' ) {
            $decoded = json_decode( $raw, true );
            return is_array( $decoded ) ? $decoded : null;
        }
        return null;
    }

    public static function order_admin_url( $order ): string {
        if ( is_object( $order ) && method_exists( $order, 'getViewUrl' ) ) {
            try {
                return (string) $order->getViewUrl( 'admin' );
            } catch ( \Throwable $e ) {
                // fall through
            }
        }
        return admin_url( 'admin.php?page=fluent-cart#/orders/' . (int) ( $order->id ?? 0 ) . '/view' );
    }

    private function order_log( $order, string $title, string $description = '', string $type = 'info' ): void {
        if ( is_object( $order ) && method_exists( $order, 'addLog' ) ) {
            try {
                $order->addLog( $title, $description, $type, 'My IAPSNJ' );
            } catch ( \Throwable $e ) {
                // logging must never break the payment path
            }
        }
    }
}
