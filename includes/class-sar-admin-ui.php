<?php
/** Administration of the features already available in SAR Control. */
defined( 'ABSPATH' ) || exit;

final class SAR_Admin_UI {
    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_post_sar_admin_action', array( __CLASS__, 'handle' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
    }

    public static function assets( $hook ) {
        if ( 'toplevel_page_sar-control' === $hook ) { wp_enqueue_style( 'sar-control-admin', SAR_CONTROL_URL . 'assets/admin.css', array(), SAR_CONTROL_VERSION ); }
        if ( 'toplevel_page_sar-control' === $hook ) {
            wp_enqueue_script( 'sar-control-admin', SAR_CONTROL_URL . 'assets/admin.js', array(), SAR_CONTROL_VERSION, true );
            wp_localize_script( 'sar-control-admin', 'SARAdmin', array( 'ru' => sar_control_russian(), 'rest' => rest_url( 'sar-control/v1/' ), 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
        }
    }

    public static function menu() {
        add_menu_page( 'SAR Control', 'SAR Control', 'manage_options', 'sar-control', array( __CLASS__, 'page' ), 'dashicons-shield', 58 );
    }

    private static function request( $method, $route, $params = array() ) {
        $request = new WP_REST_Request( $method, '/sar-control/v1' . $route );
        if ( isset( $_POST['sar_command_key'] ) && is_string( $_POST['sar_command_key'] ) ) {
            $request->set_header( 'Idempotency-Key', wp_unslash( $_POST['sar_command_key'] ) );
        }
        foreach ( $params as $key => $value ) { $request->set_param( $key, $value ); }
        $response = rest_get_server()->dispatch( $request );
        if ( $response->is_error() ) {
            $error = $response->get_data();
            return new WP_Error( 'sar_admin_error', is_array( $error ) && isset( $error['message'] ) ? $error['message'] : sar_control_text( 'Operation failed.', 'Операция не выполнена.' ) );
        }
        return $response->get_data();
    }

    private static function can_admin() {
        return current_user_can( 'manage_options' ) && current_user_can( 'sar_access' );
    }

    public static function register_routes() {
        register_rest_route( 'sar-control/v1', '/settings', array(
            'methods' => 'POST',
            'permission_callback' => static function () {
                return self::can_admin() && SAR_Permissions::allows( get_current_user_id(), 'roles.manage' );
            },
            'callback' => array( __CLASS__, 'save_settings' ),
        ) );
    }

    public static function save_settings( $request ) {
        global $wpdb;
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $options = array();
        if ( $request->has_param( 'upload_max_mib' ) ) {
            $limit = $request->get_param( 'upload_max_mib' );
            if ( ! is_int( $limit ) || $limit < 1 || $limit > 10 ) {
                return new WP_Error( 'sar_invalid_settings', sar_control_text( 'File size must be from 1 to 10 MiB.', 'Размер файла должен быть от 1 до 10 МиБ.' ), array( 'status' => 400 ) );
            }
            $options['sar_upload_max_mib'] = (string) $limit;
        }
        foreach ( array( 'notify_assignment', 'notify_due', 'notify_deployment_due' ) as $name ) {
            if ( ! $request->has_param( $name ) ) { continue; }
            if ( ! is_bool( $request[ $name ] ) ) {
                return new WP_Error( 'sar_invalid_settings', sar_control_text( 'Check notification settings.', 'Проверьте параметры уведомлений.' ), array( 'status' => 400 ) );
            }
            $options[ 'sar_' . $name ] = $request[ $name ] ? '1' : '0';
        }
        if ( ! $options ) {
            return new WP_Error( 'sar_invalid_settings', sar_control_text( 'Specify settings to change.', 'Укажите изменяемые настройки.' ), array( 'status' => 400 ) );
        }
        $expected = $request->get_param( 'settings_revision' );
        if ( null !== $expected && ( ! is_string( $expected ) || ! hash_equals( self::settings_revision( array_keys( $options ) ), $expected ) ) ) {
            return new WP_Error( 'sar_conflict', sar_control_text( 'Another user changed settings. View current values.', 'Настройки изменены другим сотрудником. Откройте актуальные значения.' ), array( 'status' => 409 ) );
        }
        SAR_Commands::after_transaction( static function () use ( $options ) {
            foreach ( array_keys( $options ) as $name ) { wp_cache_delete( $name, 'options' ); }
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        } );
        $error = new WP_Error( 'sar_database_error', sar_control_text( 'Could not save settings.', 'Не удалось сохранить настройки.' ), array( 'status' => 500 ) );
        foreach ( $options as $name => $value ) {
            if ( (string) get_option( $name, '' ) !== $value && ! update_option( $name, $value, false ) ) { return $error; }
        }
        $saved = $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => 'settings.update', 'entity_id' => 'global', 'created_at' => current_time( 'mysql', true ) ) );
        return $saved ? rest_ensure_response( array( 'saved' => true ) ) : $error;
    }

    private static function settings_revision( $names ) {
        sort( $names, SORT_STRING );
        $values = array();
        foreach ( $names as $name ) { $values[ $name ] = (string) get_option( $name, '' ); }
        return hash( 'sha256', wp_json_encode( $values ) );
    }

    public static function handle() {
        if ( ! self::can_admin() ) { wp_die( esc_html__( sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.' ), 'sar-control' ), '', array( 'response' => 403 ) ); }
        check_admin_referer( 'sar_admin_action' );
        $action = isset( $_POST['sar_action'] ) ? sanitize_key( wp_unslash( $_POST['sar_action'] ) ) : '';
        $result = new WP_Error( 'sar_invalid_action', sar_control_text( 'Unknown operation.', 'Неизвестная операция.' ) );
        if ( 'bootstrap' === $action ) {
            $result = self::request( 'POST', '/bootstrap' );
        } elseif ( 'region' === $action ) {
            $result = self::request( 'POST', '/regions', array( 'name' => sanitize_text_field( wp_unslash( $_POST['region_name'] ?? '' ) ), 'code' => sanitize_key( wp_unslash( $_POST['region_code'] ?? '' ) ) ) );
        } elseif ( 'grant' === $action ) {
            $scope = sanitize_key( wp_unslash( $_POST['scope_type'] ?? '' ) );
            $scope_id = sanitize_text_field( wp_unslash( $_POST['scope_id'] ?? '' ) );
            if ( 'global' === $scope ) { $scope_id = ''; }
            $result = self::request( 'POST', '/role-bindings', array( 'user_id' => absint( $_POST['user_id'] ?? 0 ), 'role_code' => sanitize_key( wp_unslash( $_POST['role_code'] ?? '' ) ), 'scope_type' => $scope, 'scope_id' => $scope_id ) );
        } elseif ( 'revoke' === $action ) {
            $result = self::request( 'DELETE', '/role-bindings/' . absint( $_POST['binding_id'] ?? 0 ) );
        } elseif ( 'access' === $action ) {
            $result = self::request( 'POST', '/users/' . absint( $_POST['user_id'] ?? 0 ) . '/access', array( 'suspended' => '1' === ( $_POST['suspended'] ?? '' ), 'reason' => sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) ) );
        } elseif ( in_array( $action, array( 'settings', 'settings_files', 'settings_notifications' ), true ) ) {
            $options = array();
            if ( 'settings_notifications' !== $action ) {
                $options['upload_max_mib'] = absint( $_POST['upload_max_mib'] ?? 0 );
            }
            if ( 'settings_files' !== $action ) {
                foreach ( array( 'notify_assignment', 'notify_due', 'notify_deployment_due' ) as $name ) {
                    $options[ $name ] = isset( $_POST[ $name ] );
                }
            }
            if ( isset( $_POST['settings_revision'] ) && is_string( $_POST['settings_revision'] ) ) {
                $options['settings_revision'] = wp_unslash( $_POST['settings_revision'] );
            }
            $result = self::request( 'POST', '/settings', $options );
        }
        if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), esc_html__( 'SAR Control', 'sar-control' ), array( 'response' => 400, 'back_link' => true ) ); }
        $tab_by_action = array( 'bootstrap' => 'profile', 'grant' => 'people', 'revoke' => 'people', 'access' => 'people', 'region' => 'regions', 'settings' => 'files', 'settings_files' => 'files', 'settings_notifications' => 'notifications' );
        wp_safe_redirect( add_query_arg( array( 'page' => 'sar-control', 'tab' => $tab_by_action[ $action ] ?? 'profile', 'updated' => '1', 'employee' => absint( $_POST['user_id'] ?? 0 ) ), admin_url( 'admin.php' ) ) );
        exit;
    }

    private static function form_start( $action ) {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'sar_admin_action' );
        echo '<input type="hidden" name="sar_command_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
        $settings = array(
            'settings_files' => array( 'sar_upload_max_mib' ),
            'settings_notifications' => array( 'sar_notify_assignment', 'sar_notify_due', 'sar_notify_deployment_due' ),
        );
        if ( isset( $settings[ $action ] ) ) {
            echo '<input type="hidden" name="settings_revision" value="' . esc_attr( self::settings_revision( $settings[ $action ] ) ) . '">';
        }
        echo '<input type="hidden" name="action" value="sar_admin_action"><input type="hidden" name="sar_action" value="' . esc_attr( $action ) . '">';
    }

    private static function pagination( $tab, $current, $total, $query = '' ) {
        if ( $total <= 1 ) { return; }
        echo '<div class="sar-pagination">';
        if ( $current > 1 ) { echo '<a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'sar-control', 'tab' => $tab, 'sar_paged' => $current - 1, 'sar_q' => $query ), admin_url( 'admin.php' ) ) ) . sar_control_text( '">← Previous</a>', '">← Назад</a>' ); }
        echo sar_control_text( '<span>Page ', '<span>Страница ' ) . esc_html( $current ) . sar_control_text( ' of ', ' из ' ) . esc_html( $total ) . '</span>';
        if ( $current < $total ) { echo '<a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'sar-control', 'tab' => $tab, 'sar_paged' => $current + 1, 'sar_q' => $query ), admin_url( 'admin.php' ) ) ) . sar_control_text( '">Next →</a>', '">Дальше →</a>' ); }
        echo '</div>';
    }

    public static function page() {
        if ( ! self::can_admin() ) { wp_die( esc_html__( sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.' ), 'sar-control' ) ); }
        global $wpdb;
        $table = $wpdb->prefix . 'sar_role_bindings';
        $initialized = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 0;
        echo '<div class="wrap"><h1>SAR Control</h1>';
        if ( isset( $_GET['updated'] ) && '1' === $_GET['updated'] ) { echo sar_control_text( '<div class="notice notice-success is-dismissible"><p>Operation completed.</p></div>', '<div class="notice notice-success is-dismissible"><p>Операция выполнена.</p></div>' ); }
        echo '<p><a class="button button-primary" href="' . esc_url( add_query_arg( 'sar_control', '1', home_url( '/' ) ) ) . sar_control_text( '">Open workspace</a></p>', '">Открыть рабочее приложение</a></p>' );
        if ( ! $initialized ) {
            echo sar_control_text( '<h2>Initial setup</h2><p>Make the current administrator the first administrator of SAR. Only available before the first assignment.</p>', '<h2>Первоначальная настройка</h2><p>Назначьте текущего администратора первым администратором SAR. Доступно только до первого назначения.</p>' );
            self::form_start( 'bootstrap' ); submit_button( sar_control_text( 'Assign first administrator SAR', 'Назначить первого администратора SAR' ) ); echo '</form></div>'; return;
        }
        if ( ! SAR_Permissions::allows( get_current_user_id(), 'roles.manage' ) ) {
            echo sar_control_text( '<div class="notice notice-warning"><p>Settings require the global administrator role for SAR.</p></div></div>', '<div class="notice notice-warning"><p>Для управления настройками требуется глобальная роль администратора SAR.</p></div></div>' ); return;
        }
        $tabs = array( 'profile' => sar_control_text( 'My profile', 'Мой профиль' ), 'people' => sar_control_text( 'Users and permissions', 'Пользователи и права' ), 'regions' => sar_control_text( 'Regions', 'Регионы' ), 'files' => sar_control_text( 'Files', 'Файлы' ), 'notifications' => sar_control_text( 'Notifications', 'Уведомления' ), 'audit' => sar_control_text( 'Audit log', 'Журнал' ) );
        $tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'profile';
        if ( ! isset( $tabs[ $tab ] ) ) { $tab = 'profile'; }
        $page_number = max( 1, isset( $_GET['sar_paged'] ) ? absint( $_GET['sar_paged'] ) : 1 );
        echo sar_control_text( '<nav class="nav-tab-wrapper sar-admin-tabs" aria-label="Settings sections SAR Control">', '<nav class="nav-tab-wrapper sar-admin-tabs" aria-label="Разделы настроек SAR Control">' );
        foreach ( $tabs as $key => $name ) {
            $url = add_query_arg( array( 'page' => 'sar-control', 'tab' => $key ), admin_url( 'admin.php' ) );
            echo '<a class="nav-tab' . ( $tab === $key ? ' nav-tab-active' : '' ) . '"' . ( $tab === $key ? ' aria-current="page"' : '' ) . ' href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
        }
        echo '</nav><div class="sar-admin-content">';
        $labels = array( 'system-administrator' => sar_control_text( 'System administrator SAR', 'Системный администратор SAR' ), 'team-leader' => sar_control_text( 'Team leader', 'Руководитель отряда' ), 'search-coordinator' => sar_control_text( 'Search coordinator', 'Координатор поиска' ), 'inforg' => sar_control_text( 'Information coordinator', 'Инфорг' ), 'hotline-operator' => sar_control_text( 'Hotline operator', 'Оператор горячей линии' ), 'hq-registrar' => sar_control_text( 'HQ registrar', 'Регистратор штаба' ), 'cartographer' => sar_control_text( 'Mapper', 'Картограф' ), 'group-leader' => sar_control_text( 'Group leader', 'Старший группы' ), 'searcher' => sar_control_text( 'Searcher', 'Поисковик' ), 'remote-helper' => sar_control_text( 'Remote assistant', 'Удалённый помощник' ) );
        if ( 'profile' === $tab ) {
            $user = wp_get_current_user();
            echo sar_control_text( '<h2>My profile</h2><p>This is your account for WordPress and SAR Control. Edit your name and contact details in your profile on WordPress.</p>', '<h2>Мой профиль</h2><p>Это ваша учётная запись для входа в WordPress и SAR Control. Имя и контактные данные изменяются в профиле WordPress.</p>' );
            echo sar_control_text( '<p><strong>Name:</strong> ', '<p><strong>Имя:</strong> ' ) . esc_html( $user->display_name ) . sar_control_text( '<br><strong>Username:</strong> ', '<br><strong>Имя входа:</strong> ' ) . esc_html( $user->user_login ) . '</p>';
            $own_roles = SAR_Permissions::bindings( $user->ID );
            echo sar_control_text( '<p><strong>Your roles SAR:</strong> ', '<p><strong>Ваши роли SAR:</strong> ' ) . esc_html( $own_roles ? implode( ', ', array_map( static function ( $binding ) use ( $labels ) { return $labels[ $binding['role_code'] ] ?? $binding['role_code']; }, $own_roles ) ) : sar_control_text( 'none assigned', 'не назначены' ) ) . '</p>';
            echo '<p><a class="button" href="' . esc_url( get_edit_profile_url( $user->ID ) ) . sar_control_text( '">Open profile WordPress</a></p>', '">Открыть профиль WordPress</a></p>' );
        }
        if ( 'people' === $tab ) {
        $employee = isset( $_GET['employee'] ) ? absint( $_GET['employee'] ) : 0;
        $staff_query = isset( $_GET['staff_q'] ) ? sanitize_text_field( wp_unslash( $_GET['staff_q'] ) ) : '';
        $staff_page = max( 1, absint( $_GET['staff_paged'] ?? 1 ) );
        echo sar_control_text( '<h2>Find staff member</h2><form method="get"><input type="hidden" name="page" value="sar-control"><input type="hidden" name="tab" value="people"><label>Name, call sign or username <input type="search" name="staff_q" maxlength="100" value="', '<h2>Найти сотрудника</h2><form method="get"><input type="hidden" name="page" value="sar-control"><input type="hidden" name="tab" value="people"><label>Имя, позывной или имя входа <input type="search" name="staff_q" maxlength="100" value="' ) . esc_attr( $staff_query ) . sar_control_text( '"></label> <button class="button">Find staff member</button></form>', '"></label> <button class="button">Найти сотрудника</button></form>' );
        $staff = self::request( 'GET', '/staff', array( 'q' => $staff_query, 'page' => $staff_page ) );
        if ( is_wp_error( $staff ) ) { echo sar_control_text( '<p>Could not load staff.</p>', '<p>Не удалось получить сотрудников.</p>' ); }
        else {
            echo '<ul>';
            foreach ( $staff['items'] as $person ) { echo '<li><a href="' . esc_url( add_query_arg( array( 'page' => 'sar-control', 'tab' => 'people', 'employee' => $person['id'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $person['display_name'] . ( $person['callsign'] ? ' — ' . $person['callsign'] : '' ) ) . '</a></li>'; }
            echo '</ul>';
            if ( ! $staff['items'] ) { echo sar_control_text( '<p>No staff found.</p>', '<p>Сотрудники не найдены.</p>' ); }
            foreach ( array( -1 => sar_control_text( '← Previous staff', '← Сотрудники: назад' ), 1 => sar_control_text( 'Next staff →', 'Сотрудники: дальше →' ) ) as $direction => $label ) {
                $next = $staff_page + $direction;
                if ( $next > 0 && ( $direction < 0 || $staff_page * $staff['per_page'] < $staff['total'] ) ) { echo '<a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'sar-control', 'tab' => 'people', 'staff_q' => $staff_query, 'staff_paged' => $next ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a> '; }
            }
        }
        if ( $employee ) {
            $card = self::request( 'GET', '/staff/' . $employee );
            if ( is_wp_error( $card ) ) { echo sar_control_text( '<p>Staff details unavailable.</p>', '<p>Карточка сотрудника недоступна.</p>' ); $employee = 0; }
            else {
                echo sar_control_text( '<section class="sar-staff-card"><h2>Staff details: ', '<section class="sar-staff-card"><h2>Карточка сотрудника: ' ) . esc_html( $card['display_name'] ) . sar_control_text( '</h2><p>Volunteer profile: ', '</h2><p>Профиль добровольца: ' ) . esc_html( $card['volunteer'] ? $card['volunteer']['full_name'] . ' / ' . $card['volunteer']['callsign'] : sar_control_text( 'unlinked', 'не привязан' ) ) . sar_control_text( '</p><p>Access to SAR: <strong>', '</p><p>Доступ к SAR: <strong>' ) . ( $card['suspended'] ? sar_control_text( 'suspended', 'приостановлен' ) : sar_control_text( 'active with assignments', 'действует при наличии назначений' ) ) . '</strong></p><ul>';
                foreach ( $card['bindings'] as $binding ) { echo '<li><strong>' . esc_html( ( $labels[ $binding['role_code'] ] ?? $binding['role_code'] ) . ' — ' . $binding['scope_label'] ) . '</strong><p>' . esc_html( $binding['actions'] ? implode( '; ', $binding['actions'] ) . '.' : sar_control_text( 'No actions available in this scope.', 'В этой области нет доступных действий текущего приложения.' ) ) . '</p></li>'; }
                if ( ! $card['bindings'] ) { echo sar_control_text( '<li>Roles SAR none assigned.</li>', '<li>Роли SAR не назначены.</li>' ); }
                echo sar_control_text( '</ul><p>Roles apply only within assigned scopes. Suspension disables all actions in SAR for this user; assignments are retained.</p>', '</ul><p>Роли действуют только в указанных областях. При приостановке все действия SAR недоступны; назначения сохраняются.</p>' );
                if ( $card['can_manage_access'] ) {
                    self::form_start( 'access' );
                    echo '<input type="hidden" name="user_id" value="' . esc_attr( $employee ) . '"><input type="hidden" name="suspended" value="' . ( $card['suspended'] ? '0' : '1' ) . sar_control_text( '"><p><label>Reason required<br><textarea name="reason" required minlength="3" maxlength="1000"></textarea></label></p><p>All active sessions for WordPress will end across this site. Sign in again after access is restored.</p>', '"><p><label>Обязательная причина<br><textarea name="reason" required minlength="3" maxlength="1000"></textarea></label></p><p>Все активные сессии WordPress сотрудника завершатся, в том числе в других разделах этого сайта. После восстановления доступа потребуется новый вход.</p>' );
                    submit_button( $card['suspended'] ? sar_control_text( 'Restore access to SAR', 'Возобновить доступ к SAR' ) : sar_control_text( 'Suspend access to SAR', 'Приостановить доступ к SAR' ), 'secondary' ); echo '</form>';
                }
                if ( $card['access_history'] ) {
                    echo sar_control_text( '<h3>Recent access changes (UTC)</h3><ul>', '<h3>Последние изменения доступа (UTC)</h3><ul>' );
                    foreach ( $card['access_history'] as $entry ) { echo '<li>' . esc_html( $entry['created_at'] . ' — ' . ( $entry['suspended'] ? sar_control_text( 'Suspended', 'Приостановка' ) : sar_control_text( 'Restored', 'Возобновление' ) ) . ' — ' . $entry['reason'] . sar_control_text( ' (staff member ', ' (сотрудник ' ) . $entry['actor_id'] . ')' ) . '</li>'; }
                    echo sar_control_text( '</ul><p>Showing last 20 changes. Full history retained in database.</p>', '</ul><p>Показаны последние 20 изменений. Полная история сохраняется в базе.</p>' );
                }
                echo '</section>';
            }
        }
        $query = isset( $_GET['sar_q'] ) ? sanitize_text_field( wp_unslash( $_GET['sar_q'] ) ) : '';
        $bindings = self::request( 'GET', '/role-bindings', array( 'page' => $page_number, 'q' => $query ) );
        $roles = self::request( 'GET', '/roles' );
        echo sar_control_text( '<h2>Staff and roles</h2><p>Create accounts under «Users» WordPress. An assignment sets the role in SAR and access scope. Staff can hold multiple assignments.</p>', '<h2>Сотрудники и роли</h2><p>Создавайте учётные записи в разделе «Пользователи» WordPress. Назначение определяет роль SAR и область доступа. Один сотрудник может иметь несколько назначений.</p>' );
        if ( is_wp_error( $bindings ) || is_wp_error( $roles ) ) { echo sar_control_text( '<p>Could not load assignments.</p>', '<p>Не удалось получить назначения.</p>' ); }
        else {
            $total = max( 1, (int) ceil( $bindings['total'] / $bindings['per_page'] ) );
            echo sar_control_text( '<form method="get"><input type="hidden" name="page" value="sar-control"><input type="hidden" name="tab" value="people"><label>Search staff or roles <input type="search" name="sar_q" maxlength="100" value="', '<form method="get"><input type="hidden" name="page" value="sar-control"><input type="hidden" name="tab" value="people"><label>Поиск сотрудника или роли <input type="search" name="sar_q" maxlength="100" value="' ) . esc_attr( $query ) . sar_control_text( '"></label> <button class="button">Find</button></form>', '"></label> <button class="button">Найти</button></form>' );
            echo sar_control_text( '<div class="sar-table-wrap"><table class="widefat striped"><thead><tr><th>User</th><th>Role</th><th>Scope</th><th></th></tr></thead><tbody>', '<div class="sar-table-wrap"><table class="widefat striped"><thead><tr><th>Пользователь</th><th>Роль</th><th>Область</th><th></th></tr></thead><tbody>' );
            foreach ( $bindings['items'] as $binding ) {
                $user = get_userdata( (int) $binding['user_id'] );
                $person = $user ? '<a href="' . esc_url( add_query_arg( array( 'page' => 'sar-control', 'tab' => 'people', 'employee' => $user->ID ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $user->display_name ) . '</a>' : sar_control_text( 'Deleted account', 'Удалённая учётная запись' );
                $scope_names = array( 'global' => sar_control_text( 'Entire team', 'Весь отряд' ), 'region' => sar_control_text( 'Region', 'Регион' ), 'search' => sar_control_text( 'Search', 'Поиск' ), 'task' => sar_control_text( 'Task', 'Задача' ) );
                echo sar_control_text( '<tr><td data-label="User">', '<tr><td data-label="Пользователь">' ) . $person . sar_control_text( '</td><td data-label="Role">', '</td><td data-label="Роль">' ) . esc_html( $labels[ $binding['role_code'] ] ?? $binding['role_code'] ) . sar_control_text( '</td><td data-label="Scope">', '</td><td data-label="Область">' ) . esc_html( ( $scope_names[ $binding['scope_type'] ] ?? $binding['scope_type'] ) . ': ' . SAR_Staff::scope_label( $binding['scope_type'], $binding['scope_id'] ) ) . sar_control_text( '</td><td data-label="Action">', '</td><td data-label="Действие">' );
                self::form_start( 'revoke' ); echo '<input type="hidden" name="binding_id" value="' . esc_attr( $binding['id'] ) . '">'; submit_button( sar_control_text( 'Revoke', 'Отозвать' ), 'secondary small', 'submit', false ); echo '</form></td></tr>';
            }
            echo '</tbody></table></div>'; self::pagination( 'people', $page_number, $total, $query ); echo sar_control_text( '<h3>Assign role</h3><p>Role determines permitted actions. Scope limits where permissions apply.</p>', '<h3>Назначить роль</h3><p>Роль определяет, что сотрудник может делать. Область ограничивает, где именно действуют эти права.</p>' );
            self::form_start( 'grant' );
            echo sar_control_text( '<p>Staff member: ', '<p>Сотрудник: ' ) . esc_html( $employee ? $card['display_name'] : sar_control_text( 'find and open staff details above first', 'сначала найдите и откройте карточку сотрудника выше' ) ) . '</p><input type="hidden" name="user_id" value="' . esc_attr( $employee ) . sar_control_text( '"><p><label>Role<br><select name="role_code" required><option value="">Choose role</option>', '"><p><label>Роль<br><select name="role_code" required><option value="">Выберите роль</option>' );
            foreach ( $roles as $role => $permissions ) { echo '<option value="' . esc_attr( $role ) . '">' . esc_html( $labels[ $role ] ?? $role ) . '</option>'; }
            echo sar_control_text( '</select></label></p><p><label>Scope<br><select name="scope_type"><option value="global">Entire team</option><option value="region">Region</option><option value="search">Search</option><option value="task">Task</option></select></label></p><p><label>Scope ID<br><input class="regular-text" name="scope_id"></label><br><span class="description">Leave blank for team-wide access. For region, search or task enter its UUID. UUID for a region appears under «Regions».</span></p>', '</select></label></p><p><label>Область<br><select name="scope_type"><option value="global">Весь отряд</option><option value="region">Регион</option><option value="search">Поиск</option><option value="task">Задача</option></select></label></p><p><label>Идентификатор области<br><input class="regular-text" name="scope_id"></label><br><span class="description">Для всего отряда оставьте пустым. Для региона, поиска или задачи укажите их UUID. UUID региона виден во вкладке «Регионы».</span></p>' );
            submit_button( sar_control_text( 'Assign role', 'Назначить роль' ) ); echo '</form>';
        }
        }
        if ( 'regions' === $tab ) {
        $regions = self::request( 'GET', '/regions' );
        echo sar_control_text( '<h2>Regions</h2><p>Regions organize reports and restrict staff access by territory. Add regions where your team operates.</p>', '<h2>Регионы</h2><p>Регионы помогают распределять заявки и ограничивать доступ сотрудников своей территорией. Добавьте регион, если в нём работает отряд.</p>' );
        if ( is_wp_error( $regions ) ) { echo sar_control_text( '<p>Could not load regions.</p>', '<p>Не удалось получить регионы.</p>' ); }
        else { $total = max( 1, (int) ceil( count( $regions ) / 3 ) ); $page_number = min( $page_number, $total ); echo sar_control_text( '<div class="sar-table-wrap"><table class="widefat striped"><thead><tr><th>Name</th><th>Code</th><th>UUID</th></tr></thead><tbody>', '<div class="sar-table-wrap"><table class="widefat striped"><thead><tr><th>Название</th><th>Код</th><th>UUID</th></tr></thead><tbody>' ); foreach ( array_slice( $regions, ( $page_number - 1 ) * 3, 3 ) as $region ) { echo sar_control_text( '<tr><td data-label="Name">', '<tr><td data-label="Название">' ) . esc_html( $region['name'] ) . sar_control_text( '</td><td data-label="Code">', '</td><td data-label="Код">' ) . esc_html( $region['code'] ) . '</td><td data-label="UUID"><code>' . esc_html( $region['id'] ) . '</code></td></tr>'; } echo '</tbody></table></div>'; self::pagination( 'regions', $page_number, $total ); }
        self::form_start( 'region' ); echo sar_control_text( '<p><label>Name <input name="region_name" required maxlength="200"></label> <label>Latin letters <input name="region_code" required maxlength="50" pattern="[a-z0-9_-]+"></label></p>', '<p><label>Название <input name="region_name" required maxlength="200"></label> <label>Код латиницей <input name="region_code" required maxlength="50" pattern="[a-z0-9_-]+"></label></p>' ); submit_button( sar_control_text( 'Add region', 'Добавить регион' ) ); echo '</form>';
        }
        if ( 'files' === $tab ) {
        echo sar_control_text( '<h2>Files</h2><p>Set upload limits and check private storage. Changing limits preserves existing files.</p><p>Supported types: JPG, PNG, WebP, GIF, PDF, TXT, GPX. Server may impose a lower limit.</p>', '<h2>Файлы</h2><p>Здесь задаётся максимальный размер новых вложений и проверяется закрытое хранилище поиска. Изменение ограничения не удаляет ранее загруженные файлы.</p><p>Доступные типы: JPG, PNG, WebP, GIF, PDF, TXT, GPX. Сервер может устанавливать более низкий предел.</p>' );
        self::form_start( 'settings_files' ); echo sar_control_text( '<p><label>Maximum file size, MiB <input type="number" min="1" max="10" name="upload_max_mib" value="', '<p><label>Максимальный размер файла, МиБ <input type="number" min="1" max="10" name="upload_max_mib" value="' ) . esc_attr( max( 1, min( 10, (int) get_option( 'sar_upload_max_mib', 10 ) ) ) ) . '"></label></p>';
        submit_button( sar_control_text( 'Save file settings', 'Сохранить настройки файлов' ) ); echo '</form>';
        $storage = SAR_Files::storage_status();
        echo sar_control_text( '<h3>Private storage</h3><p>', '<h3>Закрытое хранилище</h3><p>' ) . esc_html( $storage ? sar_control_text( 'Readable and writable directory outside detected web roots.', 'Каталог доступен для чтения и записи и находится вне обнаруженных корней сайта.' ) : sar_control_text( 'Private directory missing or inaccessible.', 'Закрытый каталог не настроен или недоступен.' ) ) . sar_control_text( '</p><p>Check for access via alternate URLs separately. Configure path on server; changing paths does not move files.</p>', '</p><p>Проверьте отдельно отсутствие доступа через другие веб-адреса. Путь задаётся в конфигурации сервера; смена пути не переносит существующие файлы.</p>' );
        }
        if ( 'notifications' === $tab ) {
        echo sar_control_text( '<h2>Notifications</h2><p>Choose messages shown inside SAR Control. Disabling preserves existing notifications.</p>', '<h2>Уведомления</h2><p>Выберите, какие сообщения сотрудники увидят внутри SAR Control. Отключение не удаляет ранее созданные уведомления.</p>' );
        self::form_start( 'settings_notifications' );
        echo '<p><label><input type="checkbox" name="notify_assignment" value="1" ' . checked( get_option( 'sar_notify_assignment', '1' ), '1', false ) . sar_control_text( '> Report assignment alerts</label></p><p><label><input type="checkbox" name="notify_due" value="1" ', '> Внутренние уведомления о назначении заявки</label></p><p><label><input type="checkbox" name="notify_due" value="1" ' ) . checked( get_option( 'sar_notify_due', '1' ), '1', false ) . sar_control_text( '> Overdue action alerts</label></p><p><label><input type="checkbox" name="notify_deployment_due" value="1" ', '> Внутренние уведомления о просроченном действии</label></p><p><label><input type="checkbox" name="notify_deployment_due" value="1" ' ) . checked( get_option( 'sar_notify_deployment_due', '1' ), '1', false ) . sar_control_text( '> Group overdue</label></p><p>Notifications appear while the app is open. Push and external messaging are disconnected.</p>', '> Просроченное возвращение группы</label></p><p>Уведомления появляются внутри приложения, пока оно открыто. Push и внешние сообщения не подключены.</p>' );
        submit_button( sar_control_text( 'Save notification settings', 'Сохранить настройки уведомлений' ) ); echo '</form>';
        }
        if ( 'audit' === $tab ) {
        echo sar_control_text( '<h2>Audit log</h2><p>Review who performed key actions in SAR Control. Times in UTC.</p>', '<h2>Журнал действий</h2><p>Здесь видно, кто и когда выполнил важное действие в SAR Control. Время указано по UTC.</p>' );
        $audit_table = $wpdb->prefix . 'sar_audit';
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$audit_table}" );
        $total = max( 1, (int) ceil( $count / 5 ) ); $page_number = min( $page_number, $total );
        $audit = $wpdb->get_results( $wpdb->prepare( "SELECT created_at,actor_id,action,entity_id FROM {$audit_table} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", 5, ( $page_number - 1 ) * 5 ), ARRAY_A );
        if ( null === $audit ) { echo sar_control_text( '<p>Could not read log.</p>', '<p>Не удалось прочитать журнал.</p>' ); }
        else { echo sar_control_text( '<div class="sar-table-wrap"><table class="widefat striped"><thead><tr><th>Time UTC</th><th>ID user</th><th>Action</th><th>ID object</th></tr></thead><tbody>', '<div class="sar-table-wrap"><table class="widefat striped"><thead><tr><th>Время UTC</th><th>ID пользователя</th><th>Действие</th><th>ID объекта</th></tr></thead><tbody>' ); foreach ( $audit as $entry ) { echo sar_control_text( '<tr><td data-label="Time UTC">', '<tr><td data-label="Время UTC">' ) . esc_html( $entry['created_at'] ) . sar_control_text( '</td><td data-label="User">', '</td><td data-label="Пользователь">' ) . esc_html( $entry['actor_id'] ) . sar_control_text( '</td><td data-label="Action">', '</td><td data-label="Действие">' ) . esc_html( $entry['action'] ) . sar_control_text( '</td><td data-label="Object">', '</td><td data-label="Объект">' ) . esc_html( $entry['entity_id'] ) . '</td></tr>'; } echo '</tbody></table></div>'; self::pagination( 'audit', $page_number, $total ); }
        }
        echo '</div></div>';
    }
}
