<?php
/**
 * LVB_Voucher_Notifications – e-mail dispatch for voucher orders.
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Voucher_Notifications {

    /**
     * Sent immediately after order: PDF voucher + Swiss QR-bill + payment infos.
     */
    public static function send_order_confirmation( array $voucher ) {
        $to      = $voucher['buyer_email'];
        $subject = sprintf(
            /* translators: 1: voucher code */
            __( 'Dein LakeVision-Gutschein %s', 'lakevision-booking' ),
            $voucher['code']
        );
        $body = self::render_order_body( $voucher );
        $headers = self::headers();

        $attachments = self::write_pdfs_to_tmp( $voucher );

        $ok = wp_mail( $to, $subject, $body, $headers, $attachments );
        self::cleanup_tmp( $attachments );

        LVB_Vouchers::log_event( (int) $voucher['id'], $ok ? 'email_sent' : 'email_failed', 'system',
            $ok ? 'Bestellbestätigung + PDFs an Käufer' : 'wp_mail returned false' );

        return $ok;
    }

    /**
     * Payment reminder sent via cron after 7 days unpaid.
     */
    public static function send_reminder( array $voucher ) {
        $to      = $voucher['buyer_email'];
        $subject = sprintf(
            __( 'Zahlungserinnerung – LakeVision-Gutschein %s', 'lakevision-booking' ),
            $voucher['code']
        );
        $body    = self::render_reminder_body( $voucher );
        $headers = self::headers();

        // Attach QR-bill again (no fresh voucher PDF, they already have it).
        $attachments = [];
        try {
            $qr_pdf = LVB_Voucher_QR_Bill::render( $voucher );
            $path = get_temp_dir() . 'LakeVision-QR-' . $voucher['code'] . '.pdf';
            file_put_contents( $path, $qr_pdf );
            $attachments[] = $path;
        } catch ( \Throwable $e ) {
            error_log( '[LVB voucher] reminder QR-bill failed: ' . $e->getMessage() );
        }

        $ok = wp_mail( $to, $subject, $body, $headers, $attachments );
        foreach ( $attachments as $f ) { @unlink( $f ); }

        LVB_Vouchers::log_event( (int) $voucher['id'], $ok ? 'reminder_email_sent' : 'email_failed', 'system',
            $ok ? 'Zahlungserinnerung an Käufer' : 'wp_mail returned false' );

        return $ok;
    }

    /**
     * Admin alert sent on every new order.
     */
    public static function send_admin_alert( array $voucher ) {
        $to = (string) get_option( 'lvb_voucher_admin_email', get_option( 'admin_email' ) );
        if ( ! $to ) return false;

        $subject = sprintf(
            '[LakeVision] Neuer Gutschein %s (CHF %s)',
            $voucher['code'],
            number_format( (float) $voucher['amount'], 2, '.', "'" )
        );
        $admin_url = admin_url( 'admin.php?page=lvb-vouchers&action=view&id=' . (int) $voucher['id'] );
        $body = sprintf(
            "Neuer Gutschein bestellt:\n\n" .
            "Code:    %s\n" .
            "Betrag:  CHF %s\n" .
            "Von:     %s\n" .
            "Für:     %s\n" .
            "Käufer:  %s\n" .
            "Status:  OFFEN (unbezahlt)\n\n" .
            "Im Admin öffnen:\n%s\n",
            $voucher['code'],
            number_format( (float) $voucher['amount'], 2, '.', "'" ),
            $voucher['from_name'],
            $voucher['for_name'],
            $voucher['buyer_email'],
            $admin_url
        );
        return wp_mail( $to, $subject, $body, self::headers() );
    }

    /**
     * Manually resend the voucher + QR-bill (admin action).
     */
    public static function resend_order_confirmation( array $voucher ) {
        $sent = self::send_order_confirmation( $voucher );
        LVB_Vouchers::log_event( (int) $voucher['id'], 'pdf_resent', null,
            $sent ? 'PDF via Admin erneut verschickt' : 'Erneutes Versenden fehlgeschlagen' );
        return $sent;
    }

    /**
     * Build the HTML body for the order confirmation mail.
     */
    private static function render_order_body( array $voucher ) {
        $qr_cfg      = LVB_Voucher_QR_Bill::config();
        $amount      = number_format( (float) $voucher['amount'], 2, '.', "'" );
        $iban_format = self::format_iban( $qr_cfg['iban'] );
        $twint       = $qr_cfg['twint_phone'];
        $valid_until = date_i18n( 'd.m.Y', strtotime( $voucher['valid_until'] ) );
        $site_name   = get_bloginfo( 'name' );

        ob_start(); ?>
<!DOCTYPE html>
<html>
<body style="font-family:Helvetica,Arial,sans-serif;color:#0A1620;max-width:620px;margin:auto;padding:24px;line-height:1.5;">

<h2 style="color:#0A1620;margin-top:0;">Dein LakeVision-Gutschein</h2>

<p>Hallo,<br>
vielen Dank für deine Gutschein-Bestellung. Der Gutschein liegt diesem Mail als PDF bei.</p>

<table cellpadding="0" cellspacing="0" style="margin:14px 0;border-collapse:collapse;">
<tr><td style="color:#777;padding:4px 14px 4px 0;">Code</td><td style="font-family:Courier,monospace;font-size:15px;"><?php echo esc_html( $voucher['code'] ); ?></td></tr>
<tr><td style="color:#777;padding:4px 14px 4px 0;">Betrag</td><td><b>CHF <?php echo esc_html( $amount ); ?></b></td></tr>
<tr><td style="color:#777;padding:4px 14px 4px 0;">Von</td><td><?php echo esc_html( $voucher['from_name'] ); ?></td></tr>
<tr><td style="color:#777;padding:4px 14px 4px 0;">Für</td><td><?php echo esc_html( $voucher['for_name'] ); ?></td></tr>
<tr><td style="color:#777;padding:4px 14px 4px 0;">Gültig bis</td><td><?php echo esc_html( $valid_until ); ?></td></tr>
</table>

<h3 style="color:#0A1620;margin-top:24px;">Zahlung</h3>

<p>Damit der Gutschein eingelöst werden kann, muss der Betrag noch beglichen werden. Du hast zwei Möglichkeiten:</p>

<p><b>1. Schweizer QR-Rechnung (empfohlen)</b><br>
Die QR-Rechnung liegt diesem Mail als zweites PDF bei. Scanne den QR mit deiner Banking-App oder mit der TWINT-App — Betrag, IBAN und Referenz sind bereits ausgefüllt.</p>

<?php if ( $twint ) : ?>
<p><b>2. TWINT</b><br>
Sende CHF <?php echo esc_html( $amount ); ?> an TWINT-Nr. <b><?php echo esc_html( $twint ); ?></b> mit dem Hinweis <b><?php echo esc_html( $voucher['code'] ); ?></b> im Nachrichtenfeld.</p>
<?php endif; ?>

<p style="margin-top:14px;color:#555;font-size:13px;">
IBAN (falls manuelle Überweisung): <b><?php echo esc_html( $iban_format ); ?></b><br>
Empfänger: <?php echo esc_html( $qr_cfg['creditor_name'] ); ?>, <?php echo esc_html( $qr_cfg['creditor_zip_city'] ); ?><br>
Referenz / Mitteilung: <b><?php echo esc_html( $voucher['code'] ); ?></b>
</p>

<div style="margin-top:22px;padding:14px 16px;background:#FFF3CD;border-left:3px solid #D4A72C;color:#604A00;font-size:14px;">
<b>Wichtig:</b> Der Gutschein wird vor Ort nur nach bestätigtem Zahlungseingang akzeptiert.
</div>

<p style="margin-top:24px;color:#555;font-size:13px;">
Fragen? Antworte einfach auf diese E-Mail.<br>
<em><?php echo esc_html( $site_name ); ?></em>
</p>

</body>
</html>
        <?php
        return ob_get_clean();
    }

    private static function render_reminder_body( array $voucher ) {
        $qr_cfg      = LVB_Voucher_QR_Bill::config();
        $amount      = number_format( (float) $voucher['amount'], 2, '.', "'" );
        $iban_format = self::format_iban( $qr_cfg['iban'] );
        $twint       = $qr_cfg['twint_phone'];
        $site_name   = get_bloginfo( 'name' );

        ob_start(); ?>
<!DOCTYPE html>
<html>
<body style="font-family:Helvetica,Arial,sans-serif;color:#0A1620;max-width:620px;margin:auto;padding:24px;line-height:1.5;">
<h2 style="margin-top:0;">Freundliche Zahlungserinnerung</h2>
<p>Hallo,<br>
für deinen Gutschein <b><?php echo esc_html( $voucher['code'] ); ?></b> über
<b>CHF <?php echo esc_html( $amount ); ?></b> sehen wir noch keinen Zahlungseingang.</p>
<p>Scanne einfach die beigelegte QR-Rechnung (mit Banking-App oder TWINT), dann ist alles erledigt.
<?php if ( $twint ) : ?>Alternativ TWINT an <b><?php echo esc_html( $twint ); ?></b>.<?php endif; ?></p>
<p style="color:#555;font-size:13px;">
IBAN: <b><?php echo esc_html( $iban_format ); ?></b> · Referenz: <b><?php echo esc_html( $voucher['code'] ); ?></b>
</p>
<p style="color:#555;font-size:13px;margin-top:22px;">
Falls du schon bezahlt hast, ignoriere diese Erinnerung — wir gleichen Zahlungen manuell ab.<br>
<em><?php echo esc_html( $site_name ); ?></em>
</p>
</body>
</html>
        <?php
        return ob_get_clean();
    }

    /**
     * Build the 2 temporary PDF files (gutschein + QR-bill) for attaching to mail.
     */
    private static function write_pdfs_to_tmp( array $voucher ) {
        $attachments = [];

        try {
            $pdf = LVB_Voucher_PDF::render( $voucher );
            $path = get_temp_dir() . 'LakeVision-Gutschein-' . $voucher['code'] . '.pdf';
            file_put_contents( $path, $pdf );
            $attachments[] = $path;
        } catch ( \Throwable $e ) {
            error_log( '[LVB voucher] PDF render failed: ' . $e->getMessage() );
        }

        try {
            $qr = LVB_Voucher_QR_Bill::render( $voucher );
            $path = get_temp_dir() . 'LakeVision-QR-Rechnung-' . $voucher['code'] . '.pdf';
            file_put_contents( $path, $qr );
            $attachments[] = $path;
        } catch ( \Throwable $e ) {
            error_log( '[LVB voucher] QR-bill render failed: ' . $e->getMessage() );
        }

        return $attachments;
    }

    private static function cleanup_tmp( array $paths ) {
        foreach ( $paths as $p ) { @unlink( $p ); }
    }

    private static function headers() {
        $from_name  = (string) get_option( 'lvb_voucher_from_name',  get_bloginfo( 'name' ) );
        $from_email = (string) get_option( 'lvb_voucher_from_email', get_option( 'admin_email' ) );
        return [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $from_name . ' <' . $from_email . '>',
        ];
    }

    private static function format_iban( $iban ) {
        $iban = strtoupper( preg_replace( '/\s+/', '', (string) $iban ) );
        return trim( chunk_split( $iban, 4, ' ' ) );
    }
}
