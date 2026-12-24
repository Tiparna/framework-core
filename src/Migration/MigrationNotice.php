<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Migration;

use Tiparna\Framework\Bootstrap\AdminNotice;
use Tiparna\Framework\Core\Infrastructure\Scheduling\ScheduledHook;
use Tiparna\Framework\Core\PluginIdentity;

\defined( 'ABSPATH' ) || exit;

/**
 * Shows the state of a migration runner's pending steps to users who can activate plugins, and runs a pending batched step when one of them asks.
 *
 * @since   2.0.0
 * @version 2.0.0
 *
 * @internal
 */
final class MigrationNotice {
	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity  $identity       The plugin's identity, whose entry file names the plugin in the notice.
	 * @param   MigrationRunner $runner         The runner whose pending steps the notice reports.
	 * @param   ScheduledHook   $scheduled_hook The runner's scheduled hook, which the notice's link runs.
	 */
	public function __construct(
		protected PluginIdentity $identity,
		protected MigrationRunner $runner,
		protected ScheduledHook $scheduled_hook
	) {}

	// endregion

	// region METHODS

	/**
	 * Registers the hooks that print the notice on every admin screen and handle its Run the update now link.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function register_hooks(): void {
		add_action( 'all_admin_notices', array( $this, 'render_notice' ) );
		add_action( "admin_post_{$this->scheduled_hook->hook}_now", array( $this, 'run_now' ) );
	}

	// endregion

	// region HOOKS

	/**
	 * Tells users who can activate plugins, while steps are pending, that the last run failed or that a batched step is running in the background, with a link that runs a pending batched step now.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function render_notice(): void {
		$status = $this->runner->get_status();
		if ( \is_null( $status ) ) {
			return;
		}

		$name    = get_plugin_data( $this->identity->file, false )['Name'];
		$run_now = esc_url( wp_nonce_url( admin_url( "admin-post.php?action={$this->scheduled_hook->hook}_now" ), "{$this->scheduled_hook->hook}_now" ) );
		if ( ! \is_null( $status['error'] ) ) {
			AdminNotice::print(
				$status['batched']
					? \sprintf(
						/* translators: 1: The plugin's name. 2: The error message. 3: The URL that runs the update now. */
						__( '%1$s could not update its data, so features that need the update stay off. Error: %2$s <a href="%3$s">Run the update now</a>.', 'tiparna-framework' ),
						esc_html( $name ),
						esc_html( $status['error'] ),
						$run_now
					)
					: \sprintf(
						/* translators: 1: The plugin's name. 2: The error message. */
						esc_html__( '%1$s could not update its data, so features that need the update stay off. Error: %2$s', 'tiparna-framework' ),
						esc_html( $name ),
						esc_html( $status['error'] )
					)
			);
			return;
		}

		if ( $status['batched'] ) {
			AdminNotice::print(
				\sprintf(
					/* translators: 1: The plugin's name. 2: The URL that runs the update now. */
					__( '%1$s is updating its data in the background. <a href="%2$s">Run the update now</a>.', 'tiparna-framework' ),
					esc_html( $name ),
					$run_now
				),
				array( 'type' => 'info' )
			);
		}
	}

	/**
	 * Runs the runner's scheduled hook once in this request for a user who can activate plugins, then returns to the referring page.
	 *
	 * It serves sites whose scheduler does not advance, such as sites with WP-Cron disabled and no system cron, and users who fixed what made a run fail, for whom the runner skips its wait after a failure. While another run holds the lock, it does nothing.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function run_now(): void {
		check_admin_referer( "{$this->scheduled_hook->hook}_now" );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( '', '', 403 );
		}

		/**
		 * Fires the data migration runner's scheduled hook from its notice's Run the update now link.
		 *
		 * @since   2.0.0
		 * @version 2.0.0
		 */
		do_action( $this->scheduled_hook->hook );

		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	// endregion
}
