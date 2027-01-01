<?php
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );
require_once dirname( __DIR__ ) . '/includes/class-sar-vault.php';
$options = array();
function get_option( $key, $fallback = false ) { global $options; return $options[ $key ] ?? $fallback; }
function update_option( $key, $value ) { global $options; $options[ $key ] = $value; return true; }
function verify( $ok ) { if ( ! $ok ) { throw new RuntimeException( 'Storage regression' ); } }
verify( SAR_Vault::seal( '{}', 'test' ) === '{}' );
$options['sar_vault_pins'] = array( 1 => 'missing' );
verify( false === SAR_Vault::seal( '{}', 'test' ) );
$options = array();
define( 'SAR_CONTROL_KEYS', array( 1 => base64_encode( random_bytes( 32 ) ), 2 => base64_encode( random_bytes( 32 ) ) ) );
define( 'SAR_CONTROL_KEY_VERSION', 2 );
$plain = random_bytes( 8192 );
$value = SAR_Vault::seal( $plain, 'file:a' );
verify( is_string( $value ) && $value !== $plain && $value !== SAR_Vault::seal( $plain, 'file:a' ) );
verify( SAR_Vault::open( $value, 'file:a' ) === $plain );
verify( false === SAR_Vault::open( $value, 'file:b' ) );
verify( false === SAR_Vault::open( substr( $value, 0, -6 ), 'file:a' ) );
verify( false === SAR_Vault::open( 'SAR1:3:invalid', 'file:a' ) );
$row = array_fill_keys( SAR_Vault::FIELDS, '{"synthetic":true}' );
$protected = SAR_Vault::details( $row, 'a', true );
verify( SAR_Vault::details( $protected, 'a', false ) === $row );
verify( false === SAR_Vault::details( $protected, 'b', false ) );
verify( SAR_Vault::details( $row, 'a', false ) === $row );
$options['sar_vault_pins'][2] = 'changed';
verify( false === SAR_Vault::open( $value, 'file:a' ) && false === SAR_Vault::seal( '{}', 'test' ) );
echo "Storage checks passed\n";
