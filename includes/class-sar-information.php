<?php
/** Witness reports, restricted to information workers on the search. */
defined( 'ABSPATH' ) || exit;

final class SAR_Information {
    public static function install() {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_leads';
        $actions = $wpdb->prefix . 'sar_lead_actions';
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            reporter_name varchar(200) NOT NULL DEFAULT '',
            reporter_contact varchar(200) NOT NULL DEFAULT '',
            description text NOT NULL,
            latitude decimal(10,7) DEFAULT NULL,
            longitude decimal(10,7) DEFAULT NULL,
            confidence int NOT NULL DEFAULT 3,
            status varchar(30) NOT NULL,
            revision int NOT NULL DEFAULT 1,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY search_id (search_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$actions} (
            id varchar(36) NOT NULL,
            lead_id varchar(36) NOT NULL,
            action varchar(50) NOT NULL,
            note text NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY lead_id (lead_id)
        ) {$collate};" );
    }

    public static function register_routes() {
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/leads', array(
            array( 'methods' => 'GET', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'listing' ) ),
            array( 'methods' => 'POST', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'create' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/leads/(?P<id>[a-fA-F0-9-]+)/status', array(
            'methods' => 'POST', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'status' ),
        ) );
        register_rest_route( 'sar-control/v1', '/leads/(?P<id>[a-fA-F0-9-]+)/actions', array(
            'methods' => 'GET', 'permission_callback' => array( 'SAR_Applications', 'has_access' ), 'callback' => array( __CLASS__, 'actions' ),
        ) );
    }

    private static function find( $id ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return self::not_found(); }
        $table = $wpdb->prefix . 'sar_leads';
        $lead = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A );
        if ( ! $lead || is_wp_error( SAR_Searches::accessible( $lead['search_id'], 'information.manage' ) ) ) { return self::not_found(); }
        return self::redact( $lead );
    }

    private static function redact( $lead ) {
        if ( is_wp_error( SAR_Searches::accessible( $lead['search_id'], 'searches.sensitive.read' ) ) ) {
            unset( $lead['reporter_name'], $lead['reporter_contact'] );
        }
        return $lead;
    }

    public static function listing( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'information.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        $table = $wpdb->prefix . 'sar_leads';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE search_id = %s ORDER BY created_at DESC, id DESC LIMIT 200", $search['id'] ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( array_map( array( __CLASS__, 'redact' ), $rows ) );
    }

    public static function create( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'information.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( $replay = SAR_Commands::replay( $request ) ) {
            $replay->set_data( self::redact( $replay->get_data() ) );
            return $replay;
        }
        $description = $request->get_param( 'description' );
        $name = $request->get_param( 'reporter_name' ) ?? '';
        $contact = $request->get_param( 'reporter_contact' ) ?? '';
        $confidence = $request->get_param( 'confidence' ) ?? 3;
        $location = $request->get_param( 'location' );
        if ( ! is_string( $description ) || mb_strlen( trim( $description ) ) < 2 || mb_strlen( $description ) > 10000 || ! is_string( $name ) || mb_strlen( $name ) > 200 || ! is_string( $contact ) || mb_strlen( $contact ) > 200 || ! is_numeric( $confidence ) || (int) $confidence != $confidence || $confidence < 1 || $confidence > 5 ) { return self::invalid(); }
        $lat = null; $lon = null;
        if ( null !== $location ) {
            if ( ! is_array( $location ) || ! isset( $location['latitude'], $location['longitude'] ) || ! is_numeric( $location['latitude'] ) || ! is_numeric( $location['longitude'] ) || $location['latitude'] < -90 || $location['latitude'] > 90 || $location['longitude'] < -180 || $location['longitude'] > 180 ) { return self::invalid(); }
            $lat = (float) $location['latitude']; $lon = (float) $location['longitude'];
        }
        $id = wp_generate_uuid4(); $now = current_time( 'mysql', true ); $actor = get_current_user_id();
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $reservation = SAR_Applications::reserve_submission( $request, 'leads.create:' . $search['id'], array( $description, $name, $contact, $confidence, $lat, $lon ), $id, $now );
        if ( is_wp_error( $reservation ) ) { return $reservation; }
        if ( is_array( $reservation ) ) { return new WP_REST_Response( self::find( $reservation['application_id'] ), 201 ); }
        $created = $wpdb->insert( $wpdb->prefix . 'sar_leads', array( 'id' => $id, 'search_id' => $search['id'], 'reporter_name' => sanitize_text_field( $name ), 'reporter_contact' => sanitize_text_field( $contact ), 'description' => sanitize_textarea_field( $description ), 'latitude' => $lat, 'longitude' => $lon, 'confidence' => (int) $confidence, 'status' => 'NEW', 'revision' => 1, 'created_by' => $actor, 'created_at' => $now ) );
        $action = $created && self::record( $id, $search['id'], 'lead.created', '', $actor, $now );
        if ( ! $action || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return new WP_REST_Response( self::find( $id ), 201 );
    }

    public static function status( $request ) {
        global $wpdb;
        $lead = self::find( $request['id'] );
        if ( is_wp_error( $lead ) ) { return $lead; }
        if ( $replay = SAR_Commands::replay( $request ) ) {
            // A role that permits editing leads need not permit reading their contacts.
            $replay->set_data( self::redact( $replay->get_data() ) );
            return $replay;
        }
        $status = $request->get_param( 'status' ); $revision = $request->get_param( 'revision' ); $note = $request->get_param( 'note' ) ?? '';
        if ( ! in_array( $status, array( 'NEW', 'NEEDS_VERIFICATION', 'VERIFYING', 'CONFIRMED', 'REFUTED', 'UNVERIFIED', 'CLOSED' ), true ) || ! is_numeric( $revision ) || (int) $revision != $revision || (int) $revision < 1 || ! is_string( $note ) || mb_strlen( $note ) > 10000 ) { return self::invalid(); }
        if ( false === SAR_Commands::begin() ) { return self::db_error(); }
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sar_leads SET status = %s, revision = revision + 1 WHERE id = %s AND revision = %d", $status, $lead['id'], (int) $revision ) );
        if ( false === $updated ) { SAR_Commands::rollback(); return self::db_error(); }
        if ( 0 === $updated ) { SAR_Commands::rollback(); return new WP_Error( 'sar_conflict', sar_control_text( 'Information changed. Refresh page.', 'Сведения изменены. Обновите страницу.', 'Відомості змінено. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
        $record = self::record( $lead['id'], $lead['search_id'], 'lead.status.' . $status, sanitize_textarea_field( $note ), get_current_user_id(), current_time( 'mysql', true ) );
        if ( ! $record || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::db_error(); }
        return rest_ensure_response( self::find( $lead['id'] ) );
    }

    public static function actions( $request ) {
        global $wpdb;
        $lead = self::find( $request['id'] );
        if ( is_wp_error( $lead ) ) { return $lead; }
        $table = $wpdb->prefix . 'sar_lead_actions';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE lead_id = %s ORDER BY created_at, id LIMIT 200", $lead['id'] ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    private static function record( $lead_id, $search_id, $action, $note, $actor, $now ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_lead_actions', array( 'id' => wp_generate_uuid4(), 'lead_id' => $lead_id, 'action' => $action, 'note' => $note, 'actor_id' => $actor, 'created_at' => $now ) )
            && $wpdb->insert( $wpdb->prefix . 'sar_timeline', array( 'id' => wp_generate_uuid4(), 'search_id' => $search_id, 'actor_id' => $actor, 'event_type' => $action, 'message' => sar_control_text( 'Witness details updated', 'Обновлены сведения свидетеля', 'Оновлено відомості свідка' ), 'created_at' => $now ) )
            && $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => $actor, 'action' => $action, 'entity_id' => $lead_id, 'created_at' => $now ) );
    }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Information not found.', 'Сведения не найдены.', 'Відомостей не знайдено.' ), array( 'status' => 404 ) ); }
    private static function invalid() { return new WP_Error( 'sar_invalid', sar_control_text( 'Check information.', 'Проверьте данные сведений.', 'Перевірте відомості.' ), array( 'status' => 400 ) ); }
    private static function db_error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save data.', 'Не удалось сохранить данные.', 'Не вдалося зберегти дані.' ), array( 'status' => 500 ) ); }
}
