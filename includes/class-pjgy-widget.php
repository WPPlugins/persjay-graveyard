<?php
/**
 * Dashboard widget: the score and the top three problems from the last scan.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Widget {

	/**
	 * Hooks the widget.
	 */
	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Registers the widget for administrators.
	 */
	public static function register() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_add_dashboard_widget( 'pjgy_dashboard_widget', PJGY_Admin::brand(), array( __CLASS__, 'render' ) );
	}

	/**
	 * Prints the widget. It only reads the saved scan, so it never slows the dashboard down.
	 */
	public static function render() {
		$scan = PJGY_Scanner::last();
		$url  = PJGY_Admin::page_url();

		if ( ! $scan ) {
			echo '<p>' . esc_html__( 'No scan yet. Find out how many dead plugins your site is carrying.', 'persjay-graveyard' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Open Persjay Graveyard', 'persjay-graveyard' ) . '</a></p>';
			return;
		}

		$score = $scan['score'];
		$num   = (int) $score['score'];
		$circ  = 125.66;
		$off   = round( $circ * ( 1 - $num / 100 ), 2 );
		$logo  = PJGY_Admin::logo_url();

		echo '<div class="pjgy-dw-top">';
		echo '<div class="pjgy-dw-ring" role="img" aria-label="' . esc_attr( sprintf( /* translators: %d: score */ __( 'Persjay Graveyard Score %d out of 100', 'persjay-graveyard' ), $num ) ) . '">';
		echo '<svg viewBox="0 0 48 48" width="60" height="60" aria-hidden="true"><circle cx="24" cy="24" r="20" fill="none" stroke="#e9eaf3" stroke-width="5"/><circle cx="24" cy="24" r="20" fill="none" stroke-width="5" stroke-linecap="round" transform="rotate(-90 24 24)" style="stroke:' . esc_attr( PJGY_Admin::ring_color( $num ) ) . ';stroke-dasharray:' . esc_attr( (string) $circ ) . ';stroke-dashoffset:' . esc_attr( (string) $off ) . '"/></svg>';
		echo '<b>' . esc_html( (string) $num ) . '</b></div>';
		echo '<div class="pjgy-dw-text"><div class="pjgy-dw-label">' . esc_html( $score['label'] ) . '</div>';
		echo '<div class="pjgy-dw-sub">' . esc_html( sprintf( /* translators: %s: time since the scan, e.g. "5 minutes" */ __( 'Score out of 100 · last scan %s ago', 'persjay-graveyard' ), human_time_diff( $scan['time'], time() ) ) ) . '</div></div>';
		if ( '' !== $logo ) {
			echo '<img class="pjgy-dw-logo" src="' . esc_url( $logo ) . '" width="28" height="28" alt="">';
		}
		echo '</div>';

		if ( empty( $score['issues'] ) ) {
			echo '<p class="pjgy-dw-tidy">' . esc_html__( 'Nothing to bury. Nice and tidy.', 'persjay-graveyard' ) . '</p>';
		} else {
			echo '<ul class="pjgy-dw-issues">';
			foreach ( array_slice( $score['issues'], 0, 3 ) as $issue ) {
				echo '<li class="pjgy-dw-' . esc_attr( $issue['level'] ) . '">' . esc_html( $issue['text'] ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<p class="pjgy-dw-foot"><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'See the full report', 'persjay-graveyard' ) . '</a></p>';
	}

	/**
	 * Loads the widget styles on the Dashboard screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function assets( $hook ) {
		if ( 'index.php' !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_style( 'pjgy-dashboard-widget', PJGY_URL . 'assets/dashboard-widget.css', array(), PJGY_VERSION );
	}
}
