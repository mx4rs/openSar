<?php
/** Permission templates and scoped authorization for SAR operations. */
defined( 'ABSPATH' ) || exit;

final class SAR_Permissions {
    /** The defaults mirror the existing application's permission templates. */
    public static function templates() {
        return array(
            'system-administrator' => array( '*' ),
            'team-leader' => array( 'applications.read', 'applications.manage', 'searches.read', 'searches.sensitive.read', 'searches.update', 'searches.archive', 'volunteers.manage', 'groups.manage', 'audit.read', 'roles.manage', 'users.manage', 'regions.manage', 'notifications.read' ),
            'search-coordinator' => array( 'applications.read', 'applications.manage', 'applications.convert', 'searches.read', 'searches.sensitive.read', 'searches.update', 'sectors.manage', 'volunteers.manage', 'groups.manage', 'groups.depart', 'groups.return', 'tasks.manage', 'tracks.upload', 'information.manage', 'files.manage', 'notifications.read' ),
            'inforg' => array( 'applications.read', 'searches.read', 'searches.sensitive.read', 'information.manage', 'tasks.manage', 'files.manage', 'notifications.read' ),
            'hotline-operator' => array( 'applications.create', 'applications.read', 'applications.manage', 'applications.contact.read', 'notifications.read' ),
            'hq-registrar' => array( 'searches.read', 'volunteers.manage', 'groups.manage', 'groups.depart', 'groups.return', 'notifications.read', 'equipment.manage' ),
            'cartographer' => array( 'searches.read', 'sectors.manage', 'tracks.upload', 'files.manage' ),
            'group-leader' => array( 'searches.read', 'groups.depart', 'groups.return', 'tasks.report', 'tracks.upload', 'files.manage' ),
            'searcher' => array( 'searches.read', 'tasks.report', 'tracks.upload' ),
            'remote-helper' => array( 'searches.read', 'information.manage', 'tasks.manage', 'files.manage' ),
        );
    }

    /** Scope IDs are opaque SAR identifiers, not WordPress user IDs. */
    public static function matches( $binding, $permission, $scope_ids = array() ) {
        $templates = self::templates();
        $role = isset( $binding['role_code'] ) ? $binding['role_code'] : '';
        if ( ! isset( $templates[ $role ] ) || ! ( in_array( '*', $templates[ $role ], true ) || in_array( $permission, $templates[ $role ], true ) ) ) {
            return false;
        }
        $scope = isset( $binding['scope_type'] ) ? $binding['scope_type'] : '';
        if ( 'global' === $scope ) {
            return true;
        }
        return in_array( $scope, array( 'region', 'search', 'task' ), true )
            && ! empty( $binding['scope_id'] )
            && isset( $scope_ids[ $scope ] )
            && (string) $binding['scope_id'] === (string) $scope_ids[ $scope ];
    }

    public static function bindings( $user_id ) {
        global $wpdb;
        if ( SAR_Access::suspended( $user_id ) ) { return array(); }
        $table = $wpdb->prefix . 'sar_role_bindings';
        return $wpdb->get_results( $wpdb->prepare( "SELECT role_code, scope_type, scope_id FROM {$table} WHERE user_id = %d ORDER BY id", $user_id ), ARRAY_A ) ?: array();
    }

    public static function allows( $user_id, $permission, $scope_ids = array() ) {
        if ( ! $user_id || ! user_can( $user_id, 'sar_access' ) ) {
            return false;
        }
        foreach ( self::bindings( $user_id ) as $binding ) {
            if ( self::matches( $binding, $permission, $scope_ids ) ) {
                return true;
            }
        }
        return false;
    }
}
