<?php
/** Per-account preferences independent of the WordPress locale. */
defined( 'ABSPATH' ) || exit;

final class SAR_Language {
    private const KEY = 'sar_control_language';
    private const LANGUAGES = array(
        'en' => 'English',
        'ru' => 'Русский',
        'uk' => 'Українська',
        'kk' => 'Қазақша',
    );

    public static function current() {
        $value = get_user_meta( get_current_user_id(), self::KEY, true );
        return is_string( $value ) && isset( self::LANGUAGES[ $value ] ) ? $value : 'en';
    }

    /** Load only the requested surface for Kazakh users. */
    public static function catalog( $surface ) {
        if ( 'kk' !== self::current() ) {
            return array();
        }
        static $catalog = null;
        if ( null === $catalog ) {
            $file = SAR_CONTROL_PATH . 'languages/kk.json';
            $catalog = is_readable( $file ) ? json_decode( file_get_contents( $file ), true ) : array();
        }
        return $catalog[ $surface ] ?? array();
    }

    public static function form( $profile = false ) {
        $url = add_query_arg( 'sar_control', '1', home_url( '/' ) );
        ?>
        <form class="sar-language" method="post" action="<?php echo esc_url( $url ); ?>">
            <?php wp_nonce_field( 'sar_save_language', 'sar_language_nonce', false ); ?>
            <input type="hidden" name="sar_destination" value="<?php echo $profile ? 'profile' : 'workspace'; ?>">
            <label>
                <?php echo esc_html( sar_control_text( 'Interface language', 'Язык интерфейса', 'Мова інтерфейсу' ) ); ?>
                <select name="sar_language">
                    <?php foreach ( self::LANGUAGES as $code => $name ) : ?>
                        <option lang="<?php echo esc_attr( $code ); ?>" value="<?php echo esc_attr( $code ); ?>" <?php selected( self::current(), $code ); ?>><?php echo esc_html( $name ); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="button"><?php echo esc_html( sar_control_text( 'Save language', 'Сохранить язык', 'Зберегти мову' ) ); ?></button>
        </form>
        <?php
    }

    public static function handle() {
        if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset( $_POST['sar_language'] ) ) {
            return;
        }
        $nonce = $_POST['sar_language_nonce'] ?? '';
        if ( ! current_user_can( 'sar_access' ) || ! is_string( $nonce ) || ! wp_verify_nonce( wp_unslash( $nonce ), 'sar_save_language' ) ) {
            wp_die( esc_html( sar_control_text( 'Reload the page and try again.', 'Обновите страницу и повторите попытку.', 'Оновіть сторінку й повторіть спробу.' ) ), '', array( 'response' => 403 ) );
        }
        $code = wp_unslash( $_POST['sar_language'] );
        if ( ! is_string( $code ) || ! isset( self::LANGUAGES[ $code ] ) ) {
            wp_die( esc_html( sar_control_text( 'Unsupported language.', 'Язык не поддерживается.', 'Мова не підтримується.' ) ), '', array( 'response' => 400 ) );
        }
        update_user_meta( get_current_user_id(), self::KEY, $code );
        if ( self::current() !== $code ) {
            wp_die( esc_html( sar_control_text( 'Could not save language.', 'Не удалось сохранить язык.', 'Не вдалося зберегти мову.' ) ), '', array( 'response' => 500 ) );
        }
        $profile = 'profile' === ( $_POST['sar_destination'] ?? '' ) && current_user_can( 'manage_options' );
        wp_safe_redirect( $profile ? admin_url( 'admin.php?page=sar-control' ) : add_query_arg( 'sar_control', '1', home_url( '/' ) ), 303 );
        exit;
    }
}

function sar_control_text( $english, $russian, $ukrainian ) {
    return match ( SAR_Language::current() ) {
        'ru' => $russian,
        'uk' => $ukrainian,
        'kk' => SAR_Language::catalog( 'php' )[ $english ] ?? $english,
        default => $english,
    };
}
