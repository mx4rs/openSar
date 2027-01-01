<?php
defined( 'ABSPATH' ) || exit;

final class SAR_Vault {
    const FIELDS = array( 'applicant_details', 'missing_details', 'circumstance_details', 'services_details' );

    private static function key( $version ) {
        if ( ! defined( 'SAR_CONTROL_KEYS' ) || ! is_array( SAR_CONTROL_KEYS ) || ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) || ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' ) ) { return false; }
        $encoded = SAR_CONTROL_KEYS[ $version ] ?? null;
        $key = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
        return is_string( $key ) && 32 === strlen( $key ) ? $key : false;
    }

    // Remember every required key outside the plugin directory. Never silently downgrade.
    public static function version() {
        $pins = get_option( 'sar_vault_pins', array() );
        if ( ! $pins && ! defined( 'SAR_CONTROL_KEYS' ) && ! defined( 'SAR_CONTROL_KEY_VERSION' ) ) { return 0; }
        $v = defined( 'SAR_CONTROL_KEY_VERSION' ) ? SAR_CONTROL_KEY_VERSION : null;
        if ( ! is_array( $pins ) || ! is_int( $v ) || $v < 1 || ! self::key( $v ) ) { return false; }
        foreach ( $pins as $id => $pin ) {
            $key = self::key( $id );
            if ( ! is_string( $pin ) || $id > $v || ! $key || ! hash_equals( $pin, hash_hmac( 'sha256', 'sar-v1', $key ) ) ) { return false; }
        }
        if ( ! isset( $pins[ $v ] ) ) {
            $pins[ $v ] = hash_hmac( 'sha256', 'sar-v1', self::key( $v ) );
            if ( ! update_option( 'sar_vault_pins', $pins, false ) && get_option( 'sar_vault_pins' ) !== $pins ) { return false; }
        }
        return $v;
    }

    public static function seal( $value, $context ) {
        $v = self::version();
        if ( false === $v || ! is_string( $value ) ) { return false; }
        if ( ! $v ) { return $value; }
        $nonce = random_bytes( 24 );
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $value, $v . ':' . $context, $nonce, self::key( $v ) );
        return 'SAR1:' . $v . ':' . base64_encode( $nonce . $cipher );
    }

    public static function open( $value, $context ) {
        if ( ! is_string( $value ) || false === self::version() ) { return false; }
        if ( ! str_starts_with( $value, 'SAR1:' ) ) { return $value; }
        $parts = explode( ':', $value, 3 );
        if ( 3 !== count( $parts ) || ! preg_match( '/^[1-9][0-9]*$/D', $parts[1] ) ) { return false; }
        $key = self::key( $parts[1] );
        $raw = base64_decode( $parts[2], true );
        if ( ! $key || ! $raw || strlen( $raw ) < 40 ) { return false; }
        return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, 24 ), $parts[1] . ':' . $context, substr( $raw, 0, 24 ), $key );
    }

    public static function details( $row, $id, $write ) {
        foreach ( self::FIELDS as $field ) {
            $context = $id . ':' . $field;
            $value = $row[ $field ] ?? null;
            $row[ $field ] = $write ? self::seal( $value, $context ) : self::open( $value, $context );
            if ( false === $row[ $field ] || ( ! $write && ! is_array( json_decode( $row[ $field ], true ) ) ) ) { return false; }
        }
        return $row;
    }

    // Only called by an authorized maintenance form. Share the REST write lock.
    public static function batch() {
        global $wpdb;
        $v = self::version();
        if ( ! $v || false === $wpdb->query( 'START TRANSACTION' ) ) { return false; }
        $committed = false;
        try {
            if ( 1 !== $wpdb->query( "UPDATE {$wpdb->prefix}sar_access_lock SET revision=revision+1 WHERE id=1" ) || ! SAR_Security::allowed() ) { return false; }
            $count = 0;
            foreach ( array( 'application_details' => self::FIELDS, 'commands' => array( 'result_body' ) ) as $name => $fields ) {
                $table = $wpdb->prefix . 'sar_' . $name;
                $where = implode( ' OR ', array_map( static fn( $f ) => "{$f} NOT LIKE 'SAR1:{$v}:%'", $fields ) );
                $rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE {$where} LIMIT 20", ARRAY_A );
                if ( $wpdb->last_error ) { return false; }
                foreach ( $rows as $row ) {
                    if ( 'commands' === $name ) {
                        $ids = array_intersect_key( $row, array_flip( array( 'user_id', 'request_key' ) ) );
                        $context = $row['user_id'] . ':' . $row['request_key'];
                        $body = self::open( $row['result_body'], $context );
                        if ( false === $body || null === json_decode( $body, true ) && json_last_error() ) { return false; }
                        $data = array( 'result_body' => self::seal( $body, $context ) );
                        if ( false === $data['result_body'] ) { return false; }
                    } else {
                        $id = $row['application_id'];
                        $ids = array( 'application_id' => $id );
                        $plain = self::details( array_intersect_key( $row, array_flip( $fields ) ), $id, false );
                        if ( ! $plain || ! ( $data = self::details( $plain, $id, true ) ) ) { return false; }
                    }
                    if ( 1 !== $wpdb->update( $table, $data, $ids ) ) { return false; }
                    ++$count;
                }
            }
            $cursor = get_option( 'sar_file_cursor_' . $v, '' );
            if ( ! $count ) {
                $files = $wpdb->get_results( $wpdb->prepare( "SELECT id,byte_size,sha256 FROM {$wpdb->prefix}sar_files WHERE id > %s ORDER BY id LIMIT 2", $cursor ), ARRAY_A );
                if ( $wpdb->last_error ) { return false; }
                foreach ( $files as $file ) {
                    if ( ! SAR_Files::rotate_file( $file, $v ) ) { return false; }
                    $cursor = $file['id'];
                    ++$count;
                }
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) { return false; }
            $committed = true;
            if ( $cursor ) { update_option( 'sar_file_cursor_' . $v, $cursor, false ); }
            if ( ! $count ) { update_option( 'sar_vault_schema', '2:' . $v, false ); }
            return $count;
        } finally {
            if ( ! $committed ) { $wpdb->query( 'ROLLBACK' ); }
        }
    }
}
