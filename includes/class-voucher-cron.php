<?php
/**
 * LVB_Voucher_Cron – daily maintenance for voucher orders.
 *
 *   T+7 days unpaid, no reminder sent  → send reminder, mark reminder_sent_at
 *   T+30 days unpaid                   → auto-cancel
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Voucher_Cron {

    const HOOK = 'lvb_voucher_daily';

    public static function register() {
        add_action( self::HOOK, [ __CLASS__, 'run' ] );
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            // Fire first run tomorrow at 09:15 local time.
            $first = strtotime( 'tomorrow 09:15' );
            wp_schedule_event( $first ?: ( time() + DAY_IN_SECONDS ), 'daily', self::HOOK );
        }
    }

    public static function unschedule() {
        wp_clear_scheduled_hook( self::HOOK );
    }

    public static function run() {
        global $wpdb;

        // 1. Reminders for pending vouchers ≥ 7 days old without reminder yet.
        $to_remind = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}lvb_vouchers
             WHERE status = 'pending'
               AND reminder_sent_at IS NULL
               AND created_at <= (NOW() - INTERVAL 7 DAY)
             LIMIT 50",
            ARRAY_A
        );
        foreach ( $to_remind as $v ) {
            try {
                $sent = LVB_Voucher_Notifications::send_reminder( $v );
                if ( $sent ) {
                    LVB_Vouchers::mark_reminder_sent( (int) $v['id'] );
                }
            } catch ( \Throwable $e ) {
                error_log( '[LVB voucher cron] reminder failed for #' . $v['id'] . ': ' . $e->getMessage() );
            }
        }

        // 2. Auto-cancel pending vouchers ≥ 30 days old.
        $to_cancel = $wpdb->get_results(
            "SELECT id FROM {$wpdb->prefix}lvb_vouchers
             WHERE status = 'pending'
               AND created_at <= (NOW() - INTERVAL 30 DAY)
             LIMIT 100",
            ARRAY_A
        );
        foreach ( $to_cancel as $row ) {
            LVB_Vouchers::cancel( (int) $row['id'], 'system', 'Auto-Storno nach 30 Tagen ohne Zahlungseingang' );
        }
    }
}
