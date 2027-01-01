<?php
/** Application call journal with retained previous versions. */
defined( 'ABSPATH' ) || exit;

final class SAR_Calls {
    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        $calls = $wpdb->prefix . 'sar_calls'; $versions = $wpdb->prefix . 'sar_call_versions';
        dbDelta( "CREATE TABLE {$calls} (
            id varchar(36) NOT NULL,
            application_id varchar(36) NOT NULL,
            outcome varchar(30) NOT NULL,
            note text NOT NULL,
            contact varchar(200) NOT NULL DEFAULT '',
            follow_up_at datetime DEFAULT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            revision int unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY  (id),
            KEY application_id (application_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$versions} (
            id varchar(36) NOT NULL,
            call_id varchar(36) NOT NULL,
            outcome varchar(30) NOT NULL,
            note text NOT NULL,
            contact varchar(200) NOT NULL DEFAULT '',
            follow_up_at datetime DEFAULT NULL,
            revision int unsigned NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY call_revision (call_id,revision)
        ) {$collate};" );
    }

    public static function register_routes() {
        $access = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/calls', array(
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'listing' ) ),
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'create' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/calls/(?P<call_id>[a-fA-F0-9-]+)', array(
            'methods' => 'PUT', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'update' ),
        ) );
    }

    private static function application( $id, $permission ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return self::not_found(); }
        $table = $wpdb->prefix . 'sar_applications';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id,region_id FROM {$table} WHERE id = %s", $id ), ARRAY_A );
        if ( ! $row || ! SAR_Permissions::allows( get_current_user_id(), $permission, array( 'region' => $row['region_id'] ) ) ) { return self::not_found(); }
        return $row;
    }

    private static function sensitive( $application ) {
        return SAR_Permissions::allows( get_current_user_id(), 'searches.sensitive.read', array( 'region' => $application['region_id'] ) );
    }

    private static function values( $request ) {
        $outcome = sanitize_key( (string) $request->get_param( 'outcome' ) );
        $note = sanitize_textarea_field( (string) $request->get_param( 'note' ) );
        $contact = sanitize_text_field( (string) $request->get_param( 'contact' ) );
        $follow_up = (string) $request->get_param( 'follow_up_at' );
        if ( ! in_array( $outcome, array( 'answered', 'no_answer', 'callback', 'transferred', 'other' ), true ) || ! trim( $note ) || mb_strlen( $note ) > 5000 || mb_strlen( $contact ) > 200 ) { return self::invalid(); }
        if ( $follow_up ) {
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/', $follow_up ) ) { return self::invalid(); }
            try {
                $date = new DateTimeImmutable( $follow_up );
                $errors = DateTimeImmutable::getLastErrors();
                if ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) { return self::invalid(); }
                $follow_up = $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
            } catch ( Exception $e ) { return self::invalid(); }
        }
        return array( 'outcome' => $outcome, 'note' => $note, 'contact' => $contact, 'follow_up_at' => $follow_up ?: null );
    }

    public static function listing( $request ) {
        global $wpdb;
        $application = self::application( $request['id'], 'applications.read' );
        if ( is_wp_error( $application ) ) { return $application; }
        $calls = $wpdb->prefix . 'sar_calls'; $versions = $wpdb->prefix . 'sar_call_versions';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,outcome,note,contact,follow_up_at,actor_id,created_at,revision FROM {$calls} WHERE application_id = %s ORDER BY created_at DESC,id DESC LIMIT 200", $application['id'] ), ARRAY_A );
        if ( null === $rows ) { return self::error(); }
        $sensitive = self::sensitive( $application );
        foreach ( $rows as &$row ) {
            if ( ! $sensitive ) {
                unset( $row['note'], $row['contact'] );
                $row['history'] = array();
            } else {
                $history = $wpdb->get_results( $wpdb->prepare( "SELECT outcome,note,contact,follow_up_at,revision,actor_id,created_at FROM {$versions} WHERE call_id = %s ORDER BY revision DESC", $row['id'] ), ARRAY_A );
                if ( null === $history ) { return self::error(); }
                $row['history'] = $history;
            }
        }
        return rest_ensure_response( $rows );
    }

    public static function create( $request ) {
        global $wpdb;
        $application = self::application( $request['id'], 'applications.manage' );
        if ( is_wp_error( $application ) ) { return $application; }
        $values = self::values( $request );
        if ( is_wp_error( $values ) ) { return $values; }
        if ( $values['contact'] && ! self::sensitive( $application ) ) { return self::forbidden(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $id = wp_generate_uuid4(); $now = current_time( 'mysql', true ); $actor = get_current_user_id();
        if ( false === SAR_Commands::begin() ) { return self::error(); }
        $reservation = SAR_Applications::reserve_submission( $request, 'calls.create:' . $application['id'], $values, $id, $now );
        if ( is_wp_error( $reservation ) ) { return $reservation; }
        if ( is_array( $reservation ) ) { return new WP_REST_Response( array( 'id' => $reservation['application_id'], 'revision' => 1, 'created_at' => $reservation['created_at'] ), 201 ); }
        $inserted = $wpdb->insert( $wpdb->prefix . 'sar_calls', array_merge( $values, array( 'id' => $id, 'application_id' => $application['id'], 'actor_id' => $actor, 'created_at' => $now, 'revision' => 1 ) ) );
        if ( ! $inserted || ! SAR_Applications::schedule_call_followup( $application['id'], $values['follow_up_at'] ) || ! self::audit( 'applications.call.create', $id ) || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::error(); }
        return new WP_REST_Response( array( 'id' => $id, 'revision' => 1, 'created_at' => $now ), 201 );
    }

    public static function update( $request ) {
        global $wpdb;
        $application = self::application( $request['id'], 'applications.manage' );
        if ( is_wp_error( $application ) ) { return $application; }
        if ( ! self::sensitive( $application ) ) { return self::forbidden(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $values = self::values( $request );
        if ( is_wp_error( $values ) ) { return $values; }
        $expected = (int) $request->get_param( 'revision' );
        if ( $expected < 1 || ! wp_is_uuid( (string) $request['call_id'] ) ) { return self::invalid(); }
        $calls = $wpdb->prefix . 'sar_calls';
        if ( false === SAR_Commands::begin() ) { return self::error(); }
        $old = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$calls} WHERE id = %s AND application_id = %s", $request['call_id'], $application['id'] ), ARRAY_A );
        if ( ! $old ) { SAR_Commands::rollback(); return self::not_found(); }
        if ( (int) $old['revision'] !== $expected ) { SAR_Commands::rollback(); return self::conflict(); }
        $changed = $wpdb->update( $calls, array_merge( $values, array( 'revision' => $expected + 1 ) ), array( 'id' => $old['id'], 'application_id' => $application['id'], 'revision' => $expected ) );
        if ( 1 !== $changed ) { SAR_Commands::rollback(); return self::conflict(); }
        $history = $wpdb->insert( $wpdb->prefix . 'sar_call_versions', array(
            'id' => wp_generate_uuid4(), 'call_id' => $old['id'], 'outcome' => $old['outcome'], 'note' => $old['note'],
            'contact' => $old['contact'], 'follow_up_at' => $old['follow_up_at'], 'revision' => $expected,
            'actor_id' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ),
        ) );
        if ( ! $history || ! SAR_Applications::schedule_call_followup( $application['id'], $values['follow_up_at'], $old['follow_up_at'] ) || ! self::audit( 'applications.call.update', $old['id'] ) || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::error(); }
        return rest_ensure_response( array( 'id' => $old['id'], 'revision' => $expected + 1 ) );
    }

    private static function audit( $action, $id ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => $action, 'entity_id' => $id, 'created_at' => current_time( 'mysql', true ) ) );
    }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Report or call not found.', 'Заявка или звонок не найдены.', 'Заявку або дзвінок не знайдено.' ), array( 'status' => 404 ) ); }
    private static function forbidden() { return new WP_Error( 'sar_forbidden', sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.', 'Недостатньо прав.' ), array( 'status' => 403 ) ); }
    private static function invalid() { return new WP_Error( 'sar_invalid_input', sar_control_text( 'Check call details.', 'Проверьте данные звонка.', 'Перевірте дані дзвінка.' ), array( 'status' => 400 ) ); }
    private static function conflict() { return new WP_Error( 'sar_conflict', sar_control_text( 'Call changed. Refresh page.', 'Звонок изменён. Обновите страницу.', 'Дзвінок змінено. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
    private static function error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save data.', 'Не удалось сохранить данные.', 'Не вдалося зберегти дані.' ), array( 'status' => 500 ) ); }
}
