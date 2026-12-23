<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Scheduling;

use Psr\Log\LoggerInterface as PsrLoggerInterface;
use Tiparna\Framework\Core\ComponentInterface;
use Tiparna\Framework\Core\Logging\GuardedLogger;
use Tiparna\Framework\Core\PluginIdentity;
use Tiparna\Framework\Core\Scheduling\Backends\ActionSchedulerBackend;
use Tiparna\Framework\Core\Scheduling\Backends\BackendInterface;
use Tiparna\Framework\Core\Scheduling\Backends\BackendState;
use Tiparna\Framework\Core\Scheduling\Backends\WpCronBackend;
use Tiparna\Framework\Shared\Exception\InvalidArgumentException;

\defined( 'ABSPATH' ) || exit;

/**
 * Writes to the first backend that supports writes, Action Scheduler before WP-Cron, and reads and clears every backend whose store is ready.
 *
 * Its hooks must be registered on every request, so that WP-Cron finds the schedules of the recurring events it runs.
 *
 * @since   2.0.0
 * @version 2.0.0
 *
 * @phpstan-import-type Census from BackendInterface
 */
final class Scheduler implements SchedulerInterface, ComponentInterface {
	// region FIELDS AND CONSTANTS

	/**
	 * The backends, in order of preference for writes.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     list<BackendInterface>
	 */
	protected array $backends;

	/**
	 * The WP-Cron backend, which takes every write that Action Scheduler cannot.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     WpCronBackend
	 */
	protected WpCronBackend $wp_cron;

	/**
	 * The id of the site the scheduler was built on, the only site it schedules for.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     int
	 */
	protected int $blog_id;

