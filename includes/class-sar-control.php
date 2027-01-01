<?php
/** WordPress integration for SAR Control. */
defined( 'ABSPATH' ) || exit;

final class SAR_Control {

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'sar_role_bindings';
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            role_code varchar(100) NOT NULL,
            scope_type varchar(20) NOT NULL,
            scope_id varchar(36) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            UNIQUE KEY assignment (user_id,role_code,scope_type,scope_id),
            KEY user_id (user_id),
            KEY scope (scope_type,scope_id)
        ) {$collate};" );
        SAR_Applications::install();
        SAR_Details::install();
        SAR_Calls::install();
        SAR_Administration::install();
        SAR_Searches::install();
        SAR_Information::install();
        SAR_Orientations::install();
        SAR_Files::install();
        SAR_Personnel::install();
        SAR_Operations::install();
        SAR_Equipment::install();
        SAR_Notifications::install();
        SAR_Access::migrate();
        SAR_Applications::migrate_submissions();
        SAR_Commands::migrate();
        $admin = get_role( 'administrator' );
        if ( $admin ) {
            $admin->add_cap( 'sar_access' );
        }
    }

    public static function init() {
        SAR_Access::init();
        SAR_Operations::migrate();
        SAR_Applications::migrate_submissions();
        SAR_Notifications::migrate_deployment_alerts();
        SAR_Commands::migrate();
        SAR_Admin_UI::init();
        add_filter( 'rest_post_dispatch', static function ( $response, $server, $request ) {
            if ( str_starts_with( strtolower( $request->get_route() ), '/sar-control/v1/' ) ) {
                $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
            }
            return $response;
        }, 10, 3 );
        add_filter( 'rest_dispatch_request', array( 'SAR_Commands', 'dispatch' ), 10, 4 );
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
        add_action( 'template_redirect', array( 'SAR_Interface', 'render' ), 0 );
        add_filter( 'rest_pre_serve_request', array( 'SAR_Files', 'serve' ), 10, 4 );
    }

    public static function register_routes() {
        SAR_Access::register_routes();
        SAR_Staff::register_routes();
        SAR_Applications::register_routes();
        SAR_Details::register_routes();
        SAR_Calls::register_routes();
        SAR_Administration::register_routes();
        SAR_Searches::register_routes();
        SAR_Information::register_routes();
        SAR_Orientations::register_routes();
        SAR_Files::register_routes();
        SAR_Personnel::register_routes();
        SAR_Operations::register_routes();
        SAR_Equipment::register_routes();
        SAR_Notifications::register_routes();
        SAR_Admin_UI::register_routes();
        register_rest_route(
            'sar-control/v1', '/bootstrap', array(
                'methods' => 'POST',
                'permission_callback' => static function () { return current_user_can( 'manage_options' ) && current_user_can( 'sar_access' ); },
                'callback' => array( __CLASS__, 'bootstrap' ),
            )
        );
        register_rest_route(
            'sar-control/v1',
            '/me',
            array(
                'methods'             => 'GET',
                'permission_callback' => static function () {
                    return current_user_can( 'sar_access' );
                },
                'callback'            => static function () {
                    $user = wp_get_current_user();
                    return rest_ensure_response(
                        array(
                            'id'           => $user->ID,
                            'display_name' => $user->display_name,
                            'role_bindings' => SAR_Permissions::bindings( $user->ID ),
                            'access_suspended' => SAR_Access::suspended( $user->ID ),
                            'can_manage_access' => SAR_Access::manage(),
                            'available_actions' => array_map( static function ( $binding ) {
                                return array( 'role_code' => $binding['role_code'], 'scope_type' => $binding['scope_type'], 'scope_id' => $binding['scope_id'], 'actions' => SAR_Staff::action_labels( $binding['role_code'], $binding['scope_type'] ) );
                            }, SAR_Permissions::bindings( $user->ID ) ),
                        )
                    );
                },
            )
        );
    }

    /** Allow one initial administrator to establish the first SAR binding. */
    public static function bootstrap( $request ) {
        global $wpdb;
        if ( SAR_Access::manage() && ( $replay = SAR_Commands::replay( $request ) ) ) { return $replay; }
        $table = $wpdb->prefix . 'sar_role_bindings';
        $user_id = get_current_user_id();
        $result = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (user_id, role_code, scope_type, scope_id) SELECT %d, %s, %s, %s WHERE NOT EXISTS (SELECT 1 FROM {$table})",
            $user_id, 'system-administrator', 'global', ''
        ) );
        if ( false === $result ) {
            return new WP_Error( 'sar_database_error', sar_control_text( 'Could not initialize access.', 'Не удалось настроить доступ.', 'Не вдалося налаштувати доступ.' ), array( 'status' => 500 ) );
        }
        if ( 0 === $result ) {
            return new WP_Error( 'sar_already_initialized', sar_control_text( 'Access already initialized.', 'Начальный доступ уже настроен.', 'Початковий доступ уже налаштовано.' ), array( 'status' => 409 ) );
        }
        if ( ! $wpdb->insert( $wpdb->prefix . 'sar_audit', array(
            'id' => wp_generate_uuid4(), 'actor_id' => $user_id, 'action' => 'roles.bootstrap',
            'entity_id' => (string) $user_id, 'created_at' => current_time( 'mysql', true ),
        ) ) ) {
            return new WP_Error( 'sar_database_error', sar_control_text( 'Could not log initial access.', 'Не удалось записать начальный доступ в журнал.', 'Не вдалося записати початковий доступ у журнал.' ), array( 'status' => 500 ) );
        }
        return rest_ensure_response( array( 'initialized' => true ) );
    }
}
