<?php
/** Disposable SQLite adapter for the production migration and retention methods. */
if ( 'cli' !== PHP_SAPI ) { exit; }
require __DIR__ . '/vault.php';
$options = array();
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
require dirname( __DIR__ ) . '/includes/class-sar-retention.php';
class SAR_Security { public static function allowed() { return true; } }
function current_time() { return gmdate( 'Y-m-d H:i:s' ); }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function get_current_user_id() { return 1; }
$wpdb = new class {
    public $prefix = 'wp_';
    public $last_error = '';
    public $db;
    public function __construct() { $this->db = new PDO( 'sqlite::memory:' ); }
    public function query( $sql ) { return $this->db->exec( 'START TRANSACTION' === $sql ? 'BEGIN' : $sql ); }
    public function prepare( $sql, ...$args ) { return sprintf( $sql, ...array_map( array( $this->db, 'quote' ), $args ) ); }
    public function get_results( $sql ) { return $this->db->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
    public function get_col( $sql ) { return $this->db->query( $sql )->fetchAll( PDO::FETCH_COLUMN ); }
    public function get_row( $sql ) { return $this->get_results( $sql )[0]; }
    public function update( $table, $data, $ids ) {
        $parts = static fn( $a ) => array_map( static fn( $k ) => "$k=?", array_keys( $a ) );
        $q = $this->db->prepare( "UPDATE $table SET " . implode( ',', $parts( $data ) ) . ' WHERE ' . implode( ' AND ', $parts( $ids ) ) );
        $q->execute( array_merge( array_values( $data ), array_values( $ids ) ) );
        return $q->rowCount();
    }
    public function insert( $table, $data ) {
        $q = $this->db->prepare( "INSERT INTO $table VALUES (?,?,?,?,?)" );
        $q->execute( array_values( $data ) );
        return $q->rowCount();
    }
};
$wpdb->query( "CREATE TABLE wp_sar_access_lock(id,revision);
INSERT INTO wp_sar_access_lock VALUES (1,1);
CREATE TABLE wp_sar_application_details(application_id TEXT,applicant_details,missing_details,circumstance_details,services_details,revision INTEGER);
CREATE TABLE wp_sar_files(id TEXT,byte_size INTEGER,sha256 TEXT);
CREATE TABLE wp_sar_commands(user_id TEXT,request_key TEXT,result_body);
CREATE TABLE wp_sar_applications(id TEXT,status,applicant_name,applicant_phone);
CREATE TABLE wp_sar_searches(application_id TEXT);
CREATE TABLE wp_sar_application_history(application_id TEXT,status,created_at);
CREATE TABLE wp_sar_calls(application_id TEXT,created_at);
CREATE TABLE wp_sar_audit(id,actor_id,action,entity_id,created_at);
INSERT INTO wp_sar_searches VALUES ('2');
INSERT INTO wp_sar_application_history VALUES ('1','CLOSED','2000-01-01'),('2','CLOSED','2000-01-01'),('3','CLOSED','2000-01-01');
INSERT INTO wp_sar_applications VALUES ('1','CLOSED','Demo','123'),('2','CLOSED','Demo','123'),('3','NEW','Demo','123');" );
for ( $i = 1; $i <= 23; ++$i ) {
    $wpdb->query( "INSERT INTO wp_sar_application_details VALUES ('$i','{}','{}','{}','{}',1);
                   INSERT INTO wp_sar_commands VALUES ('1','$i','{}')" );
}
verify( SAR_Vault::batch() === 40 );
$wpdb->query( "UPDATE wp_sar_commands SET result_body='SAR1:1:broken' WHERE request_key='23'" );
verify( false === SAR_Vault::batch() );
verify( 3 === count( $wpdb->get_col( "SELECT application_id FROM wp_sar_application_details WHERE missing_details='{}'" ) ) );
$wpdb->query( "UPDATE wp_sar_commands SET result_body='{}' WHERE request_key='23'" );
verify( 6 === SAR_Vault::batch() && 0 === SAR_Vault::batch() && 0 === SAR_Vault::batch() );
verify( '{}' === SAR_Vault::open( $wpdb->get_col( "SELECT result_body FROM wp_sar_commands WHERE request_key='23'" )[0], '1:23' ) );
$options['sar_contact_days'] = 30;
verify( ! SAR_Retention::clear( 0 ) && ! SAR_Retention::clear( 10 ) );
verify( SAR_Retention::clear( 30 ) && SAR_Retention::clear( 30 ) );
verify( array( '', '123', '123' ) === $wpdb->get_col( 'SELECT applicant_phone FROM wp_sar_applications ORDER BY id' ) );
verify( array( 'privacy.contacts' ) === $wpdb->get_col( 'SELECT action FROM wp_sar_audit' ) );
echo "SQLite migration, rollback, repeat and contact checks passed\n";
require dirname( __DIR__ ) . '/includes/class-sar-files.php';
function wp_is_uuid( $id ) { return 1 === preg_match( '/^[a-f0-9-]{36}$/D', $id ); }
$dir = sys_get_temp_dir() . '/sar-' . bin2hex( random_bytes( 8 ) );
verify( mkdir( $dir, 0700 ) );
define( 'SAR_CONTROL_PRIVATE_DIR', $dir );
$id = '77777777-7777-4777-8777-777777777777';
$path = $dir . '/' . $id;
$original = random_bytes( 1024 );
try {
    $wpdb->db->prepare( 'INSERT INTO wp_sar_files VALUES (?,?,?)' )->execute( array( $id, strlen( $original ), hash( 'sha256', $original ) ) );
    file_put_contents( $path, 'damaged' );
    verify( false === SAR_Vault::batch() && file_get_contents( $path ) === 'damaged' );
    file_put_contents( $path, $original );
    verify( 1 === SAR_Vault::batch() && 0 === SAR_Vault::batch() );
    $backup = file_get_contents( $path );
    verify( $backup !== $original && SAR_Vault::open( $backup, 'file:' . $id ) === $original );
    $options['sar_file_cursor_2'] = '';
    verify( 1 === SAR_Vault::batch() && file_get_contents( $path ) === $backup );
    $nonce = random_bytes( 24 );
    $old = 'SAR1:1:' . base64_encode( $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $original, '1:file:' . $id, $nonce, base64_decode( SAR_CONTROL_KEYS[1] ) ) );
    file_put_contents( $path, $old );
    $options['sar_file_cursor_2'] = '';
    verify( 1 === SAR_Vault::batch() && str_starts_with( file_get_contents( $path ), 'SAR1:2:' ) );
    verify( SAR_Vault::open( file_get_contents( $path ), 'file:' . $id ) === $original );
    file_put_contents( $path, $backup );
    verify( SAR_Vault::open( file_get_contents( $path ), 'file:' . $id ) === $original );
    echo "File migration, recovery and rotation passed\n";
} finally {
    if ( is_file( $path ) ) { unlink( $path ); }
    rmdir( $dir );
}
