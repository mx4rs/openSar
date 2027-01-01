<?php
defined( 'ABSPATH' ) || exit;

final class SAR_Security {
    public static function init() {
        add_action( 'admin_post_sar_security', array( __CLASS__, 'handle' ) );
        add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard' ), 5, 3 );
    }

    public static function allowed() {
        return current_user_can( 'manage_options' ) && SAR_Permissions::allows( get_current_user_id(), '*' );
    }

    public static function minutes( $name ) {
        return max( 0, min( 1440, (int) get_option( 'sar_minutes_' . $name, 'idle' === $name ? 0 : 1440 ) ) );
    }

    public static function guard( $result, $server, $request ) {
        if ( ! str_starts_with( $request->get_route(), '/sar-control/v1/' ) || ! get_current_user_id() ) { return $result; }
        $token = wp_get_session_token();
        $limit = self::minutes( 'idle' ) * 60;
        if ( $limit && $token ) {
            $key = 'sar_activity_' . hash( 'sha256', $token );
            $last = get_transient( $key );
            if ( $last && time() - $last >= $limit ) {
                WP_Session_Tokens::get_instance( get_current_user_id() )->destroy( $token );
                return new WP_Error( 'sar_idle', sar_control_text( 'Session locked. Sign in again.', 'Сеанс заблокирован. Войдите снова.', 'Сеанс заблоковано. Увійдіть знову.' ), array( 'status' => 401 ) );
            }
            if ( ! $last || '1' === $request->get_header( 'x-sar-active' ) ) { set_transient( $key, time(), 30 * DAY_IN_SECONDS ); }
        }
        if ( false === SAR_Vault::version() ) { return self::failure(); }
        return $result;
    }

    private static function failure() {
        return new WP_Error( 'sar_storage_locked', sar_control_text( 'Storage unavailable. Check keys and database.', 'Хранилище недоступно. Проверьте ключи и базу.', 'Сховище недоступне. Перевірте ключі та базу.' ), array( 'status' => 503 ) );
    }

    public static function handle() {
        if ( ! self::allowed() || 'POST' !== $_SERVER['REQUEST_METHOD'] ) { wp_die( 403 ); }
        check_admin_referer( 'sar_security' );
        $op = $_POST['operation'] ?? '';
        if ( 'save' === $op ) {
            update_option( 'sar_contact_days', max( 0, min( 36500, (int) ( $_POST['days'] ?? 0 ) ) ), false );
            foreach ( array( 'idle', 'draft' ) as $name ) {
                update_option( 'sar_minutes_' . $name, max( 0, min( 1440, (int) ( $_POST[ $name ] ?? 0 ) ) ), false );
            }
        } elseif ( 'clear' === $op ) {
            if ( empty( $_POST['confirm'] ) || ! SAR_Retention::clear( (int) ( $_POST['days'] ?? 0 ) ) ) { wp_die( self::failure() ); }
        } elseif ( 'sessions' === $op ) {
            wp_destroy_other_sessions();
        } elseif ( 'batch' === $op ) {
            if ( false === SAR_Vault::batch() ) { wp_die( self::failure() ); }
        } else { wp_die( 400 ); }
        wp_safe_redirect( admin_url( 'admin.php?page=sar-control&updated=1' ) );
        exit;
    }

