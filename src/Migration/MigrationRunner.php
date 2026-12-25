<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Migration;

use Psr\Clock\ClockInterface as PsrClockInterface;
use Psr\Log\LoggerInterface as PsrLoggerInterface;
use Tiparna\Framework\Core\ComponentInterface;
use Tiparna\Framework\Core\Infrastructure\Locking\Lock;
use Tiparna\Framework\Core\Infrastructure\Locking\LockClaim;
use Tiparna\Framework\Core\Infrastructure\Logging\GuardedLogger;
use Tiparna\Framework\Core\Infrastructure\Scheduling\ScheduledHook;
use Tiparna\Framework\Core\Infrastructure\Scheduling\SchedulerInterface;
use Tiparna\Framework\Core\Infrastructure\Storage\OptionRows;
use Tiparna\Framework\Core\PluginIdentity;
use Tiparna\Framework\Core\Shared\Clock\SystemClock;
use Tiparna\Framework\Core\Shared\Exception\InvalidArgumentException;
use Tiparna\Framework\Core\Shared\Exception\RuntimeException;

\defined( 'ABSPATH' ) || exit;

/**
 * Brings a plugin's stored data to the revision its code expects, running the pending migration steps in order under a database lock.
 *
 * Plain steps run on wp_loaded of any request. Batched steps run only from the runner's own scheduled hook, so no visitor waits for bulk work, and only once the plugin's boot/succeeded action has fired. A plugin runs one runner, since the plugin's slug names the scheduled hook.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
final class MigrationRunner implements ComponentInterface {
	// region FIELDS AND CONSTANTS

	/**
	 * The seconds that a run's hold on the lock lasts after it is taken or refreshed, after which another run takes the lock over.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     int
	 */
	protected const int LOCK_TTL = 600;

	/**
	 * The seconds after a failure in which only the notice's Run the update now link runs the failed step again.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     int
	 */
	protected const int RETRY_DELAY = 600;

	/**
	 * The option that stores the data revision, which starts the name of every other option the runner owns.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     string
	 */
	protected string $option;

	/**
	 * The clock that the lock, the batch budget and the wait after a failure read.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     PsrClockInterface
	 */
	protected PsrClockInterface $clock;

	/**
	 * The lock that keeps every other run out while one runs the steps.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     Lock
	 */
	protected Lock $lock;

	/**
	 * The hook that runs the steps in the background, built once so that a slug too long to name it fails at construction.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     ScheduledHook
	 */
	protected ScheduledHook $scheduled_hook;

	/**
	 * The token that names this runner's hold on the lock.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     string
	 */
	protected string $owner;

	/**
	 * The time at which this request's budget ends, set when its first step or batch begins and kept for every later run in the request.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     float|null
	 */
	protected ?float $deadline = null;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity                                         $identity         The plugin's identity, whose prefix starts the option that stores the data revision, {prefix}_revision.
	 * @param   list<(callable(): void)|BatchedMigrationStepInterface> $steps            The migration steps, append-only, where index 0 brings the data to revision 1.
	 * @param   PsrLoggerInterface                                     $logger           The logger that records failures and warnings.
	 * @param   SchedulerInterface                                     $scheduler        The scheduler that runs the runner's hook in the background.
	 * @param   int                                                    $batch_time_limit Optional. The seconds, from 1, that a request spends on steps and batches before it pauses. Default is 20.
	 * @param   PsrClockInterface|null                                 $clock            Optional. The clock. Default is the system clock.
	 *
	 * @throws  InvalidArgumentException Thrown when the slug cannot root the scheduled hook.
	 */
	public function __construct(
		protected PluginIdentity $identity,
		protected array $steps,
		protected PsrLoggerInterface $logger,
		protected SchedulerInterface $scheduler,
		protected int $batch_time_limit = 20,
		?PsrClockInterface $clock = null
	) {
		$this->option         = "{$identity->prefix}_revision";
		$this->clock          = $clock ?? new SystemClock();
		$this->lock           = new Lock( $identity, 'revision_lock', self::LOCK_TTL, $this->clock );
		$this->scheduled_hook = new ScheduledHook( "{$identity->hook_root}/migration/run" );
		$this->owner          = wp_generate_uuid4();
		$this->logger         = new GuardedLogger( $identity, $logger );
	}

	// endregion

	// region GETTERS

	/**
	 * Returns the stored data revision, where a missing or malformed value reads as 0, which run() re-checks under the lock.
	 *
	 * A plugin's data revision is stored in its {prefix}_revision option.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $option The option that stores the data revision.
	 *
	 * @return  int<0, max>
	 */
	public static function get_revision( string $option ): int {
		return \max( 0, \filter_var( get_option( $option, 0 ), \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE ) ?? 0 );
	}

	/**
	 * Returns whether the next pending step is batched and the last run's error message, or null when no step is pending.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @internal
	 *
	 * @return  array{batched: bool, error: string|null}|null
	 */
	public function get_status(): ?array {
		$revision = self::get_revision( $this->option );
		if ( $revision >= \count( $this->steps ) ) {
			return null;
		}

		return array(
			'batched' => $this->steps[ $revision ] instanceof BatchedMigrationStepInterface,
			'error'   => $this->get_error()['message'] ?? null,
		);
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
		add_action( 'wp_loaded', array( $this, 'run' ) );
		add_action( $this->scheduled_hook->hook, array( $this, 'run' ) );
		new MigrationNotice( $this->identity, $this, $this->scheduled_hook )->register_hooks();
	}

	// endregion

	// region HOOKS

	/**
	 * Runs the pending steps under the lock, pausing at a batched step outside the runner's hook or before the plugin has booted, or once the request's budget is spent.
	 *
	 * After a failure it waits out the retry delay, so that a broken step does not run on every request, unless the notice's link asks for the run or the environment is local or development, where the step is being fixed.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @throws  \Throwable Thrown when a step fails in a local or development environment, after its error was recorded.
	 *
	 * @return  void
	 */
	public function run(): void {
		$target = \count( $this->steps );
		$cached = self::get_revision( $this->option );
		if ( $cached === $target ) {
			return;
		}

		$is_local = \in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		$error    = $this->get_error();
		if ( ! \is_null( $error ) && $this->clock->now()->getTimestamp() <= $error['at'] + self::RETRY_DELAY && ! $is_local && ! doing_action( "admin_post_{$this->scheduled_hook->hook}_now" ) ) {
			return;
		}

		// Until the plugin boots a batched step waits unscheduled, since a failed boot can leave the code it reads through unloaded, and the first request that boots schedules it.
		$booted = 0 < did_action( "{$this->identity->hook_root}/boot/succeeded" );
		if ( ( $this->steps[ $cached ] ?? null ) instanceof BatchedMigrationStepInterface ) {
			if ( ! $booted ) {
				return;
			}

			// Outside the hook a pending batched step only schedules the hook and takes no lock, and where the cached revision is stale, the hook's run clears it and runs whichever steps are pending.
			if ( ! doing_action( $this->scheduled_hook->hook ) ) {
				$this->schedule_continuation();
				return;
			}
		}

		try {
			$claim = $this->lock->acquire( $this->owner );
		} catch ( RuntimeException $exception ) {
			$this->logger->warning(
				'Could not take the data migration lock: {error}',
				array(
					'error'     => $exception->getMessage(),
					'exception' => $exception,
				)
			);
			return;
		}

		if ( LockClaim::Busy === $claim ) {
			return;
		}

		$revision = null;
		try {
			$row = OptionRows::get( $this->option );

			// A malformed revision stops the run, because reading it as 0 would run every step again.
			$stored = \is_null( $row ) ? 0 : \filter_var( $row->raw, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE );
			if ( \is_null( $stored ) || $stored < 0 ) {
				throw new RuntimeException( "The stored data revision '$row->raw' is not a non-negative integer." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
			}

			$revision = $stored;
			if ( \is_null( $row ) || $revision !== $cached ) { // Another request can write its stale copy of the autoloaded options back to a persistent object cache, where a 0 reads like a missing row, and every later request would then come here again.
				OptionRows::forget( $this->option );
			}

			if ( $revision > $target ) {
				$this->checkpoint( $target ); // A re-upgrade then re-runs the newer, convergent steps over the rollback-era data.
				$this->logger->warning(
					'The stored data revision {stored} is above the code\'s revision {target}, so it was written back.',
					array(
						'stored' => $revision,
						'target' => $target,
					)
				);
				$revision = $target;
			} elseif ( LockClaim::TakenOver === $claim ) { // A run that ends by itself releases its lock, so the last one was killed.
				$this->record_error( 'Step ' . ( $revision + 1 ) . ' did not finish within ' . self::LOCK_TTL / MINUTE_IN_SECONDS . ' minutes.', $revision );
				$this->logger->warning(
					'Data migration step {step} did not finish within {minutes} minutes, so it runs again.',
					array(
						'step'    => $revision + 1,
						'minutes' => self::LOCK_TTL / MINUTE_IN_SECONDS,
					)
				);
			}

			if ( \is_null( $row ) ) {
				add_option(
					"{$this->option}_first_run",
					array(
						'v'  => 1,
						'at' => $this->clock->now()->getTimestamp(),
					),
					'',
					false
				);
			}

			while ( $revision < $target ) {
				if ( ! $this->refresh_lock( $revision ) ) { // The previous checkpoint fired option hooks, so another run may have taken the lock over since the last check.
					return;
				}

				$step = $this->steps[ $revision ];
				if ( $step instanceof BatchedMigrationStepInterface && ! $booted ) {
					$this->release_lock();
					return;
				}

				$memory_limit = wp_convert_hr_to_bytes( (string) \ini_get( 'memory_limit' ) );
				$spent        = ! \is_null( $this->deadline ) && ( $this->get_time() >= $this->deadline || ( 0 < $memory_limit && \memory_get_usage( true ) > 0.9 * $memory_limit ) );
				if ( $spent || ( $step instanceof BatchedMigrationStepInterface && ! doing_action( $this->scheduled_hook->hook ) ) ) {
					$this->release_lock(); // The lock goes first, so that the continuation can take it.
					$this->schedule_continuation();

					return;
				}

				$this->deadline ??= $this->get_time() + $this->batch_time_limit;

				$position = null;
				$last_id  = 0;
				$next_id  = null;
				if ( $step instanceof BatchedMigrationStepInterface ) {
					$position = OptionRows::get( "{$this->option}_position" );
					$value    = $position?->value;
					if ( \is_array( $value ) && 1 === ( $value['v'] ?? null ) && ( $value['revision'] ?? null ) === $revision && \is_int( $value['last_id'] ?? null ) ) { // A run whose lock was taken over can leave the position of an earlier step.
						$last_id = $value['last_id'];
					}

					$next_id = $step->process_batch( $last_id );
					if ( wp_cache_supports( 'flush_runtime' ) ) {
						wp_cache_flush_runtime();
					}
				} else {
					$step();
				}

				if ( ! $this->refresh_lock( $revision ) ) { // A run whose lock was taken over must leave the revision and the error row to the run that holds it now.
					return;
				}

				if ( \is_null( $next_id ) ) {
					$this->checkpoint( $revision + 1 );
					++$revision;
				} elseif ( $next_id !== $last_id ) {
					$value = array(
						'v'        => 1,
						'revision' => $revision,
						'last_id'  => $next_id,
					);
					if ( \is_null( $position ) ) { // A row that another run changed since the read stays as it is, and the next batch starts from it.
						OptionRows::insert( "{$this->option}_position", $value );
					} else {
						OptionRows::replace( $position, $value );
					}
				}

				if ( false !== get_option( "{$this->option}_error" ) ) { // The step or batch succeeded, so a recorded failure is no longer current.
					delete_option( "{$this->option}_error" );
				}
			}
		} catch ( \Throwable $exception ) {
			if ( $this->refresh_lock( $revision ?? 0 ) ) {
				$this->record_error( $exception->getMessage(), $revision );
			}

			$this->logger->error(
				'Data migration failed: {message}',
				array(
					'message'   => $exception->getMessage(),
					'exception' => $exception,
				)
			);

			$this->release_lock();
			if ( $is_local ) {
				throw $exception;
			}

			return;
		}

		$this->release_lock();
	}

	// endregion

	// region HELPERS

	/**
	 * Refreshes this run's hold on the lock and returns whether the run still holds it, logging a warning when another run took the lock over or the refresh failed.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   int $revision The revision this run has reached.
	 *
	 * @return  bool
	 */
	protected function refresh_lock( int $revision ): bool {
		try {
			if ( $this->lock->refresh( $this->owner ) ) {
				return true;
			}

			$this->logger->warning( 'Another run took over the data migration lock, so this run stopped at revision {revision}.', array( 'revision' => $revision ) );
		} catch ( RuntimeException $exception ) {
			$this->logger->warning(
				'Could not refresh the data migration lock, so this run stopped at revision {revision}: {error}',
				array(
					'revision'  => $revision,
					'error'     => $exception->getMessage(),
					'exception' => $exception,
				)
			);
		}

		return false;
	}

	/**
	 * Releases this run's hold on the lock, and leaves a lock that another run took over in place.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	protected function release_lock(): void {
		try {
			$this->lock->release( $this->owner );
		} catch ( RuntimeException $exception ) {
			$this->logger->warning(
				'Could not release the data migration lock, which expires in {minutes} minutes: {error}',
				array(
					'minutes'   => self::LOCK_TTL / MINUTE_IN_SECONDS,
					'error'     => $exception->getMessage(),
					'exception' => $exception,
				)
			);
		}
	}

	/**
	 * Schedules the runner's next invocation, and logs a scheduler failure, which a later request retries.
	 *
	 * Inside its own hook a running Action Scheduler invocation satisfies the enqueue, so the next request or process continues, and a queue run that keeps claiming, as wp action-scheduler run does, finds nothing of the runner's due and ends.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	protected function schedule_continuation(): void {
		$scheduled = $this->scheduler->enqueue( $this->scheduled_hook );
		if ( true !== $scheduled ) {
			$this->logger->warning(
				'Could not schedule the next data migration run: {error}',
				array(
					'error'     => $scheduled->get_error_message(),
					'exception' => $scheduled->get_error_data(),
				)
			);
		}
	}

	/**
	 * Records a reached revision, and the highest revision ever reached, and clears the position of the step that was running.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   int $revision The revision reached.
	 *
	 * @throws  RuntimeException Thrown when the revision is not written.
	 *
	 * @return  void
	 */
	protected function checkpoint( int $revision ): void {
		delete_option( "{$this->option}_position" ); // The position goes first, so that a request killed in between makes the step start over instead of skipping records in a later run.
		if ( ! update_option( $this->option, $revision, true ) ) {
			throw new RuntimeException( "Could not record data revision '$revision'." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}

		if ( $revision > self::get_revision( "{$this->option}_high_water" ) ) {
			update_option( "{$this->option}_high_water", $revision, false );
		}
	}

	/**
	 * Writes the error row, keeping the time of the first failure in a row of failures.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string   $message  The failure's message.
	 * @param   int|null $revision The revision whose step failed, or null for a failure before any step.
	 *
	 * @return  void
	 */
	protected function record_error( string $message, ?int $revision ): void {
		$now = $this->clock->now()->getTimestamp();
		update_option(
			"{$this->option}_error",
			array(
				'v'        => 1,
				'revision' => $revision,
				'message'  => $message,
				'since'    => $this->get_error()['since'] ?? $now,
				'at'       => $now,
			),
			false
		);
	}

	/**
	 * Returns the stored error's message, the time the failure began and the time of the last failure, or null when no valid version 1 row is stored.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  array{message: string, since: int, at: int}|null
	 */
	protected function get_error(): ?array {
		$row = get_option( "{$this->option}_error", null );
		if ( ! \is_array( $row ) || 1 !== ( $row['v'] ?? null ) || ! \is_string( $row['message'] ?? null ) || ! \is_int( $row['since'] ?? null ) || ! \is_int( $row['at'] ?? null ) ) {
			return null;
		}

		return array(
			'message' => $row['message'],
			'since'   => $row['since'],
			'at'      => $row['at'],
		);
	}

	/**
	 * Returns the clock's time in seconds, with microseconds.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  float
	 */
	protected function get_time(): float {
		return (float) $this->clock->now()->format( 'U.u' );
	}

	// endregion
}
