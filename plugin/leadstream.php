<?php
/**
 * Plugin Name:       LeadStream by Timberbrook Marketing
 * Plugin URI:        https://leadstream.io
 * Description:       Attribution that flows through your whole funnel. Captures UTMs, click IDs, and referrer data; fills form hidden fields; and (Pro) pushes offline conversions back to ad platforms.
 * Version:           0.12.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Timberbrook Marketing
 * Author URI:        https://timberbrookmarketing.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       leadstream
 * Domain Path:       /languages
 *
 * @package LeadStream
 */

defined( 'ABSPATH' ) || exit;

define( 'LEADSTREAM_VERSION', '0.12.2' );
define( 'LEADSTREAM_FILE', __FILE__ );
define( 'LEADSTREAM_PATH', plugin_dir_path( __FILE__ ) );
define( 'LEADSTREAM_URL', plugin_dir_url( __FILE__ ) );
define( 'LEADSTREAM_BASENAME', plugin_basename( __FILE__ ) );

// Beta sites get verbose logging and rate-limit bypass. Remove before v1.0 public release.
define(
	'LEADSTREAM_BETA_DOMAINS',
	array(
		'timberbrookmarketing.com',
		'nolimitcarts.com',
		'controlstation.com',
		'nexeris.us',
		'ascendpropertymanagement.co',
	)
);

if ( file_exists( LEADSTREAM_PATH . 'vendor/autoload.php' ) ) {
	require_once LEADSTREAM_PATH . 'vendor/autoload.php';
}

// Self-update (PUC). The plugin reads update.json from the "update-channel"
// release and downloads the zip it names. Both are plain release downloads,
// not GitHub API calls: the API limits anonymous requests per IP address,
// which blocks update checks on shared hosting. PUC polls every 12 hours and
// surfaces updates in WP admin like any wp.org plugin.
if ( class_exists( '\YahnisElsts\PluginUpdateChecker\v5\PucFactory' ) ) {
	$leadstream_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/nvertefeuille95/leadstream/releases/download/update-channel/update.json',
		LEADSTREAM_FILE,
		'leadstream'
	);
}

register_activation_hook( __FILE__, array( '\LeadStream\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\LeadStream\Activator', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\LeadStream\Core::instance()->init();
	}
);
