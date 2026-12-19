<?php
/**
 * LVB_Vouchers – gift voucher core logic.
 *
 * Handles creation, status transitions, code generation and the audit log
 * for gift certificates ordered through the public `/gutscheine` page.
 *
 * Statuses:
 *   pending   – ordered, PDF sent, awaiting payment
 *   paid      – marked as paid by admin (bank/TWINT)
 *   redeemed  – marked as redeemed on-site by admin
 *   cancelled – auto-cancelled after 30 days unpaid, or manually
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Vouchers {

    /**
     * Generate a new unique voucher code: LV-YYYY-XXXXXX (6 hex upper).
     */
    public static function generate_code() {
        global $wpdb;
        $year = date( 'Y' );
        for ( $attempt = 0; $attempt < 10; $attempt++ ) {
            $suffix = strtoupper( bin2hex( random_bytes( 3 ) ) );
            $code   = "LV-$year-$suffix";
            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}lvb_vouchers WHERE code = %s",
                $code
            ) );
            if ( ! $exists ) {
                return $code;
            }
        }
        // Astronomically unlikely but fall through with a timestamp suffix.
        return 'LV-' . $year . '-' . strtoupper( substr( uniqid(), -6 ) );
    }

    /**
     * Create a new voucher row with status=pending.
     *
     * @param array $data {
     *     @type float  amount       required
     *     @type string buyer_email  required
     *     @type string from_name    required
     *     @type string for_name     required
     *     @type string message      optional
     *     @type string ip           optional (will be hashed)
     * }
     * @return array|WP_Error  Row on success, WP_Error on validation failure.
     */
    public static function create( $data ) {
        global $wpdb;

        $amount = isset( $data['amount'] ) ? (float) $data['amount'] : 0;
        if ( $amount < 50 || $amount > 5000 ) {
            return new WP_Error( 'lvb_voucher_amount', __( 'Betrag muss zwischen CHF 50 und CHF 5000 liegen.', 'lakevision-booking' ) );
        }
        $buyer_email = isset( $data['buyer_email'] ) ? sanitize_email( $data['buyer_email'] ) : '';
        if ( ! is_email( $buyer_email ) ) {
            return new WP_Error( 'lvb_voucher_email', __( 'Bitte gib eine gültige E-Mail-Adresse an.', 'lakevision-booking' ) );
        }
        $from_name = isset( $data['from_name'] ) ? trim( wp_strip_all_tags( $data['from_name'] ) ) : '';
        $for_name  = isset( $data['for_name']  ) ? trim( wp_strip_all_tags( $data['for_name']  ) ) : '';
        if ( '' === $from_name || '' === $for_name ) {
            return new WP_Error( 'lvb_voucher_names', __( 'Bitte gib Absender und Empfänger an.', 'lakevision-booking' ) );
        }
        if ( mb_strlen( $from_name ) > 100 || mb_strlen( $for_name ) > 100 ) {
            return new WP_Error( 'lvb_voucher_names', __( 'Namen sind zu lang (max. 100 Zeichen).', 'lakevision-booking' ) );
        }

        $message = isset( $data['message'] ) ? trim( wp_strip_all_tags( $data['message'] ) ) : '';
        if ( mb_strlen( $message ) > 500 ) {
            $message = mb_substr( $message, 0, 500 );
        }

        $validity_months = (int) get_option( 'lvb_voucher_validity_months', 12 );
        $valid_until     = date( 'Y-m-d', strtotime( "+{$validity_months} months" ) );

        $code = self::generate_code();

        $ip_hash = null;
        if ( ! empty( $data['ip'] ) ) {
            $ip_hash = hash( 'sha256', $data['ip'] . wp_salt( 'secure_auth' ) );
        }

        $inserted = $wpdb->insert( "{$wpdb->prefix}lvb_vouchers", [
            'code'        => $code,
            'amount'      => $amount,
            'buyer_email' => $buyer_email,
            'from_name'   => $from_name,
            'for_name'    => $for_name,
            'message'     => $message ?: null,
            'status'      => 'pending',
            'valid_until' => $valid_until,
            'ip_hash'     => $ip_hash,
        ], [ '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ] );

        if ( false === $inserted ) {
            return new WP_Error( 'lvb_voucher_db', __( 'Speichern fehlgeschlagen. Bitte versuch es nochmal.', 'lakevision-booking' ) );
        }

        $voucher_id = (int) $wpdb->insert_id;
        self::log_event( $voucher_id, 'created', 'system', 'Bestellung über das Online-Formular' );

        return self::get( $voucher_id );
    }

    /**
     * Get a voucher by ID.
     */
    public static function get( $id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}lvb_vouchers WHERE id = %d",
            (int) $id
        ), ARRAY_A );
        return $row ?: null;
    }

    /**
     * Get a voucher by its code.
     */
    public static function get_by_code( $code ) {
        global $wpdb;
        $code = strtoupper( trim( (string) $code ) );
        $row  = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}lvb_vouchers WHERE code = %s",
            $code
        ), ARRAY_A );
        return $row ?: null;
    }

    /**
     * List vouchers with optional status filter + search + pagination.
     *
     * @param array $args {
     *   @type string|array $status
     *   @type string       $search     Searches code, buyer_email, from_name, for_name.
     *   @type int          $per_page   Default 25.
     *   @type int          $page       1-based.
     *   @type string       $orderby    Default created_at.
     *   @type string       $order      ASC|DESC default DESC.
     * }
     * @return array [ rows => [...], total => int ]
     */
    public static function query( $args = [] ) {
        global $wpdb;
        $where  = [];
        $params = [];

        if ( ! empty( $args['status'] ) ) {
            $statuses = (array) $args['status'];
            $statuses = array_map( 'sanitize_key', $statuses );
            $in       = "'" . implode( "','", array_map( 'esc_sql', $statuses ) ) . "'";
            $where[]  = "status IN ($in)";
        }

        if ( ! empty( $args['search'] ) ) {
            $like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
            $where[] = '(code LIKE %s OR buyer_email LIKE %s OR from_name LIKE %s OR for_name LIKE %s)';
            array_push( $params, $like, $like, $like, $like );
        }

        $where_sql = $where ? ( 'WHERE ' . implode( ' AND ', $where ) ) : '';

        $allowed_orderby = [ 'created_at', 'amount', 'status', 'code', 'buyer_email', 'valid_until' ];
        $orderby = in_array( $args['orderby'] ?? '', $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
        $order   = ( isset( $args['order'] ) && strtoupper( $args['order'] ) === 'ASC' ) ? 'ASC' : 'DESC';

        $per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 25 ) ) );
        $page     = max( 1, (int) ( $args['page'] ?? 1 ) );
        $offset   = ( $page - 1 ) * $per_page;

        $sql_rows  = "SELECT * FROM {$wpdb->prefix}lvb_vouchers $where_sql ORDER BY $orderby $order LIMIT %d OFFSET %d";
        $sql_count = "SELECT COUNT(*) FROM {$wpdb->prefix}lvb_vouchers $where_sql";

        $row_params = array_merge( $params, [ $per_page, $offset ] );

        if ( $params || $row_params ) {
            $rows = $wpdb->get_results( $wpdb->prepare( $sql_rows, $row_params ), ARRAY_A );
            $tot  = $params
                ? (int) $wpdb->get_var( $wpdb->prepare( $sql_count, $params ) )
                : (int) $wpdb->get_var( $sql_count );
        } else {
            $rows = $wpdb->get_results( $wpdb->prepare( $sql_rows, $per_page, $offset ), ARRAY_A );
            $tot  = (int) $wpdb->get_var( $sql_count );
        }

        return [ 'rows' => $rows ?: [], 'total' => $tot ];
    }

    /**
     * Mark voucher as paid. Idempotent.
     */
    public static function mark_paid( $id, $actor = null ) {
        return self::transition( $id, 'paid', 'paid_at', $actor, 'Als bezahlt markiert' );
    }

    /**
     * Mark voucher as redeemed.
     */
    public static function mark_redeemed( $id, $actor = null ) {
        global $wpdb;
        $voucher = self::get( $id );
        if ( ! $voucher ) return false;
        if ( $voucher['status'] === 'cancelled' ) return false;

        if ( $voucher['status'] === 'redeemed' ) return true;

        $wpdb->update(
            "{$wpdb->prefix}lvb_vouchers",
            [ 'status' => 'redeemed', 'redeemed_at' => current_time( 'mysql' ) ],
            [ 'id' => (int) $id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        self::log_event( (int) $id, 'redeemed', $actor ?: self::current_user_label(), 'Vor Ort eingelöst' );
        return true;
    }

    /**
     * Cancel voucher (manual or automatic). Keeps the row.
     */
    public static function cancel( $id, $actor = null, $reason = '' ) {
        return self::transition( $id, 'cancelled', 'cancelled_at', $actor, $reason ?: 'Storniert' );
    }

    /**
     * Revert cancelled -> pending (admin might undo an auto-storno).
     */
    public static function reactivate( $id, $actor = null ) {
        global $wpdb;
        $voucher = self::get( $id );
        if ( ! $voucher || $voucher['status'] !== 'cancelled' ) return false;
        $wpdb->update(
            "{$wpdb->prefix}lvb_vouchers",
            [ 'status' => 'pending', 'cancelled_at' => null ],
            [ 'id' => (int) $id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        self::log_event( (int) $id, 'reactivated', $actor ?: self::current_user_label(), 'Status zurück auf offen' );
        return true;
    }

    /**
     * Delete voucher row and events (hard delete). Rarely used – prefer cancel().
     */
    public static function delete( $id, $actor = null ) {
        global $wpdb;
        $id = (int) $id;
        $wpdb->delete( "{$wpdb->prefix}lvb_voucher_events", [ 'voucher_id' => $id ], [ '%d' ] );
        $deleted = $wpdb->delete( "{$wpdb->prefix}lvb_vouchers", [ 'id' => $id ], [ '%d' ] );
        return (bool) $deleted;
    }

    /**
     * Mark that a reminder was sent (used by cron to avoid double sending).
     */
    public static function mark_reminder_sent( $id ) {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}lvb_vouchers",
            [ 'reminder_sent_at' => current_time( 'mysql' ) ],
            [ 'id' => (int) $id ],
            [ '%s' ],
            [ '%d' ]
        );
        self::log_event( (int) $id, 'reminder_sent', 'system', 'Zahlungserinnerung versendet' );
    }

    /**
     * Shared status transition helper.
     */
    private static function transition( $id, $new_status, $timestamp_col, $actor, $note ) {
        global $wpdb;
        $voucher = self::get( $id );
        if ( ! $voucher ) return false;

        if ( $voucher['status'] === $new_status ) {
            return true; // idempotent
        }

        $wpdb->update(
            "{$wpdb->prefix}lvb_vouchers",
            [ 'status' => $new_status, $timestamp_col => current_time( 'mysql' ) ],
            [ 'id' => (int) $id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        self::log_event( (int) $id, $new_status, $actor ?: self::current_user_label(), $note );
        return true;
    }

    /**
     * Append an audit-log event.
     */
    public static function log_event( $voucher_id, $type, $actor = null, $notes = null ) {
        global $wpdb;
        $wpdb->insert( "{$wpdb->prefix}lvb_voucher_events", [
            'voucher_id' => (int) $voucher_id,
            'event_type' => $type,
            'actor'      => $actor,
            'notes'      => $notes,
        ], [ '%d', '%s', '%s', '%s' ] );
    }

    /**
     * Get event log for a voucher (newest first).
     */
    public static function get_events( $voucher_id ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}lvb_voucher_events WHERE voucher_id = %d ORDER BY created_at DESC, id DESC",
            (int) $voucher_id
        ), ARRAY_A );
    }

    /**
     * Status counts for the admin overview tabs.
     */
    public static function status_counts() {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}lvb_vouchers GROUP BY status",
            ARRAY_A
        );
        $out = [ 'pending' => 0, 'paid' => 0, 'redeemed' => 0, 'cancelled' => 0, 'all' => 0 ];
        foreach ( $rows as $r ) {
            $out[ $r['status'] ] = (int) $r['n'];
            $out['all'] += (int) $r['n'];
        }
        return $out;
    }

    /**
     * Human label for status.
     */
    public static function status_label( $status ) {
        $map = [
            'pending'   => __( 'Offen (unbezahlt)', 'lakevision-booking' ),
            'paid'      => __( 'Bezahlt', 'lakevision-booking' ),
            'redeemed'  => __( 'Eingelöst', 'lakevision-booking' ),
            'cancelled' => __( 'Storniert', 'lakevision-booking' ),
        ];
        return $map[ $status ] ?? $status;
    }

    /**
     * Current WP user label for audit log.
     */
    private static function current_user_label() {
        if ( ! function_exists( 'wp_get_current_user' ) ) {
            return 'system';
        }
        $u = wp_get_current_user();
        return $u && $u->ID ? $u->user_login : 'system';
    }

    /**
     * Rate limit: has this IP ordered recently? Used before create().
     */
    public static function is_rate_limited( $ip, $window_seconds = 3600, $max = 3 ) {
        global $wpdb;
        $hash  = hash( 'sha256', $ip . wp_salt( 'secure_auth' ) );
        $since = gmdate( 'Y-m-d H:i:s', time() - $window_seconds );
        $n = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}lvb_vouchers
             WHERE ip_hash = %s AND created_at >= %s",
            $hash, $since
        ) );
        return $n >= $max;
    }
}