	/**
	 * The logger that records the jobs left scheduled on deactivation.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     PsrLoggerInterface
	 */
	protected PsrLoggerInterface $logger;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity     $identity The plugin's identity, whose prefix names its Action Scheduler group and prefixes its WP-Cron schedules.
	 * @param   PsrLoggerInterface $logger   The logger that records the jobs left scheduled on deactivation.
	 */
	public function __construct( PluginIdentity $identity, PsrLoggerInterface $logger ) {
		$this->wp_cron  = new WpCronBackend( $identity->prefix );
		$this->backends = array( new ActionSchedulerBackend( $identity->prefix ), $this->wp_cron );
		$this->blog_id  = get_current_blog_id();
		$this->logger   = new GuardedLogger( $identity, $logger );
	}

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function register_hooks(): void {
		$this->wp_cron->register_schedules();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function enqueue( ScheduledHook $hook, int $priority = 10 ): true|\WP_Error {
		$ready = $this->check_ready( __METHOD__ );
		if ( true !== $ready ) {
			return $ready;
		}

		try {
			$census = $this->census( $hook );
			if ( 0 < $census['pending'] + $census['running'] ) {
				return true;
			}

			return $this->get_writable_backend()->enqueue( $hook, $priority );
		} catch ( \Throwable $exception ) {
			return self::get_failure( $exception );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @throws  InvalidArgumentException Thrown when the timestamp is below 1.
	 */
	#[\Override]
	public function schedule_single( ScheduledHook $hook, int $timestamp, int $priority = 10 ): true|\WP_Error {
		if ( $timestamp < 1 ) {
			throw new InvalidArgumentException( "Timestamp '$timestamp' is not a positive Unix time." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
		}

		$ready = $this->check_ready( __METHOD__ );
		if ( true !== $ready ) {
			return $ready;
		}

		try {
			if ( 0 < $this->census( $hook )['pending'] ) {
				return true;
			}

			return $this->get_writable_backend()->schedule_single( $hook, $timestamp, $priority );
		} catch ( \Throwable $exception ) {
			return self::get_failure( $exception );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function ensure_recurring( ScheduledHook $hook, Recurrence $recurrence, int $priority = 10 ): true|\WP_Error {
		$ready = $this->check_ready( __METHOD__ );
		if ( true !== $ready ) {
			return $ready;
		}

		try {
			$census = $this->census( $hook );
			if ( 0 < $census['running_recurring'] || array( $recurrence->interval ) === $census['pending_intervals'] ) {
				return true;
			}

			$cleared = array() === $census['pending_intervals'] ? true : $this->clear( $hook );
			if ( true !== $cleared ) {
				return $cleared;
			}

			return $this->get_writable_backend()->schedule_recurring( $hook, $recurrence, $priority );
		} catch ( \Throwable $exception ) {
			return self::get_failure( $exception );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function is_scheduled( ScheduledHook $hook ): bool {
		if ( true !== $this->check_ready( __METHOD__ ) ) {
			return false;
		}

		$census = $this->census( $hook );
		return 0 < $census['pending'] + $census['running'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function clear_scheduled_hook( ScheduledHook $hook ): true|\WP_Error {
		$ready = $this->check_ready( __METHOD__ );
		if ( true !== $ready ) {
			return $ready;
		}

		try {
			return $this->clear( $hook );
		} catch ( \Throwable $exception ) {
			return self::get_failure( $exception );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @throws  InvalidArgumentException Thrown when the hook name is invalid.
	 */
	#[\Override]
	public function unschedule_hook( string $hook ): true|\WP_Error {
		new ScheduledHook( $hook ); // Given no hook name, Action Scheduler would cancel the pending actions of every hook.
		$ready = $this->check_ready( __METHOD__ );
		if ( true !== $ready ) {
			return $ready;
		}

		try {
			foreach ( $this->get_readable_backends() as $backend ) {
				$cleared = $backend->unschedule_hook( $hook );
				if ( true !== $cleared ) {
					return $cleared;
				}
			}

			return true;
		} catch ( \Throwable $exception ) {
			return self::get_failure( $exception );
		}
	}

	// endregion

	// region METHODS

	/**
	 * Unschedules every hook the footprint names under cron_hooks and as_hooks, and logs a warning for each one that stays scheduled.
	 *
	 * A plugin calls it on deactivation, because a job left behind would fire a hook that no code handles.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @phpstan-param array{cron_hooks?: list<non-empty-string>, as_hooks?: list<non-empty-string>, ...} $footprint
	 *
	 * @param   array<string, mixed> $footprint The plugin's stored data by kind, as its uninstall hands it to the engine.
	 *
	 * @throws  InvalidArgumentException Thrown when a hook name is invalid.
	 *
	 * @return  void
	 */
	public function unschedule_footprint( array $footprint ): void {
		foreach ( array( ...( $footprint['cron_hooks'] ?? array() ), ...( $footprint['as_hooks'] ?? array() ) ) as $hook ) {
			$unscheduled = $this->unschedule_hook( $hook );
			if ( true !== $unscheduled ) {
				$this->logger->warning(
					'Could not unschedule {hook} on deactivation: {error}',
					array(
						'hook'      => $hook,
						'error'     => $unscheduled->get_error_message(),
						'exception' => $unscheduled->get_error_data(),
					)
				);
			}
		}
	}

	// endregion

	// region HELPERS

	/**
	 * Returns true when scheduling is ready, and otherwise an error with a developer notice.
	 *
	 * Action Scheduler initializes its store at init priority 1, so routing an earlier call to WP-Cron would split one hook across both schedulers.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $method The public method called, for the developer notice.
	 *
	 * @return  true|\WP_Error
	 */
	protected function check_ready( string $method ): true|\WP_Error {
		$ready = match ( true ) {
			0 === did_action( 'init' ) || \array_any( $this->backends, static fn ( BackendInterface $backend ): bool => BackendState::Initializing === $backend->get_state() )
				=> new \WP_Error( 'scheduler_not_ready', 'Scheduling waits until init has fired and Action Scheduler has initialized.' ),
			// Readiness is measured for the site the scheduler was built on, while another site may run other plugins or lack Action Scheduler's tables.
			get_current_blog_id() !== $this->blog_id
				=> new \WP_Error( 'scheduler_switched', 'Scheduling is not supported while switched to another site.' ),
			default => true,
		};

		if ( true !== $ready ) {
			_doing_it_wrong( esc_html( $method ), esc_html( $ready->get_error_message() ), '2.0.0' );
		}

		return $ready;
	}

	/**
	 * Returns the first backend that takes writes, which is WP-Cron when Action Scheduler does not.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  BackendInterface
	 */
	protected function get_writable_backend(): BackendInterface {
		return \array_find( $this->backends, static fn ( BackendInterface $backend ): bool => BackendState::Supported === $backend->get_state() ) ?? $this->wp_cron;
	}

	/**
	 * Returns the error that a write returns in place of a throw.
	 *
	 * A throw comes from code the scheduler does not own, such as another plugin's filter callback, and writes report every failure as an error.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   \Throwable $exception The throw.
	 *
	 * @return  \WP_Error
	 */
	protected static function get_failure( \Throwable $exception ): \WP_Error {
		return new \WP_Error( 'scheduler_failed', $exception->getMessage(), $exception );
	}

	/**
	 * Cancels every pending invocation of the hook on every readable backend, then checks that none is left.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   ScheduledHook $hook The hook to cancel.
	 *
	 * @return  true|\WP_Error
	 */
	protected function clear( ScheduledHook $hook ): true|\WP_Error {
		foreach ( $this->get_readable_backends() as $backend ) {
			$cleared = $backend->clear_scheduled_hook( $hook );
			if ( true !== $cleared ) {
				return $cleared;
			}
		}

		$census = $this->census( $hook );
		return match ( true ) {
			0 < $census['running_recurring'] => new \WP_Error( 'scheduler_running', "A recurring occurrence of hook '$hook->hook' is running and queues its successor when it completes." ),
			0 < $census['pending']           => new \WP_Error( 'scheduler_failed', "Hook '$hook->hook' still has pending invocations." ),
			default                          => true,
		};
	}

	/**
	 * Returns the hook's invocations summed over every readable backend.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   ScheduledHook $hook The hook to count.
	 *
	 * @return  Census
	 */
	protected function census( ScheduledHook $hook ): array {
		$census = array(
			'pending'           => 0,
			'pending_intervals' => array(),
			'running'           => 0,
			'running_recurring' => 0,
		);
		foreach ( $this->get_readable_backends() as $backend ) {
			$counted                      = $backend->census( $hook );
			$census['pending']           += $counted['pending'];
			$census['pending_intervals']  = \array_merge( $census['pending_intervals'], $counted['pending_intervals'] );
			$census['running']           += $counted['running'];
			$census['running_recurring'] += $counted['running_recurring'];
		}

		return $census;
	}

	/**
	 * Returns the backends whose store can be read and cleared, supported or not.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  list<BackendInterface>
	 */
	protected function get_readable_backends(): array {
		return \array_values( \array_filter( $this->backends, static fn ( BackendInterface $backend ): bool => \in_array( $backend->get_state(), array( BackendState::Supported, BackendState::Unsupported ), true ) ) );
	}

	// endregion
}
