<?php
/** Tasks and field deployments. */
defined( 'ABSPATH' ) || exit;

final class SAR_Operations {
    const SCHEMA_VERSION = 4;

    /** Add operational history without modifying existing deployments. */
    public static function migrate() {
        global $wpdb;
        if ( (int) get_option( 'sar_operations_schema_version', 0 ) >= self::SCHEMA_VERSION ) { return true; }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $details = $wpdb->prefix . 'sar_deployment_details';
        $people = $wpdb->prefix . 'sar_deployment_people';
        $corrections = $wpdb->prefix . 'sar_deployment_corrections';
        dbDelta( "CREATE TABLE {$details} (
            deployment_id varchar(36) NOT NULL,
            departed_by bigint(20) unsigned NOT NULL,
            returned_by bigint(20) unsigned DEFAULT NULL,
            responsible_user_id bigint(20) unsigned DEFAULT NULL,
            cancelled_at datetime DEFAULT NULL,
            departure_recorded_at datetime DEFAULT NULL,
            return_recorded_at datetime DEFAULT NULL,
            PRIMARY KEY  (deployment_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$people} (
            deployment_id varchar(36) NOT NULL,
            volunteer_id varchar(36) NOT NULL,
            registration_id varchar(36) NOT NULL,
            PRIMARY KEY  (deployment_id,volunteer_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$corrections} (
            id varchar(36) NOT NULL,
            deployment_id varchar(36) NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            reason text NOT NULL,
            before_data text NOT NULL,
            after_data text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY deployment_id (deployment_id)
        ) {$collate};" );
        if ( false === $wpdb->query( "SELECT deployment_id,departed_by,returned_by,responsible_user_id,cancelled_at,departure_recorded_at,return_recorded_at FROM {$details} LIMIT 0" ) || false === $wpdb->query( "SELECT deployment_id,volunteer_id,registration_id FROM {$people} LIMIT 0" ) || false === $wpdb->query( "SELECT id,deployment_id,actor_id,reason,before_data,after_data,created_at FROM {$corrections} LIMIT 0" ) ) { return false; }
        update_option( 'sar_operations_schema_version', self::SCHEMA_VERSION, false );
        return true;
    }

    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        $tasks = $wpdb->prefix . 'sar_tasks'; $deployments = $wpdb->prefix . 'sar_deployments'; $active = $wpdb->prefix . 'sar_active_people';
        dbDelta( "CREATE TABLE {$tasks} (
            serial bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            title varchar(250) NOT NULL,
            instructions text NOT NULL,
            status varchar(30) NOT NULL,
            assigned_group_id varchar(36) NOT NULL DEFAULT '',
            result text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (serial),
            UNIQUE KEY id (id),
            KEY search_id (search_id),
            KEY assigned_group_id (assigned_group_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$deployments} (
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            group_id varchar(36) NOT NULL,
            task_id varchar(36) NOT NULL,
            departed_at datetime NOT NULL,
            expected_return_at datetime DEFAULT NULL,
            returned_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY group_id (group_id),
            KEY search_id (search_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$active} (
            volunteer_id varchar(36) NOT NULL,
            group_id varchar(36) NOT NULL,
            deployment_id varchar(36) NOT NULL,
            PRIMARY KEY  (volunteer_id),
            KEY deployment_id (deployment_id)
        ) {$collate};" );
    }

    public static function register_routes() {
        $access = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/tasks', array(
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'create_task' ) ),
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'list_tasks' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/tasks/mine', array(
            'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'my_tasks' ),
        ) );
        register_rest_route( 'sar-control/v1', '/tasks/(?P<id>[a-fA-F0-9-]+)/draft-access', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'draft_access' ) ) );
        foreach ( array( 'assign' => 'assign', 'report' => 'report', 'complete' => 'complete' ) as $path => $callback ) {
            register_rest_route( 'sar-control/v1', '/tasks/(?P<id>[a-fA-F0-9-]+)/' . $path, array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, $callback ) ) );
        }
        foreach ( array( 'depart' => 'depart', 'return' => 'return_group' ) as $path => $callback ) {
            register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/' . $path, array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, $callback ) ) );
        }
        register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/deployments', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'group_history' ) ) );
        register_rest_route( 'sar-control/v1', '/deployments/(?P<id>[a-fA-F0-9-]+)/correct-time', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'correct_time' ) ) );
        register_rest_route( 'sar-control/v1', '/deployments/(?P<id>[a-fA-F0-9-]+)/cancel', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'cancel_mark' ) ) );
        register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/responsibles', array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'responsibles' ) ) );
    }

    public static function responsibles( $request ) {
        global $wpdb;
        $group = self::group( $request['id'] );
        if ( ! $group || ! self::can_operate_group( $group, 'groups.depart' ) ) { return self::not_found(); }
        $search = SAR_Searches::accessible( $group['search_id'], 'groups.depart' );
        if ( is_wp_error( $search ) ) { return self::not_found(); }
        $bindings = $wpdb->prefix . 'sar_role_bindings';
        $candidates = $wpdb->get_results( "SELECT DISTINCT u.ID AS id,u.display_name FROM {$wpdb->users} u JOIN {$bindings} b ON b.user_id=u.ID ORDER BY u.display_name,u.ID", ARRAY_A );
        if ( null === $candidates ) { return self::error(); }
        $result = array();
        foreach ( $candidates as $candidate ) {
            $id = (int) $candidate['id'];
            if ( ! SAR_Access::suspended( $id ) && user_can( $id, 'sar_access' ) && SAR_Permissions::allows( $id, 'groups.manage', array( 'search' => $search['id'], 'region' => $search['region_id'] ) ) ) { $result[] = array( 'id' => $id, 'display_name' => $candidate['display_name'] ); }
        }
        return rest_ensure_response( $result );
    }

    public static function group_history( $request ) {
        global $wpdb;
        $group = self::group( $request['id'] );
        if ( ! $group || is_wp_error( SAR_Searches::accessible( $group['search_id'], 'groups.manage' ) ) ) { return self::not_found(); }
        $deployments = $wpdb->prefix . 'sar_deployments'; $details = $wpdb->prefix . 'sar_deployment_details';
        $people = $wpdb->prefix . 'sar_deployment_people'; $volunteers = $wpdb->prefix . 'sar_volunteers'; $corrections = $wpdb->prefix . 'sar_deployment_corrections';
        $tasks = $wpdb->prefix . 'sar_tasks';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT d.*,x.departed_by,x.returned_by,x.responsible_user_id,x.cancelled_at,t.title AS task_title,du.display_name AS departed_by_name,ru.display_name AS returned_by_name,ou.display_name AS responsible_name FROM {$deployments} d LEFT JOIN {$details} x ON x.deployment_id = d.id LEFT JOIN {$tasks} t ON t.id=d.task_id LEFT JOIN {$wpdb->users} du ON du.ID=x.departed_by LEFT JOIN {$wpdb->users} ru ON ru.ID=x.returned_by LEFT JOIN {$wpdb->users} ou ON ou.ID=x.responsible_user_id WHERE d.group_id = %s ORDER BY d.departed_at DESC, d.id DESC LIMIT 500", $group['id'] ), ARRAY_A );
        if ( null === $rows ) { return self::error(); }
        foreach ( $rows as &$row ) {
            $row['people'] = $wpdb->get_results( $wpdb->prepare( "SELECT p.volunteer_id,p.registration_id,v.full_name,v.callsign FROM {$people} p LEFT JOIN {$volunteers} v ON v.id = p.volunteer_id WHERE p.deployment_id = %s ORDER BY v.full_name", $row['id'] ), ARRAY_A );
            if ( null === $row['people'] ) { return self::error(); }
            $row['corrections'] = $wpdb->get_results( $wpdb->prepare( "SELECT c.actor_id,u.display_name AS actor_name,c.reason,c.before_data,c.after_data,c.created_at FROM {$corrections} c LEFT JOIN {$wpdb->users} u ON u.ID=c.actor_id WHERE c.deployment_id = %s ORDER BY c.created_at,c.id", $row['id'] ), ARRAY_A );
            if ( null === $row['corrections'] ) { return self::error(); }
        }
        return rest_ensure_response( $rows );
    }

    /** ISO 8601 timestamps must be explicit and valid; storage is UTC. */
    private static function utc_time( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value ) ) { return false; }
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', str_replace( 'Z', '+00:00', $value ) );
        $errors = DateTimeImmutable::getLastErrors();
        if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) ) { return false; }
        return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
    }

    public static function correct_time( $request ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_deployments';
        $id = (string) $request['id'];
        $detail_table = $wpdb->prefix . 'sar_deployment_details';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT d.* FROM {$table} d LEFT JOIN {$detail_table} x ON x.deployment_id=d.id WHERE d.id = %s AND x.cancelled_at IS NULL", $id ), ARRAY_A );
        if ( ! $row || is_wp_error( SAR_Searches::accessible( $row['search_id'], 'groups.manage' ) ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $reason = trim( sanitize_textarea_field( (string) $request->get_param( 'reason' ) ) );
        $field = (string) $request->get_param( 'field' );
        $value = self::utc_time( $request->get_param( 'value' ) );
        $expected = $request->get_param( 'expected_value' );
        if ( ! $reason || mb_strlen( $reason ) > 2000 || ! in_array( $field, array( 'departed_at', 'returned_at' ), true ) || false === $value || ( 'returned_at' === $field && ! $row['returned_at'] ) ) { return self::invalid(); }
        if ( null !== $expected && $expected !== $row[ $field ] ) { return self::conflict(); }
        $departure = 'departed_at' === $field ? $value : $row['departed_at'];
        $returned = 'returned_at' === $field ? $value : $row['returned_at'];
        if ( $value > current_time( 'mysql', true ) || ( $returned && $returned < $departure ) || $value === $row[ $field ] ) { return self::invalid(); }
        if ( ! self::begin() ) { return self::error(); }
        $changed = $wpdb->update( $table, array( $field => $value ), array( 'id' => $id, 'departed_at' => $row['departed_at'], 'returned_at' => $row['returned_at'] ) );
        if ( 1 !== $changed ) { self::rollback(); return self::conflict(); }
        $saved = $wpdb->insert( $wpdb->prefix . 'sar_deployment_corrections', array( 'id' => wp_generate_uuid4(), 'deployment_id' => $id, 'actor_id' => get_current_user_id(), 'reason' => $reason, 'before_data' => wp_json_encode( array( $field => $row[ $field ] ) ), 'after_data' => wp_json_encode( array( $field => $value ) ), 'created_at' => current_time( 'mysql', true ) ) );
        if ( ! $saved || ! self::event( $row['search_id'], 'groups.correct_time', $id, sar_control_text( 'Group departure or return corrected', 'Исправлено время выхода или возврата группы', 'Виправлено час виходу або повернення групи' ) ) || ! self::commit() ) { self::rollback(); return self::error(); }
        return rest_ensure_response( array( 'id' => $id, 'field' => $field, 'value' => $value ) );
    }

    public static function cancel_mark( $request ) {
        global $wpdb;
        $deployments = $wpdb->prefix . 'sar_deployments'; $details = $wpdb->prefix . 'sar_deployment_details';
        $people = $wpdb->prefix . 'sar_deployment_people'; $active = $wpdb->prefix . 'sar_active_people';
        $groups = $wpdb->prefix . 'sar_groups'; $tasks = $wpdb->prefix . 'sar_tasks'; $members = $wpdb->prefix . 'sar_group_members';
        $id = (string) $request['id']; $kind = (string) $request->get_param( 'kind' );
        $reason = trim( sanitize_textarea_field( (string) $request->get_param( 'reason' ) ) );
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT d.*,x.cancelled_at,x.returned_by,x.return_recorded_at FROM {$deployments} d JOIN {$details} x ON x.deployment_id=d.id WHERE d.id=%s", $id ), ARRAY_A );
        if ( ! $row || is_wp_error( SAR_Searches::accessible( $row['search_id'], 'groups.manage' ) ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        if ( ! $reason || mb_strlen( $reason ) > 2000 || ! in_array( $kind, array( 'departure', 'return' ), true ) ) { return self::invalid(); }
        if ( $request->has_param( 'expected_departed_at' ) && ( $request->get_param( 'expected_departed_at' ) !== $row['departed_at'] || $request->get_param( 'expected_returned_at' ) !== $row['returned_at'] ) ) { return self::conflict(); }
        if ( $row['cancelled_at'] || ( 'departure' === $kind && $row['returned_at'] ) || ( 'return' === $kind && ! $row['returned_at'] ) ) { return self::conflict(); }
        if ( ! self::begin() ) { return self::error(); }
        $from = 'departure' === $kind ? 'ON_TASK' : 'AT_HQ'; $to = 'departure' === $kind ? 'ASSIGNED' : 'ON_TASK';
        if ( 1 !== $wpdb->update( $groups, array( 'status' => $to ), array( 'id' => $row['group_id'], 'status' => $from ) ) ) { self::rollback(); return self::conflict(); }
        $snapshot = $wpdb->get_results( $wpdb->prepare( "SELECT volunteer_id,registration_id FROM {$people} WHERE deployment_id=%s ORDER BY registration_id", $id ), ARRAY_A );
        $current = $wpdb->get_col( $wpdb->prepare( "SELECT registration_id FROM {$members} WHERE group_id=%s ORDER BY registration_id", $row['group_id'] ) );
        if ( ! $snapshot || $current !== array_column( $snapshot, 'registration_id' ) ) { self::rollback(); return self::conflict(); }
        $now = current_time( 'mysql', true );
        if ( 'departure' === $kind ) {
            $task = $wpdb->get_row( $wpdb->prepare( "SELECT status,result,assigned_group_id FROM {$tasks} WHERE id=%s", $row['task_id'] ), ARRAY_A );
            $corrections = $wpdb->prefix . 'sar_deployment_corrections';
            if ( ! $task || 'IN_PROGRESS' !== $task['status'] || '' !== $task['result'] || $task['assigned_group_id'] !== $row['group_id'] || $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$corrections} WHERE deployment_id=%s LIMIT 1", $id ) ) || 1 !== $wpdb->update( $tasks, array( 'status' => 'ASSIGNED' ), array( 'id' => $row['task_id'], 'status' => 'IN_PROGRESS', 'result' => '' ) ) || 1 !== $wpdb->update( $details, array( 'cancelled_at' => $now ), array( 'deployment_id' => $id, 'cancelled_at' => null ) ) || false === $wpdb->delete( $active, array( 'deployment_id' => $id ) ) ) { self::rollback(); return self::conflict(); }
            $before = array( 'departure' => $row['departed_at'] ); $after = array( 'departure_cancelled_at' => $now );
        } else {
            if ( ! $row['return_recorded_at'] ) { self::rollback(); return self::conflict(); }
            $later = $wpdb->get_var( $wpdb->prepare( "SELECT d.id FROM {$deployments} d LEFT JOIN {$details} x ON x.deployment_id=d.id WHERE d.group_id=%s AND d.id<>%s AND x.cancelled_at IS NULL AND (x.departure_recorded_at IS NULL OR x.departure_recorded_at >= %s) LIMIT 1", $row['group_id'], $id, $row['return_recorded_at'] ) );
            if ( $later || 1 !== $wpdb->update( $deployments, array( 'returned_at' => null ), array( 'id' => $id, 'returned_at' => $row['returned_at'] ) ) ) { self::rollback(); return self::conflict(); }
            foreach ( $snapshot as $person ) {
                $old = $wpdb->suppress_errors( true );
                $inserted = $wpdb->insert( $active, array( 'volunteer_id' => $person['volunteer_id'], 'group_id' => $row['group_id'], 'deployment_id' => $id ) );
                $wpdb->suppress_errors( $old );
                if ( ! $inserted ) { self::rollback(); return self::conflict(); }
            }
            if ( false === $wpdb->update( $details, array( 'returned_by' => null, 'return_recorded_at' => null ), array( 'deployment_id' => $id ) ) ) { self::rollback(); return self::error(); }
            $before = array( 'returned_at' => $row['returned_at'], 'returned_by' => $row['returned_by'] ); $after = array( 'returned_at' => null );
        }
        $saved = $wpdb->insert( $wpdb->prefix . 'sar_deployment_corrections', array( 'id' => wp_generate_uuid4(), 'deployment_id' => $id, 'actor_id' => get_current_user_id(), 'reason' => $reason, 'before_data' => wp_json_encode( $before ), 'after_data' => wp_json_encode( $after ), 'created_at' => $now ) );
        if ( ! $saved || ! self::event( $row['search_id'], 'groups.cancel_' . $kind, $id, sar_control_text( 'Incorrect group entry cancelled', 'Отменена ошибочная отметка группы', 'Скасовано помилкову позначку групи' ) ) || ! self::commit() ) { self::rollback(); return self::error(); }
        return rest_ensure_response( array( 'id' => $id, 'group_status' => $to ) );
    }

    public static function create_task( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'tasks.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $title = sanitize_text_field( (string) $request->get_param( 'title' ) );
        if ( ! $title || mb_strlen( $title ) > 250 ) { return self::invalid(); }
        $id = wp_generate_uuid4();
        if ( ! self::begin() ) { return self::error(); }
        $ok = $wpdb->insert( $wpdb->prefix . 'sar_tasks', array( 'id' => $id, 'search_id' => $search['id'], 'title' => $title, 'instructions' => sanitize_textarea_field( (string) $request->get_param( 'instructions' ) ), 'status' => 'READY', 'assigned_group_id' => '', 'result' => '', 'created_at' => current_time( 'mysql', true ) ) );
        $serial = (int) $wpdb->insert_id;
        if ( ! $ok || ! self::event( $search['id'], 'tasks.create', $id, sar_control_text( 'Task created №', 'Создана задача №', 'Створено завдання №' ) . $serial ) || ! self::commit() ) { self::rollback(); return self::error(); }
        return new WP_REST_Response( array( 'id' => $id, 'number' => (string) $serial, 'title' => $title, 'status' => 'READY' ), 201 );
    }

    public static function list_tasks( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'tasks.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        $table = $wpdb->prefix . 'sar_tasks';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,serial AS number,title,instructions,status,assigned_group_id,result,created_at FROM {$table} WHERE search_id = %s ORDER BY serial DESC LIMIT 500", $search['id'] ), ARRAY_A );
        return null === $rows ? self::error() : rest_ensure_response( $rows );
    }

    private static function task( $id ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return null; }
        $table = $wpdb->prefix . 'sar_tasks';
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A );
    }

    private static function group( $id ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return null; }
        $table = $wpdb->prefix . 'sar_groups';
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A );
    }

    /** Coordinators and HQ registrars manage groups; field leaders act for their own group. */
    private static function can_operate_group( $group, $permission ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $group['search_id'], $permission );
        if ( is_wp_error( $search ) ) { return false; }
        if ( SAR_Permissions::allows( get_current_user_id(), 'groups.manage', array( 'search' => $search['id'], 'region' => $search['region_id'] ) ) ) { return true; }
        $registrations = $wpdb->prefix . 'sar_registrations'; $volunteers = $wpdb->prefix . 'sar_volunteers';
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT v.id FROM {$registrations} r JOIN {$volunteers} v ON v.id = r.volunteer_id WHERE r.id = %s AND r.search_id = %s AND v.user_id = %d AND v.active = 1", $group['leader_registration_id'], $group['search_id'], get_current_user_id() ) );
    }

    public static function my_tasks( $request ) {
        global $wpdb;
        $global = false; $regions = array(); $searches = array(); $tasks = array();
        foreach ( SAR_Permissions::bindings( get_current_user_id() ) as $binding ) {
            $scope = $binding['scope_type'];
            $scope_id = $binding['scope_id'];
            if ( 'global' === $scope && SAR_Permissions::matches( $binding, 'tasks.report' ) ) { $global = true; }
            if ( 'region' === $scope && SAR_Permissions::matches( $binding, 'tasks.report', array( 'region' => $scope_id ) ) ) { $regions[] = $scope_id; }
            if ( 'search' === $scope && SAR_Permissions::matches( $binding, 'tasks.report', array( 'search' => $scope_id ) ) ) { $searches[] = $scope_id; }
            if ( 'task' === $scope && SAR_Permissions::matches( $binding, 'tasks.report', array( 'task' => $scope_id ) ) ) { $tasks[] = $scope_id; }
        }
        if ( ! $global && ! $regions && ! $searches && ! $tasks ) { return rest_ensure_response( array() ); }
        $t = $wpdb->prefix . 'sar_tasks'; $s = $wpdb->prefix . 'sar_searches';
        $v = $wpdb->prefix . 'sar_volunteers'; $r = $wpdb->prefix . 'sar_registrations'; $m = $wpdb->prefix . 'sar_group_members'; $g = $wpdb->prefix . 'sar_groups';
        $visibility = array(); $args = array(); $scopes = array(); $scope_args = array();
        if ( $global ) { $scopes[] = '1=1'; }
        if ( $regions ) { $scopes[] = 's.region_id IN (' . implode( ',', array_fill( 0, count( $regions ), '%s' ) ) . ')'; $scope_args = array_merge( $scope_args, $regions ); }
        if ( $searches ) { $scopes[] = 's.id IN (' . implode( ',', array_fill( 0, count( $searches ), '%s' ) ) . ')'; $scope_args = array_merge( $scope_args, $searches ); }
        if ( $scopes ) {
            $visibility[] = "(EXISTS (SELECT 1 FROM {$v} v JOIN {$r} r ON r.volunteer_id = v.id JOIN {$m} m ON m.registration_id = r.id WHERE v.user_id = %d AND v.active = 1 AND m.group_id = t.assigned_group_id) AND (" . implode( ' OR ', $scopes ) . '))';
            $args[] = get_current_user_id(); $args = array_merge( $args, $scope_args );
        }
        if ( $tasks ) { $visibility[] = 't.id IN (' . implode( ',', array_fill( 0, count( $tasks ), '%s' ) ) . ')'; $args = array_merge( $args, $tasks ); }
        $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
        $deployments = $wpdb->prefix . 'sar_deployments';
        $deployment_details = $wpdb->prefix . 'sar_deployment_details';
        // The leader still needs the return action if HQ completes this particular task first.
        $pending_return = "t.status = 'COMPLETED' AND g.status = 'ON_TASK'
            AND EXISTS (SELECT 1 FROM {$deployments} d LEFT JOIN {$deployment_details} dd ON dd.deployment_id=d.id WHERE d.group_id = g.id AND d.task_id = t.id AND d.returned_at IS NULL AND dd.cancelled_at IS NULL)
            AND EXISTS (SELECT 1 FROM {$r} leader JOIN {$v} profile ON profile.id = leader.volunteer_id
                WHERE leader.id = g.leader_registration_id AND leader.search_id = s.id AND profile.user_id = %d AND profile.active = 1)";
        $sql = "SELECT t.id,t.serial AS number,t.search_id,t.title,t.instructions,t.status,t.assigned_group_id,t.result,s.number AS search_number,g.callsign AS group_callsign,g.status AS group_status FROM {$t} t JOIN {$s} s ON s.id = t.search_id LEFT JOIN {$g} g ON g.id = t.assigned_group_id WHERE (" . implode( ' OR ', $visibility ) . ") AND (t.status IN ('ASSIGNED','IN_PROGRESS','RESULT_PENDING') OR ({$pending_return})) ORDER BY t.serial DESC LIMIT 50 OFFSET %d";
        $args[] = get_current_user_id();
        $args[] = ( $page - 1 ) * 50;
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
        if ( null === $rows ) { return self::error(); }
        foreach ( $rows as &$row ) {
            $group = self::group( $row['assigned_group_id'] );
            $row['can_depart'] = $group && 'ASSIGNED' === $group['status'] && self::can_operate_group( $group, 'groups.depart' );
            $row['can_return'] = $group && 'ON_TASK' === $group['status'] && self::can_operate_group( $group, 'groups.return' );
        }
        return rest_ensure_response( $rows );
    }

    public static function assign( $request ) {
        global $wpdb;
        $task = self::task( $request['id'] ); $group = self::group( $request->get_param( 'group_id' ) );
        if ( ! $task || ! $group || $task['search_id'] !== $group['search_id'] ) { return self::not_found(); }
        if ( is_wp_error( SAR_Searches::accessible( $task['search_id'], 'tasks.manage' ) ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        if ( ! self::begin() ) { return self::error(); }
        $g = $wpdb->update( $wpdb->prefix . 'sar_groups', array( 'status' => 'ASSIGNED' ), array( 'id' => $group['id'], 'status' => 'AT_HQ' ) );
        $t = $g && $wpdb->update( $wpdb->prefix . 'sar_tasks', array( 'status' => 'ASSIGNED', 'assigned_group_id' => $group['id'] ), array( 'id' => $task['id'], 'status' => 'READY', 'assigned_group_id' => '' ) );
        if ( ! $g || ! $t ) { self::rollback(); return self::conflict(); }
        if ( ! self::event( $task['search_id'], 'tasks.assign', $task['id'], sar_control_text( 'Task assigned to group ', 'Задача назначена группе ', 'Завдання призначено групі ' ) . $group['callsign'] ) || ! self::commit() ) { self::rollback(); return self::error(); }
        return rest_ensure_response( array( 'id' => $task['id'], 'status' => 'ASSIGNED', 'assigned_group_id' => $group['id'] ) );
    }

    public static function depart( $request ) {
        global $wpdb;
        $group = self::group( $request['id'] );
        if ( ! $group || ! self::can_operate_group( $group, 'groups.depart' ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $expected = (string) $request->get_param( 'expected_return_at' );
        $responsible = (int) $request->get_param( 'responsible_user_id' );
        if ( $expected ) {
            $expected = self::utc_time( $expected );
            $search = SAR_Searches::accessible( $group['search_id'], 'groups.depart' );
            if ( false === $expected || $expected <= current_time( 'mysql', true ) || ! $responsible || ! get_userdata( $responsible ) || ! user_can( $responsible, 'sar_access' ) || SAR_Access::suspended( $responsible ) || is_wp_error( $search ) || ! SAR_Permissions::allows( $responsible, 'groups.manage', array( 'search' => $search['id'], 'region' => $search['region_id'] ) ) ) { return self::invalid(); }
        } elseif ( $responsible ) {
            return self::invalid();
        }
        if ( ! self::migrate() ) { return self::error(); }
        if ( ! self::begin() ) { return self::error(); }
        $changed = $wpdb->update( $wpdb->prefix . 'sar_groups', array( 'status' => 'ON_TASK' ), array( 'id' => $group['id'], 'status' => 'ASSIGNED' ) );
        if ( 1 !== $changed ) { self::rollback(); return self::conflict(); }
        $tasks = $wpdb->prefix . 'sar_tasks';
        $task = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$tasks} WHERE assigned_group_id = %s AND status = %s", $group['id'], 'ASSIGNED' ), ARRAY_A );
        if ( ! $task || 1 !== $wpdb->update( $tasks, array( 'status' => 'IN_PROGRESS' ), array( 'id' => $task['id'], 'status' => 'ASSIGNED' ) ) ) { self::rollback(); return self::conflict(); }
        $deployment = wp_generate_uuid4(); $now = current_time( 'mysql', true );
        $ok = $wpdb->insert( $wpdb->prefix . 'sar_deployments', array( 'id' => $deployment, 'search_id' => $group['search_id'], 'group_id' => $group['id'], 'task_id' => $task['id'], 'departed_at' => $now, 'expected_return_at' => $expected ?: null, 'returned_at' => null ) );
        $members = $wpdb->prefix . 'sar_group_members'; $registrations = $wpdb->prefix . 'sar_registrations';
        $people = $wpdb->get_results( $wpdb->prepare( "SELECT r.volunteer_id,r.id AS registration_id FROM {$members} m JOIN {$registrations} r ON r.id = m.registration_id WHERE m.group_id = %s", $group['id'] ), ARRAY_A );
        if ( ! $ok || ! $people ) { self::rollback(); return self::error(); }
        if ( ! $wpdb->insert( $wpdb->prefix . 'sar_deployment_details', array( 'deployment_id' => $deployment, 'departed_by' => get_current_user_id(), 'returned_by' => null, 'responsible_user_id' => $responsible ?: null, 'departure_recorded_at' => $now ) ) ) { self::rollback(); return self::error(); }
        foreach ( $people as $person ) {
            $suppressed = $wpdb->suppress_errors( true );
            $inserted = $wpdb->insert( $wpdb->prefix . 'sar_active_people', array( 'volunteer_id' => $person['volunteer_id'], 'group_id' => $group['id'], 'deployment_id' => $deployment ) );
            $wpdb->suppress_errors( $suppressed );
            if ( ! $inserted ) { self::rollback(); return self::conflict(); }
            if ( ! $wpdb->insert( $wpdb->prefix . 'sar_deployment_people', array( 'deployment_id' => $deployment, 'volunteer_id' => $person['volunteer_id'], 'registration_id' => $person['registration_id'] ) ) ) { self::rollback(); return self::error(); }
        }
        if ( ! self::event( $group['search_id'], 'groups.depart', $deployment, sar_control_text( 'Group ', 'Группа ', 'Група ' ) . $group['callsign'] . sar_control_text( ' departed on assignment', ' вышла на задачу', ' вийшла на завдання' ) ) || ! self::commit() ) { self::rollback(); return self::error(); }
        return new WP_REST_Response( array( 'id' => $deployment, 'group_id' => $group['id'], 'task_id' => $task['id'], 'departed_at' => $now, 'expected_return_at' => $expected ?: null ), 201 );
    }

    public static function return_group( $request ) {
        global $wpdb;
        $group = self::group( $request['id'] );
        if ( ! $group || ! self::can_operate_group( $group, 'groups.return' ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        if ( ! self::begin() ) { return self::error(); }
        $changed = $wpdb->update( $wpdb->prefix . 'sar_groups', array( 'status' => 'AT_HQ' ), array( 'id' => $group['id'], 'status' => 'ON_TASK' ) );
        if ( 1 !== $changed ) { self::rollback(); return self::conflict(); }
        $deployments = $wpdb->prefix . 'sar_deployments';
        $details = $wpdb->prefix . 'sar_deployment_details';
        $deployment = $wpdb->get_row( $wpdb->prepare( "SELECT d.id FROM {$deployments} d LEFT JOIN {$details} x ON x.deployment_id=d.id WHERE d.group_id = %s AND d.returned_at IS NULL AND x.cancelled_at IS NULL", $group['id'] ), ARRAY_A );
        $now = current_time( 'mysql', true );
        if ( ! $deployment || 1 !== $wpdb->update( $deployments, array( 'returned_at' => $now ), array( 'id' => $deployment['id'], 'returned_at' => null ) ) ) { self::rollback(); return self::conflict(); }
        // Older deployments have no departure author; zero means unknown, not a reconstructed author.
        $details_table = $wpdb->prefix . 'sar_deployment_details';
        $detail_exists = $wpdb->get_var( $wpdb->prepare( "SELECT deployment_id FROM {$details_table} WHERE deployment_id=%s", $deployment['id'] ) );
        $saved_detail = $detail_exists ? $wpdb->update( $details_table, array( 'returned_by' => get_current_user_id(), 'return_recorded_at' => $now ), array( 'deployment_id' => $deployment['id'] ) ) : $wpdb->insert( $details_table, array( 'deployment_id' => $deployment['id'], 'departed_by' => 0, 'returned_by' => get_current_user_id(), 'return_recorded_at' => $now ) );
        if ( false === $saved_detail ) { self::rollback(); return self::error(); }
        if ( false === $wpdb->delete( $wpdb->prefix . 'sar_active_people', array( 'deployment_id' => $deployment['id'] ) ) || ! self::event( $group['search_id'], 'groups.return', $deployment['id'], sar_control_text( 'Group ', 'Группа ', 'Група ' ) . $group['callsign'] . sar_control_text( ' returned', ' вернулась', ' повернулася' ) ) || ! self::commit() ) { self::rollback(); return self::error(); }
        return rest_ensure_response( array( 'id' => $deployment['id'], 'returned_at' => $now, 'group_status' => 'AT_HQ' ) );
    }

    public static function report( $request ) { return self::finish_task( $request, false ); }
    public static function complete( $request ) { return self::finish_task( $request, true ); }

    private static function can_report_task( $task ) {
        global $wpdb;
        $searches = $wpdb->prefix . 'sar_searches';
        $search = $wpdb->get_row( $wpdb->prepare( "SELECT id,region_id FROM {$searches} WHERE id = %s", $task['search_id'] ), ARRAY_A );
        if ( ! $search || ! SAR_Permissions::allows( get_current_user_id(), 'tasks.report', array( 'task' => $task['id'], 'search' => $search['id'], 'region' => $search['region_id'] ) ) ) { return false; }
        foreach ( SAR_Permissions::bindings( get_current_user_id() ) as $binding ) {
            if ( 'task' === $binding['scope_type'] && SAR_Permissions::matches( $binding, 'tasks.report', array( 'task' => $task['id'] ) ) ) { return true; }
        }
        $v = $wpdb->prefix . 'sar_volunteers'; $r = $wpdb->prefix . 'sar_registrations'; $m = $wpdb->prefix . 'sar_group_members';
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT v.id FROM {$v} v JOIN {$r} r ON r.volunteer_id = v.id JOIN {$m} m ON m.registration_id = r.id WHERE v.user_id = %d AND v.active = 1 AND m.group_id = %s", get_current_user_id(), $task['assigned_group_id'] ) );
    }

    public static function draft_access( $request ) {
        $task = self::task( $request['id'] );
        if ( ! $task || ! self::can_report_task( $task ) ) { return self::not_found(); }
        return rest_ensure_response( array( 'id' => $task['id'], 'title' => $task['title'], 'status' => $task['status'] ) );
    }

    private static function finish_task( $request, $complete ) {
        global $wpdb;
        $task = self::task( $request['id'] );
        if ( ! $task ) { return self::not_found(); }
        if ( $complete ) {
            if ( is_wp_error( SAR_Searches::accessible( $task['search_id'], 'tasks.manage' ) ) ) { return self::not_found(); }
        } else {
            if ( ! self::can_report_task( $task ) ) { return self::not_found(); }
        }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $result = sanitize_textarea_field( (string) $request->get_param( 'result' ) );
        if ( ! $result ) { return self::invalid(); }
        if ( $request->has_param( 'expected_status' ) && $request->get_param( 'expected_status' ) !== $task['status'] ) {
            return new WP_Error( 'sar_conflict', sar_control_text( 'Task state or result changed. Open current task.', 'Состояние или результат задачи изменились. Откройте актуальную задачу.', 'Стан або результат завдання змінилися. Відкрийте актуальне завдання.' ), array( 'status' => 409 ) );
        }
        $allowed = $complete ? array( 'IN_PROGRESS', 'RESULT_PENDING' ) : array( 'IN_PROGRESS' );
        $new_status = $complete ? 'COMPLETED' : 'RESULT_PENDING';
        if ( ! self::begin() ) { return self::error(); }
        if ( ! $complete ) {
            $reservation = SAR_Applications::reserve_submission( $request, 'tasks.report:' . $task['id'], array( $result ), $task['id'], current_time( 'mysql', true ) );
            if ( is_wp_error( $reservation ) ) { return $reservation; }
            if ( is_array( $reservation ) ) { return rest_ensure_response( array( 'id' => $task['id'], 'status' => 'RESULT_PENDING' ) ); }
        }
        if ( ! in_array( $task['status'], $allowed, true ) ) { self::rollback(); return self::conflict(); }
        $changed = $wpdb->update( $wpdb->prefix . 'sar_tasks', array( 'status' => $new_status, 'result' => $result ), array( 'id' => $task['id'], 'status' => $task['status'] ) );
        if ( 1 !== $changed ) { self::rollback(); return self::conflict(); }
        $action = $complete ? 'tasks.complete' : 'tasks.report';
        if ( ! self::event( $task['search_id'], $action, $task['id'], $complete ? sar_control_text( 'Task completed', 'Задача завершена', 'Завдання завершено' ) : sar_control_text( 'Task result submitted', 'Передан результат задачи', 'Передано результат завдання' ) ) || ! self::commit() ) { self::rollback(); return self::error(); }
        return rest_ensure_response( array( 'id' => $task['id'], 'status' => $new_status ) );
    }

    private static function begin() { return false !== SAR_Commands::begin(); }
    private static function commit() { return false !== SAR_Commands::commit(); }
    private static function rollback() { SAR_Commands::rollback(); }
    private static function event( $search_id, $action, $entity_id, $message ) {
        global $wpdb; $now = current_time( 'mysql', true ); $actor = get_current_user_id();
        return $wpdb->insert( $wpdb->prefix . 'sar_timeline', array( 'id' => wp_generate_uuid4(), 'search_id' => $search_id, 'actor_id' => $actor, 'event_type' => $action, 'message' => $message, 'created_at' => $now ) ) && $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => $actor, 'action' => $action, 'entity_id' => $entity_id, 'created_at' => $now ) );
    }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Task or group not found.', 'Задача или группа не найдена.', 'Завдання або групу не знайдено.' ), array( 'status' => 404 ) ); }
    private static function invalid() { return new WP_Error( 'sar_invalid_input', sar_control_text( 'Check your entries.', 'Проверьте введённые данные.', 'Перевірте введені дані.' ), array( 'status' => 400 ) ); }
    private static function conflict() { return new WP_Error( 'sar_conflict', sar_control_text( 'State changed or participant already deployed.', 'Состояние изменилось или участник уже находится на задаче.', 'Стан змінився або учасник уже на завданні.' ), array( 'status' => 409 ) ); }
    private static function error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save data.', 'Не удалось сохранить данные.', 'Не вдалося зберегти дані.' ), array( 'status' => 500 ) ); }
}
