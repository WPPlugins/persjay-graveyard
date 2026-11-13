<?php
/**
 * Plugin Name:       Persjay Graveyard
 * Plugin URI:        https://persjay.com/plugins/persjay-graveyard/
 * Description:       Find dead, abandoned and leftover plugin clutter, see what it costs, and clean it up safely.
 * Version:           0.3.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Jaypee Peros
 * Author URI:        https://persjay.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       persjay-graveyard
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'PJGY_FILE' ) ) {
	register_activation_hook( __FILE__, static function () {
		wp_die( esc_html__( 'Deactivate the other edition of Persjay Graveyard before activating this one.', 'persjay-graveyard' ) );
	} );
	return;
}

define( 'PJGY_VERSION', '0.3.1' );
define( 'PJGY_FILE', __FILE__ );
define( 'PJGY_DIR', plugin_dir_path( __FILE__ ) );
define( 'PJGY_URL', plugin_dir_url( __FILE__ ) );

require_once PJGY_DIR . 'includes/class-pjgy-scanner.php';
require_once PJGY_DIR . 'includes/class-pjgy-plans.php';
require_once PJGY_DIR . 'includes/class-pjgy-score.php';
require_once PJGY_DIR . 'includes/class-pjgy-explain.php';
require_once PJGY_DIR . 'includes/class-pjgy-history.php';
require_once PJGY_DIR . 'includes/class-pjgy-cleanup.php';
require_once PJGY_DIR . 'includes/class-pjgy-snapshots.php';
require_once PJGY_DIR . 'includes/class-pjgy-widget.php';
require_once PJGY_DIR . 'includes/class-pjgy-admin.php';

register_deactivation_hook(
	PJGY_FILE,
	static function () {
		foreach ( array( 'pjgy_scheduled_scan', 'pjgy_alert_check', 'pjgy_purge_snapshots' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		PJGY_Scanner::init();
		PJGY_Admin::init();
		PJGY_Widget::init();
		PJGY_Snapshots::init();
		PJGY_History::init();
	}
);
