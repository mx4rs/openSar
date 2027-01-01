<?php
/** Internal per-user notifications; no external delivery is implied. */
defined( 'ABSPATH' ) || exit;

final class SAR_Notifications {
    const DEPLOYMENT_SCHEMA_VERSION = 1;
    public static function migrate_deployment_alerts() {
        global $wpdb;
        if ( (int) get_option( 'sar_deployment_alert_schema_version', 0 ) >= self::DEPLOYMENT_SCHEMA_VERSION ) { return true; }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'sar_deployment_alerts'; $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            id varchar(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            deployment_id varchar(36) NOT NULL,
            due_at datetime NOT NULL,
            alert_key varchar(64) NOT NULL,
            created_at datetime NOT NULL,
            read_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY alert_key (alert_key),
            KEY user_id (user_id)
        ) {$collate};" );
        if ( false === $wpdb->query( "SELECT id,user_id,deployment_id,due_at,alert_key,created_at,read_at FROM {$table} LIMIT 0" ) ) { return false; }
        update_option( 'sar_deployment_alert_schema_version', self::DEPLOYMENT_SCHEMA_VERSION, false );
        return true;
    }

    private static function deployment_alerts( $user ) {
        global $wpdb;
        if ( ! self::migrate_deployment_alerts() ) { return false; }
        $d = $wpdb->prefix . 'sar_deployments'; $x = $wpdb->prefix . 'sar_deployment_details'; $g = $wpdb->prefix . 'sar_groups'; $s = $wpdb->prefix . 'sar_searches'; $a = $wpdb->prefix . 'sar_deployment_alerts';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT d.id,d.search_id,d.expected_return_at,s.region_id,g.callsign FROM {$d} d JOIN {$x} x ON x.deployment_id=d.id JOIN {$g} g ON g.id=d.group_id JOIN {$s} s ON s.id=d.search_id WHERE x.responsible_user_id=%d AND x.cancelled_at IS NULL AND d.returned_at IS NULL AND d.expected_return_at IS NOT NULL AND d.expected_return_at<=%s ORDER BY d.expected_return_at LIMIT 200", $user, current_time( 'mysql', true ) ), ARRAY_A );
        if ( null === $rows ) { return false; }
        $visible = array();
        foreach ( $rows as $row ) {
            $scope = array( 'region' => $row['region_id'], 'search' => $row['search_id'] );
            if ( ! SAR_Permissions::allows( $user, 'groups.manage', $scope ) || ! SAR_Permissions::allows( $user, 'notifications.read', $scope ) ) { continue; }
            $key = hash( 'sha256', $user . ':' . $row['id'] . ':' . $row['expected_return_at'] );
            $alert = $wpdb->get_row( $wpdb->prepare( "SELECT id,created_at,read_at FROM {$a} WHERE alert_key=%s AND user_id=%d", $key, $user ), ARRAY_A );
            if ( ! $alert && '0' === get_option( 'sar_notify_deployment_due', '1' ) ) { continue; }
            if ( ! $alert ) {
                $suppressed = $wpdb->suppress_errors( true );
                $wpdb->insert( $a, array( 'id' => wp_generate_uuid4(), 'user_id' => $user, 'deployment_id' => $row['id'], 'due_at' => $row['expected_return_at'], 'alert_key' => $key, 'created_at' => current_time( 'mysql', true ), 'read_at' => null ) );
                $wpdb->suppress_errors( $suppressed );
                $alert = $wpdb->get_row( $wpdb->prepare( "SELECT id,created_at,read_at FROM {$a} WHERE alert_key=%s AND user_id=%d", $key, $user ), ARRAY_A );
            }
            if ( ! $alert ) { return false; }
            $visible[] = array_merge( $alert, array( 'kind' => 'deployment.overdue', 'object_type' => 'deployment', 'object_id' => $row['id'], 'search_id' => $row['search_id'], 'deployment_id' => $row['id'], 'message' => sar_control_text( 'Group return overdue ', 'Просрочено ожидаемое возвращение группы ', 'Група не повернулася вчасно ' ) . $row['callsign'] ) );
        }
        return $visible;
    }
    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$wpdb->prefix}sar_notifications (
            id varchar(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            application_id varchar(36) NOT NULL,
            kind varchar(60) NOT NULL,
            message varchar(500) NOT NULL,
            dedupe_key varchar(64) NOT NULL,
            created_at datetime NOT NULL,
            read_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY dedupe_key (dedupe_key),
            KEY user_created (user_id,created_at)
        ) {$collate};" );
    }

    public static function register_routes() {
        $access = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/notifications', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'listing' ) ) );
        register_rest_route( 'sar-control/v1', '/notifications/(?P<id>[a-fA-F0-9-]+)/read', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'mark_read' ) ) );
    }

    /** Must be called in the caller's transaction for assignment alerts. */
    public static function enqueue( $user, $application, $kind, $message, $key ) {
        global $wpdb;
        if ( 'application.assigned' === $kind && '0' === get_option( 'sar_notify_assignment', '1' ) ) { return true; }
        if ( 'application.due' === $kind && '0' === get_option( 'sar_notify_due', '1' ) ) { return true; }
        $table = $wpdb->prefix . 'sar_notifications'; $digest = hash( 'sha256', $key );
        $suppressed = $wpdb->suppress_errors( true );
        $inserted = $wpdb->insert( $table, array( 'id' => wp_generate_uuid4(), 'user_id' => $user, 'application_id' => $application, 'kind' => $kind, 'message' => $message, 'dedupe_key' => $digest, 'created_at' => current_time( 'mysql', true ), 'read_at' => null ) );
        $wpdb->suppress_errors( $suppressed );
        if ( $inserted ) { return true; }
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE dedupe_key = %s", $digest ) );
    }

    /** Lazily materialize only this user's overdue work; does not use WP-Cron. */
    private static function materialize( $user ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_applications';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,region_id,next_action_due_at FROM {$table} WHERE assigned_to_id = %d AND next_action <> '' AND next_action_due_at IS NOT NULL AND next_action_due_at <= %s AND status IN ('NEW','CALLBACK_REQUIRED','INFO_COLLECTION','VERIFICATION','ACCEPTED') ORDER BY next_action_due_at LIMIT 100", $user, current_time( 'mysql', true ) ), ARRAY_A );
        if ( null === $rows ) { return false; }
        foreach ( $rows as $row ) {
            $scope = array( 'region' => $row['region_id'] );
            if ( ! SAR_Permissions::allows( $user, 'notifications.read', $scope ) || ! SAR_Permissions::allows( $user, 'applications.read', $scope ) ) { continue; }
            if ( ! self::enqueue( $user, $row['id'], 'application.due', sar_control_text( 'Assigned report follow-up overdue', 'Истёк срок следующего действия по назначенной заявке', 'Минув термін наступної дії за призначеною заявкою' ), 'due:' . $row['id'] . ':' . $user . ':' . $row['next_action_due_at'] ) ) { return false; }
        }
        return true;
    }

    public static function listing( $request ) {
        global $wpdb;
        $user = get_current_user_id();
        if ( ! self::materialize( $user ) ) { return self::error(); }
        $notifications = $wpdb->prefix . 'sar_notifications'; $applications = $wpdb->prefix . 'sar_applications';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT n.id,n.application_id,n.kind,n.message,n.created_at,n.read_at,a.region_id FROM {$notifications} n JOIN {$applications} a ON a.id = n.application_id WHERE n.user_id = %d AND a.assigned_to_id = %d ORDER BY n.created_at DESC,n.id DESC LIMIT 200", $user, $user ), ARRAY_A );
        if ( null === $rows ) { return self::error(); }
        $visible = array();
        foreach ( $rows as $row ) {
            $scope = array( 'region' => $row['region_id'] );
            if ( SAR_Permissions::allows( $user, 'notifications.read', $scope ) && SAR_Permissions::allows( $user, 'applications.read', $scope ) ) {
                // Render standard events in the recipient's current language.
                $row['message'] = match ( $row['kind'] ) {
                    'application.assigned' => sar_control_text( 'A report was assigned to you', 'Вам назначена заявка на обработку', 'Вам призначено заявку для опрацювання' ),
                    'application.due' => sar_control_text( 'Follow-up overdue on an assigned report', 'Истёк срок следующего действия по назначенной заявке', 'Минув термін наступної дії за призначеною заявкою' ),
                    default => $row['message'],
                };
                unset( $row['region_id'] );
                $row['object_type'] = 'application'; $row['object_id'] = $row['application_id']; $visible[] = $row; }
        }
        $deployment_alerts = self::deployment_alerts( $user );
        if ( false === $deployment_alerts ) { return self::error(); }
        $visible = array_merge( $visible, $deployment_alerts );
        usort( $visible, static function ( $a, $b ) { return strcmp( $b['created_at'], $a['created_at'] ); } );
        return rest_ensure_response( array_slice( $visible, 0, 200 ) );
    }

    public static function mark_read( $request ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $request['id'] ) ) { return self::not_found(); }
        $n = $wpdb->prefix . 'sar_notifications'; $a = $wpdb->prefix . 'sar_applications'; $user = get_current_user_id();
        $deployment_alerts = self::deployment_alerts( $user );
        if ( false === $deployment_alerts ) { return self::error(); }
        foreach ( $deployment_alerts as $alert ) {
            if ( $alert['id'] !== $request['id'] ) { continue; }
            if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
            if ( $alert['read_at'] ) { return rest_ensure_response( array( 'id' => $alert['id'], 'read_at' => $alert['read_at'] ) ); }
            $now = current_time( 'mysql', true );
            $changed = $wpdb->update( $wpdb->prefix . 'sar_deployment_alerts', array( 'read_at' => $now ), array( 'id' => $alert['id'], 'user_id' => $user, 'read_at' => null ) );
            if ( false === $changed ) { return self::error(); }
            if ( 1 === $changed && ! self::audit_read( $alert['id'], $user, $now ) ) { return self::error(); }
            if ( 0 === $changed ) { $table = $wpdb->prefix . 'sar_deployment_alerts'; $now = $wpdb->get_var( $wpdb->prepare( "SELECT read_at FROM {$table} WHERE id=%s AND user_id=%d", $alert['id'], $user ) ); }
            return rest_ensure_response( array( 'id' => $alert['id'], 'read_at' => $now ) );
        }
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT n.id,n.application_id,n.read_at,a.region_id FROM {$n} n JOIN {$a} a ON a.id = n.application_id WHERE n.id = %s AND n.user_id = %d AND a.assigned_to_id = %d", $request['id'], $user, $user ), ARRAY_A );
        if ( ! $row ) { return self::not_found(); }
        $scope = array( 'region' => $row['region_id'] );
        if ( ! SAR_Permissions::allows( $user, 'notifications.read', $scope ) || ! SAR_Permissions::allows( $user, 'applications.read', $scope ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        if ( null !== $row['read_at'] ) { return rest_ensure_response( array( 'id' => $row['id'], 'read_at' => $row['read_at'] ) ); }
        $now = current_time( 'mysql', true );
        $changed = $wpdb->update( $n, array( 'read_at' => $now ), array( 'id' => $row['id'], 'user_id' => $user, 'read_at' => null ) );
        if ( false === $changed ) { return self::error(); }
        if ( 1 === $changed && ! self::audit_read( $row['id'], $user, $now ) ) { return self::error(); }
        if ( 0 === $changed ) { $now = $wpdb->get_var( $wpdb->prepare( "SELECT read_at FROM {$n} WHERE id = %s AND user_id = %d", $row['id'], $user ) ); }
        return rest_ensure_response( array( 'id' => $row['id'], 'read_at' => $now ) );
    }
    private static function audit_read( $id, $user, $now ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_audit', array(
            'id' => wp_generate_uuid4(), 'actor_id' => $user, 'action' => 'notifications.read',
            'entity_id' => $id, 'created_at' => $now,
        ) );
    }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Notification not found.', 'Уведомление не найдено.', 'Сповіщення не знайдено.' ), array( 'status' => 404 ) ); }
    private static function error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not load notifications.', 'Не удалось получить уведомления.', 'Не вдалося завантажити сповіщення.' ), array( 'status' => 500 ) ); }
}
