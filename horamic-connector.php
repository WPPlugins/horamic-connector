<?php
/**
 * Plugin Name:       Horamic Connector
 * Description:       Sends privacy-friendly page statistics from this site to your Horamic project.
 * Version:           0.4.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Horamic
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       horamic-connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HORAMIC_CONNECTOR_VERSION', '0.4.2' );
define( 'HORAMIC_CONNECTOR_FILE', __FILE__ );
define( 'HORAMIC_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );

// Overridable only in wp-config.php: define( 'HORAMIC_ENDPOINT', '...' ).
if ( ! defined( 'HORAMIC_DEFAULT_ENDPOINT' ) ) {
	define( 'HORAMIC_DEFAULT_ENDPOINT', 'https://app.horamic.com' );
}

require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-source-classifier.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-ai-bots.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-bot-filter.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-settings.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-api-client.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-storage.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-tracker.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-beacon.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-flow.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-source-detail.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-hours.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-engagement.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-sync.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-site-health.php';
require_once HORAMIC_CONNECTOR_DIR . 'includes/class-horamic-plugin.php';

register_activation_hook( __FILE__, array( 'Horamic_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Horamic_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Horamic_Plugin', 'boot' ) );
