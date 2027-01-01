<?php
defined( 'ABSPATH' ) || exit;

final class SAR_Retention {
    // Limit this operation to closed intake records that never became searches.
    private static function selection( $days ) {
        global $wpdb;
        $p = $wpdb->prefix . 'sar_';
        $before = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
        return $wpdb->prepare( " FROM {$p}applications a
            WHERE a.status='CLOSED' AND a.applicant_phone<>''
            AND NOT EXISTS (SELECT 1 FROM {$p}searches s WHERE s.application_id=a.id)
            AND EXISTS (SELECT 1 FROM {$p}application_history h WHERE h.application_id=a.id AND h.status='CLOSED')
            AND NOT EXISTS (SELECT 1 FROM {$p}application_history h WHERE h.application_id=a.id AND h.created_at >= %s)
            AND NOT EXISTS (SELECT 1 FROM {$p}calls c WHERE c.application_id=a.id AND c.created_at >= %s)", $before, $before );
    }

    public static function panel() {
        global $wpdb;
        $days = max( 0, min( 36500, (int) get_option( 'sar_contact_days', 0 ) ) );
        $label = sar_control_text( 'Days since last history entry for closed reports without a search. Zero disables cleanup.', 'Дни с последнего события по закрытым заявкам без поиска. Ноль отключает очистку.', 'Дні від останньої події за закритими заявками без пошуку. Нуль вимикає очищення.' );
        echo '<p><label>' . esc_html( $label ) . ' <input required type="number" min="0" max="36500" name="days" value="' . $days . '"></label></p>';
        if ( ! $days ) { return; }
        $count = $wpdb->get_var( 'SELECT COUNT(*)' . self::selection( $days ) );
        if ( ! $count ) { return; }
        echo '<p>' . esc_html( sprintf( sar_control_text( '%d eligible. Only applicant name, phone and applicant section are cleared. Copies in other fields, logs and backups remain.', 'Подходят заявок — %d. Очищаются только имя, телефон и раздел заявителя. Копии в других полях, журналах и резервных копиях остаются.', 'Підходять заявок — %d. Очищаються лише ім’я, телефон і розділ заявника. Копії в інших полях, журналах і резервних копіях залишаються.' ), $count ) ) . '</p>';
        echo '<label><input type="checkbox" name="confirm" value="1">' . esc_html( sar_control_text( 'Backup verified', 'Копия проверена', 'Копію перевірено' ) ) . '</label> <button class="button" name="operation" value="clear">' . esc_html( sar_control_text( 'Erase up to 20 contacts', 'Стереть до 20 контактов', 'Стерти до 20 контактів' ) ) . '</button>';
    }

    public static function clear( $days ) {
        global $wpdb;
        $p = $wpdb->prefix . 'sar_';
        if ( ! SAR_Security::allowed() || $days < 1 || $days !== (int) get_option( 'sar_contact_days' ) || false === SAR_Vault::version() || false === $wpdb->query( 'START TRANSACTION' ) ) { return false; }
        $done = false;
        try {
            if ( 1 !== $wpdb->query( "UPDATE {$p}access_lock SET revision=revision+1 WHERE id=1" ) || ! SAR_Security::allowed() ) { return false; }
            $ids = $wpdb->get_col( 'SELECT a.id' . self::selection( $days ) . ' ORDER BY a.id LIMIT 20' );
            if ( $wpdb->last_error ) { return false; }
            foreach ( $ids as $id ) {
                $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}application_details WHERE application_id=%s", $id ), ARRAY_A );
                if ( ! $row || ! SAR_Vault::details( $row, $id, false ) ) { return false; }
                $empty = SAR_Vault::seal( '{}', $id . ':applicant_details' );
                if ( false === $empty || 1 !== $wpdb->update( $p . 'application_details', array( 'applicant_details' => $empty, 'revision' => $row['revision'] + 1 ), array( 'application_id' => $id, 'revision' => $row['revision'] ) ) ) { return false; }
                if ( 1 !== $wpdb->update( $p . 'applications', array( 'applicant_name' => '', 'applicant_phone' => '' ), array( 'id' => $id, 'status' => 'CLOSED' ) ) ) { return false; }
            }
            if ( $ids && 1 !== $wpdb->insert( $p . 'audit', array( 'id' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(), 'action' => 'privacy.contacts', 'entity_id' => wp_generate_uuid4(), 'created_at' => current_time( 'mysql', true ) ) ) ) { return false; }
            $done = false !== $wpdb->query( 'COMMIT' );
            return $done;
        } finally {
            if ( ! $done ) { $wpdb->query( 'ROLLBACK' ); }
        }
    }
}
