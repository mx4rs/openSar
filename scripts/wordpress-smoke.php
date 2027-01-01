<?php
/** Only run via wp eval-file in the disposable GitHub Actions site. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'OPENSAR_CI' )
    || 'opensar_ci' !== DB_NAME || 'http://opensar.invalid' !== get_option( 'home' ) ) {
    exit( 1 );
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
global $wpdb;
$check = static function ( $ok, $label ) {
    if ( ! $ok ) {
        WP_CLI::error( $label );
    }
    WP_CLI::log( 'PASS ' . $label );
};
$call = static function ( $method, $path, $expected, $params = array(), $key = '' ) use ( $check ) {
    $request = new WP_REST_Request( $method, '/sar-control/v1/' . $path );
    $request->set_body_params( $params );
    if ( $key ) {
        $request->set_header( 'Idempotency-Key', $key );
    }
    $response = rest_do_request( $request );
    $check( $expected === $response->get_status(), $method . ' ' . $path . ' expected ' . $expected . ', got ' . $response->get_status() );
    return $response->get_data();
};
$check( is_plugin_active( 'sar-control/sar-control.php' ), 'stable plugin basename' );
$check( 'drill_' === $wpdb->prefix, 'custom table prefix' );
$admin = get_current_user_id();
$check( current_user_can( 'sar_access' ), 'administrator access' );
$id = get_option( 'opensar_ci_report' );
if ( ! $id ) {
    $call( 'POST', 'bootstrap', 200 );
    $data = array( 'missing_name' => 'Exercise 01', 'applicant_name' => 'Test caller', 'applicant_phone' => '0000000000' );
    $key = wp_generate_uuid4();
    $report = $call( 'POST', 'applications', 201, $data, $key );
    $id = $report['id'];
    $repeat = $call( 'POST', 'applications', 201, $data, $key );
    $check( $id && $id === $repeat['id'], 'retry returns the original report' );
    $call( 'POST', 'applications/' . $id . '/convert-to-search', 201 );
    update_option( 'opensar_ci_report', $id );
}
$check( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sar_applications" ), 'one report' );
$check( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sar_searches" ), 'one search' );
$check( ! empty( $call( 'GET', 'me', 200 )['role_bindings'] ), 'administrator binding' );
$call( 'GET', 'applications', 200 );
wp_set_current_user( 0 );
$call( 'GET', 'applications', 401 );
wp_set_current_user( $admin );
