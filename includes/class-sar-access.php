<?php
/** Central suspension policy and serialized changes to administrator access. */
defined( 'ABSPATH' ) || exit;

final class SAR_Access {
    const SCHEMA_VERSION = 1;
    private static $deleting = 0;

    public static function migrate() {
        global $wpdb;
        if ( (int) get_option( 'sar_access_schema_version', 0 ) >= self::SCHEMA_VERSION ) { return true; }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $state = $wpdb->prefix . 'sar_user_access';
        $history = $wpdb->prefix . 'sar_access_history';
        $lock = $wpdb->prefix . 'sar_access_lock';
        dbDelta( "CREATE TABLE {$state} (
            user_id bigint(20) unsigned NOT NULL,
            suspended tinyint(1) NOT NULL DEFAULT 0,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            changed_at datetime NOT NULL,
            PRIMARY KEY  (user_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$history} (
            id varchar(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            suspended tinyint(1) NOT NULL,
            reason text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$lock} (
            id bigint(20) unsigned NOT NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY  (id)
        ) {$collate};" );
        foreach ( array( $state => 'user_id,suspended,revision,changed_at', $history => 'id,user_id,actor_id,suspended,reason,created_at', $lock => 'id,revision' ) as $table => $columns ) {
            if ( false === $wpdb->query( "SELECT {$columns} FROM {$table} LIMIT 0" ) ) { return false; }
        }
        if ( ! $wpdb->get_var( "SELECT id FROM {$lock} WHERE id = 1" ) && false === $wpdb->insert( $lock, array( 'id' => 1, 'revision' => 1 ) ) ) { return false; }
        update_option( 'sar_access_schema_version', self::SCHEMA_VERSION, false );
        return true;
    }

    public static function init() {
        self::migrate();
        add_filter( 'user_has_cap', array( __CLASS__, 'capabilities' ), 20, 4 );
        add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_guard' ), 5, 3 );
        add_action( 'delete_user', array( __CLASS__, 'before_delete' ), 1, 3 );
        add_action( 'deleted_user', array( __CLASS__, 'after_delete' ), 100, 3 );
        add_action( 'shutdown', array( __CLASS__, 'rollback_delete' ) );
    }

    public static function suspended( $user_id ) {
        global $wpdb;
        if ( ! $user_id || (int) get_option( 'sar_access_schema_version', 0 ) < self::SCHEMA_VERSION ) { return true; }
        $table = $wpdb->prefix . 'sar_user_access';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT suspended FROM {$table} WHERE user_id = %d", $user_id ), ARRAY_A );
        return '' !== $wpdb->last_error || ( $row && (int) $row['suspended'] === 1 );
    }

    public static function capabilities( $allcaps, $caps, $args, $user ) {
        if ( in_array( 'sar_access', $caps, true ) && self::suspended( $user->ID ) ) { $allcaps['sar_access'] = false; }
        return $allcaps;
    }

    public static function rest_guard( $result, $server, $request ) {
        if ( preg_match( '#^/sar-control/v1(?:/|$)#', $request->get_route() ) && get_current_user_id() && self::suspended( get_current_user_id() ) ) {
            return new WP_Error( 'sar_access_suspended', sar_control_text( 'Access to SAR suspended. Contact your administrator.', 'Доступ к SAR приостановлен. Обратитесь к администратору.', 'Доступ до SAR призупинено. Зверніться до адміністратора.' ), array( 'status' => 403 ) );
        }
        return $result;
    }

    /** Begin once per command. The shared row serializes suspension, revocation and deletion. */
    public static function begin() {
        global $wpdb;
        if ( SAR_Commands::active() ) { return true; }
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return false; }
        $table = $wpdb->prefix . 'sar_access_lock';
        if ( 1 !== $wpdb->query( "UPDATE {$table} SET revision = revision + 1 WHERE id = 1" ) ) { $wpdb->query( 'ROLLBACK' ); return false; }
        return true;
    }

    public static function is_last_admin( $user_id ) {
        global $wpdb;
        $b = $wpdb->prefix . 'sar_role_bindings';
        $ids = $wpdb->get_col( "SELECT DISTINCT b.user_id FROM {$b} b JOIN {$wpdb->users} u ON u.ID = b.user_id WHERE b.role_code = 'system-administrator' AND b.scope_type = 'global'" );
        if ( '' !== $wpdb->last_error ) { return true; }
        $active = array_values( array_filter( $ids, static function ( $id ) { return user_can( (int) $id, 'sar_access' ); } ) );
        return in_array( (string) $user_id, array_map( 'strval', $active ), true ) && count( $active ) <= 1;
    }

    public static function manage() {
        return SAR_Permissions::allows( get_current_user_id(), '*' );
    }

    public static function register_routes() {
        register_rest_route( 'sar-control/v1', '/users/(?P<id>\d+)/access', array(
            'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'manage' ), 'callback' => array( __CLASS__, 'change' ),
        ) );
    }

    public static function change( $request ) {
        global $wpdb;
        $user_id = (int) $request['id'];
        $suspended = $request->get_param( 'suspended' );
        $reason = $request->get_param( 'reason' );
        if ( is_string( $reason ) ) { $reason = trim( sanitize_textarea_field( $reason ) ); }
        if ( ! get_user_by( 'id', $user_id ) || ! is_bool( $suspended ) || ! is_string( $reason ) || mb_strlen( trim( $reason ) ) < 3 || mb_strlen( $reason ) > 1000 ) {
            return new WP_Error( 'sar_invalid_access', sar_control_text( 'Specify staff member, access state and a reason of 3 to 1000 characters.', 'Укажите сотрудника, состояние доступа и причину от 3 до 1000 символов.', 'Вкажіть співробітника, стан доступу й причину від 3 до 1000 символів.' ), array( 'status' => 400 ) );
        }
        if ( ! self::begin() ) { return self::error(); }
        if ( ! self::manage() ) { SAR_Commands::rollback(); return new WP_Error( 'sar_forbidden', sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.', 'Недостатньо прав.' ), array( 'status' => 403 ) ); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        if ( $suspended && self::is_last_admin( $user_id ) ) { SAR_Commands::rollback(); return new WP_Error( 'sar_last_admin', sar_control_text( 'Cannot suspend the last active administrator of SAR.', 'Нельзя приостановить доступ последнего действующего администратора SAR.', 'Не можна призупинити доступ останнього активного адміністратора SAR.' ), array( 'status' => 409 ) ); }
        $table = $wpdb->prefix . 'sar_user_access';
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT suspended,revision FROM {$table} WHERE user_id = %d", $user_id ), ARRAY_A );
        if ( '' !== $wpdb->last_error ) { SAR_Commands::rollback(); return self::error(); }
        if ( (bool) ( $existing['suspended'] ?? false ) === $suspended ) { SAR_Commands::rollback(); return new WP_Error( 'sar_access_unchanged', sar_control_text( 'Access already in this state.', 'Это состояние доступа уже установлено.', 'Цей стан доступу вже встановлено.' ), array( 'status' => 409 ) ); }
        $now = current_time( 'mysql', true );
        $data = array( 'suspended' => (int) $suspended, 'revision' => (int) ( $existing['revision'] ?? 0 ) + 1, 'changed_at' => $now );
        $ok = $existing ? $wpdb->update( $table, $data, array( 'user_id' => $user_id ) ) : $wpdb->insert( $table, array_merge( array( 'user_id' => $user_id ), $data ) );
        $history = $ok && $wpdb->insert( $wpdb->prefix . 'sar_access_history', array( 'id' => wp_generate_uuid4(), 'user_id' => $user_id, 'actor_id' => get_current_user_id(), 'suspended' => (int) $suspended, 'reason' => sanitize_textarea_field( $reason ), 'created_at' => $now ) );
        $audit = $history && $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => $suspended ? 'access.suspend' : 'access.resume', 'entity_id' => (string) $user_id, 'created_at' => $now ) );
        if ( $audit ) {
            // Both directions invalidate all old sessions in the same transaction.
            WP_Session_Tokens::get_instance( $user_id )->destroy_all();
            $audit = ! $wpdb->last_error;
            SAR_Commands::after_transaction( static function () use ( $user_id ) { wp_cache_delete( $user_id, 'user_meta' ); } );
        }
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::error(); }
        return rest_ensure_response( array( 'user_id' => $user_id, 'suspended' => $suspended, 'login_required' => true ) );
    }

