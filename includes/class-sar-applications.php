<?php
/** Search intake storage and REST API. */
defined( 'ABSPATH' ) || exit;

final class SAR_Applications {
    const SUBMISSION_SCHEMA_VERSION = 1;
    public static function migrate_submissions() {
        global $wpdb;
        if ( (int) get_option( 'sar_submission_schema_version', 0 ) >= self::SUBMISSION_SCHEMA_VERSION ) { return true; }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'sar_submission_keys'; $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            user_id bigint(20) unsigned NOT NULL,
            request_key varchar(36) NOT NULL,
            request_hash varchar(64) NOT NULL,
            application_id varchar(36) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (user_id,request_key)
        ) {$collate};" );
        if ( false === $wpdb->query( "SELECT user_id,request_key,request_hash,application_id,created_at FROM {$table} LIMIT 0" ) ) { return false; }
        update_option( 'sar_submission_schema_version', self::SUBMISSION_SCHEMA_VERSION, false );
        return true;
    }

    /** Reserve inside the caller's transaction; duplicate reads happen after rollback. */
    public static function reserve_submission( $request, $scope, $values, $result_id, $now ) {
        global $wpdb;
        $key = (string) $request->get_header( 'idempotency-key' );
        if ( ! $key ) { return null; }
        if ( ! wp_is_uuid( $key ) ) { SAR_Commands::rollback(); return new WP_Error( 'sar_invalid_key', sar_control_text( 'Invalid retry key.', 'Некорректный ключ повторной отправки.', 'Некоректний ключ повторного надсилання.' ), array( 'status' => 400 ) ); }
        $hash = hash( 'sha256', wp_json_encode( array( $scope, $values ) ) );
        $table = $wpdb->prefix . 'sar_submission_keys'; $user = get_current_user_id();
        if ( SAR_Commands::active() ) {
            $existing = $wpdb->get_row( $wpdb->prepare( "SELECT request_hash,application_id,created_at FROM {$table} WHERE user_id=%d AND request_key=%s", $user, $key ), ARRAY_A );
            if ( $wpdb->last_error ) { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not verify retry.', 'Не удалось проверить повторную отправку.', 'Не вдалося перевірити повторне надсилання.' ), array( 'status' => 500 ) ); }
            return $existing && ! hash_equals( $existing['request_hash'], $hash ) ? SAR_Commands::key_conflict() : $existing;
        }
        $suppressed = $wpdb->suppress_errors( true );
        $inserted = $wpdb->insert( $table, array( 'user_id' => $user, 'request_key' => $key, 'request_hash' => $hash, 'application_id' => $result_id, 'created_at' => $now ) );
        $wpdb->suppress_errors( $suppressed );
        if ( $inserted ) { return null; }
        SAR_Commands::rollback();
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT request_hash,application_id,created_at FROM {$table} WHERE user_id=%d AND request_key=%s", $user, $key ), ARRAY_A );
        if ( ! $existing ) { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not verify retry.', 'Не удалось проверить повторную отправку.', 'Не вдалося перевірити повторне надсилання.' ), array( 'status' => 500 ) ); }
        if ( ! hash_equals( $existing['request_hash'], $hash ) ) { return new WP_Error( 'sar_key_conflict', sar_control_text( 'Data changed. Create a new submission.', 'Данные изменились. Создайте новую отправку.', 'Дані змінилися. Створіть нове надсилання.' ), array( 'status' => 409 ) ); }
        return $existing;
    }
    public static function install() {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        $applications = $wpdb->prefix . 'sar_applications';
        $history = $wpdb->prefix . 'sar_application_history';
        $audit = $wpdb->prefix . 'sar_audit';
        dbDelta( "CREATE TABLE {$applications} (
            id varchar(36) NOT NULL,
            region_id varchar(36) NOT NULL DEFAULT '',
            status varchar(50) NOT NULL DEFAULT 'NEW',
            missing_name varchar(200) NOT NULL,
            applicant_name varchar(200) NOT NULL,
            applicant_phone varchar(50) NOT NULL,
            circumstances longtext NOT NULL,
            assigned_to_id bigint(20) unsigned DEFAULT NULL,
            next_action varchar(500) NOT NULL DEFAULT '',
            next_action_due_at datetime DEFAULT NULL,
            urgency varchar(20) NOT NULL DEFAULT 'normal',
            work_revision int unsigned NOT NULL DEFAULT 1,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY region_status (region_id,status),
            KEY created_at (created_at)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$history} (
            id varchar(36) NOT NULL,
            application_id varchar(36) NOT NULL,
            status varchar(50) NOT NULL,
            previous_status varchar(50) NOT NULL DEFAULT '',
            comment text NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY application_id (application_id)
        ) {$collate};" );
        dbDelta( "CREATE TABLE {$audit} (
            id varchar(36) NOT NULL,
            actor_id bigint(20) unsigned NOT NULL,
            action varchar(100) NOT NULL,
            entity_id varchar(36) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY entity_id (entity_id),
            KEY created_at (created_at)
        ) {$collate};" );
    }

    public static function register_routes() {
        register_rest_route( 'sar-control/v1', '/applications', array(
            array(
                'methods' => 'GET',
                'permission_callback' => array( __CLASS__, 'has_access' ),
                'callback' => array( __CLASS__, 'listing' ),
            ),
            array(
                'methods' => 'POST',
                'permission_callback' => array( __CLASS__, 'has_access' ),
                'callback' => array( __CLASS__, 'create' ),
            ),
        ) );
        register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/status', array(
            'methods' => 'POST',
            'permission_callback' => array( __CLASS__, 'has_access' ),
            'callback' => array( __CLASS__, 'change_status' ),
        ) );
        register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/history', array(
            'methods' => 'GET',
            'permission_callback' => array( __CLASS__, 'has_access' ),
            'callback' => array( __CLASS__, 'history' ),
        ) );
        register_rest_route( 'sar-control/v1', '/applications/(?P<id>[a-fA-F0-9-]+)/work', array(
            'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'has_access' ), 'callback' => array( __CLASS__, 'update_work' ),
        ) );
        register_rest_route( 'sar-control/v1', '/application-assignees', array(
            'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'has_access' ), 'callback' => array( __CLASS__, 'assignees' ),
        ) );
        register_rest_route( 'sar-control/v1', '/applications/draft-access', array(
            'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'has_access' ), 'callback' => array( __CLASS__, 'draft_access' ),
        ) );
    }

    public static function draft_access( $request ) {
        global $wpdb;
        $region = (string) $request->get_param( 'region_id' );
        if ( ( $region && ! wp_is_uuid( $region ) ) || ! SAR_Permissions::allows( get_current_user_id(), 'applications.create', array( 'region' => $region ) ) ) { return new WP_Error( 'sar_not_found', sar_control_text( 'Draft unavailable.', 'Черновик недоступен.', 'Чернетка недоступна.' ), array( 'status' => 404 ) ); }
        if ( $region && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sar_regions WHERE id=%s", $region ) ) ) { return new WP_Error( 'sar_not_found', sar_control_text( 'Draft unavailable.', 'Черновик недоступен.', 'Чернетка недоступна.' ), array( 'status' => 404 ) ); }
        return rest_ensure_response( array( 'allowed' => true ) );
    }

    public static function has_access() {
        return current_user_can( 'sar_access' );
    }

    public static function create( $request ) {
        global $wpdb;
        $region = sanitize_text_field( (string) $request->get_param( 'region_id' ) );
        if ( $region && ! wp_is_uuid( $region ) ) {
            return new WP_Error( 'sar_invalid_region', sar_control_text( 'Invalid region ID.', 'Некорректный идентификатор региона.', 'Некоректний ідентифікатор регіону.' ), array( 'status' => 400 ) );
        }
        if ( ! SAR_Permissions::allows( get_current_user_id(), 'applications.create', array( 'region' => $region ) ) ) {
            return new WP_Error( 'sar_forbidden', sar_control_text( 'Cannot create reports.', 'Нет доступа к созданию заявки.', 'Немає доступу до створення заявки.' ), array( 'status' => 403 ) );
        }
        if ( $region ) {
            $table = $wpdb->prefix . 'sar_regions';
            if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %s", $region ) ) ) {
                return new WP_Error( 'sar_invalid_region', sar_control_text( 'Region not found.', 'Регион не найден.', 'Регіон не знайдено.' ), array( 'status' => 400 ) );
            }
        }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $details = SAR_Details::validate( $request );
        if ( is_wp_error( $details ) ) { return $details; }
        $missing = sanitize_text_field( (string) $request->get_param( 'missing_name' ) );
        $applicant = sanitize_text_field( (string) $request->get_param( 'applicant_name' ) );
        $phone = sanitize_text_field( (string) $request->get_param( 'applicant_phone' ) );
        $circumstances = sanitize_textarea_field( (string) $request->get_param( 'circumstances' ) );
        if ( ! $missing || ! $applicant || ! $phone || mb_strlen( $missing ) > 200 || mb_strlen( $applicant ) > 200 || mb_strlen( $phone ) > 50 || mb_strlen( $circumstances ) > 10000 ) {
            return new WP_Error( 'sar_invalid_application', sar_control_text( 'Enter missing person name, caller and phone.', 'Укажите имя пропавшего, заявителя и телефон.', 'Вкажіть імена зниклої особи й заявника та номер телефону.' ), array( 'status' => 400 ) );
        }
        $id = wp_generate_uuid4();
        $now = current_time( 'mysql', true );
        $actor = get_current_user_id();
        $request_key = (string) $request->get_header( 'idempotency-key' );
        if ( $request_key && ! wp_is_uuid( $request_key ) ) { return new WP_Error( 'sar_invalid_key', sar_control_text( 'Invalid retry key.', 'Некорректный ключ повторной отправки.', 'Некоректний ключ повторного надсилання.' ), array( 'status' => 400 ) ); }
        if ( $request_key && ! self::migrate_submissions() ) { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not prepare save.', 'Не удалось подготовить сохранение.', 'Не вдалося підготувати збереження.' ), array( 'status' => 500 ) ); }
        if ( false === SAR_Commands::begin() ) {
            return new WP_Error( 'sar_database_error', sar_control_text( 'Could not start saving report.', 'Не удалось начать сохранение заявки.', 'Не вдалося почати збереження заявки.' ), array( 'status' => 500 ) );
        }
        $reservation = self::reserve_submission( $request, 'applications.create', array( $region, $missing, $applicant, $phone, $circumstances, $details ), $id, $now );
        if ( is_wp_error( $reservation ) ) { return $reservation; }
        if ( is_array( $reservation ) ) { return new WP_REST_Response( array( 'id' => $reservation['application_id'], 'status' => 'NEW' ), 201 ); }
        $created = $wpdb->insert( $wpdb->prefix . 'sar_applications', array(
            'id' => $id, 'region_id' => $region, 'status' => 'NEW', 'missing_name' => $missing,
            'applicant_name' => $applicant, 'applicant_phone' => $phone,
            'circumstances' => $circumstances,
            'created_by' => $actor, 'created_at' => $now,
        ) );
        $detail_saved = $created && SAR_Details::insert( $id, $details );
        $history = $detail_saved && $wpdb->insert( $wpdb->prefix . 'sar_application_history', array(
            'id' => wp_generate_uuid4(), 'application_id' => $id, 'status' => 'NEW', 'previous_status' => '', 'comment' => sar_control_text( 'Report registered', 'Заявка зарегистрирована', 'Заявку зареєстровано' ), 'actor_id' => $actor, 'created_at' => $now,
        ) );
        $audit = $history && $wpdb->insert( $wpdb->prefix . 'sar_audit', array(
            'id' => wp_generate_uuid4(), 'actor_id' => $actor, 'action' => 'applications.create', 'entity_id' => $id, 'created_at' => $now,
        ) );
        if ( ! $audit || false === SAR_Commands::commit() ) {
            SAR_Commands::rollback();
            return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save report.', 'Не удалось сохранить заявку.', 'Не вдалося зберегти заявку.' ), array( 'status' => 500 ) );
        }
        return new WP_REST_Response( array( 'id' => $id, 'status' => 'NEW' ), 201 );
    }

    public static function listing( $request ) {
        global $wpdb;
        $user = get_current_user_id();
        $regions = array();
        $global = false;
        foreach ( SAR_Permissions::bindings( $user ) as $binding ) {
            if ( SAR_Permissions::matches( $binding, 'applications.read' ) && 'global' === $binding['scope_type'] ) {
                $global = true;
            } elseif ( 'region' === $binding['scope_type'] && SAR_Permissions::matches( $binding, 'applications.read', array( 'region' => $binding['scope_id'] ) ) ) {
                $regions[] = $binding['scope_id'];
            }
        }
        if ( ! $global && ! $regions ) {
            return new WP_Error( 'sar_forbidden', sar_control_text( 'Report access denied.', 'Нет доступа к заявкам.', 'Немає доступу до заявок.' ), array( 'status' => 403 ) );
        }
        $table = $wpdb->prefix . 'sar_applications';
        $page = max( 1, min( 10000, (int) $request->get_param( 'page' ) ) );
        $offset = ( $page - 1 ) * 50;
        $sql = "SELECT * FROM {$table}";
        $args = array(); $conditions = array();
        if ( ! $global ) {
            $conditions[] = 'region_id IN (' . implode( ',', array_fill( 0, count( $regions ), '%s' ) ) . ')';
            $args = $regions;
        }
        $queue = sanitize_key( (string) $request->get_param( 'queue' ) );
        $open = "status IN ('NEW','CALLBACK_REQUIRED','INFO_COLLECTION','VERIFICATION','ACCEPTED')";
        if ( 'new' === $queue ) { $conditions[] = "status = 'NEW'"; }
        elseif ( 'callback' === $queue ) { $conditions[] = "status = 'CALLBACK_REQUIRED'"; }
        elseif ( 'open' === $queue ) { $conditions[] = $open; }
        elseif ( 'unassigned' === $queue ) { $conditions[] = 'assigned_to_id IS NULL AND ' . $open; }
        elseif ( 'mine' === $queue ) { $conditions[] = 'assigned_to_id = %d AND ' . $open; $args[] = $user; }
        elseif ( 'overdue' === $queue ) { $conditions[] = 'next_action_due_at < %s AND ' . $open; $args[] = current_time( 'mysql', true ); }
        elseif ( '' !== $queue ) { return new WP_Error( 'sar_invalid_queue', sar_control_text( 'Unknown queue.', 'Неизвестная очередь.', 'Невідома черга.' ), array( 'status' => 400 ) ); }
        $region = sanitize_text_field( (string) $request->get_param( 'region_id' ) );
        if ( $region ) { if ( ! wp_is_uuid( $region ) ) { return new WP_Error( 'sar_invalid_region', sar_control_text( 'Invalid region.', 'Некорректный регион.', 'Некоректний регіон.' ), array( 'status' => 400 ) ); } $conditions[] = 'region_id = %s'; $args[] = $region; }
        $status = sanitize_text_field( (string) $request->get_param( 'status' ) );
        if ( $status ) { $conditions[] = 'status = %s'; $args[] = $status; }
        $query = sanitize_text_field( (string) $request->get_param( 'q' ) );
        if ( $query ) { if ( mb_strlen( $query ) > 100 ) { return new WP_Error( 'sar_invalid_query', sar_control_text( 'Query too long.', 'Слишком длинный поиск.', 'Пошуковий запит задовгий.' ), array( 'status' => 400 ) ); } $conditions[] = 'missing_name LIKE %s'; $args[] = '%' . $wpdb->esc_like( $query ) . '%'; }
        if ( $conditions ) { $sql .= ' WHERE ' . implode( ' AND ', $conditions ); }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 50 OFFSET %d';
        $args[] = $offset;
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
        if ( null === $rows ) {
            return new WP_Error( 'sar_database_error', sar_control_text( 'Could not load reports.', 'Не удалось загрузить заявки.', 'Не вдалося завантажити заявки.' ), array( 'status' => 500 ) );
        }
        foreach ( $rows as &$row ) {
            if ( ! SAR_Permissions::allows( $user, 'searches.sensitive.read', array( 'region' => $row['region_id'] ) ) ) {
                unset( $row['applicant_name'], $row['applicant_phone'], $row['circumstances'] );
            }
        }
        return rest_ensure_response( $rows );
    }

    private static function authorized_application( $id, $permission ) {
        global $wpdb;
        if ( ! wp_is_uuid( $id ) ) {
            return new WP_Error( 'sar_not_found', sar_control_text( 'Report not found.', 'Заявка не найдена.', 'Заявку не знайдено.' ), array( 'status' => 404 ) );
        }
        $table = $wpdb->prefix . 'sar_applications';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, region_id, status FROM {$table} WHERE id = %s", $id ), ARRAY_A );
        if ( ! $row || ! SAR_Permissions::allows( get_current_user_id(), $permission, array( 'region' => $row['region_id'] ) ) ) {
            return new WP_Error( 'sar_not_found', sar_control_text( 'Report not found.', 'Заявка не найдена.', 'Заявку не знайдено.' ), array( 'status' => 404 ) );
        }
        return $row;
    }

    public static function history( $request ) {
        global $wpdb;
        $row = self::authorized_application( $request['id'], 'applications.read' );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        $table = $wpdb->prefix . 'sar_application_history';
        $history = $wpdb->get_results( $wpdb->prepare( "SELECT id, status, previous_status, comment, actor_id, created_at FROM {$table} WHERE application_id = %s ORDER BY created_at DESC, id DESC", $row['id'] ), ARRAY_A );
        if ( null === $history ) { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not load history.', 'Не удалось загрузить историю.', 'Не вдалося завантажити історію.' ), array( 'status' => 500 ) ); }
        if ( ! SAR_Permissions::allows( get_current_user_id(), 'searches.sensitive.read', array( 'region' => $row['region_id'] ) ) ) {
            foreach ( $history as &$item ) { unset( $item['comment'] ); }
        }
        return rest_ensure_response( $history );
    }

    public static function assignees( $request ) {
        global $wpdb;
        $region = sanitize_text_field( (string) $request->get_param( 'region_id' ) );
        if ( $region && ! wp_is_uuid( $region ) ) { return new WP_Error( 'sar_invalid_region', sar_control_text( 'Invalid region.', 'Некорректный регион.', 'Некоректний регіон.' ), array( 'status' => 400 ) ); }
        if ( ! SAR_Permissions::allows( get_current_user_id(), 'applications.manage', array( 'region' => $region ) ) ) { return new WP_Error( 'sar_forbidden', sar_control_text( 'Insufficient permissions.', 'Недостаточно прав.', 'Недостатньо прав.' ), array( 'status' => 403 ) ); }
        $table = $wpdb->prefix . 'sar_role_bindings';
        $ids = $wpdb->get_col( "SELECT DISTINCT user_id FROM {$table}" );
        $result = array();
        foreach ( $ids as $id ) {
            if ( ! SAR_Permissions::allows( (int) $id, 'applications.manage', array( 'region' => $region ) ) ) { continue; }
            $user = get_user_by( 'id', (int) $id );
            if ( $user ) { $result[] = array( 'id' => $user->ID, 'display_name' => $user->display_name ); }
        }
        usort( $result, static function ( $a, $b ) { return strcmp( $a['display_name'], $b['display_name'] ); } );
        return rest_ensure_response( $result );
    }

    /** Parse an explicit-offset datetime into UTC for database storage. */
    public static function utc_date( $value ) {
        if ( ! $value ) { return null; }
        if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) { return new WP_Error( 'sar_invalid_date', sar_control_text( 'Specify date with time zone.', 'Укажите дату с часовым поясом.', 'Вкажіть дату з часовим поясом.' ), array( 'status' => 400 ) ); }
        try {
            $date = new DateTimeImmutable( $value ); $errors = DateTimeImmutable::getLastErrors();
            if ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) { return new WP_Error( 'sar_invalid_date', sar_control_text( 'Invalid date.', 'Некорректная дата.', 'Некоректна дата.' ), array( 'status' => 400 ) ); }
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( Exception $e ) { return new WP_Error( 'sar_invalid_date', sar_control_text( 'Invalid date.', 'Некорректная дата.', 'Некоректна дата.' ), array( 'status' => 400 ) ); }
    }

    public static function update_work( $request ) {
        global $wpdb;
        $application = self::authorized_application( $request['id'], 'applications.manage' );
        if ( is_wp_error( $application ) ) { return $application; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $assignee = (int) $request->get_param( 'assigned_to_id' );
        $action = sanitize_text_field( (string) $request->get_param( 'next_action' ) );
        $urgency = sanitize_key( (string) $request->get_param( 'urgency' ) );
        $revision = (int) $request->get_param( 'work_revision' );
        $due = self::utc_date( $request->get_param( 'next_action_due_at' ) );
        if ( is_wp_error( $due ) ) { return $due; }
        if ( $revision < 1 || mb_strlen( $action ) > 500 || ! in_array( $urgency, array( 'low', 'normal', 'urgent' ), true ) || ( $due && ! $action ) ) { return new WP_Error( 'sar_invalid_work', sar_control_text( 'Check follow-up details.', 'Проверьте данные рабочего действия.', 'Перевірте дані наступної дії.' ), array( 'status' => 400 ) ); }
        if ( $assignee && ( ! get_user_by( 'id', $assignee ) || ! SAR_Permissions::allows( $assignee, 'applications.manage', array( 'region' => $application['region_id'] ) ) ) ) { return new WP_Error( 'sar_invalid_assignee', sar_control_text( 'Staff member lacks report access in this region.', 'Сотрудник не имеет доступа к заявкам этого региона.', 'Співробітник не має доступу до заявок цього регіону.' ), array( 'status' => 400 ) ); }
        if ( false === SAR_Commands::begin() ) { return new WP_Error( 'sar_database_error', sar_control_text( 'Could not start saving.', 'Не удалось начать сохранение.', 'Не вдалося почати збереження.' ), array( 'status' => 500 ) ); }
        $before = $wpdb->get_row( $wpdb->prepare( "SELECT assigned_to_id FROM {$wpdb->prefix}sar_applications WHERE id = %s AND work_revision = %d", $application['id'], $revision ), ARRAY_A );
        $changed = $wpdb->update( $wpdb->prefix . 'sar_applications', array(
            'assigned_to_id' => $assignee ?: null, 'next_action' => $action, 'next_action_due_at' => $due,
            'urgency' => $urgency, 'work_revision' => $revision + 1,
        ), array( 'id' => $application['id'], 'work_revision' => $revision ) );
        if ( false === $changed ) { SAR_Commands::rollback(); return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save changes. Try again.', 'Не удалось сохранить рабочие данные. Попробуйте ещё раз.', 'Не вдалося зберегти робочі дані. Спробуйте ще раз.' ), array( 'status' => 500 ) ); }
        if ( 1 !== $changed ) { SAR_Commands::rollback(); return new WP_Error( 'sar_conflict', sar_control_text( 'Follow-up changed. Refresh page.', 'Рабочие данные изменены. Обновите страницу.', 'Робочі дані змінено. Оновіть сторінку.' ), array( 'status' => 409 ) ); }
        if ( ! $before || ( $assignee && (int) $before['assigned_to_id'] !== $assignee && ! SAR_Notifications::enqueue( $assignee, $application['id'], 'application.assigned', sar_control_text( 'Report assigned to you', 'Вам назначена заявка на обработку', 'Вам призначено заявку для опрацювання' ), 'assign:' . $application['id'] . ':' . $revision ) ) ) { SAR_Commands::rollback(); return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save notification.', 'Не удалось сохранить уведомление.', 'Не вдалося зберегти сповіщення.' ), array( 'status' => 500 ) ); }
        $audit = $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => 'applications.work.update', 'entity_id' => $application['id'], 'created_at' => current_time( 'mysql', true ) ) );
        if ( ! $audit || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save changes.', 'Не удалось сохранить рабочие данные.', 'Не вдалося зберегти робочі дані.' ), array( 'status' => 500 ) ); }
        return rest_ensure_response( array( 'id' => $application['id'], 'assigned_to_id' => $assignee ?: null, 'next_action' => $action, 'next_action_due_at' => $due, 'urgency' => $urgency, 'work_revision' => $revision + 1 ) );
    }

    /** Called within the call transaction; never replace an unrelated action. */
    public static function schedule_call_followup( $application_id, $new_due, $old_due = null ) {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_applications';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT assigned_to_id,next_action,next_action_due_at,work_revision FROM {$table} WHERE id = %s", $application_id ), ARRAY_A );
        if ( ! $row ) { return false; }
        $owns = sar_control_text( 'Follow-up call', 'Повторный звонок', 'Повторний дзвінок' ) === $row['next_action'] && $old_due && $old_due === $row['next_action_due_at'];
        if ( ! $owns && ( ! $new_due || '' !== $row['next_action'] ) ) { return true; }
        $action = $new_due ? sar_control_text( 'Follow-up call', 'Повторный звонок', 'Повторний дзвінок' ) : '';
        $changed = $wpdb->update( $table, array(
            'next_action' => $action, 'next_action_due_at' => $new_due,
            'assigned_to_id' => $row['assigned_to_id'] ?: ( $new_due ? get_current_user_id() : null ),
            'work_revision' => (int) $row['work_revision'] + 1,
        ), array( 'id' => $application_id, 'work_revision' => (int) $row['work_revision'] ) );
        return 1 === $changed;
    }

    public static function change_status( $request ) {
        global $wpdb;
        $row = self::authorized_application( $request['id'], 'applications.manage' );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $status = sanitize_text_field( (string) $request->get_param( 'status' ) );
        $allowed = array( 'NEW', 'CALLBACK_REQUIRED', 'INFO_COLLECTION', 'VERIFICATION', 'ACCEPTED', 'DECLINED', 'DUPLICATE', 'TRANSFERRED', 'CLOSED' );
        if ( ! in_array( $status, $allowed, true ) ) {
            return new WP_Error( 'sar_invalid_status', sar_control_text( 'Invalid report status.', 'Недопустимый статус заявки.', 'Неприпустимий статус заявки.' ), array( 'status' => 400 ) );
        }
        if ( 'CONVERTED_TO_SEARCH' === $row['status'] ) {
            return new WP_Error( 'sar_conflict', sar_control_text( 'Report status linked to search.', 'Статус заявки связан с поиском.', 'Статус заявки пов’язано з пошуком.' ), array( 'status' => 409 ) );
        }
        if ( $row['status'] === $status ) {
            return rest_ensure_response( array( 'id' => $row['id'], 'status' => $status ) );
        }
        if ( false === SAR_Commands::begin() ) {
            return new WP_Error( 'sar_database_error', sar_control_text( 'Could not start saving.', 'Не удалось начать сохранение.', 'Не вдалося почати збереження.' ), array( 'status' => 500 ) );
        }
        $changed = $wpdb->update( $wpdb->prefix . 'sar_applications', array( 'status' => $status ), array( 'id' => $row['id'], 'status' => $row['status'] ) );
        if ( 1 !== $changed ) {
            SAR_Commands::rollback();
            return new WP_Error( 'sar_conflict', sar_control_text( 'Report changed. Refresh page.', 'Заявка была изменена. Обновите страницу.', 'Заявку було змінено. Оновіть сторінку.' ), array( 'status' => 409 ) );
        }
        $actor = get_current_user_id();
        $now = current_time( 'mysql', true );
        $history = $wpdb->insert( $wpdb->prefix . 'sar_application_history', array(
            'id' => wp_generate_uuid4(), 'application_id' => $row['id'], 'status' => $status,
            'previous_status' => $row['status'], 'comment' => sanitize_textarea_field( (string) $request->get_param( 'comment' ) ),
            'actor_id' => $actor, 'created_at' => $now,
        ) );
        $audit = $history && $wpdb->insert( $wpdb->prefix . 'sar_audit', array(
            'id' => wp_generate_uuid4(), 'actor_id' => $actor, 'action' => 'applications.status.change', 'entity_id' => $row['id'], 'created_at' => $now,
        ) );
        if ( ! $audit || false === SAR_Commands::commit() ) {
            SAR_Commands::rollback();
            return new WP_Error( 'sar_database_error', sar_control_text( 'Could not save status.', 'Не удалось сохранить статус.', 'Не вдалося зберегти статус.' ), array( 'status' => 500 ) );
        }
        return rest_ensure_response( array( 'id' => $row['id'], 'status' => $status ) );
    }
}
