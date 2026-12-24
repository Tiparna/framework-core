<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Infrastructure\Logging;

use Psr\Log\InvalidArgumentException as PsrInvalidArgumentException;
use Tiparna\Framework\Core\PluginIdentity;

\defined( 'ABSPATH' ) || exit;

/**
 * Writes log records to the PHP error log and to Query Monitor.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
final class ErrorLogLogger extends AbstractLogger {
	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity $identity  The identity of the plugin, whose slug starts every record.
	 * @param   string|null    $threshold Optional. The lowest level to log, which replaces the default of warning, or of every level under WP_DEBUG. Default is null.
	 *
	 * @throws  PsrInvalidArgumentException Thrown when the threshold is not a PSR-3 level.
	 */
	public function __construct(
		protected PluginIdentity $identity,
		?string $threshold = null
	) {
		parent::__construct( $threshold );
	}

	// endregion

	// region INHERITED METHODS

	/**
	 * Writes a record to the PHP error log and fires Query Monitor's action for its level.
	 *
	 * Records below the threshold are dropped, and without one, records below warning are dropped unless WP_DEBUG is on.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed              $level   The record's level, one of the PsrLogLevel constants.
	 * @param   string|\Stringable $message The message, with placeholders.
	 * @param   array<mixed>       $context The values to interpolate, and any Throwable to write after the message under the exception key.
	 *
	 * @throws  PsrInvalidArgumentException Thrown when the level is not a PSR-3 level.
	 *
	 * @return  void
	 */
	#[\Override]
	public function log( mixed $level, string|\Stringable $message, array $context = array() ): void {
		$severity = $this->get_severity( $level );
		if ( $severity < $this->get_threshold() ) {
			return;
		}

		\error_log( $this->format_record( $this->identity, $level, $this->interpolate( (string) $message, $context ), $context ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Writing to the error log is this logger's purpose.
		try {
			do_action( "qm/$level", $message, $context );
		} catch ( \Throwable $exception ) {
			\error_log( $this->format_record( $this->identity, $level, "The logger failed: $exception", array() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The error log already holds the record, so only the failure is missing.
		}
	}

	// endregion
}
