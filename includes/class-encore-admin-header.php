<?php
/**
 * Shared project-links header shown at the top of every Encore admin page,
 * matching ETECF's header markup and style exactly (see
 * includes/class-etecf-settings.php in the etecf repo, render_admin_header()).
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin page header.
 */
class Encore_Admin_Header {

	/**
	 * Tab bar across the three Encore pages, shown only inside Ryō Chess's
	 * menu, where the Tools and Settings menu rows are hidden and these tabs
	 * are the way to them (owner request, 2026-10-09). Standalone, the menu
	 * rows are visible and no bar is drawn. A tab is listed only when the user
	 * holds the capability its page needs.
	 *
	 * @param string $current Slug of the page being drawn.
	 */
	public static function render_tabs( $current ) {
		if ( ! Encore_Admin_List::ryochess_active() ) {
			return;
		}
		// Recurring Events is a tab of the Ryō Chess Settings bar, so that bar leads the page.
		if ( class_exists( 'Ryochess_Settings_Tabs' ) ) {
			Ryochess_Settings_Tabs::render( 'recurring-events' );
		}
		$tabs = array();
		if ( current_user_can( ENCORE_CAP_VIEW ) ) {
			$tabs[ Encore_Admin_List::PAGE_SLUG ] = __( 'Recurring Events', 'encore-events' );
		}
		if ( current_user_can( ENCORE_CAP_SETTINGS ) ) {
			$tabs['encore-tools']    = __( 'Tools', 'encore-events' );
			$tabs['encore-settings'] = __( 'Settings', 'encore-events' );
		}
		if ( ! $tabs ) {
			return;
		}
		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Recurring Events sections', 'encore-events' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a class="nav-tab%s" href="%s"%s>%s</a>',
				$slug === $current ? ' nav-tab-active' : '',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$slug === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Print the header.
	 */
	public static function render() {
		// Inside Ryō Chess the name, version and project links row is left out (owner request, 2026-10-21); standalone it stays.
		$standalone = ! Encore_Admin_List::ryochess_active();
		?>
		<?php if ( $standalone ) : ?>
		<p class="description">
			<strong><?php esc_html_e( 'Encore Recurring Events', 'encore-events' ); ?> v<?php echo esc_html( ENCORE_VERSION ); ?></strong>:
			<a href="https://github.com/christefano/encore-events" target="_blank" rel="noopener"><?php esc_html_e( 'GitHub', 'encore-events' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'encore-events' ); ?></span></a>
			&nbsp;|&nbsp;
			<a href="https://github.com/christefano/encore-events#readme" target="_blank" rel="noopener"><?php esc_html_e( 'README', 'encore-events' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'encore-events' ); ?></span></a>
			&nbsp;|&nbsp;
			<a href="https://macchess.org/donate" target="_blank" rel="noopener"><?php esc_html_e( 'Donate', 'encore-events' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'encore-events' ); ?></span></a>
		</p>
		<?php endif; ?>
		<p class="description">
			<?php esc_html_e( 'Recurring events for The Events Calendar: daily, weekly, biweekly, monthly, bimonthly, and custom schedules, including US holiday exclusions.', 'encore-events' ); ?>
		</p>
		<?php
	}
}
