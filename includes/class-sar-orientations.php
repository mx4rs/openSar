<?php
/** Search orientation drafts and versions. Publication is an internal status only. */
defined( 'ABSPATH' ) || exit;

final class SAR_Orientations {
    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$wpdb->prefix}sar_orientations (
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            status varchar(30) NOT NULL,
            latest_version int NOT NULL DEFAULT 1,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY search_id (search_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$wpdb->prefix}sar_orientation_versions (
            id varchar(36) NOT NULL,
            orientation_id varchar(36) NOT NULL,
            version int NOT NULL,
            format varchar(30) NOT NULL,
            content longtext NOT NULL,
            status varchar(30) NOT NULL,
            revision int NOT NULL DEFAULT 1,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY orientation_version (orientation_id,version)
        ) {$collate};" );
    }

    public static function register_routes() {
        $permission = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/orientations', array(
            array( 'methods' => 'GET', 'permission_callback' => $permission, 'callback' => array( __CLASS__, 'listing' ) ),
            array( 'methods' => 'POST', 'permission_callback' => $permission, 'callback' => array( __CLASS__, 'create' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/orientations/(?P<id>[a-fA-F0-9-]+)/versions', array(
            array( 'methods' => 'GET', 'permission_callback' => $permission, 'callback' => array( __CLASS__, 'versions' ) ),
            array( 'methods' => 'POST', 'permission_callback' => $permission, 'callback' => array( __CLASS__, 'add_version' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/orientation-versions/(?P<id>[a-fA-F0-9-]+)/status', array(
            'methods' => 'POST', 'permission_callback' => $permission, 'callback' => array( __CLASS__, 'status' ),
        ) );
    }

    private static function orientation( $id, $permission ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return self::not_found(); }
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sar_orientations WHERE id = %s", $id ), ARRAY_A );
        if ( ! $row || is_wp_error( SAR_Searches::accessible( $row['search_id'], $permission ) ) ) { return self::not_found(); }
        return $row;
    }

    private static function input( $request, $draft = false ) {
        $format = $request->get_param( 'format' ) ?? ( $draft ? 'WEB' : null );
        $content = $request->get_param( 'content' ) ?? ( $draft ? array() : null );
        if ( ! in_array( $format, array( 'A4', 'A5', 'SOCIAL', 'STORIES', 'TELEGRAM', 'WEB' ), true ) || ! is_array( $content ) || count( $content ) > 100 ) { return self::invalid(); }
        $clean = array();
        foreach ( $content as $key => $value ) {
            if ( ! is_string( $key ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,80}$/D', $key ) || ! is_string( $value ) || mb_strlen( $value ) > 10000 ) { return self::invalid(); }
            $clean[ $key ] = sanitize_textarea_field( $value );
        }
        $json = wp_json_encode( (object) $clean );
        if ( false === $json || strlen( $json ) > 100000 ) { return self::invalid(); }
        return array( 'format' => $format, 'content' => $clean );
    }

    private static function format_version( $row ) {
        $row['content'] = json_decode( $row['content'], true );
        $row['version'] = (int) $row['version']; $row['revision'] = (int) $row['revision'];
        return $row;
    }

    public static function listing( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'] );
        if ( is_wp_error( $search ) ) { return $search; }
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sar_orientations WHERE search_id = %s ORDER BY created_at DESC, id DESC LIMIT 200", $search['id'] ), ARRAY_A );
        if ( null === $rows ) { return self::db_error(); }
        foreach ( $rows as &$row ) {
            $version = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sar_orientation_versions WHERE orientation_id = %s AND version = %d", $row['id'], $row['latest_version'] ), ARRAY_A );
            $row['latest_version'] = $version ? self::format_version( $version ) : null;
        }
        return rest_ensure_response( $rows );
    }

    public static function create( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'information.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $input = self::input( $request, true );
        if ( is_wp_error( $input ) ) { return $input; }
        $name = $wpdb->get_var( $wpdb->prepare( "SELECT missing_name FROM {$wpdb->prefix}sar_applications WHERE id = %s", $search['application_id'] ) );
        if ( null === $name ) { return self::db_error(); }
        $content = array_merge( array( 'title' => sar_control_text( 'MISSING PERSON: ', 'РОЗЫСК: ', 'РОЗШУК: ' ) . $name, 'missing_name' => $name, 'search_number' => $search['number'], 'contact_instruction' => sar_control_text( 'Contact search HQ if you have information.', 'При наличии информации свяжитесь со штабом поиска.', 'За наявності інформації зв’яжіться зі штабом пошуку.' ), 'status_note' => sar_control_text( 'Draft. Manual confirmation required for publication.', 'Черновик. Публикация требует ручного подтверждения.', 'Чернетка. Публікація потребує ручного підтвердження.' ) ), $input['content'] );
        $id = wp_generate_uuid4(); $version_id = wp_generate_uuid4(); $now = current_time( 'mysql', true ); $actor = get_current_user_id();
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $ok = $wpdb->insert( $wpdb->prefix . 'sar_orientations', array( 'id' => $id, 'search_id' => $search['id'], 'status' => 'DRAFT', 'latest_version' => 1, 'created_by' => $actor, 'created_at' => $now ) )
            && $wpdb->insert( $wpdb->prefix . 'sar_orientation_versions', array( 'id' => $version_id, 'orientation_id' => $id, 'version' => 1, 'format' => $input['format'], 'content' => wp_json_encode( (object) $content ), 'status' => 'DRAFT', 'revision' => 1, 'created_by' => $actor, 'created_at' => $now ) )
            && self::record( $search['id'], $id, 'orientation.draft_created', $actor, $now );
        if ( ! $ok || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id, 'search_id' => $search['id'], 'status' => 'DRAFT', 'latest_version' => array( 'id' => $version_id, 'version' => 1, 'format' => $input['format'], 'content' => $content, 'status' => 'DRAFT', 'revision' => 1 ), 'created_by' => $actor, 'created_at' => $now ), 201 );
    }

    public static function versions( $request ) {
        global $wpdb;
        $orientation = self::orientation( $request['id'], 'searches.read' );
        if ( is_wp_error( $orientation ) ) { return $orientation; }
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sar_orientation_versions WHERE orientation_id = %s ORDER BY version DESC LIMIT 200", $orientation['id'] ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( array_map( array( __CLASS__, 'format_version' ), $rows ) );
    }

    public static function add_version( $request ) {
        global $wpdb;
        $orientation = self::orientation( $request['id'], 'information.manage' );
        if ( is_wp_error( $orientation ) ) { return $orientation; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $input = self::input( $request ); $expected = $request->get_param( 'latest_version' );
        if ( is_wp_error( $input ) || ! is_numeric( $expected ) || (int) $expected != $expected || (int) $expected < 1 ) { return self::invalid(); }
        $id = wp_generate_uuid4(); $now = current_time( 'mysql', true ); $actor = get_current_user_id(); $next = (int) $expected + 1;
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sar_orientations SET latest_version = %d, status = %s WHERE id = %s AND latest_version = %d", $next, 'DRAFT', $orientation['id'], $expected ) );
        if ( false === $updated ) { SAR_Commands::rollback(); return self::db_error(); }
        if ( 1 !== $updated ) { SAR_Commands::rollback(); return self::conflict(); }
        $row = array( 'id' => $id, 'orientation_id' => $orientation['id'], 'version' => $next, 'format' => $input['format'], 'content' => wp_json_encode( (object) $input['content'] ), 'status' => 'DRAFT', 'revision' => 1, 'created_by' => $actor, 'created_at' => $now );
        $ok = $wpdb->insert( $wpdb->prefix . 'sar_orientation_versions', $row ) && self::record( $orientation['search_id'], $id, 'orientation.version_created', $actor, $now );
        if ( ! $ok || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( self::format_version( $row ), 201 );
    }

    public static function status( $request ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $request['id'] ) ) { return self::not_found(); }
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sar_orientation_versions WHERE id = %s", $request['id'] ), ARRAY_A );
        if ( ! $row ) { return self::not_found(); }
        $orientation = self::orientation( $row['orientation_id'], 'information.manage' );
        if ( is_wp_error( $orientation ) ) { return $orientation; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $status = $request->get_param( 'status' ); $revision = $request->get_param( 'revision' );
        if ( ! in_array( $status, array( 'DRAFT', 'REVIEW', 'APPROVED', 'PUBLISHED', 'OUTDATED', 'REMOVED' ), true ) || ! is_numeric( $revision ) || (int) $revision != $revision || (int) $revision < 1 ) { return self::invalid(); }
        if ( $row['status'] === $status ) { return self::conflict(); }
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sar_orientation_versions SET status = %s, revision = revision + 1 WHERE id = %s AND revision = %d", $status, $row['id'], $revision ) );
        if ( false === $updated ) { SAR_Commands::rollback(); return self::db_error(); }
        if ( 1 !== $updated ) { SAR_Commands::rollback(); return self::conflict(); }
        $parent = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sar_orientations SET status = %s WHERE id = %s AND latest_version = %d", $status, $orientation['id'], $row['version'] ) );
        $ok = false !== $parent && self::record( $orientation['search_id'], $row['id'], 'orientation.status_changed', get_current_user_id(), current_time( 'mysql', true ) );
        if ( ! $ok || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        $row['status'] = $status; $row['revision'] = (int) $revision + 1;
        return rest_ensure_response( self::format_version( $row ) );
    }

    private static function record( $search_id, $entity_id, $event, $actor, $now ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_timeline', array( 'id' => wp_generate_uuid4(), 'search_id' => $search_id, 'actor_id' => $actor, 'event_type' => $event, 'message' => sar_control_text( 'Bulletin changed', 'Изменена ориентировка', 'Орієнтування змінено' ), 'created_at' => $now ) )
            && $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => $actor, 'action' => $event, 'entity_id' => $entity_id, 'created_at' => $now ) );
    }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Bulletin not found.', 'Ориентировка не найдена.', 'Орієнтування не знайдено.' ), array( 'status' => 404 ) ); }
    private static function invalid() { return new WP_Error( 'sar_invalid', sar_control_text( 'Check bulletin details.', 'Проверьте данные ориентировки.', 'Перевірте дані орієнтування.' ), array( 'status' => 400 ) ); }
    private static function conflict() { return new WP_Error( 'sar_conflict', sar_control_text( 'Bulletin changed since last edit. Refresh page.', 'Ориентировка изменилась. Обновите страницу.', 'Орієнтування змінилося. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
    private static function db_error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save bulletin.', 'Не удалось сохранить ориентировку.', 'Не вдалося зберегти орієнтування.' ), array( 'status' => 500 ) ); }
}