    public static function panel() {
        if ( ! self::allowed() ) { return; }
        global $wpdb;
        $version = SAR_Vault::version();
        $audit = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sar_audit" );
        echo '<section id="sar-security"><h2>' . esc_html( sar_control_text( 'Security Center', 'Центр безопасности', 'Центр безпеки' ) ) . '</h2><ul>';
        $lines = array(
            is_ssl() ? sar_control_text( 'HTTPS detected for this request. Check redirects.', 'Запрос по HTTPS. Проверьте перенаправления.', 'Запит через HTTPS. Перевірте перенаправлення.' ) : sar_control_text( 'HTTP detected. Enable HTTPS.', 'Обнаружен HTTP. Включите HTTPS.', 'Виявлено HTTP. Увімкніть HTTPS.' ),
            null === $audit ? sar_control_text( 'Audit query failed. Check database access.', 'Ошибка чтения журнала. Проверьте доступ к базе.', 'Помилка читання журналу. Перевірте доступ до бази.' ) : sar_control_text( 'Database audit table readable. Verify log integrity and transaction support.', 'Журнал в базе читается. Проверьте целостность и поддержку транзакций.', 'Журнал у базі читається. Перевірте цілісність і підтримку транзакцій.' ),
            SAR_Files::storage_status() ? sar_control_text( 'Directory writable. Check public aliases.', 'Каталог доступен для записи. Проверьте публичные псевдонимы.', 'Каталог доступний для запису. Перевірте публічні псевдоніми.' ) : sar_control_text( 'Private directory unavailable. Configure SAR_CONTROL_PRIVATE_DIR.', 'Закрытый каталог недоступен. Настройте SAR_CONTROL_PRIVATE_DIR.', 'Закритий каталог недоступний. Налаштуйте SAR_CONTROL_PRIVATE_DIR.' ),
            sar_control_text( 'MFA and backups unverified. Test a second factor and restore a separate copy.', 'MFA и копии не проверены. Испытайте второй фактор и восстановление отдельной копии.', 'MFA та копії не перевірені. Випробуйте другий фактор і відновлення окремої копії.' ),
            sar_control_text( 'Idle lock ends this WordPress session. Unsaved input may be lost. Zero disables each option.', 'Блокировка завершает этот сеанс WordPress. Несохранённые данные могут пропасть. Ноль отключает соответствующую функцию.', 'Блокування завершує цей сеанс WordPress. Незбережені дані можуть зникнути. Нуль вимикає відповідну функцію.' ),
        );
        if ( false === $version ) { $lines[] = self::failure()->get_error_message(); }
        elseif ( ! $version ) { $lines[] = sar_control_text( 'Plain storage. Review key setup before enabling partial encryption.', 'Открытое хранение. Перед частичным шифрованием изучите настройку ключей.', 'Відкрите зберігання. Перед частковим шифруванням вивчіть налаштування ключів.' ); }
        else {
            $lines[] = sar_control_text( 'Only structured sections, replay bodies and file contents are protected after migration. Keep all keys.', 'После миграции защищены только разделы анкеты, ответы команд и содержимое файлов. Храните все ключи.', 'Після міграції захищені лише розділи анкети, відповіді команд і вміст файлів. Зберігайте всі ключі.' );
            $lines[] = get_option( 'sar_vault_schema' ) === '2:' . $version ? sar_control_text( 'Database batch scan complete. Test recovery.', 'Обход базы завершён. Проверьте восстановление.', 'Обхід бази завершено. Перевірте відновлення.' ) : sar_control_text( 'Back up first. Repeat batches until complete.', 'Создайте копию. Повторяйте обработку до завершения.', 'Створіть копію. Повторюйте обробку до завершення.' );
        }
        foreach ( $lines as $line ) { echo '<li>' . esc_html( $line ) . '</li>'; }
        echo '</ul><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="sar_security">';
        wp_nonce_field( 'sar_security' );
        foreach ( array( 'idle' => sar_control_text( 'Idle minutes', 'Минуты бездействия', 'Хвилини бездіяльності' ), 'draft' => sar_control_text( 'Draft lifetime in minutes', 'Срок черновиков в минутах', 'Строк чернеток у хвилинах' ) ) as $name => $label ) {
            echo '<p><label>' . esc_html( $label ) . ' <input required type="number" min="0" max="1440" name="' . esc_attr( $name ) . '" value="' . self::minutes( $name ) . '"></label></p>';
        }
        $buttons = array( 'save' => sar_control_text( 'Save limits', 'Сохранить лимиты', 'Зберегти ліміти' ), 'sessions' => sar_control_text( 'End my other WordPress sessions', 'Завершить мои другие сеансы WordPress', 'Завершити мої інші сеанси WordPress' ) );
        if ( $version ) { $buttons['batch'] = sar_control_text( 'Encrypt next batch', 'Зашифровать следующую порцию', 'Зашифрувати наступну порцію' ); }
        foreach ( $buttons as $op => $label ) { echo '<button class="button" name="operation" value="' . esc_attr( $op ) . '">' . esc_html( $label ) . '</button> '; }
        SAR_Retention::panel();
        echo '</form></section>';
    }
}
