<?php
/** Staff cards, including accounts with no SAR assignments. */
defined( 'ABSPATH' ) || exit;

final class SAR_Staff {
    public static function action_labels( $role, $scope ) {
        $permissions = SAR_Permissions::templates()[ $role ] ?? array();
        if ( in_array( '*', $permissions, true ) ) { return array( sar_control_text( 'All actions in SAR and staff access management', 'Все действия SAR и управление доступом сотрудников', 'Усі дії SAR й керування доступом співробітників' ) ); }
        $labels = array(
            'applications.read' => sar_control_text( 'View reports', 'Просмотр заявок', 'Перегляд заявок' ), 'applications.create' => sar_control_text( 'Take reports', 'Приём заявок', 'Приймання заявок' ), 'applications.manage' => sar_control_text( 'Handle reports and calls', 'Обработка заявок и звонков', 'Опрацювання заявок і дзвінків' ), 'applications.convert' => sar_control_text( 'Convert report to search', 'Создание поиска из заявки', 'Створення пошуку із заявки' ), 'applications.contact.read' => sar_control_text( 'View caller contact', 'Просмотр контакта заявителя', 'Перегляд контактів заявника' ),
            'searches.read' => sar_control_text( 'View searches and shared files', 'Просмотр поисков и открытых материалов', 'Перегляд пошуків і відкритих матеріалів' ), 'searches.sensitive.read' => sar_control_text( 'View restricted information and files', 'Просмотр закрытых сведений и материалов', 'Перегляд закритих відомостей і матеріалів' ),
            'volunteers.manage' => sar_control_text( 'Manage search participants', 'Управление участниками поиска', 'Керування учасниками пошуку' ), 'groups.manage' => sar_control_text( 'Form groups', 'Формирование групп', 'Формування груп' ), 'groups.depart' => sar_control_text( 'Record group departure', 'Отметка выхода группы', 'Фіксація виходу групи' ), 'groups.return' => sar_control_text( 'Record group return', 'Отметка возвращения группы', 'Фіксація повернення групи' ),
            'tasks.manage' => sar_control_text( 'Create and manage tasks', 'Постановка и обработка задач', 'Створення й опрацювання завдань' ), 'tasks.report' => sar_control_text( 'Report own task result', 'Передача результата своей задачи', 'Передавання результату свого завдання' ), 'information.manage' => sar_control_text( 'Manage information and bulletin versions', 'Работа со сведениями и версиями ориентировки', 'Робота з відомостями й версіями орієнтування' ), 'files.manage' => sar_control_text( 'Upload search files', 'Загрузка материалов поиска', 'Завантаження матеріалів пошуку' ), 'notifications.read' => sar_control_text( 'Internal report alerts', 'Внутренние уведомления о заявках', 'Внутрішні сповіщення про заявки' ),
            'roles.manage' => sar_control_text( 'Assign and revoke roles', 'Назначение и отзыв ролей', 'Призначення та відкликання ролей' ), 'users.manage' => sar_control_text( 'View staff details', 'Просмотр карточек сотрудников', 'Перегляд карток співробітників' ), 'regions.manage' => sar_control_text( 'Manage regions', 'Управление регионами', 'Керування регіонами' ), 'audit.read' => sar_control_text( 'View audit log', 'Просмотр журнала', 'Перегляд журналу' ), 'equipment.manage' => sar_control_text( 'Issue and return equipment', 'Выдача и возврат оборудования', 'Видача та повернення обладнання' ),
        );
        $global_only = array( 'roles.manage', 'users.manage', 'regions.manage', 'audit.read' );
        $region_only = array( 'applications.read', 'applications.create', 'applications.manage', 'applications.convert', 'applications.contact.read', 'notifications.read' );
        $actions = array();
        foreach ( $permissions as $permission ) {
            if ( ! isset( $labels[ $permission ] ) || ( 'global' !== $scope && in_array( $permission, $global_only, true ) ) || ( ! in_array( $scope, array( 'global', 'region' ), true ) && in_array( $permission, $region_only, true ) ) || ( 'task' === $scope && 'tasks.report' !== $permission ) ) { continue; }
            $actions[] = 'group-leader' === $role && in_array( $permission, array( 'groups.depart', 'groups.return' ), true ) ? $labels[ $permission ] . sar_control_text( ' (own group)', ' (своей группы)', ' (своєї групи)' ) : $labels[ $permission ];
        }
        return $actions;
    }
    public static function register_routes() {
        register_rest_route( 'sar-control/v1', '/staff', array( 'methods' => 'GET', 'permission_callback' => array( 'SAR_Administration', 'manage_users' ), 'callback' => array( __CLASS__, 'listing' ) ) );
        register_rest_route( 'sar-control/v1', '/staff/(?P<id>\d+)', array( 'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'can_read' ), 'callback' => array( __CLASS__, 'card' ) ) );
    }

    public static function can_read( $request ) {
        return current_user_can( 'sar_access' ) && ( get_current_user_id() === (int) $request['id'] || SAR_Administration::manage_users() );
    }

    public static function scope_label( $type, $id ) {
        global $wpdb;
        if ( 'global' === $type ) { return sar_control_text( 'Entire team', 'Весь отряд', 'Весь загін' ); }
        $map = array( 'region' => array( 'sar_regions', 'name' ), 'search' => array( 'sar_searches', 'number' ), 'task' => array( 'sar_tasks', 'title' ) );
        if ( ! isset( $map[ $type ] ) ) { return sar_control_text( 'Unknown scope', 'Неизвестная область', 'Невідома область' ); }
        list( $suffix, $column ) = $map[ $type ];
        $table = $wpdb->prefix . $suffix;
        return $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE id = %s", $id ) ) ?: sar_control_text( 'Scope removed or unavailable', 'Область удалена или недоступна', 'Область видалено або недоступна' );
    }

    public static function listing( $request ) {
        global $wpdb;
        $q = $request->get_param( 'q' ) ?? '';
        if ( ! is_string( $q ) || mb_strlen( $q ) > 100 ) { return new WP_Error( 'sar_invalid_query', sar_control_text( 'Enter up to 100 characters.', 'Введите до 100 символов.', 'Введіть до 100 символів.' ), array( 'status' => 400 ) ); }
        $q = trim( $q );
        $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
        $v = $wpdb->prefix . 'sar_volunteers';
        $where = '1=1'; $params = array();
        if ( '' !== $q ) {
            $like = '%' . $wpdb->esc_like( $q ) . '%';
            $where = '(u.display_name LIKE %s OR u.user_login LIKE %s OR v.full_name LIKE %s OR v.callsign LIKE %s)';
            $params = array( $like, $like, $like, $like );
        }
        $from = "FROM {$wpdb->users} u LEFT JOIN {$v} v ON v.user_id = u.ID WHERE {$where}";
        $sql = "SELECT COUNT(*) {$from}";
        $count = $wpdb->get_var( $params ? $wpdb->prepare( $sql, $params ) : $sql );
        if ( null === $count ) { return self::error(); }
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT u.ID AS id,u.display_name,v.callsign {$from} ORDER BY u.ID LIMIT %d OFFSET %d", array_merge( $params, array( 20, ( $page - 1 ) * 20 ) ) ), ARRAY_A );
        return null === $rows ? self::error() : rest_ensure_response( array( 'items' => $rows, 'total' => (int) $count, 'per_page' => 20, 'page' => $page ) );
    }

    public static function card( $request ) {
        global $wpdb;
        $id = (int) $request['id'];
        $user = get_userdata( $id );
        if ( ! $user ) { return new WP_Error( 'sar_not_found', sar_control_text( 'Staff member not found.', 'Сотрудник не найден.', 'Співробітника не знайдено.' ), array( 'status' => 404 ) ); }
        $v = $wpdb->prefix . 'sar_volunteers'; $b = $wpdb->prefix . 'sar_role_bindings';
        $profile = $wpdb->get_row( $wpdb->prepare( "SELECT id,full_name,callsign FROM {$v} WHERE user_id = %d", $id ), ARRAY_A );
        $bindings = $wpdb->get_results( $wpdb->prepare( "SELECT id,role_code,scope_type,scope_id FROM {$b} WHERE user_id = %d ORDER BY id", $id ), ARRAY_A );
        if ( null === $bindings ) { return self::error(); }
        foreach ( $bindings as &$binding ) { $binding['scope_label'] = self::scope_label( $binding['scope_type'], $binding['scope_id'] ); $binding['permissions'] = SAR_Permissions::templates()[ $binding['role_code'] ] ?? array(); $binding['actions'] = self::action_labels( $binding['role_code'], $binding['scope_type'] ); }
        unset( $binding );
        $history = array();
        if ( SAR_Access::manage() ) {
            $table = $wpdb->prefix . 'sar_access_history';
            $history = $wpdb->get_results( $wpdb->prepare( "SELECT actor_id,suspended,reason,created_at FROM {$table} WHERE user_id = %d ORDER BY created_at DESC,id DESC LIMIT 20", $id ), ARRAY_A );
            if ( null === $history ) { return self::error(); }
        }
        return rest_ensure_response( array( 'id' => $id, 'display_name' => $user->display_name, 'volunteer' => $profile, 'suspended' => SAR_Access::suspended( $id ), 'bindings' => $bindings, 'can_manage_access' => SAR_Access::manage(), 'access_history' => $history ) );
    }

    private static function error() { return new WP_Error( 'sar_staff_error', sar_control_text( 'Could not load staff.', 'Не удалось получить сотрудников.', 'Не вдалося завантажити список співробітників.' ), array( 'status' => 503 ) ); }
}
