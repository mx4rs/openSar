<?php
/**
 * Plugin Name: SAR Control
 * Description: OpenSAR — private workspace for volunteer search and rescue teams.
 * Version: 0.2.0
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Text Domain: sar-control
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'SAR_CONTROL_VERSION', '0.2.0' );
define( 'SAR_CONTROL_PATH', plugin_dir_path( __FILE__ ) );
define( 'SAR_CONTROL_URL', plugin_dir_url( __FILE__ ) );

require_once SAR_CONTROL_PATH . 'includes/class-sar-language.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-permissions.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-vault.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-retention.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-security.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-commands.php';
add_action( 'plugins_loaded', array( 'SAR_Security', 'init' ) );
require_once SAR_CONTROL_PATH . 'includes/class-sar-access.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-staff.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-administration.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-applications.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-details.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-calls.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-searches.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-information.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-orientations.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-files.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-personnel.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-operations.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-equipment.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-notifications.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-interface.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-admin-ui.php';
require_once SAR_CONTROL_PATH . 'includes/class-sar-control.php';

register_activation_hook( __FILE__, array( 'SAR_Control', 'activate' ) );
add_action( 'plugins_loaded', array( 'SAR_Control', 'init' ) );
