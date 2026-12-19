<?php
/**
 * LVB_Voucher_QR_Bill – Swiss QR-bill (payment slip) generator.
 *
 * Uses sprain/swiss-qr-bill's HtmlOutput → Dompdf pipeline to produce an
 * ISO 20022 QR-Rechnung PDF that the buyer can scan with any Swiss banking
 * app (including TWINT).
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Voucher_QR_Bill {

    /**
     * Render the QR-bill to binary PDF (A4 payment part + receipt).
     *
     * @throws \RuntimeException on missing library or missing creditor config.
     */
    public static function render( array $voucher ) {
        $autoload = LVB_PLUGIN_DIR . 'vendor/autoload.php';
        if ( ! is_readable( $autoload ) ) {
            throw new \RuntimeException( 'QR-bill library not installed.' );
        }
        require_once $autoload;

        $cfg = self::config();
        if ( empty( $cfg['iban'] ) || empty( $cfg['creditor_name'] ) ) {
            throw new \RuntimeException( 'QR-Rechnung: IBAN oder Empfänger nicht konfiguriert.' );
        }

        $qrBill = \Sprain\SwissQrBill\QrBill::create();

        $qrBill->setCreditor(
            \Sprain\SwissQrBill\DataGroup\Element\CombinedAddress::create(
                $cfg['creditor_name'],
                $cfg['creditor_address'] ?: '',
                $cfg['creditor_zip_city'] ?: '',
                'CH'
            )
        );
        $qrBill->setCreditorInformation(
            \Sprain\SwissQrBill\DataGroup\Element\CreditorInformation::create( $cfg['iban'] )
        );
        $qrBill->setPaymentAmountInformation(
            \Sprain\SwissQrBill\DataGroup\Element\PaymentAmountInformation::create(
                'CHF',
                (float) $voucher['amount']
            )
        );

        // Creditor Reference (ISO 11649) – alphanumeric payload of the voucher code.
        $reference_raw = preg_replace( '/[^A-Z0-9]/', '', strtoupper( $voucher['code'] ) );
        if ( strlen( $reference_raw ) > 21 ) {
            $reference_raw = substr( $reference_raw, 0, 21 );
        }
        try {
            $reference = \Sprain\SwissQrBill\Reference\RfCreditorReferenceGenerator::generate( $reference_raw );
            $qrBill->setPaymentReference(
                \Sprain\SwissQrBill\DataGroup\Element\PaymentReference::create(
                    \Sprain\SwissQrBill\DataGroup\Element\PaymentReference::TYPE_SCOR,
                    $reference
                )
            );
            $message = 'Gutschein ' . self::ascii( $voucher['code'] );
        } catch ( \Throwable $e ) {
            $qrBill->setPaymentReference(
                \Sprain\SwissQrBill\DataGroup\Element\PaymentReference::create(
                    \Sprain\SwissQrBill\DataGroup\Element\PaymentReference::TYPE_NON
                )
            );
            $message = sprintf(
                'Gutschein %s - Von %s fuer %s',
                self::ascii( $voucher['code'] ),
                self::ascii( $voucher['from_name'] ),
                self::ascii( $voucher['for_name'] )
            );
        }
        $qrBill->setAdditionalInformation(
            \Sprain\SwissQrBill\DataGroup\Element\AdditionalInformation::create(
                self::ascii( $message )
            )
        );

        $output = new \Sprain\SwissQrBill\PaymentPart\Output\HtmlOutput\HtmlOutput( $qrBill, 'de' );
        $payment_part_html = $output->setPrintable( false )->getPaymentPart();

        $html = self::wrap_html( $payment_part_html, $voucher );

        $options = new \Dompdf\Options();
        $options->set( 'isRemoteEnabled', false );
        $options->set( 'defaultFont', 'helvetica' );
        $options->set( 'isHtml5ParserEnabled', true );
        $options->set( 'chroot', LVB_PLUGIN_DIR );

        $dompdf = new \Dompdf\Dompdf( $options );
        $dompdf->loadHtml( $html, 'UTF-8' );
        $dompdf->setPaper( 'A4', 'portrait' );
        $dompdf->render();

        return $dompdf->output();
    }

    private static function wrap_html( $payment_part_html, array $voucher ) {
        $iban_formatted = self::format_iban( self::config()['iban'] );
        $amount = number_format( (float) $voucher['amount'], 2, '.', "'" );

        return '<!DOCTYPE html>
<html lang="de-CH">
<head>
<meta charset="UTF-8">
<style>
    @page { size: A4 portrait; margin: 0; }
    * { box-sizing: border-box; font-family: Helvetica, Arial, sans-serif; }
    body { margin: 0; color: #111; }
    .topinfo {
        padding: 18mm 15mm 10mm 15mm;
        font-size: 10pt;
        line-height: 1.5;
    }
    .topinfo h1 { font-size: 15pt; margin: 0 0 8mm 0; color: #0A1620; }
    .topinfo .row { margin: 1.5mm 0; }
    .topinfo .row b { display: inline-block; min-width: 40mm; color: #555; }
    .separator-hint {
        margin: 10mm 15mm 0 15mm;
        padding-top: 4mm;
        border-top: 1px dashed #999;
        font-size: 8pt;
        color: #777;
    }
</style>
</head>
<body>
    <div class="topinfo">
        <h1>QR-Rechnung – LakeVision Gutschein</h1>
        <div class="row"><b>Gutschein-Code:</b> ' . esc_html( $voucher['code'] ) . '</div>
        <div class="row"><b>Betrag:</b> CHF ' . esc_html( $amount ) . '</div>
        <div class="row"><b>Von:</b> ' . esc_html( $voucher['from_name'] ) . '</div>
        <div class="row"><b>Für:</b> ' . esc_html( $voucher['for_name'] ) . '</div>
        <div class="row"><b>IBAN:</b> ' . esc_html( $iban_formatted ) . '</div>
        <div class="row" style="margin-top:4mm;color:#555;">
            Scanne den untenstehenden QR mit deiner Banking-App oder TWINT-App — IBAN, Betrag und Referenz
            sind bereits vorausgefüllt.
        </div>
        <div class="separator-hint">Zahlteil zum Ablösen und Bezahlen – unten</div>
    </div>
    ' . $payment_part_html . '
</body>
</html>';
    }

    public static function config() {
        return [
            'iban'             => preg_replace( '/\s+/', '', (string) get_option( 'lvb_voucher_iban', 'CH6206900052945110406' ) ),
            'creditor_name'    => (string) get_option( 'lvb_voucher_creditor_name', 'Robert Fraefel' ),
            'creditor_address' => (string) get_option( 'lvb_voucher_creditor_address', 'Seehaldenstrasse 19' ),
            'creditor_zip_city'=> (string) get_option( 'lvb_voucher_creditor_zip_city', '8265 Mammern' ),
            'twint_phone'      => (string) get_option( 'lvb_voucher_twint_phone', '' ),
        ];
    }

    private static function format_iban( $iban ) {
        $iban = strtoupper( preg_replace( '/\s+/', '', (string) $iban ) );
        return trim( chunk_split( $iban, 4, ' ' ) );
    }

    private static function ascii( $s ) {
        $s = (string) $s;
        if ( function_exists( 'iconv' ) ) {
            $conv = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $s );
            if ( false !== $conv ) return $conv;
        }
        return preg_replace( '/[^\x20-\x7E]/', '', $s );
    }
}
