<?php
/** A standalone authenticated interface on the WordPress origin. */
defined( 'ABSPATH' ) || exit;

final class SAR_Interface {
    public static function render() {
        if ( ! isset( $_GET['sar_control'] ) || '1' !== $_GET['sar_control'] ) { return; }
        nocache_headers();
        header( 'X-Frame-Options: DENY' );
        header( "Content-Security-Policy: frame-ancestors 'none'; base-uri 'none'; object-src 'none'" );
        header( 'Cache-Control: private, no-store, max-age=0', true );
        header( 'X-Robots-Tag: noindex, nofollow', true );
        header( 'Referrer-Policy: same-origin', true );
        if ( ! is_user_logged_in() ) {
            wp_safe_redirect( wp_login_url( add_query_arg( 'sar_control', '1', home_url( '/' ) ) ) );
            exit;
        }
        if ( ! current_user_can( 'sar_access' ) ) { wp_die( esc_html__( sar_control_text( 'Access denied to SAR Control.', 'Нет доступа к SAR Control.', 'Немає доступу до SAR Control.' ), 'sar-control' ), '', array( 'response' => 403 ) ); }
        SAR_Language::handle();
        $config = array( 'idle' => SAR_Security::minutes( 'idle' ), 'draft' => SAR_Security::minutes( 'draft' ), 'language' => SAR_Language::current(), 'kk' => SAR_Language::catalog( 'app' ), 'api' => esc_url_raw( rest_url( 'sar-control/v1/' ) ), 'nonce' => wp_create_nonce( 'wp_rest' ), 'logout' => wp_logout_url( home_url( '/' ) ), 'login' => wp_login_url( add_query_arg( 'sar_control', '1', home_url( '/' ) ) ) );
        header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
        ?><!doctype html>
<html <?php echo 'lang="' . esc_attr( SAR_Language::current() ) . '"'; ?>><head><meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>SAR Control</title><link rel="stylesheet" href="<?php echo esc_url( SAR_CONTROL_URL . 'assets/app.css?ver=' . SAR_CONTROL_VERSION ); ?>"></head>
<body><template id="sar-language"><?php SAR_Language::form(); ?></template><div id="app"><p class="loading"><?php echo esc_html( sar_control_text( 'Loading SAR Control…', 'Загрузка SAR Control…', 'Завантаження SAR Control…' ) ); ?></p></div>
<script>window.sarConfig = <?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;</script>
<script src="<?php echo esc_url( SAR_CONTROL_URL . 'assets/app.js?ver=' . SAR_CONTROL_VERSION ); ?>" defer></script></body></html><?php
        exit;
    }
}
