<?php
/** Private search attachments, stored outside the web root. */
defined( 'ABSPATH' ) || exit;

final class SAR_Files {
    const MAX_BYTES = 10485760;

    public static function install() {
        global $wpdb;
        $table = $wpdb->prefix . 'sar_files'; $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            id varchar(36) NOT NULL,
            search_id varchar(36) NOT NULL,
            original_name varchar(255) NOT NULL,
            mime varchar(100) NOT NULL,
            access_level varchar(20) NOT NULL DEFAULT 'restricted',
            byte_size bigint(20) unsigned NOT NULL,
            sha256 varchar(64) NOT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY search_id (search_id)
        ) {$collate};" );
    }

    public static function register_routes() {
        $access = array( 'SAR_Applications', 'has_access' );
        register_rest_route( 'sar-control/v1', '/searches/(?P<id>[a-fA-F0-9-]+)/attachments', array(
            array( 'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'listing' ) ),
            array( 'methods' => 'POST', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'upload' ) ),
        ) );
        register_rest_route( 'sar-control/v1', '/attachments/(?P<id>[a-fA-F0-9-]+)/(?P<action>file|preview)', array(
            'methods' => 'GET', 'permission_callback' => $access, 'callback' => array( __CLASS__, 'download' ),
        ) );
    }

    /** The operator must configure a directory outside the entire web document root. */
    private static function root() {
        $configured = defined( 'SAR_CONTROL_PRIVATE_DIR' ) ? SAR_CONTROL_PRIVATE_DIR : get_option( 'sar_control_private_dir', '' );
        if ( ! is_string( $configured ) || ! $configured ) { return false; }
        $root = @realpath( $configured );
        $site = @realpath( ABSPATH );
        if ( ! $root || ! $site || ! is_dir( $root ) || ! is_readable( $root ) || ! is_writable( $root ) ) { return false; }
        $normalized = static function ( $path ) { return strtolower( str_replace( '\\', '/', rtrim( $path, '/\\' ) ) ); };
        $root_cmp = $normalized( $root );
        $web_roots = array( $site );
        if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && @realpath( $_SERVER['DOCUMENT_ROOT'] ) ) { $web_roots[] = realpath( $_SERVER['DOCUMENT_ROOT'] ); }
        foreach ( $web_roots as $web_root ) {
            $web_cmp = $normalized( $web_root );
            if ( $root_cmp === $web_cmp || str_starts_with( $root_cmp . '/', $web_cmp . '/' ) ) { return false; }
        }
        return $root;
    }

    public static function storage_status() { return false !== self::root(); }

    // Atomic replacement in the same directory. Retrying after a crash is safe.
    public static function rotate_file( $file, $version ) {
        $root = self::root();
        if ( ! $root || ! wp_is_uuid( $file['id'] ) || ! $version || $version !== SAR_Vault::version() ) { return false; }
        $path = $root . DIRECTORY_SEPARATOR . $file['id'];
        if ( is_link( $path ) || ! is_file( $path ) || filesize( $path ) > 15000000 ) { return false; }
        $raw = @file_get_contents( $path );
        $plain = SAR_Vault::open( $raw, 'file:' . $file['id'] );
        if ( false === $plain || strlen( $plain ) !== (int) $file['byte_size'] || ! hash_equals( $file['sha256'], hash( 'sha256', $plain ) ) ) { return false; }
        if ( str_starts_with( $raw, "SAR1:{$version}:" ) ) { return true; }
        unset( $raw );
        $next = SAR_Vault::seal( $plain, 'file:' . $file['id'] );
        if ( false === $next ) { return false; }
        $tmp = $path . '.' . bin2hex( random_bytes( 12 ) ) . '.tmp';
        $stream = @fopen( $tmp, 'xb' );
        if ( ! $stream ) { return false; }
        try {
            if ( ! @chmod( $tmp, 0600 ) || strlen( $next ) !== fwrite( $stream, $next ) || ! fflush( $stream ) ) { return false; }
            if ( ! fclose( $stream ) || ! hash_equals( hash( 'sha256', $next ), (string) @hash_file( 'sha256', $tmp ) ) ) { return false; }
            return @rename( $tmp, $path );
        } finally {
            if ( is_resource( $stream ) ) { fclose( $stream ); }
            if ( is_file( $tmp ) ) { @unlink( $tmp ); }
        }
    }

    private static function inspect( $source, $filename ) {
        if ( ! is_file( $source ) || is_link( $source ) || ! is_readable( $source ) ) { return self::invalid(); }
        $size = filesize( $source );
        $limit = max( 1, min( 10, (int) get_option( 'sar_upload_max_mib', 10 ) ) );
        if ( ! $size || $size > $limit * 1048576 ) { return new WP_Error( 'sar_file_size', sprintf( sar_control_text( 'File size must be from 1 byte to %d MiB.', 'Размер файла должен быть от 1 байта до %d МиБ.', 'Розмір файлу має бути від 1 байта до %d МіБ.' ), $limit ), array( 'status' => 413 ) ); }
        $name = sanitize_file_name( wp_basename( $filename ) );
        $ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        if ( ! $name || strlen( $name ) > 255 || ! function_exists( 'finfo_open' ) ) { return self::invalid(); }
        $finfo = finfo_open( FILEINFO_MIME_TYPE );
        if ( ! $finfo ) { return self::invalid(); }
        $mime = finfo_file( $finfo, $source ); finfo_close( $finfo );
        $allowed = array(
            'jpg' => array( 'image/jpeg' ), 'jpeg' => array( 'image/jpeg' ), 'png' => array( 'image/png' ),
            'webp' => array( 'image/webp' ), 'gif' => array( 'image/gif' ), 'pdf' => array( 'application/pdf' ),
            'txt' => array( 'text/plain' ), 'gpx' => array( 'text/xml', 'application/xml', 'text/plain' ),
        );
        if ( ! isset( $allowed[ $ext ] ) || ! in_array( $mime, $allowed[ $ext ], true ) ) { return self::invalid(); }
        if ( str_starts_with( $mime, 'image/' ) ) {
            $image = @getimagesize( $source );
            if ( ! $image || $image['mime'] !== $mime || $image[0] * $image[1] > 25000000 ) { return self::invalid(); }
        }
        return array( 'name' => $name, 'size' => $size, 'mime' => $mime );
    }

    public static function upload( $request ) {
        $search = SAR_Searches::accessible( (string) $request['id'], 'files.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( $replay = SAR_Commands::replay( $request ) ) { return $replay; }
        $files = $request->get_file_params();
        $file = isset( $files['file'] ) ? $files['file'] : null;
        if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'], $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) { return self::invalid(); }
        return self::store( (string) $request['id'], $file['tmp_name'], (string) $file['name'], (string) ( $request->get_param( 'access_level' ) ?: 'restricted' ) );
    }

    /** Shared storage implementation; HTTP callers must pass upload()'s is_uploaded_file check. */
    public static function store( $search_id, $source, $filename, $access_level = 'restricted' ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $search_id, 'files.manage' );
        if ( is_wp_error( $search ) ) { return $search; }
        if ( ! in_array( $access_level, array( 'restricted', 'team' ), true ) ) { return self::invalid(); }
        $root = self::root();
        if ( ! $root ) { return new WP_Error( 'sar_storage_unavailable', sar_control_text( 'Private storage not configured.', 'Закрытое хранилище не настроено.', 'Закрите сховище не налаштовано.' ), array( 'status' => 503 ) ); }
        $file = self::inspect( $source, $filename );
        if ( is_wp_error( $file ) ) { return $file; }
        $id = wp_generate_uuid4(); $destination = $root . DIRECTORY_SEPARATOR . $id;
        $input = @fopen( $source, 'rb' ); $output = @fopen( $destination, 'xb' );
        if ( ! $input || ! $output ) {
            if ( $input ) { fclose( $input ); } if ( $output ) { fclose( $output ); @unlink( $destination ); }
            return self::error();
        }
        if ( ! @chmod( $destination, 0600 ) ) { fclose( $input ); fclose( $output ); @unlink( $destination ); return self::error(); }
        $plain = stream_get_contents( $input, $file['size'] + 1 );
        fclose( $input );
        $payload = SAR_Vault::seal( $plain, 'file:' . $id );
        $ok = false !== $payload && strlen( $payload ) === fwrite( $output, $payload );
        if ( ! fclose( $output ) || ! $ok ) { @unlink( $destination ); return self::error(); }
        $copied = strlen( $plain );
        $digest = hash( 'sha256', $plain );
        if ( $copied !== $file['size'] || ! $digest ) { @unlink( $destination ); return self::error(); }
        SAR_Commands::on_rollback( static function () use ( $destination ) { @unlink( $destination ); } );
        if ( false === SAR_Commands::begin() ) { @unlink( $destination ); return self::error(); }
        $now = current_time( 'mysql', true ); $actor = get_current_user_id();
        $row = $wpdb->insert( $wpdb->prefix . 'sar_files', array( 'id' => $id, 'search_id' => $search['id'], 'original_name' => $file['name'], 'mime' => $file['mime'], 'access_level' => $access_level, 'byte_size' => $copied, 'sha256' => $digest, 'created_by' => $actor, 'created_at' => $now ) );
        $timeline = $row && $wpdb->insert( $wpdb->prefix . 'sar_timeline', array( 'id' => wp_generate_uuid4(), 'search_id' => $search['id'], 'actor_id' => $actor, 'event_type' => 'files.upload', 'message' => sar_control_text( 'File added', 'Добавлен файл', 'Додано файл' ), 'created_at' => $now ) );
        if ( ! $timeline || ! self::audit( 'files.upload', $id ) || false === SAR_Commands::commit() ) { SAR_Commands::rollback(); @unlink( $destination ); return self::error(); }
        return new WP_REST_Response( array( 'id' => $id, 'name' => $file['name'], 'media_type' => $file['mime'], 'access_level' => $access_level, 'byte_size' => $copied, 'sha256' => $digest, 'created_at' => $now ), 201 );
    }

    public static function listing( $request ) {
        global $wpdb;
        $search = SAR_Searches::accessible( $request['id'] );
        if ( is_wp_error( $search ) ) { return $search; }
        $table = $wpdb->prefix . 'sar_files';
        $sensitive = SAR_Permissions::allows( get_current_user_id(), 'searches.sensitive.read', array( 'search' => $search['id'], 'region' => $search['region_id'] ) );
        $sql = "SELECT id,original_name AS name,mime AS media_type,access_level,byte_size,sha256,created_at FROM {$table} WHERE search_id = %s";
        if ( ! $sensitive ) { $sql .= " AND access_level = 'team'"; }
        $rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY created_at DESC,id DESC LIMIT 200', $search['id'] ), ARRAY_A );
        return null === $rows ? self::error() : rest_ensure_response( $rows );
    }

    private static function readable( $id, $action ) {
        global $wpdb;
        if ( ! wp_is_uuid( (string) $id ) ) { return self::not_found(); }
        $table = $wpdb->prefix . 'sar_files';
        $file = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A );
        $search = $file ? SAR_Searches::accessible( $file['search_id'] ) : null;
        if ( ! $file || ! $search || is_wp_error( $search ) ) { return self::not_found(); }
        if ( 'team' !== $file['access_level'] && ! SAR_Permissions::allows( get_current_user_id(), 'searches.sensitive.read', array( 'search' => $search['id'], 'region' => $search['region_id'] ) ) ) { return self::not_found(); }
        if ( 'preview' === $action && ! in_array( $file['mime'], array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) { return self::not_found(); }
        $root = self::root();
        if ( ! $root ) { return new WP_Error( 'sar_storage_unavailable', sar_control_text( 'Private storage not configured.', 'Закрытое хранилище не настроено.', 'Закрите сховище не налаштовано.' ), array( 'status' => 503 ) ); }
        $path = $root . DIRECTORY_SEPARATOR . $file['id'];
        if ( ! is_file( $path ) || is_link( $path ) || ! is_readable( $path ) ) { return self::not_found(); }
        return $file;
    }

    public static function download( $request ) {
        $file = self::readable( $request['id'], $request['action'] );
        if ( is_wp_error( $file ) ) { return $file; }
        if ( ! self::audit( 'files.' . $request['action'], $file['id'] ) ) { return self::error(); }
        $response = rest_ensure_response( array( '_sar_private_file' => $file['id'] ) );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public static function serve( $served, $result, $request, $server ) {
        if ( $served || ! preg_match( '#^/sar-control/v1/attachments/([a-fA-F0-9-]+)/(file|preview)$#', $request->get_route(), $match ) || is_wp_error( $result ) || 200 !== $result->get_status() ) { return $served; }
        $file = self::readable( $match[1], $match[2] );
        if ( is_wp_error( $file ) ) { status_header( 404 ); return true; }
        $root = self::root(); $path = $root . DIRECTORY_SEPARATOR . $file['id'];
        $plain = SAR_Vault::open( @file_get_contents( $path, false, null, 0, 15000000 ), 'file:' . $file['id'] );
        if ( false === $plain || strlen( $plain ) !== (int) $file['byte_size'] || ! hash_equals( $file['sha256'], hash( 'sha256', $plain ) ) ) { status_header( 503 ); return true; }
        $server->send_header( 'Content-Type', $file['mime'] );
        $server->send_header( 'Content-Length', (string) $file['byte_size'] );
        $server->send_header( 'Content-Disposition', ( 'preview' === $match[2] ? 'inline' : 'attachment' ) . "; filename=\"attachment\"; filename*=UTF-8''" . rawurlencode( $file['original_name'] ) );
        $server->send_header( 'X-Content-Type-Options', 'nosniff' );
        $server->send_header( 'Content-Security-Policy', "default-src 'none'; sandbox" );
        $server->send_header( 'Cache-Control', 'private, no-store, max-age=0' );
        echo $plain;
        return true;
    }

    private static function audit( $action, $id ) {
        global $wpdb;
        return $wpdb->insert( $wpdb->prefix . 'sar_audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => $action, 'entity_id' => $id, 'created_at' => current_time( 'mysql', true ) ) );
    }
    private static function invalid() { return new WP_Error( 'sar_invalid_file', sar_control_text( 'Unsupported or corrupt file.', 'Файл не поддерживается или повреждён.', 'Файл не підтримується або пошкоджений.' ), array( 'status' => 400 ) ); }
    private static function not_found() { return new WP_Error( 'sar_not_found', sar_control_text( 'File not found.', 'Файл не найден.', 'Файл не знайдено.' ), array( 'status' => 404 ) ); }
    private static function error() { return new WP_Error( 'sar_file_error', sar_control_text( 'Could not save file.', 'Не удалось сохранить файл.', 'Не вдалося зберегти файл.' ), array( 'status' => 500 ) ); }
}
