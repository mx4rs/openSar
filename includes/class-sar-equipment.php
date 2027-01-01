<?php
/** Individual equipment inventory and issue/return transactions. */
defined( 'ABSPATH' ) || exit;

final class SAR_Equipment {
    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$wpdb->prefix}sar_equipment (
            id varchar(36) NOT NULL,
            inventory_code varchar(100) NOT NULL,
            name varchar(200) NOT NULL,
            category varchar(100) NOT NULL,
            status varchar(30) NOT NULL,
            current_issue_id varchar(36) DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY inventory_code (inventory_code),
            KEY status (status)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$wpdb->prefix}sar_equipment_issues (
            id varchar(36) NOT NULL,
            equipment_id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            group_id varchar(36) DEFAULT NULL,
            issued_by bigint(20) unsigned NOT NULL,
            issued_at datetime NOT NULL,
            returned_by bigint(20) unsigned DEFAULT NULL,
            returned_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY search_id (search_id),
            KEY equipment_id (equipment_id)
        ) {$collate};" );
    }

    public static function register_routes() {
        $access = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/equipment', array(
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'listing' ) ),
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'create' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/equipment/issues', array(
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'issues' ) ),
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'issue' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/equipment/issues/(?P<id>[a-fA-F0-9-]+)/return', array(
            'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'return_item' ),
        ) );
    }

    /** The inventory is shared; a scoped equipment manager can access the catalogue. */
    private static function can_catalogue() {
        $user = get_current_user_id();
        if ( ! $user || ! current_user_can( 'sar_access' ) ) { return false; }
        foreach ( SAR_Permissions::bindings( $user ) as $binding ) {
            $scope = $binding['scope_type'];
            $ids = 'global' === $scope ? array() : array( $scope => $binding['scope_id'] );
            if ( SAR_Permissions::matches( $binding, 'equipment.manage', $ids ) ) { return true; }
        }
        return false;
    }

    public static function listing( $request ) {
        global $wpdb;
        if ( ! self::can_catalogue() ) { return self::forbidden(); }
        $status = $request->get_param( 'status' );
        if ( null !== $status && ! in_array( $status, array( 'AVAILABLE', 'ISSUED' ), true ) ) { return self::invalid(); }
        $table = $wpdb->prefix . 'sar_equipment';
        $sql = "SELECT id, inventory_code, name, category, status FROM {$table}";
        if ( null !== $status ) { $sql = $wpdb->prepare( $sql . ' WHERE status = %s', $status ); }
        $rows = $wpdb->get_results( $sql . ' ORDER BY inventory_code LIMIT 500', ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    public static function create( $request ) {
        global $wpdb;
        if ( ! self::can_catalogue() ) { return self::forbidden(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $code = $request->get_param( 'inventory_code' ); $name = $request->get_param( 'name' ); $category = $request->get_param( 'category' ) ?? 'other';
        if ( ! is_string( $code ) || ! is_string( $name ) || ! is_string( $category ) ) { return self::invalid(); }
        $code = trim( sanitize_text_field( $code ) ); $name = trim( sanitize_text_field( $name ) ); $category = trim( sanitize_text_field( $category ) );
        if ( ! $code || ! $name || ! $category || mb_strlen( $code ) > 100 || mb_strlen( $name ) > 200 || mb_strlen( $category ) > 100 ) { return self::invalid(); }
        if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sar_equipment WHERE inventory_code = %s", $code ) ) ) { return self::conflict(); }
        $id = wp_generate_uuid4(); $now = current_time( 'mysql', true );
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $previous_suppression = $wpdb->suppress_errors( true );
        $created = $wpdb->insert( $wpdb->prefix . 'sar_equipment', array( 'id' => $id, 'inventory_code' => $code, 'name' => $name, 'category' => $category, 'status' => 'AVAILABLE', 'current_issue_id' => null, 'created_at' => $now ) );
        $wpdb->suppress_errors( $previous_suppression );
        if ( ! $created ) {
            $duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sar_equipment WHERE inventory_code = %s", $code ) );
            SAR_Commands::rollback(); return $duplicate ? self::conflict() : self::db_error();
        }
        $audit = self::audit( 'equipment.create', $id, $now );
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id, 'inventory_code' => $code, 'name' => $name, 'category' => $category, 'status' => 'AVAILABLE' ), 201 );
    }

    public static function issues( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'equipment.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.id, i.equipment_id, e.inventory_code, e.name, i.group_id, i.issued_by, i.issued_at, i.returned_at, i.returned_by FROM {$wpdb->prefix}sar_equipment_issues i JOIN {$wpdb->prefix}sar_equipment e ON e.id = i.equipment_id WHERE i.search_id = %s ORDER BY i.issued_at DESC, i.id DESC LIMIT 500", $search['id'] ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    public static function issue( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'equipment.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $equipment = $request->get_param( 'equipment_id' ); $group = $request->get_param( 'group_id' );
        if ( ! is_string( $equipment ) || ! wp_is_uuid( $equipment ) || ( null !== $group && ( ! is_string( $group ) || ! wp_is_uuid( $group ) ) ) ) { return self::invalid(); }
        if ( $group && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sar_groups WHERE id = %s AND search_id = %s", $group, $search['id'] ) ) ) { return self::invalid(); }
        $id = wp_generate_uuid4(); $now = current_time( 'mysql', true ); $actor = get_current_user_id();
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sar_equipment SET status = %s, current_issue_id = %s WHERE id = %s AND status = %s AND current_issue_id IS NULL", 'ISSUED', $id, $equipment, 'AVAILABLE' ) );
        if ( false === $updated ) { SAR_Commands::rollback(); return self::db_error(); }
        if ( 1 !== $updated ) { SAR_Commands::rollback(); return self::conflict(); }
        $ok = $wpdb->insert( $wpdb->prefix . 'sar_equipment_issues', array( 'id' => $id, 'equipment_id' => $equipment, 'search_id' => $search['id'], 'group_id' => $group, 'issued_by' => $actor, 'issued_at' => $now, 'returned_at' => null, 'returned_by' => null ) )
            && self::event( $search['id'], 'equipment.issued', $id, $now );
        if ( ! $ok || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id, 'equipment_id' => $equipment, 'status' => 'ISSUED' ), 201 );
    }

    public static function return_item( $request ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $request['id'] ) ) { return self::not_found(); }
        $issue = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sar_equipment_issues WHERE id = %s", $request['id'] ), ARRAY_A );
        if ( ! $issue || is_wp_error( SAR_Searches::accessible( $issue['search_id'], 'equipment.manage' ) ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $now = current_time( 'mysql', true );
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sar_equipment_issues SET returned_at = %s, returned_by = %d WHERE id = %s AND returned_at IS NULL", $now, get_current_user_id(), $issue['id'] ) );
        if ( false === $updated ) { SAR_Commands::rollback(); return self::db_error(); }
        if ( 1 !== $updated ) { SAR_Commands::rollback(); return self::conflict(); }
        $item = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sar_equipment SET status = %s, current_issue_id = NULL WHERE id = %s AND status = %s AND current_issue_id = %s", 'AVAILABLE', $issue['equipment_id'], 'ISSUED', $issue['id'] ) );
        if ( 1 !== $item || ! self::event( $issue['search_id'], 'equipment.returned', $issue['id'], $now ) || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return rest_ensure_response( array( 'id' => $issue['id'], 'returned_at' => $now, 'equipment_status' => 'AVAILABLE' ) );
    }

    private static function audit( $action, $entity, $now ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => $action, 'entity_id' => $entity, 'created_at' => $now ) );
    }
    private static function event( $search, $action, $entity, $now ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_timeline', array( 'id' => wp_generate_uuid4(), 'search_id' => $search, 'actor_id' => get_current_user_id(), 'event_type' => $action, 'message' => sar_control_text( 'Equipment transaction', 'Операция с оборудованием', 'Операція з обладнанням' ), 'created_at' => $now ) ) && self::audit( $action, $entity, $now );
    }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Loan not found.', 'Выдача не найдена.', 'Запис про видачу не знайдено.' ), array( 'status' => 404 ) ); }
    private static function invalid() { return new WP_Error( 'sar_invalid', sar_control_text( 'Check equipment data.', 'Проверьте данные оборудования.', 'Перевірте дані обладнання.' ), array( 'status' => 400 ) ); }
    private static function forbidden() { return new WP_Error( 'sar_forbidden', sar_control_text( 'Equipment access denied.', 'Нет доступа к оборудованию.', 'Немає доступу до обладнання.' ), array( 'status' => 403 ) ); }
    private static function conflict() { return new WP_Error( 'sar_conflict', sar_control_text( 'Equipment unavailable or operation already completed.', 'Оборудование недоступно или операция уже выполнена.', 'Обладнання недоступне або операцію вже виконано.' ), array( 'status' => 409 ) ); }
    private static function db_error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save operation.', 'Не удалось сохранить операцию.', 'Не вдалося зберегти операцію.' ), array( 'status' => 500 ) ); }
}
