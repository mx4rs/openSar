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
$checks = 0;
foreach ( SAR_Permissions::templates() as $name => $actions ) {
    foreach ( array( 'region', 'search', 'task' ) as $type ) {
        $binding = array( 'role_code' => $name, 'scope_type' => $type, 'scope_id' => 'demo' );
        foreach ( array_unique( array_merge( $actions, array( 'roles.manage', 'files.manage', 'searches.read', 'applications.manage', '*' ) ) ) as $action ) {
            $allowed = in_array( '*', $actions, true ) || in_array( $action, $actions, true );
            foreach ( array( array( $type => 'demo' ), array( $type => 'other' ), array(), array( 'other' => 'demo' ) ) as $i => $scope ) {
                if ( SAR_Permissions::matches( $binding, $action, $scope ) !== ( 0 === $i && $allowed ) ) {
                    throw new RuntimeException( 'Scope regression ' . $name . ' ' . $type . ' ' . $action );
                }
                ++$checks;
            }
        }
    }
}
echo $checks . " additional scope checks passed\n";
