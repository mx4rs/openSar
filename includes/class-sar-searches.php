<?php
/** Search cases and conversion from intake. */
defined( 'ABSPATH' ) || exit;

final class SAR_Searches {
    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        $searches = $wpdb->prefix . 'sar_searches';
        $timeline = $wpdb->prefix . 'sar_timeline';
        dbDelta( "CREATE TABLE {$searches} (
            serial bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            id varchar(36) NOT NULL,
            application_id varchar(36) NOT NULL,
            number varchar(40) NOT NULL,
            region_id varchar(36) NOT NULL DEFAULT '',
            status varchar(50) NOT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (serial),
            UNIQUE KEY id (id),
            UNIQUE KEY application_id (application_id),
            UNIQUE KEY number (number),
            KEY region_status (region_id,status)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$timeline} (
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            event_type varchar(100) NOT NULL,
            message text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY search_id (search_id)
        ) {$collate};" );
    }

    public static function register_routes() {
        register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/convert-to-search', array(
            'methods' => 'POST', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'convert' ),
        ) );
        register_rest_route( 'sar-control/v1', '/searches', array(
            'methods' => 'GET', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'listing' ),
        ) );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)', array(
            'methods' => 'GET', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'get' ),
        ) );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/timeline', array(
            'methods' => 'GET', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'timeline' ),
        ) );
    }

    public static function convert( $request ) {
        global $wpdb;
        $application_id = (string) $request['id'];
        if ( ! wp_is_uuid( $application_id ) ) { return self::not_found(); }
        $applications = $wpdb->prefix . 'sar_applications';
        $searches = $wpdb->prefix . 'sar_searches';
        $application = $wpdb->get_row( $wpdb->prepare( "SELECT id, region_id, status FROM {$applications} WHERE id = %s", $application_id ), ARRAY_A );
        if ( ! $application || ! SAR_Permissions::allows( get_current_user_id(), 'applications.convert', array( 'region' => $application['region_id'] ) ) ) { return self::not_found(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, application_id, number, region_id, status, created_at FROM {$searches} WHERE application_id = %s", $application_id ), ARRAY_A );
        if ( $existing ) { return rest_ensure_response( $existing ); }
        if ( 'CONVERTED_TO_SEARCH' === $application['status'] ) { return self::conflict(); }
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $updated = $wpdb->update( $applications, array( 'status' => 'CONVERTED_TO_SEARCH' ), array( 'id' => $application_id, 'status' => $application['status'] ) );
        if ( 1 !== $updated ) { SAR_Commands::rollback(); return self::conflict(); }
        $id = wp_generate_uuid4();
        $actor = get_current_user_id();
        $now = current_time( 'mysql', true );
        $created = $wpdb->insert( $searches, array(
            'id' => $id, 'application_id' => $application_id, 'number' => $id,
            'region_id' => $application['region_id'], 'status' => 'INFORMATION_GATHERING',
            'created_by' => $actor, 'created_at' => $now,
        ) );
        $serial = (int) $wpdb->insert_id;
        $number = gmdate( 'Y' ) . '-' . str_pad( (string) $serial, 4, '0', STR_PAD_LEFT );
        $numbered = $created && $wpdb->update( $searches, array( 'number' => $number ), array( 'id' => $id ) );
        $history = $numbered && $wpdb->insert( $wpdb->prefix . 'sar_application_history', array(
            'id' => wp_generate_uuid4(), 'application_id' => $application_id, 'status' => 'CONVERTED_TO_SEARCH',
            'previous_status' => $application['status'], 'comment' => sar_control_text( 'Search created ', 'Создан поиск ', 'Пошук створено ' ) . $number, 'actor_id' => $actor, 'created_at' => $now,
        ) );
        $timeline = $history && $wpdb->insert( $wpdb->prefix . 'sar_timeline', array(
            'id' => wp_generate_uuid4(), 'search_id' => $id, 'actor_id' => $actor,
            'event_type' => 'search.created', 'message' => sar_control_text( 'Search created ', 'Создан поиск ', 'Пошук створено ' ) . $number, 'created_at' => $now,
        ) );
        $audit = $timeline && $wpdb->insert( $wpdb->prefix . 'sar_audit', array(
            'id' => wp_generate_uuid4(), 'actor_id' => $actor, 'action' => 'applications.convert', 'entity_id' => $id, 'created_at' => $now,
        ) );
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id, 'application_id' => $application_id, 'number' => $number, 'region_id' => $application['region_id'], 'status' => 'INFORMATION_GATHERING', 'created_at' => $now ), 201 );
    }

    public static function accessible( $id, $permission = 'searches.read' ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return self::not_found(); }
        $table = $wpdb->prefix . 'sar_searches';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, application_id, number, region_id, status, created_at FROM {$table} WHERE id = %s", $id ), ARRAY_A );
        if ( ! $row || ! SAR_Permissions::allows( get_current_user_id(), $permission, array( 'region' => $row['region_id'], 'search' => $row['id'] ) ) ) { return self::not_found(); }
        return $row;
    }

    public static function get( $request ) {
        $row = self::accessible( $request['id'] );
        if ( is_wp_error( $row ) ) { return $row; }
        $scope = array( 'region' => $row['region_id'], 'search' => $row['id'] );
        $row['permissions'] = array(
            'files_manage' => SAR_Permissions::allows( get_current_user_id(), 'files.manage', $scope ),
            'information_manage' => SAR_Permissions::allows( get_current_user_id(), 'information.manage', $scope ),
            'tasks_manage' => SAR_Permissions::allows( get_current_user_id(), 'tasks.manage', $scope ),
        );
        return rest_ensure_response( $row );
    }

    public static function listing( $request ) {
        global $wpdb;
        $regions = array(); $search_ids = array(); $global = false;
        foreach ( SAR_Permissions::bindings( get_current_user_id() ) as $binding ) {
            $scope = $binding['scope_type'];
            if ( 'global' === $scope && SAR_Permissions::matches( $binding, 'searches.read' ) ) { $global = true; }
            if ( 'region' === $scope && SAR_Permissions::matches( $binding, 'searches.read', array( 'region' => $binding['scope_id'] ) ) ) { $regions[] = $binding['scope_id']; }
            if ( 'search' === $scope && SAR_Permissions::matches( $binding, 'searches.read', array( 'search' => $binding['scope_id'] ) ) ) { $search_ids[] = $binding['scope_id']; }
        }
        if ( ! $global && ! $regions && ! $search_ids ) { return new WP_Error( 'sar_forbidden', sar_control_text( 'Search access denied.', 'Нет доступа к поискам.', 'Немає доступу до пошуків.' ), array( 'status' => 403 ) ); }
        $table = $wpdb->prefix . 'sar_searches';
        $sql = "SELECT id, application_id, number, region_id, status, created_at FROM {$table}";
        $conditions = array(); $args = array();
        if ( ! $global ) {
            if ( $regions ) { $conditions[] = 'region_id IN (' . implode( ',', array_fill( 0, count( $regions ), '%s' ) ) . ')'; $args = array_merge( $args, $regions ); }
            if ( $search_ids ) { $conditions[] = 'id IN (' . implode( ',', array_fill( 0, count( $search_ids ), '%s' ) ) . ')'; $args = array_merge( $args, $search_ids ); }
            $sql .= ' WHERE ' . implode( ' OR ', $conditions );
        }
        $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
        $sql .= ' ORDER BY serial DESC LIMIT 50 OFFSET %d'; $args[] = ( $page - 1 ) * 50;
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    public static function timeline( $request ) {
        global $wpdb;
        $search = self::accessible( $request['id'] );
        if ( is_wp_error( $search ) ) { return $search; }
        $table = $wpdb->prefix . 'sar_timeline';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, actor_id, event_type, message, created_at FROM {$table} WHERE search_id = %s ORDER BY created_at DESC, id DESC LIMIT 200", $search['id'] ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Search or report not found.', 'Поиск или заявка не найдены.', 'Пошук або заявку не знайдено.' ), array( 'status' => 404 ) ); }
    private static function conflict() { return new WP_Error( 'sar_conflict', sar_control_text( 'Report updated. Refresh page.', 'Заявка изменена. Обновите страницу.', 'Заявку змінено. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
    private static function db_error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save data.', 'Не удалось сохранить данные.', 'Не вдалося зберегти дані.' ), array( 'status' => 500 ) ); }
}
