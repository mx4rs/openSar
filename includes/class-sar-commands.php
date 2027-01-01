<?php
/** Transaction and replay boundary for SAR REST mutations. */
defined( 'ABSPATH' ) || exit;

final class SAR_Commands {
    private static $context;

    public static function migrate() {
        global $wpdb;
        if ( '1' === (string) get_option( 'sar_command_schema_version' ) ) { return true; }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'sar_commands';
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            user_id bigint(20) unsigned NOT NULL,
            request_key varchar(36) NOT NULL,
            request_hash char(64) NOT NULL,
            result_status int NOT NULL,
            result_body longtext NOT NULL,
            authorization_hint varchar(100) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (user_id,request_key)
        ) {$collate};" );
        if ( false === $wpdb->query( "SELECT request_hash,result_status,result_body,authorization_hint FROM {$table} LIMIT 0" ) ) { return false; }
        if ( ! SAR_Personnel::migrate_group_revision() ) { return false; }
        update_option( 'sar_command_schema_version', '1', false );
        return true;
    }

    public static function active() { return null !== self::$context; }

    // Direct PHP callers retain the original transaction boundary.
    public static function begin() {
        global $wpdb;
        return self::active() ? true : $wpdb->query( 'START TRANSACTION' );
    }
    public static function commit() {
        global $wpdb;
        return self::active() ? true : $wpdb->query( 'COMMIT' );
    }
    public static function rollback() {
        global $wpdb;
        if ( self::active() ) { self::$context['failed'] = true; return; }
        $wpdb->query( 'ROLLBACK' );
    }

    public static function on_rollback( $callback ) {
        if ( self::active() ) { self::$context['rollback'][] = $callback; }
    }

    public static function after_transaction( $callback ) {
        if ( self::active() ) { self::$context['after'][] = $callback; }
        else { $callback(); }
    }

    /** Call only after checking the current command-specific permissions. */
    public static function replay( $request ) {
        if ( ! self::active() || self::$context['request'] !== $request || ! self::$context['stored'] ) { return null; }
        self::$context['replayed'] = true;
        $row = self::$context['stored'];
        $plain = SAR_Vault::open( $row['result_body'], $row['user_id'] . ':' . $row['request_key'] );
        if ( false === $plain ) { return self::database_error(); }
        $decoded = json_decode( $plain, true );
        if ( json_last_error() ) { return self::database_error(); }
        $response = new WP_REST_Response( $decoded, (int) $row['result_status'] );
        $response->header( 'Idempotency-Replayed', 'true' );
        return $response;
    }

    /** A deleted binding has no row from which to resolve its former role. */
    public static function authorization_hint( $request ) {
        return self::active() && self::$context['request'] === $request ? ( self::$context['stored']['authorization_hint'] ?? '' ) : '';
    }
    public static function set_authorization_hint( $hint ) {
        if ( self::active() ) { self::$context['hint'] = $hint; }
    }

    private static function canonicalize( $value ) {
        if ( ! is_array( $value ) ) { return $value; }
        if ( ! array_is_list( $value ) ) { ksort( $value, SORT_STRING ); }
        return array_map( array( __CLASS__, 'canonicalize' ), $value );
    }

    private static function fingerprint( $request ) {
        $params = $request->get_params();
        unset( $params['_wpnonce'], $params['rest_route'] );
        $files = array();
        foreach ( $request->get_file_params() as $field => $file ) {
            if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'], $file['error'] )
                || UPLOAD_ERR_OK !== $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) { return false; }
            $digest = hash_file( 'sha256', $file['tmp_name'] );
            if ( false === $digest ) { return false; }
            $files[ $field ] = array( $file['name'], $digest );
        }
        $json = wp_json_encode( array( $request->get_method(), $request->get_route(), self::canonicalize( $params ), self::canonicalize( $files ) ), JSON_PRESERVE_ZERO_FRACTION );
        return false === $json ? false : hash( 'sha256', $json );
    }

    /** Acquire the write lock before domain reads, including reads of current permissions. */
    private static function acquire() {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_access_lock';
        for ( $attempt = 0; $attempt < 2; ++$attempt ) {
            $previous = $wpdb->suppress_errors( true );
            $started = false !== $wpdb->query( 'START TRANSACTION' );
            if ( $started && 1 === $wpdb->query( "UPDATE {$table} SET revision = revision + 1 WHERE id = 1" ) ) {
                $wpdb->suppress_errors( $previous );
                return true;
            }
            $locked = preg_match( '/database (?:table )?is (?:locked|busy)|SQLITE_(?:BUSY|LOCKED)/i', $wpdb->last_error );
            $rolled_back = ! $started || false !== $wpdb->query( 'ROLLBACK' );
            $wpdb->suppress_errors( $previous );
            if ( ! $locked || ! $rolled_back ) { return self::database_error(); }
            if ( 0 === $attempt ) { usleep( 50000 ); }
        }
        return new WP_Error( 'sar_database_busy', sar_control_text( 'Database busy. Retry with the same data.', 'База занята. Повторите отправку с теми же данными.', 'База даних зайнята. Повторіть надсилання з тими самими даними.' ), array( 'status' => 503 ) );
    }

    public static function dispatch( $preempted, $request, $route, $handler ) {
        global $wpdb;
        if ( null !== $preempted || ! str_starts_with( $route, '/sar-control/v1/' )
            || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) { return $preempted; }
        if ( self::active() || ! self::migrate() ) { return self::database_error(); }
        $user = get_current_user_id();
        if ( ! $user ) { return new WP_Error( 'rest_forbidden', sar_control_text( 'Sign in required.', 'Требуется вход.', 'Потрібно ввійти.' ), array( 'status' => 401 ) ); }
        $key = strtolower( (string) $request->get_header( 'idempotency-key' ) );
        if ( '' !== $key && ! wp_is_uuid( $key ) ) {
            return new WP_Error( 'sar_invalid_key', sar_control_text( 'Invalid retry key.', 'Некорректный ключ повторной отправки.', 'Некоректний ключ повторного надсилання.' ), array( 'status' => 400 ) );
        }
        $hash = '' !== $key ? self::fingerprint( $request ) : null;
        if ( false === $hash ) { return new WP_Error( 'sar_invalid_command', sar_control_text( 'Could not verify command data.', 'Не удалось проверить данные команды.', 'Не вдалося перевірити дані команди.' ), array( 'status' => 400 ) ); }
        $lock = self::acquire();
        if ( is_wp_error( $lock ) ) { return $lock; }
        $table = $wpdb->prefix . 'sar_commands';
        $committed = false;
        self::$context = array( 'request' => $request, 'stored' => null, 'replayed' => false, 'failed' => false, 'hint' => '', 'rollback' => array(), 'after' => array() );
        try {
            if ( SAR_Access::suspended( $user ) ) {
                return new WP_Error( 'sar_access_suspended', sar_control_text( 'Access to SAR suspended.', 'Доступ к SAR приостановлен.', 'Доступ до SAR призупинено.' ), array( 'status' => 403 ) );
            }
            $allowed = call_user_func( $handler['permission_callback'], $request );
            if ( is_wp_error( $allowed ) ) { return $allowed; }
            if ( false === $allowed || null === $allowed ) {
                return new WP_Error( 'rest_forbidden', sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.', 'Недостатньо прав.' ), array( 'status' => 403 ) );
            }
            if ( '' !== $key ) {
                $stored = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id=%d AND request_key=%s", $user, $key ), ARRAY_A );
                if ( $wpdb->last_error ) { return self::database_error(); }
                if ( $stored && ! hash_equals( $stored['request_hash'], $hash ) ) { return self::key_conflict(); }
                self::$context['stored'] = $stored;
                if ( ! $stored && ! self::accepts_legacy_key( $request, $user, $key ) ) { return self::key_conflict(); }
            }
            $result = call_user_func( $handler['callback'], $request );
            if ( is_wp_error( $result ) ) { return $result; }
            $response = rest_ensure_response( $result );
            if ( $response->is_error() ) { return $response; }
            if ( self::$context['failed'] ) { return self::database_error(); }
            if ( self::$context['stored'] ) {
                // Roll back even the lock update on replay. A missing gate fails closed.
                return self::$context['replayed'] ? $response : self::database_error();
            }
            if ( '' !== $key ) {
                $body = SAR_Vault::seal( wp_json_encode( $response->get_data() ), $user . ':' . $key );
                if ( false === $body || 1 !== $wpdb->insert( $table, array(
                    'user_id' => $user, 'request_key' => $key, 'request_hash' => $hash,
                    'result_status' => $response->get_status(), 'result_body' => $body,
                    'authorization_hint' => self::$context['hint'], 'created_at' => current_time( 'mysql', true ),
                ) ) ) { return self::database_error(); }
            }
            $committed = false !== $wpdb->query( 'COMMIT' );
            return $committed ? $response : self::database_error();
        } finally {
            $context = self::$context;
            self::$context = null;
            if ( ! $committed && false !== $wpdb->query( 'ROLLBACK' ) ) {
                foreach ( $context['rollback'] as $callback ) { $callback(); }
            }
            foreach ( $context['after'] as $callback ) { $callback(); }
        }
    }

    private static function accepts_legacy_key( $request, $user, $key ) {
        global $wpdb;
        if ( 'POST' === $request->get_method() && preg_match( '#^/sar-control/v1/(applications|applications/[a-f0-9-]+/calls|searches/[a-f0-9-]+/leads|tasks/[a-f0-9-]+/report)$#iD', $request->get_route() ) ) {
            return true; // The four original callbacks validate their historical payload hash.
        }
        $table = $wpdb->prefix . 'sar_submission_keys';
        $found = $wpdb->get_var( $wpdb->prepare( "SELECT request_key FROM {$table} WHERE user_id=%d AND request_key=%s", $user, $key ) );
        return ! $wpdb->last_error && null === $found;
    }

    public static function key_conflict() {
        return new WP_Error( 'sar_key_conflict', sar_control_text( 'Key already used for another command.', 'Этот ключ уже использован для другой команды.', 'Цей ключ уже використано для іншої команди.' ), array( 'status' => 409 ) );
    }
    private static function database_error() {
        return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save command.', 'Не удалось сохранить команду.', 'Не вдалося зберегти команду.' ), array( 'status' => 500 ) );
    }
}
