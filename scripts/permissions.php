<?php
/** Standalone checks for the pure permission matcher. */
if ( 'cli' !== PHP_SAPI ) { exit; }
define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/includes/class-sar-permissions.php';

$binding = array( 'role_code' => 'searcher', 'scope_type' => 'search', 'scope_id' => 'one' );
$cases = array(
    array( $binding, 'searches.read', array( 'search' => 'one' ), true ),
    array( $binding, 'searches.read', array( 'search' => 'two' ), false ),
    array( $binding, 'searches.read', array( 'region' => 'one' ), false ),
    array( $binding, 'applications.contact.read', array( 'search' => 'one' ), false ),
    array( $binding, 'roles.manage', array( 'search' => 'one' ), false ),
    array( array( 'role_code' => 'unknown', 'scope_type' => 'global' ), 'searches.read', array(), false ),
    array( array( 'role_code' => 'system-administrator', 'scope_type' => 'global' ), 'roles.manage', array(), true ),
);
foreach ( $cases as $index => list( $role, $action, $scope, $expected ) ) {
    if ( SAR_Permissions::matches( $role, $action, $scope ) !== $expected ) {
        throw new RuntimeException( 'Permission regression ' . $index );
    }
}
echo count( $cases ) . " permission checks passed\n";
