<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Infrastructure\Logging;

use Psr\Log\AbstractLogger as PsrAbstractLogger;
use Psr\Log\InvalidArgumentException as PsrInvalidArgumentException;
use Psr\Log\LogLevel as PsrLogLevel;
use Tiparna\Framework\Core\PluginIdentity;

\defined( 'ABSPATH' ) || exit;

/**
 * Ranks, interpolates and formats log records for the framework's loggers, each of which writes them in its own log() method.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
abstract class AbstractLogger extends PsrAbstractLogger {
	// region FIELDS AND CONSTANTS

	/**
	 * The severity of each level, as WooCommerce ranks them.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     array<string, int>
	 */
	protected const array SEVERITIES = array(
		PsrLogLevel::EMERGENCY => 800,
		PsrLogLevel::ALERT     => 700,
		PsrLogLevel::CRITICAL  => 600,
		PsrLogLevel::ERROR     => 500,
		PsrLogLevel::WARNING   => 400,
		PsrLogLevel::NOTICE    => 300,
		PsrLogLevel::INFO      => 200,
		PsrLogLevel::DEBUG     => 100,
	);

	/**
	 * The severity of the lowest level logged, or null for the WP_DEBUG default.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     int|null
	 */
	protected ?int $threshold = null;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string|null $threshold Optional. The lowest level to log, which replaces the default of warning, or of every level under WP_DEBUG. Default is null.
	 *
	 * @throws  PsrInvalidArgumentException Thrown when the threshold is not a PSR-3 level.
	 */
	public function __construct( ?string $threshold = null ) {
		if ( ! \is_null( $threshold ) ) {
			$this->threshold = $this->get_severity( $threshold );
		}
	}

	// endregion

	// region METHODS

	/**
	 * Returns the severity of the level.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @phpstan-assert string $level
	 *
	 * @param   mixed $level The level, one of the PsrLogLevel constants.
	 *
	 * @throws  PsrInvalidArgumentException Thrown when the level is not a PSR-3 level.
	 *
	 * @return  int
	 */
	protected function get_severity( mixed $level ): int {
		if ( ! \is_string( $level ) || ! \array_key_exists( $level, self::SEVERITIES ) ) {
			$shown = \is_string( $level ) ? $level : \get_debug_type( $level );
			throw new PsrInvalidArgumentException( "Log level '$shown' is not a PSR-3 level." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
		}

		return self::SEVERITIES[ $level ];
	}

	/**
	 * Returns the severity of the lowest level logged: the threshold's, or without one, debug under WP_DEBUG and warning otherwise.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  int
	 */
	protected function get_threshold(): int {
		return $this->threshold ?? self::SEVERITIES[ \defined( 'WP_DEBUG' ) && WP_DEBUG ? PsrLogLevel::DEBUG : PsrLogLevel::WARNING ];
	}

	/**
	 * Replaces each {key} placeholder in the message with its scalar, null or Stringable context value, with its line breaks escaped.
	 *
	 * Only the values the message uses are cast, and a placeholder whose value throws while casting stays as it is, because PSR-3 forbids a context value from making logging fail. Line breaks are escaped so that a value cannot start a forged record.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string       $message The message with placeholders.
	 * @param   array<mixed> $context The values to interpolate.
	 *
	 * @return  string
	 */
	protected function interpolate( string $message, array $context ): string {
		$replacements = array();
		foreach ( $context as $key => $value ) {
			$placeholder = '{' . $key . '}';
			if ( ! \str_contains( $message, $placeholder ) || ! ( \is_null( $value ) || \is_scalar( $value ) || $value instanceof \Stringable ) ) {
				continue;
			}

			try {
				$replacements[ $placeholder ] = \str_replace( array( "\r", "\n" ), array( '\r', '\n' ), (string) $value );
			} catch ( \Throwable ) {
				continue;
			}
		}

		return \strtr( $message, $replacements );
	}

	/**
	 * Returns the context with each value that JSON cannot encode replaced by the name of its type, and a Throwable under the exception key by its text.
	 *
	 * JSON would turn a Throwable into an empty object, and a jsonSerialize() that throws would escape the logger.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   array<mixed> $context The record's context.
	 *
	 * @return  array<mixed>
	 */
	protected function get_encodable_context( array $context ): array {
		foreach ( $context as $key => $value ) {
			if ( 'exception' === $key && $value instanceof \Throwable ) {
				$context[ $key ] = (string) $value;
				continue;
			}

			try {
				$json = wp_json_encode( $value );
			} catch ( \Throwable ) {
				$json = false;
			}

			if ( false === $json ) {
				$context[ $key ] = \get_debug_type( $value );
			}
		}

		return $context;
	}

	/**
	 * Returns the record as one entry of the PHP error log: the plugin's slug and the level, the message, and any Throwable under the context's exception key on the lines after.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity $identity The identity of the plugin the record belongs to.
	 * @param   string         $level    The record's level.
	 * @param   string         $message  The message as it is written.
	 * @param   array<mixed>   $context  The record's context.
	 *
	 * @return  string
	 */
	protected function format_record( PluginIdentity $identity, string $level, string $message, array $context ): string {
		$exception = $context['exception'] ?? null;
		return "[$identity->slug.$level] $message" . ( $exception instanceof \Throwable ? "\n$exception" : '' );
	}

	// endregion
}
