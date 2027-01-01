<?php
/** Volunteers, arrival registration and search groups. */
defined( 'ABSPATH' ) || exit;

final class SAR_Personnel {
    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        $volunteers = $wpdb->prefix . 'sar_volunteers';
        $registrations = $wpdb->prefix . 'sar_registrations';
        $groups = $wpdb->prefix . 'sar_groups';
        $members = $wpdb->prefix . 'sar_group_members';
        dbDelta( "CREATE TABLE {$volunteers} (
            id varchar(36) NOT NULL,
            user_id bigint(20) unsigned DEFAULT NULL,
            full_name varchar(200) NOT NULL,
            callsign varchar(100) NOT NULL DEFAULT '',
            phone varchar(50) NOT NULL DEFAULT '',
            active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_id (user_id),
            KEY full_name (full_name)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$registrations} (
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            volunteer_id varchar(36) NOT NULL,
            status varchar(30) NOT NULL,
            transport varchar(100) NOT NULL DEFAULT '',
            seats_available int NOT NULL DEFAULT 0,
            notes text NOT NULL,
            arrived_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY search_volunteer (search_id,volunteer_id),
            KEY volunteer_id (volunteer_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$groups} (
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            callsign varchar(100) NOT NULL,
            leader_registration_id varchar(36) NOT NULL,
            members_revision int unsigned NOT NULL DEFAULT 1,
            status varchar(30) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY search_callsign (search_id,callsign)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$members} (
            group_id varchar(36) NOT NULL,
            registration_id varchar(36) NOT NULL,
            PRIMARY KEY  (group_id,registration_id),
            KEY registration_id (registration_id)
        ) {$collate};" );
    }