    public static function before_delete( $user_id, $reassign = null, $user = null ) {
        global $wpdb;
        if ( SAR_Commands::active() || self::$deleting || ! self::begin() ) { wp_die( sar_control_text( 'Could not verify access SAR before deletion.', 'Не удалось проверить доступ SAR перед удалением.', 'Не вдалося перевірити доступ SAR перед видаленням.' ), '', array( 'response' => 503 ) ); }
        if ( self::is_last_admin( $user_id ) ) { $wpdb->query( 'ROLLBACK' ); wp_die( sar_control_text( 'Cannot delete the last active administrator of SAR.', 'Нельзя удалить последнего действующего администратора SAR.', 'Не можна видалити останнього активного адміністратора SAR.' ), '', array( 'response' => 409 ) ); }
        self::$deleting = (int) $user_id;
    }

    public static function after_delete( $user_id ) {
        global $wpdb;
        if ( self::$deleting !== (int) $user_id ) { return; }
        $ok = false !== $wpdb->delete( $wpdb->prefix . 'sar_role_bindings', array( 'user_id' => $user_id ) );
        $ok = $ok && false !== $wpdb->delete( $wpdb->prefix . 'sar_user_access', array( 'user_id' => $user_id ) );
        if ( ! $ok || false === $wpdb->query( 'COMMIT' ) ) { $wpdb->query( 'ROLLBACK' ); wp_die( sar_control_text( 'Deletion incomplete. Check audit log WordPress.', 'Удаление не завершено. Проверьте журнал WordPress.', 'Видалення не завершено. Перевірте журнал WordPress.' ), '', array( 'response' => 500 ) ); }
        self::$deleting = 0;
    }

    public static function rollback_delete() {
        global $wpdb;
        if ( self::$deleting ) { $wpdb->query( 'ROLLBACK' ); self::$deleting = 0; }
    }

    private static function error() { return new WP_Error( 'sar_access_error', sar_control_text( 'Could not change access.', 'Не удалось изменить состояние доступа.', 'Не вдалося змінити стан доступу.' ), array( 'status' => 503 ) ); }
}
