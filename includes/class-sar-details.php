<?php
/** Structured application details. */
defined( 'ABSPATH' ) || exit;

final class SAR_Details {
    public static function install() {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_application_details'; $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            application_id varchar(36) NOT NULL,
            missing_age int DEFAULT NULL,
            last_seen_at datetime DEFAULT NULL,
            last_known_location varchar(500) NOT NULL DEFAULT '',
            applicant_details longtext NOT NULL,
            missing_details longtext NOT NULL,
            circumstance_details longtext NOT NULL,
            services_details longtext NOT NULL,
            revision int unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY  (application_id)
        ) {$collate};" );
        // Preserve applications created by earlier development versions.
        $applications = $wpdb->prefix . 'sar_applications';
        $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (application_id,missing_age,last_seen_at,last_known_location,applicant_details,missing_details,circumstance_details,services_details,revision) SELECT a.id,NULL,NULL,%s,%s,%s,%s,%s,1 FROM {$applications} a WHERE NOT EXISTS (SELECT 1 FROM {$table} d WHERE d.application_id = a.id)", '', '{}', '{}', '{}', '{}' ) );
    }

    public static function register_routes() {
        $access = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)', array(
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'get' ) ),
            array( 'methods' => 'PUT', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'update' ) ),
        ) );
    }

    private static function schemas() {
        return array(
            'applicant_details' => array( 'additional_phone' => 50, 'relationship' => 200, 'address' => 500, 'contact_preference' => 100, 'comment' => 5000, 'personal_data_consent' => 'bool' ),
            'missing_details' => array( 'birth_date' => 30, 'sex' => 50, 'phone' => 50, 'address' => 500, 'workplace_or_school' => 300, 'transport' => 300, 'health' => 5000, 'behavior' => 5000, 'medication' => 2000, 'orientation_ability' => 1000, 'distinguishing_marks' => 2000, 'height_cm' => 'height', 'build' => 200, 'hair' => 300, 'clothing' => 2000, 'footwear' => 1000, 'belongings' => 2000 ),
            'circumstance_details' => array( 'last_seen_by' => 200, 'intended_route' => 2000, 'environment' => 'environment', 'possible_directions' => 2000, 'phone_available' => 'bool', 'vehicle_available' => 'bool', 'relatives_contact' => 2000 ),
            'services_details' => array( 'police_reported' => 'bool', 'police_unit' => 300, 'police_case_number' => 200, 'police_contact' => 300, 'other_services' => 3000, 'comment' => 5000 ),
        );
    }

    public static function validate( $request ) {
        $age = $request->get_param( 'missing_age' );
        if ( null !== $age && '' !== $age && ( ! is_numeric( $age ) || (string) (int) $age !== (string) $age || (int) $age < 0 || (int) $age > 130 ) ) { return self::invalid(); }
        $seen = SAR_Applications::utc_date( $request->get_param( 'last_seen_at' ) );
        if ( is_wp_error( $seen ) ) { return $seen; }
        $location = sanitize_text_field( (string) $request->get_param( 'last_known_location' ) );
        if ( mb_strlen( $location ) > 500 ) { return self::invalid(); }
        $data = array( 'missing_age' => null === $age || '' === $age ? null : (int) $age, 'last_seen_at' => $seen, 'last_known_location' => $location );
        foreach ( self::schemas() as $section => $schema ) {
            $input = $request->get_param( $section );
            if ( null === $input ) { $input = array(); }
            if ( ! is_array( $input ) || array_diff( array_keys( $input ), array_keys( $schema ) ) ) { return self::invalid(); }
            $clean = array();
            foreach ( $input as $key => $value ) {
                if ( null === $value ) { continue; }
                $type = $schema[ $key ];
                if ( 'bool' === $type ) { if ( ! is_bool( $value ) ) { return self::invalid(); } $clean[ $key ] = $value; }
                elseif ( 'height' === $type ) { if ( ! is_int( $value ) || $value < 30 || $value > 300 ) { return self::invalid(); } $clean[ $key ] = $value; }
                elseif ( 'environment' === $type ) { if ( ! is_string( $value ) || ! in_array( $value, array( 'city', 'forest', 'village', 'water', 'transport', 'mixed' ), true ) ) { return self::invalid(); } $clean[ $key ] = $value; }
                else { if ( ! is_string( $value ) || mb_strlen( $value ) > $type ) { return self::invalid(); } $clean[ $key ] = sanitize_textarea_field( $value ); }
            }
            $encoded = wp_json_encode( (object) $clean, JSON_UNESCAPED_UNICODE );
            if ( false === $encoded ) { return self::invalid(); }
            $data[ $section ] = $encoded;
        }
        return $data;
    }

    public static function insert( $id, $details ) {
        global $wpdb;
        $details = SAR_Vault::details( $details, $id, true );
        if ( ! $details ) { return false; }
        return $wpdb->insert( $wpdb->prefix . 'sar_application_details', array_merge( $details, array( 'application_id' => $id, 'revision' => 1 ) ) );
    }

    private static function authorized( $id, $permission ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return self::not_found(); }
        $table = $wpdb->prefix . 'sar_applications';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A );
        if ( ! $row || ! SAR_Permissions::allows( get_current_user_id(), $permission, array( 'region' => $row['region_id'] ) ) ) { return self::not_found(); }
        return $row;
    }

    public static function get( $request ) {
        global $wpdb;
        $row = self::authorized( $request['id'], 'applications.read' );
        if ( is_wp_error( $row ) ) { return $row; }
        $table = $wpdb->prefix . 'sar_application_details';
        $details = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE application_id = %s", $row['id'] ), ARRAY_A );
        if ( ! $details ) { return new WP_Error( 'sar_details_missing', sar_control_text( 'Report details unavailable.', 'Подробности заявки недоступны.', 'Подробиці заявки недоступні.' ), array( 'status' => 500 ) ); }
        $row['missing_age'] = null === $details['missing_age'] ? null : (int) $details['missing_age'];
        $row['details_revision'] = (int) $details['revision'];
        $scope = array( 'region' => $row['region_id'] );
        $row['permissions'] = array(
            'manage' => SAR_Permissions::allows( get_current_user_id(), 'applications.manage', $scope ),
            'sensitive' => SAR_Permissions::allows( get_current_user_id(), 'searches.sensitive.read', $scope ),
        );
        if ( SAR_Permissions::allows( get_current_user_id(), 'searches.sensitive.read', array( 'region' => $row['region_id'] ) ) ) {
            $row['last_seen_at'] = $details['last_seen_at']; $row['last_known_location'] = $details['last_known_location'];
            $details = SAR_Vault::details( $details, $row['id'], false );
            if ( ! $details ) { return self::error(); }
            foreach ( array_keys( self::schemas() ) as $section ) { $row[ $section ] = json_decode( $details[ $section ], true ); }
        } else {
            unset( $row['applicant_name'], $row['circumstances'] );
            if ( ! SAR_Permissions::allows( get_current_user_id(), 'applications.contact.read', $scope ) ) { unset( $row['applicant_phone'] ); }
        }
        return rest_ensure_response( $row );
    }

    public static function update( $request ) {
        global $wpdb;
        $row = self::authorized( $request['id'], 'applications.manage' );
        if ( is_wp_error( $row ) ) { return $row; }
        if ( ! SAR_Permissions::allows( get_current_user_id(), 'searches.sensitive.read', array( 'region' => $row['region_id'] ) ) ) { return new WP_Error( 'sar_forbidden', sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.', 'Недостатньо прав.' ), array( 'status' => 403 ) ); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $revision = (int) $request->get_param( 'details_revision' );
        $missing = sanitize_text_field( (string) $request->get_param( 'missing_name' ) );
        $applicant = sanitize_text_field( (string) $request->get_param( 'applicant_name' ) );
        $phone = sanitize_text_field( (string) $request->get_param( 'applicant_phone' ) );
        $circumstances = sanitize_textarea_field( (string) $request->get_param( 'circumstances' ) );
        if ( $revision < 1 || ! $missing || ! $applicant || ! $phone || mb_strlen( $missing ) > 200 || mb_strlen( $applicant ) > 200 || mb_strlen( $phone ) > 50 || mb_strlen( $circumstances ) > 10000 ) { return self::invalid(); }
        $details = self::validate( $request );
        if ( is_wp_error( $details ) ) { return $details; }
        if ( false === SAR_Commands::begin() ) { return self::error(); }
        $old = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}sar_application_details WHERE application_id=%s", $row['id'] ), ARRAY_A );
        $details = SAR_Vault::details( $details, $row['id'], true );
        if ( ! $details || ! $old || ! SAR_Vault::details( $old, $row['id'], false ) ) { SAR_Commands::rollback(); return self::error(); }
        $changed = $wpdb->update( $wpdb->prefix . 'sar_application_details', array_merge( $details, array( 'revision' => $revision + 1 ) ), array( 'application_id' => $row['id'], 'revision' => $revision ) );
        if ( false === $changed ) { SAR_Commands::rollback(); return self::error(); }
        if ( 1 !== $changed ) { SAR_Commands::rollback(); return new WP_Error( 'sar_conflict', sar_control_text( 'Record changed. Refresh page.', 'Карточка изменена. Обновите страницу.', 'Картку змінено. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
        $updated = $wpdb->update( $wpdb->prefix . 'sar_applications', array( 'missing_name' => $missing, 'applicant_name' => $applicant, 'applicant_phone' => $phone, 'circumstances' => $circumstances ), array( 'id' => $row['id'] ) );
        $audit = false !== $updated && $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => 'applications.update', 'entity_id' => $row['id'], 'created_at' => current_time( 'mysql', true ) ) );
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return self::error(); }
        return rest_ensure_response( array( 'id' => $row['id'], 'details_revision' => $revision + 1 ) );
    }

    private static function invalid() { return new WP_Error( 'sar_invalid_details', sar_control_text( 'Check report details.', 'Проверьте сведения заявки.', 'Перевірте відомості заявки.' ), array( 'status' => 400 ) ); }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'Report not found.', 'Заявка не найдена.', 'Заявку не знайдено.' ), array( 'status' => 404 ) ); }
    private static function error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save report.', 'Не удалось сохранить заявку.', 'Не вдалося зберегти заявку.' ), array( 'status' => 500 ) ); }
}
