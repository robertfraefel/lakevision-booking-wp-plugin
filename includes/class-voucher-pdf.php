<?php
/**
 * LVB_Voucher_PDF – render a gift voucher as a PDF via Dompdf.
 *
 * The template is a trimmed, Dompdf-friendly version of the Lea-70 layout
 * (A5 landscape, dark panel + wakesurf photo band + right stub with amount,
 * code and QR).
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Voucher_PDF {

    /**
     * Build a PDF for the given voucher. Returns binary PDF string.
     *
     * @throws \RuntimeException if Dompdf/library is missing.
     */
    public static function render( array $voucher ) {
        $autoload = LVB_PLUGIN_DIR . 'vendor/autoload.php';
        if ( ! is_readable( $autoload ) ) {
            throw new \RuntimeException( 'Dompdf not installed. Run composer install in the plugin directory.' );
        }
        require_once $autoload;

        // Build the data URI for the hero image once, so Dompdf can render it
        // from the plugin assets without network access.
        $image_path = LVB_PLUGIN_DIR . 'assets/images/voucher-hero.jpg';
        $image_uri  = '';
        if ( is_readable( $image_path ) ) {
            $image_uri = 'data:image/jpeg;base64,' . base64_encode( file_get_contents( $image_path ) );
        }

        // QR code (points to the site). Rendered as a transparent PNG data-URI.
        $qr_uri = self::qr_data_uri( home_url( '/' ) );

        $html = self::render_html( $voucher, $image_uri, $qr_uri );

        $options = new \Dompdf\Options();
        $options->set( 'isRemoteEnabled', false );
        $options->set( 'defaultFont', 'helvetica' );
        $options->set( 'isHtml5ParserEnabled', true );
        $options->set( 'chroot', LVB_PLUGIN_DIR );

        $dompdf = new \Dompdf\Dompdf( $options );
        $dompdf->loadHtml( $html, 'UTF-8' );
        $dompdf->setPaper( 'A5', 'landscape' );
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Generate a QR-code PNG data URI.
     */
    private static function qr_data_uri( $text ) {
        if ( ! class_exists( '\Endroid\QrCode\QrCode' ) ) {
            return '';
        }
        $builder = new \Endroid\QrCode\Builder\Builder(
            writer: new \Endroid\QrCode\Writer\PngWriter()
        );
        $result = $builder
            ->data( $text )
            ->encoding( new \Endroid\QrCode\Encoding\Encoding( 'UTF-8' ) )
            ->size( 600 )
            ->margin( 0 )
            ->build();
        return $result->getDataUri();
    }

    /**
     * Compose the HTML for Dompdf. Keep layout simple and inline-styled —
     * Dompdf's CSS engine does not support modern layouts (flex, filter, etc.).
     */
    private static function render_html( array $voucher, $image_uri, $qr_uri ) {
        $amount      = number_format( (float) $voucher['amount'], 2, '.', "'" );
        $amount_int  = (int) $voucher['amount'];
        $amount_disp = ( fmod( (float) $voucher['amount'], 1 ) === 0.0 )
            ? $amount_int . '.&ndash;'
            : $amount;
        $code        = esc_html( $voucher['code'] );
        $from_name   = esc_html( $voucher['from_name'] );
        $for_name    = esc_html( $voucher['for_name'] );
        $valid_until = '';
        if ( ! empty( $voucher['valid_until'] ) ) {
            $ts = strtotime( $voucher['valid_until'] );
            $valid_until = $ts ? date_i18n( 'd.m.Y', $ts ) : esc_html( $voucher['valid_until'] );
        }

        ob_start(); ?>
<!DOCTYPE html>
<html lang="de-CH">
<head>
<meta charset="UTF-8">
<style>
    @page { size: A5 landscape; margin: 0; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Helvetica, Arial, sans-serif; color: #FFFFFF; }
    .page {
        width: 210mm; height: 148mm;
        background: #0A1620;
        position: relative;
    }
    .photo {
        position: absolute;
        left: 0; top: 0;
        width: 130mm; height: 65mm;
        <?php if ( $image_uri ) : ?>
        background: url('<?php echo $image_uri; ?>') center 35% no-repeat;
        background-size: cover;
        <?php else: ?>
        background: linear-gradient(135deg, #1a4a5c 0%, #0f2838 100%);
        <?php endif; ?>
    }
    .photo-fade {
        position: absolute;
        left: 0; top: 55mm;
        width: 130mm; height: 10mm;
        background: url("data:image/svg+xml;base64,<?php echo base64_encode('<svg xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none" viewBox="0 0 10 10"><defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#0A1620" stop-opacity="0"/><stop offset="1" stop-color="#0A1620" stop-opacity="1"/></linearGradient></defs><rect width="10" height="10" fill="url(#g)"/></svg>'); ?>") repeat-x;
        background-size: 100% 100%;
    }
    .text-panel {
        position: absolute;
        left: 0; top: 65mm;
        width: 130mm; height: 83mm;
        padding: 10mm 12mm 10mm 12mm;
    }
    .logo {
        font-family: Helvetica, Arial, sans-serif;
        font-size: 18pt;
        font-weight: bold;
        letter-spacing: 3pt;
        color: #FFFFFF;
    }
    .logo .wave { color: #4FD1E6; }
    .eyebrow {
        margin-top: 4mm;
        color: #4FD1E6;
        letter-spacing: 3pt;
        font-size: 9pt;
        text-transform: uppercase;
        font-weight: bold;
    }
    .headline {
        margin-top: 3mm;
        font-size: 22pt;
        line-height: 1.1;
        font-weight: bold;
        color: #FFFFFF;
    }
    .headline .accent { color: #4FD1E6; display: block; }
    .sub {
        margin-top: 4mm;
        color: #B6D7E0;
        font-size: 9.5pt;
        line-height: 1.4;
        width: 95mm;
    }
    .forline {
        position: absolute;
        bottom: 10mm;
        left: 12mm;
        color: #8FB1BD;
        font-size: 9pt;
    }
    .forline b { color: #FFFFFF; font-weight: bold; font-size: 11pt; }

    .stub {
        position: absolute;
        right: 0; top: 0;
        width: 80mm; height: 148mm;
        background: #FFFFFF;
        color: #0A1620;
        border-left: 1.5pt dashed #B6D7E0;
    }
    .stub-inner {
        padding: 12mm 10mm 12mm 10mm;
        text-align: center;
    }
    .stub-label {
        color: #4F8A99;
        font-size: 8.5pt;
        letter-spacing: 2pt;
        text-transform: uppercase;
        font-weight: bold;
    }
    .amount {
        margin-top: 5mm;
        font-size: 44pt;
        font-weight: bold;
        color: #0A1620;
        line-height: 1;
    }
    .amount small {
        display: block;
        font-size: 11pt;
        letter-spacing: 3pt;
        color: #4F8A99;
        margin-top: 2mm;
        font-weight: bold;
    }
    .code-box {
        margin-top: 9mm;
        padding: 3.5mm 4mm;
        border: 1pt solid #0A1620;
        border-radius: 1.5mm;
        background: #F5FAFB;
        text-align: center;
    }
    .code-box small {
        display: block;
        font-size: 7pt;
        letter-spacing: 2pt;
        color: #4F8A99;
        text-transform: uppercase;
        font-weight: bold;
    }
    .code-box b {
        display: block;
        margin-top: 1.5mm;
        font-family: Courier, monospace;
        font-size: 13pt;
        letter-spacing: 1pt;
        color: #0A1620;
    }
    .qr {
        margin-top: 6mm;
        text-align: center;
    }
    .qr img {
        width: 28mm; height: 28mm;
        display: block;
        margin: 0 auto;
    }
    .qr-caption {
        margin-top: 2mm;
        font-size: 8pt;
        color: #4F8A99;
    }
    .valid {
        margin-top: 6mm;
        font-size: 8pt;
        color: #4F8A99;
    }
</style>
</head>
<body>
<div class="page">

    <div class="photo"></div>
    <div class="photo-fade"></div>

    <div class="text-panel">
        <div class="logo">LAKE<span class="wave">~</span>VISION</div>
        <div class="eyebrow">Geschenkgutschein</div>
        <div class="headline">
            Ride the Wave.
            <span class="accent">Feel the Freedom.</span>
        </div>
        <div class="sub">
            Einlösbar für eine <b>WakeSurf&nbsp;/ WakeBoard Session</b>
            am Untersee · Mammern · Bodensee. Equipment &amp; Coaching inklusive.
        </div>
        <div class="forline">
            Von <b><?php echo $from_name; ?></b><br>
            für <b><?php echo $for_name; ?></b>
        </div>
    </div>

    <div class="stub">
        <div class="stub-inner">
            <div class="stub-label">Gutschein</div>
            <div class="amount">
                <?php echo $amount_disp; ?>
                <small>CHF</small>
            </div>
            <div class="code-box">
                <small>Code</small>
                <b><?php echo $code; ?></b>
            </div>
            <div class="qr">
                <?php if ( $qr_uri ) : ?>
                    <img src="<?php echo $qr_uri; ?>" alt="QR">
                <?php endif; ?>
                <div class="qr-caption">lakevision.ch</div>
            </div>
            <?php if ( $valid_until ) : ?>
                <div class="valid">Gültig bis <?php echo esc_html( $valid_until ); ?></div>
            <?php endif; ?>
        </div>
    </div>

</div>
</body>
</html>
<?php
        return ob_get_clean();
    }
}
