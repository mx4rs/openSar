<?php
/** Regions and role assignments. */
defined( 'ABSPATH' ) || exit;

final class SAR_Administration {
    public static function install() {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_regions';
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            id varchar(36) NOT NULL,
            code varchar(50) NOT NULL,
            name varchar(200) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code (code)
        ) {$collate};" );
    }

    public static function register_routes() {
        register_rest_route( 'sar-control/v1', '/access-scopes', array(
            'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'manage_roles' ), 'callback' => array( __CLASS__, 'scope_search' ),
        ) );
        register_rest_route( 'sar-control/v1', '/regions', array(
            array( 'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'access' ), 'callback' => array( __CLASS__, 'regions' ) ),
            array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'manage_regions' ), 'callback' => array( __CLASS__, 'create_region' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/role-bindings', array(
            array( 'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'manage_roles' ), 'callback' => array( __CLASS__, 'bindings' ) ),
            array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'manage_roles' ), 'callback' => array( __CLASS__, 'grant' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/role-bindings/(?P<id>\d+)', array(
            'methods' => 'DELETE', 'permission_callback' => array( __CLASS__, 'manage_roles' ), 'callback' => array( __CLASS__, 'revoke' ),
        ) );
        register_rest_route( 'sar-control/v1', '/roles', array(
            'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'manage_roles' ), 'callback' => array( __CLASS__, 'roles' ),
        ) );
        register_rest_route( 'sar-control/v1', '/users', array(
            'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'manage_users' ), 'callback' => array( __CLASS__, 'users' ),
        ) );
    }

    public static function access() { return current_user_can( 'sar_access' ); }
    public static function manage_regions() { return SAR_Permissions::allows( get_current_user_id(), 'regions.manage' ); }
    public static function manage_roles() { return SAR_Permissions::allows( get_current_user_id(), 'roles.manage' ); }
    public static function manage_users() { return SAR_Permissions::allows( get_current_user_id(), 'users.manage' ); }

    public static function roles() {
        return rest_ensure_response( SAR_Permissions::templates() );
    }

    /** Names and numbers only; the caller must have global role administration. */
    public static function scope_search( $request ) {
        global $wpdb;
        $type = $request->get_param( 'type' );
        $query = $request->get_param( 'q' );
        if ( ! in_array( $type, array( 'region', 'search', 'task' ), true ) || ! is_string( $query ) || ( mb_strlen( trim( $query ) ) < 2 && ! ctype_digit( trim( $query ) ) ) || mb_strlen( $query ) > 100 ) {
            return new WP_Error( 'sar_invalid_query', sar_control_text( 'Select scope and enter a name of at least 2 characters or a number.', 'Выберите область и введите название от 2 символов или номер.', 'Виберіть область і введіть назву від 2 символів або номер.' ), array( 'status' => 400 ) );
        }
        $like = '%' . $wpdb->esc_like( trim( $query ) ) . '%';
        if ( 'region' === $type ) {
            $table = $wpdb->prefix . 'sar_regions';
            $sql = "SELECT id, name AS label, code AS number FROM {$table} WHERE name LIKE %s OR code LIKE %s ORDER BY name, id LIMIT 50";
        } elseif ( 'search' === $type ) {
            $table = $wpdb->prefix . 'sar_searches';
            $sql = "SELECT id, number AS label, number FROM {$table} WHERE number LIKE %s OR number LIKE %s ORDER BY serial DESC LIMIT 50";
        } else {
            $table = $wpdb->prefix . 'sar_tasks';
            $sql = "SELECT id, title AS label, serial AS number FROM {$table} WHERE title LIKE %s OR CAST(serial AS CHAR) LIKE %s ORDER BY serial DESC LIMIT 50";
        }
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $like, $like ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    public static function users( $request ) {
        $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
        $args = array( 'number' => 50, 'offset' => ( $page - 1 ) * 50, 'orderby' => 'ID', 'order' => 'ASC' );
        $query = $request->get_param( 'q' );
        if ( null !== $query ) {
            if ( ! is_string( $query ) || mb_strlen( trim( $query ) ) < 2 || mb_strlen( $query ) > 100 ) { return new WP_Error( 'sar_invalid_query', sar_control_text( 'Enter from 2 to 100 characters.', 'Введите от 2 до 100 символов.', 'Введіть від 2 до 100 символів.' ), array( 'status' => 400 ) ); }
            $args['search'] = '*' . esc_attr( trim( $query ) ) . '*';
            $args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
        }
        $users = get_users( $args );
        return rest_ensure_response( array_map( static function ( $user ) {
            return array( 'id' => $user->ID, 'display_name' => $user->display_name, 'email' => $user->user_email );
        }, $users ) );
    }

    public static function regions() {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_regions';
        $bindings = SAR_Permissions::bindings( get_current_user_id() );
        $global = false;
        $ids = array();
        foreach ( $bindings as $binding ) {
            if ( 'global' === $binding['scope_type'] ) { $global = true; }
            if ( 'region' === $binding['scope_type'] && $binding['scope_id'] ) { $ids[] = $binding['scope_id']; }
        }
        if ( ! $global && ! $ids ) { return rest_ensure_response( array() ); }
        if ( $global ) {
            $rows = $wpdb->get_results( "SELECT id, code, name FROM {$table} ORDER BY name", ARRAY_A );
        } else {
            $sql = "SELECT id, code, name FROM {$table} WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') ORDER BY name';
            $rows = $wpdb->get_results( $wpdb->prepare( $sql, $ids ), ARRAY_A );
        }
        return null === $rows ? new WP_Error( 'sar_database_error', sar_control_text( 'Could not load regions.', 'Не удалось получить регионы.', 'Не вдалося завантажити регіони.' ), array( 'status' => 500 ) ) : rest_ensure_response( $rows );
    }

    public static function create_region( $request ) {
        global $wpdb;
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $code = sanitize_key( (string) $request->get_param( 'code' ) );
        $name = sanitize_text_field( (string) $request->get_param( 'name' ) );
        if ( ! $code || ! $name || strlen( $code ) > 50 || mb_strlen( $name ) > 200 ) {
            return new WP_Error( 'sar_invalid_region', sar_control_text( 'Enter region code and name.', 'Укажите код и название региона.', 'Вкажіть код і назву регіону.' ), array( 'status' => 400 ) );
        }
        $id = wp_generate_uuid4();
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $created = $wpdb->insert( $wpdb->prefix . 'sar_regions', array( 'id' => $id, 'code' => $code, 'name' => $name ) );
        $audit = $created && self::audit( 'regions.create', $id );
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id, 'code' => $code, 'name' => $name ), 201 );
    }

    public static function bindings( $request ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_role_bindings';
        if ( null !== $request->get_param( 'page' ) ) {
            $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
            $query = trim( (string) $request->get_param( 'q' ) );
            if ( mb_strlen( $query ) > 100 ) { return new WP_Error( 'sar_invalid_query', sar_control_text( 'Search must not exceed 100 characters.', 'Поиск не должен превышать 100 символов.', 'Пошуковий запит не повинен перевищувати 100 символів.' ), array( 'status' => 400 ) ); }
            $where = '1=1';
            $params = array();
            if ( '' !== $query ) {
                $like = '%' . $wpdb->esc_like( $query ) . '%';
                $where = '(u.display_name LIKE %s OR u.user_login LIKE %s OR b.role_code LIKE %s)';
                $params = array( $like, $like, $like );
            }
            $from = "FROM {$table} b LEFT JOIN {$wpdb->users} u ON u.ID = b.user_id WHERE {$where}";
            $count_sql = "SELECT COUNT(*) {$from}";
            $count = $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );
            if ( null === $count ) { return self::db_error(); }
            $sql = "SELECT b.id, b.user_id, b.role_code, b.scope_type, b.scope_id {$from} ORDER BY b.id LIMIT %d OFFSET %d";
            $rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( 20, ( $page - 1 ) * 20 ) ) ), ARRAY_A );
            return null === $rows ? self::db_error() : rest_ensure_response( array( 'items' => $rows, 'total' => (int) $count, 'page' => $page, 'per_page' => 20 ) );
        }
        // Preserve the existing response shape for clients that have not opted into pagination.
        $rows = $wpdb->get_results( "SELECT id, user_id, role_code, scope_type, scope_id FROM {$table} ORDER BY id LIMIT 500", ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    private static function may_manage_role( $role ) {
        $templates = SAR_Permissions::templates();
        if ( ! isset( $templates[ $role ] ) ) { return false; }
        $actor = get_current_user_id();
        foreach ( $templates[ $role ] as $permission ) {
            if ( ! SAR_Permissions::allows( $actor, $permission ) ) { return false; }
        }
        return true;
    }

    public static function grant( $request ) {
        global $wpdb;
        $user_id = (int) $request->get_param( 'user_id' );
        $role = sanitize_key( (string) $request->get_param( 'role_code' ) );
        $scope = sanitize_key( (string) $request->get_param( 'scope_type' ) );
        $scope_id = sanitize_text_field( (string) $request->get_param( 'scope_id' ) );
        $user = get_user_by( 'id', $user_id );
        if ( ! $user || ! in_array( $scope, array( 'global', 'region', 'search', 'task' ), true ) || ( 'global' === $scope ? '' !== $scope_id : ! wp_is_uuid( $scope_id ) ) ) {
            return new WP_Error( 'sar_invalid_binding', sar_control_text( 'Invalid user or scope.', 'Некорректный пользователь или область действия.', 'Некоректний користувач або область дії.' ), array( 'status' => 400 ) );
        }
        if ( ! self::may_manage_role( $role ) || ( 'system-administrator' === $role && 'global' !== $scope ) ) {
            return new WP_Error( 'sar_forbidden', sar_control_text( 'Cannot assign this role.', 'Нельзя назначить эту роль.', 'Не можна призначити цю роль.' ), array( 'status' => 403 ) );
        }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $scope_tables = array( 'region' => 'sar_regions', 'search' => 'sar_searches', 'task' => 'sar_tasks' );
        if ( isset( $scope_tables[ $scope ] ) ) {
            // The table suffix comes exclusively from the fixed map, never from the request.
            $table = $wpdb->prefix . $scope_tables[ $scope ];
            if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %s", $scope_id ) ) ) {
                return new WP_Error( 'sar_invalid_scope', sar_control_text( 'Scope not found.', 'Область доступа не найдена.', 'Область доступу не знайдено.' ), array( 'status' => 400 ) );
            }
        }
        if ( ! SAR_Access::begin() ) { return self::db_error(); }
        if ( ! self::manage_roles() || ! self::may_manage_role( $role ) ) { SAR_Commands::rollback(); return new WP_Error( 'sar_forbidden', sar_control_text( 'Permissions changed. Refresh page.', 'Полномочия изменились. Обновите страницу.', 'Повноваження змінилися. Оновіть сторінку.' ), array( 'status' => 403 ) ); }
        $ok = $wpdb->insert( $wpdb->prefix . 'sar_role_bindings', array( 'user_id' => $user_id, 'role_code' => $role, 'scope_type' => $scope, 'scope_id' => $scope_id ) );
        $id = (int) $wpdb->insert_id;
        $audit = $ok && self::audit( 'roles.grant', (string) $id );
        if ( $audit && empty( $user->caps['sar_access'] ) ) {
            $user->add_cap( 'sar_access' );
            $audit = ! $wpdb->last_error;
            SAR_Commands::after_transaction( static function () use ( $user_id ) { clean_user_cache( $user_id ); } );
        }
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id ), 201 );
    }

    public static function revoke( $request ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_role_bindings';
        $role = SAR_Commands::authorization_hint( $request );
        if ( $role && self::may_manage_role( $role ) && ( $replay = SAR_Commands::replay( $request ) ) ) { return $replay; }
        $binding = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, role_code, scope_type FROM {$table} WHERE id = %d", (int) $request['id'] ), ARRAY_A );
        if ( ! $binding ) { return new WP_Error( 'sar_not_found', sar_control_text( 'Assignment not found.', 'Назначение не найдено.', 'Призначення не знайдено.' ), array( 'status' => 404 ) ); }
        if ( ! self::may_manage_role( $binding['role_code'] ) || ( (int) $binding['user_id'] === get_current_user_id() && 'system-administrator' === $binding['role_code'] && 'global' === $binding['scope_type'] ) ) {
            return new WP_Error( 'sar_forbidden', sar_control_text( 'Cannot revoke assignment.', 'Нельзя отозвать это назначение.', 'Не можна відкликати це призначення.' ), array( 'status' => 403 ) );
        }
        if ( ! SAR_Access::begin() ) { return self::db_error(); }
        $binding = $wpdb->get_row( $wpdb->prepare( "SELECT id,user_id,role_code,scope_type FROM {$table} WHERE id = %d", (int) $request['id'] ), ARRAY_A );
        if ( ! $binding || ! self::may_manage_role( $binding['role_code'] ) ) { SAR_Commands::rollback(); return new WP_Error( 'sar_forbidden', sar_control_text( 'Assignment changed or unavailable.', 'Назначение изменено или недоступно.', 'Призначення змінено або недоступне.' ), array( 'status' => 409 ) ); }
        if ( 'system-administrator' === $binding['role_code'] && 'global' === $binding['scope_type'] && SAR_Access::is_last_admin( $binding['user_id'] ) ) {
            SAR_Commands::rollback();
            return new WP_Error( 'sar_last_admin', sar_control_text( 'Cannot revoke the last active administrator role for SAR.', 'Нельзя отозвать роль последнего действующего администратора SAR.', 'Не можна відкликати роль останнього активного адміністратора SAR.' ), array( 'status' => 409 ) );
        }
        SAR_Commands::set_authorization_hint( $binding['role_code'] );
        $deleted = $wpdb->delete( $table, array( 'id' => (int) $binding['id'] ) );
        $audit = $deleted && self::audit( 'roles.revoke', (string) $binding['id'] );
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( null, 204 );
    }

    private static function audit( $action, $entity_id ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => $action, 'entity_id' => $entity_id, 'created_at' => current_time( 'mysql', true ) ) );
    }

    private static function db_error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save data.', 'Не удалось сохранить данные.', 'Не вдалося зберегти дані.' ), array( 'status' => 500 ) ); }
}