    public static function migrate_group_revision() {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_groups';
        if ( $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'members_revision'" ) ) { return true; }
        $previous = $wpdb->suppress_errors( true );
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN members_revision int unsigned NOT NULL DEFAULT 1" );
        $present = (bool) $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'members_revision'" );
        $wpdb->suppress_errors( $previous );
        return $present;
    }

    public static function register_routes() {
        $access = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/volunteers', array(
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'create_volunteer' ) ),
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'list_volunteers' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/volunteers/(?P<id>[a-fA-F0-9-]+)/account', array(
            'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'link_account' ),
        ) );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/registrations', array(
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'register_volunteer' ) ),
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'list_registrations' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/volunteer-candidates', array(
            'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'volunteer_candidates' ),
        ) );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/groups', array(
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'create_group' ) ),
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'list_groups' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/groups/(?P<id>[a-fA-F0-9-]+)/members', array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'update_group_members' ) ) );
    }

    public static function update_group_members( $request ) {
        global $wpdb;
        $groups = $wpdb->prefix . 'sar_groups'; $registrations = $wpdb->prefix . 'sar_registrations'; $members_table = $wpdb->prefix . 'sar_group_members';
        $group = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$groups} WHERE id=%s", $request['id'] ), ARRAY_A );
        if ( ! $group || is_wp_error( SAR_Searches::accessible( $group['search_id'], 'groups.manage' ) ) ) { return new WP_Error( 'sar_not_found', sar_control_text( 'Group not found.', 'Группа не найдена.', 'Групу не знайдено.' ), array( 'status' => 404 ) ); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $leader = (string) $request->get_param( 'leader_registration_id' ); $members = $request->get_param( 'registration_ids' );
        if ( ! wp_is_uuid( $leader ) || ! is_array( $members ) || ! count( $members ) || count( $members ) > 100 || ! in_array( $leader, $members, true ) ) { return self::invalid(); }
        $members = array_values( array_unique( $members ) );
        foreach ( $members as $member ) { if ( ! is_string( $member ) || ! wp_is_uuid( $member ) ) { return self::invalid(); } }
        $sql = "SELECT id FROM {$registrations} WHERE search_id=%s AND id IN (" . implode( ',', array_fill( 0, count( $members ), '%s' ) ) . ')';
        if ( count( $members ) !== count( $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( $group['search_id'] ), $members ) ) ) ) ) { return self::invalid(); }
        $revision = $request->get_param( 'members_revision' ) ?? $group['members_revision'];
        if ( ! is_numeric( $revision ) || (int) $revision != $revision || (int) $revision < 1 ) { return self::invalid(); }
        $next_revision = (int) $revision + 1;
        if ( ! self::begin() ) { return self::db_error(); }
        $updated = $wpdb->update( $groups, array( 'leader_registration_id' => $leader, 'members_revision' => $next_revision ), array( 'id' => $group['id'], 'status' => 'AT_HQ', 'members_revision' => (int) $revision ) );
        if ( false === $updated ) { self::rollback(); return self::db_error(); }
        if ( 1 !== $updated ) {
            self::rollback();
            return new WP_Error( 'sar_conflict', sar_control_text( 'Group roster or state changed. Open current roster.', 'Состав или состояние группы изменились. Откройте актуальный состав.', 'Склад або стан групи змінилися. Відкрийте актуальний склад.' ), array( 'status' => 409 ) );
        }
        if ( false === $wpdb->delete( $members_table, array( 'group_id' => $group['id'] ) ) ) { self::rollback(); return self::db_error(); }
        foreach ( $members as $member ) { if ( ! $wpdb->insert( $members_table, array( 'group_id' => $group['id'], 'registration_id' => $member ) ) ) { self::rollback(); return self::db_error(); } }
        if ( ! self::event( $group['search_id'], 'groups.members', sar_control_text( 'Roster updated ', 'Изменён состав группы ', 'Змінено склад групи ' ) . $group['callsign'], $group['id'] ) || ! self::commit() ) { self::rollback(); return self::db_error(); }
        return rest_ensure_response( array( 'id' => $group['id'], 'leader_registration_id' => $leader, 'member_ids' => $members, 'members_revision' => $next_revision ) );
    }

    public static function create_volunteer( $request ) {
        global $wpdb;
        if ( ! SAR_Permissions::allows( get_current_user_id(), 'volunteers.manage' ) ) { return self::forbidden(); }
        $name = sanitize_text_field( (string) $request->get_param( 'full_name' ) );
        $callsign = sanitize_text_field( (string) $request->get_param( 'callsign' ) );
        $phone = sanitize_text_field( (string) $request->get_param( 'phone' ) );
        $user_id = (int) $request->get_param( 'user_id' );
        if ( $user_id && ! SAR_Permissions::allows( get_current_user_id(), 'users.manage' ) ) { return self::forbidden(); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        if ( ! $name || mb_strlen( $name ) > 200 || mb_strlen( $callsign ) > 100 || mb_strlen( $phone ) > 50 || ( $user_id && ! get_user_by( 'id', $user_id ) ) ) { return self::invalid(); }
        $id = wp_generate_uuid4();
        if ( ! self::begin() ) { return self::db_error(); }
        $created = $wpdb->insert( $wpdb->prefix . 'sar_volunteers', array(
            'id' => $id, 'user_id' => $user_id ?: null, 'full_name' => $name, 'callsign' => $callsign,
            'phone' => $phone, 'active' => 1, 'created_at' => current_time( 'mysql', true ),
        ) );
        if ( ! $created || ! self::audit( 'volunteers.create', $id ) || ! self::commit() ) { self::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id, 'full_name' => $name, 'callsign' => $callsign ), 201 );
    }

    public static function list_volunteers( $request ) {
        global $wpdb;
        if ( ! SAR_Permissions::allows( get_current_user_id(), 'volunteers.manage' ) ) { return self::forbidden(); }
        $table = $wpdb->prefix . 'sar_volunteers';
        $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,user_id,full_name,callsign,phone,active FROM {$table} ORDER BY full_name,id LIMIT 50 OFFSET %d", ( $page - 1 ) * 50 ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    public static function link_account( $request ) {
        global $wpdb;
        $actor = get_current_user_id();
        if ( ! SAR_Permissions::allows( $actor, 'volunteers.manage' ) || ! SAR_Permissions::allows( $actor, 'users.manage' ) ) { return self::forbidden(); }
        if ( ! wp_is_uuid( (string) $request['id'] ) || ! $request->has_param( 'user_id' ) || ! $request->has_param( 'expected_user_id' ) ) { return self::invalid(); }
        $user = $request->get_param( 'user_id' ); $expected = $request->get_param( 'expected_user_id' );
        foreach ( array( $user, $expected ) as $value ) {
            if ( null !== $value && ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < 1 ) ) { return self::invalid(); }
        }
        $user = null === $user ? null : (int) $user; $expected = null === $expected ? null : (int) $expected;
        if ( null !== $user && ! get_user_by( 'id', $user ) ) { return self::invalid(); }
        $table = $wpdb->prefix . 'sar_volunteers';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id,user_id FROM {$table} WHERE id = %s", $request['id'] ), ARRAY_A );
        if ( ! $row ) { return new WP_Error( 'sar_not_found', sar_control_text( 'Volunteer not found.', 'Доброволец не найден.', 'Волонтера не знайдено.' ), array( 'status' => 404 ) ); }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $current = null === $row['user_id'] ? null : (int) $row['user_id'];
        if ( $current !== $expected ) { return new WP_Error( 'sar_conflict', sar_control_text( 'Account link changed. Refresh page.', 'Привязка изменилась. Обновите страницу.', 'Прив’язка змінилася. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
        if ( $current === $user ) { return rest_ensure_response( array( 'id' => $row['id'], 'user_id' => $user ) ); }
        if ( ! self::begin() ) { return self::db_error(); }
        $suppressed = $wpdb->suppress_errors( true );
        $updated = $wpdb->update( $table, array( 'user_id' => $user ), array( 'id' => $row['id'], 'user_id' => $expected ) );
        $wpdb->suppress_errors( $suppressed );
        if ( false === $updated ) {
            $duplicate = $user && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d", $user ) );
            self::rollback();
            return $duplicate ? new WP_Error( 'sar_conflict', sar_control_text( 'Account already linked to another volunteer.', 'Учётная запись уже привязана к другому добровольцу.', 'Обліковий запис уже прив’язано до іншого волонтера.' ), array( 'status' => 409 ) ) : self::db_error();
        }
        if ( 1 !== $updated ) { self::rollback(); return new WP_Error( 'sar_conflict', sar_control_text( 'Account link changed. Refresh page.', 'Привязка изменилась. Обновите страницу.', 'Прив’язка змінилася. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
        if ( ! self::audit( 'volunteers.account', $row['id'] ) || ! self::commit() ) { self::rollback(); return self::db_error(); }
        return rest_ensure_response( array( 'id' => $row['id'], 'user_id' => $user ) );
    }

    /** Search-scoped lookup exposes only the identity needed for registration. */
    public static function volunteer_candidates( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'volunteers.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        $query = $request->get_param( 'q' );
        if ( ! is_string( $query ) ) { return self::invalid(); }
        $query = trim( sanitize_text_field( $query ) );
        if ( mb_strlen( $query ) < 2 || mb_strlen( $query ) > 100 ) { return self::invalid(); }
        $like = '%' . $wpdb->esc_like( $query ) . '%';
        $volunteers = $wpdb->prefix . 'sar_volunteers'; $registrations = $wpdb->prefix . 'sar_registrations';
        $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
        $sql = "SELECT v.id,v.full_name,v.callsign FROM {$volunteers} v WHERE v.active = 1 AND (v.full_name LIKE %s OR v.callsign LIKE %s) AND NOT EXISTS (SELECT 1 FROM {$registrations} r WHERE r.search_id = %s AND r.volunteer_id = v.id) ORDER BY v.full_name,v.id LIMIT 50 OFFSET %d";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $like, $like, $search['id'], ( $page - 1 ) * 50 ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    public static function register_volunteer( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'volunteers.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $id = (string) $request->get_param( 'volunteer_id' );
        $volunteers = $wpdb->prefix . 'sar_volunteers';
        if ( ! wp_is_uuid( $id ) || ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$volunteers} WHERE id = %s AND active = 1", $id ) ) ) { return self::invalid(); }
        $transport = sanitize_text_field( (string) $request->get_param( 'transport' ) );
        $seats = (int) $request->get_param( 'seats_available' );
        if ( mb_strlen( $transport ) > 100 || $seats < 0 || $seats > 100 ) { return self::invalid(); }
        $registrations = $wpdb->prefix . 'sar_registrations';
        if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$registrations} WHERE search_id = %s AND volunteer_id = %s", $search['id'], $id ) ) ) {
            return new WP_Error( 'sar_conflict', sar_control_text( 'Participant already registered.', 'Участник уже зарегистрирован.', 'Учасника вже зареєстровано.' ), array( 'status' => 409 ) );
        }
        $registration = wp_generate_uuid4();
        if ( ! self::begin() ) { return self::db_error(); }
        $suppress = $wpdb->suppress_errors( true );
        $created = $wpdb->insert( $wpdb->prefix . 'sar_registrations', array(
            'id' => $registration, 'search_id' => $search['id'], 'volunteer_id' => $id, 'status' => 'ARRIVED',
            'transport' => $transport, 'seats_available' => $seats,
            'notes' => sanitize_textarea_field( (string) $request->get_param( 'notes' ) ), 'arrived_at' => current_time( 'mysql', true ),
        ) );
        $wpdb->suppress_errors( $suppress );
        if ( ! $created ) { self::rollback(); return new WP_Error( 'sar_conflict', sar_control_text( 'Could not register participant; possibly already registered.', 'Не удалось зарегистрировать участника; возможно, он уже зарегистрирован.', 'Не вдалося зареєструвати учасника; можливо, його вже зареєстровано.' ), array( 'status' => 409 ) ); }
        if ( ! self::event( $search['id'], 'volunteer.registered', sar_control_text( 'Participant registered', 'Зарегистрирован участник', 'Зареєстровано учасника' ), $registration ) || ! self::commit() ) { self::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $registration, 'volunteer_id' => $id, 'status' => 'ARRIVED' ), 201 );
    }

    public static function list_registrations( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'volunteers.manage' );
        if ( is_wp_error( $search ) ) { $search = SAR_Searches::accessible( $request['id'], 'groups.manage' ); }
        if ( is_wp_error( $search ) ) { return $search; }
        $r = $wpdb->prefix . 'sar_registrations'; $v = $wpdb->prefix . 'sar_volunteers';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.id,r.volunteer_id,r.status,r.transport,r.seats_available,r.notes,r.arrived_at,v.full_name,v.callsign,v.phone FROM {$r} r JOIN {$v} v ON v.id = r.volunteer_id WHERE r.search_id = %s ORDER BY r.arrived_at DESC LIMIT 500", $search['id'] ), ARRAY_A );
        return null === $rows ? self::db_error() : rest_ensure_response( $rows );
    }

    public static function create_group( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'groups.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $callsign = sanitize_text_field( (string) $request->get_param( 'callsign' ) );
        $leader = (string) $request->get_param( 'leader_registration_id' );
        $members = $request->get_param( 'registration_ids' );
        if ( ! $callsign || mb_strlen( $callsign ) > 100 || ! is_array( $members ) || count( $members ) > 100 || ! wp_is_uuid( $leader ) || ! in_array( $leader, $members, true ) ) { return self::invalid(); }
        $members = array_values( array_unique( $members ) );
        foreach ( $members as $member ) { if ( ! is_string( $member ) || ! wp_is_uuid( $member ) ) { return self::invalid(); } }
        $table = $wpdb->prefix . 'sar_registrations';
        $sql = "SELECT id FROM {$table} WHERE search_id = %s AND id IN (" . implode( ',', array_fill( 0, count( $members ), '%s' ) ) . ')';
        $valid = $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( $search['id'] ), $members ) ) );
        if ( count( $valid ) !== count( $members ) ) { return self::invalid(); }
        $groups = $wpdb->prefix . 'sar_groups';
        if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$groups} WHERE search_id = %s AND callsign = %s", $search['id'], $callsign ) ) ) {
            return new WP_Error( 'sar_conflict', sar_control_text( 'Call sign taken.', 'Позывной уже занят.', 'Позивний уже зайнятий.' ), array( 'status' => 409 ) );
        }
        $id = wp_generate_uuid4();
        if ( ! self::begin() ) { return self::db_error(); }
        $suppress = $wpdb->suppress_errors( true );
        $created = $wpdb->insert( $wpdb->prefix . 'sar_groups', array( 'id' => $id, 'search_id' => $search['id'], 'callsign' => $callsign, 'leader_registration_id' => $leader, 'status' => 'AT_HQ', 'created_at' => current_time( 'mysql', true ) ) );
        $wpdb->suppress_errors( $suppress );
        if ( ! $created ) { self::rollback(); return new WP_Error( 'sar_conflict', sar_control_text( 'Could not create group; call sign may be taken.', 'Не удалось создать группу; возможно, позывной уже занят.', 'Не вдалося створити групу; можливо, позивний уже зайнятий.' ), array( 'status' => 409 ) ); }
        foreach ( $members as $member ) {
            if ( ! $wpdb->insert( $wpdb->prefix . 'sar_group_members', array( 'group_id' => $id, 'registration_id' => $member ) ) ) { self::rollback(); return self::db_error(); }
        }
        if ( ! self::event( $search['id'], 'groups.create', sar_control_text( 'Group created ', 'Создана группа ', 'Створено групу ' ) . $callsign, $id ) || ! self::commit() ) { self::rollback(); return self::db_error(); }
        return new WP_REST_Response( array( 'id' => $id, 'callsign' => $callsign, 'status' => 'AT_HQ', 'member_ids' => $members ), 201 );
    }

    public static function list_groups( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'], 'groups.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        $groups = $wpdb->prefix . 'sar_groups'; $members = $wpdb->prefix . 'sar_group_members';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,callsign,leader_registration_id,members_revision,status,created_at FROM {$groups} WHERE search_id = %s ORDER BY created_at DESC LIMIT 500", $search['id'] ), ARRAY_A );
        if ( null === $rows ) { return self::db_error(); }
        $registrations = $wpdb->prefix . 'sar_registrations'; $volunteers = $wpdb->prefix . 'sar_volunteers';
        $deployments = $wpdb->prefix . 'sar_deployments'; $deployment_details = $wpdb->prefix . 'sar_deployment_details'; $tasks = $wpdb->prefix . 'sar_tasks';
        foreach ( $rows as &$row ) {
            $row['members'] = $wpdb->get_results( $wpdb->prepare( "SELECT r.id AS registration_id,v.full_name,v.callsign FROM {$members} m JOIN {$registrations} r ON r.id=m.registration_id JOIN {$volunteers} v ON v.id=r.volunteer_id WHERE m.group_id=%s ORDER BY v.full_name", $row['id'] ), ARRAY_A );
            if ( null === $row['members'] ) { return self::db_error(); }
            $row['member_ids'] = array_column( $row['members'], 'registration_id' );
            $row['active_deployment'] = $wpdb->get_row( $wpdb->prepare( "SELECT d.id,d.departed_at,d.expected_return_at,t.title AS task_title,u.display_name AS responsible_name FROM {$deployments} d LEFT JOIN {$deployment_details} x ON x.deployment_id=d.id LEFT JOIN {$tasks} t ON t.id=d.task_id LEFT JOIN {$wpdb->users} u ON u.ID=x.responsible_user_id WHERE d.group_id=%s AND d.returned_at IS NULL AND x.cancelled_at IS NULL ORDER BY d.departed_at DESC LIMIT 1", $row['id'] ), ARRAY_A );
            if ( $wpdb->last_error ) { return self::db_error(); }
            if ( $row['active_deployment'] ) { $row['active_deployment']['overdue'] = ! empty( $row['active_deployment']['expected_return_at'] ) && $row['active_deployment']['expected_return_at'] < current_time( 'mysql', true ); }
            $row['last_returned_at'] = $wpdb->get_var( $wpdb->prepare( "SELECT d.returned_at FROM {$deployments} d LEFT JOIN {$deployment_details} x ON x.deployment_id=d.id WHERE d.group_id=%s AND d.returned_at IS NOT NULL AND x.cancelled_at IS NULL ORDER BY d.returned_at DESC LIMIT 1", $row['id'] ) );
            if ( $wpdb->last_error ) { return self::db_error(); }
        }
        return rest_ensure_response( $rows );
    }

    private static function begin() { return false !== SAR_Commands::begin(); }
    private static function commit() { return false !== SAR_Commands::commit(); }
    private static function rollback() { SAR_Commands::rollback(); }
    private static function audit( $action, $id ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => $action, 'entity_id' => $id, 'created_at' => current_time( 'mysql', true ) ) );
    }
    private static function event( $search_id, $action, $message, $entity_id ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_timeline', array( 'id' => wp_generate_uuid4(), 'search_id' => $search_id, 'actor_id' => get_current_user_id(), 'event_type' => $action, 'message' => $message, 'created_at' => current_time( 'mysql', true ) ) ) && self::audit( $action, $entity_id );
    }
    private static function invalid() { return new WP_Error( 'sar_invalid_input', sar_control_text( 'Check entries and search roster.', 'Проверьте введённые данные и состав поиска.', 'Перевірте введені дані й склад пошуку.' ), array( 'status' => 400 ) ); }
    private static function forbidden() { return new WP_Error( 'sar_forbidden', sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.', 'Недостатньо прав.' ), array( 'status' => 403 ) ); }
    private static function db_error() { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save data.', 'Не удалось сохранить данные.', 'Не вдалося зберегти дані.' ), array( 'status' => 500 ) ); }
}
