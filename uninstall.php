<?php
/**
 * Removes Persjay Graveyard's settings and saved results when the plugin is deleted.
 *
 * @package PersjayGraveyard
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-pjgy-uninstall.php';
PJGY_Uninstall::run();
