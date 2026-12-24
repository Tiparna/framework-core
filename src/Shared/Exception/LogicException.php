<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Shared\Exception;

\defined( 'ABSPATH' ) || exit;

/**
 * An exception thrown for a developer error that a code change fixes.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
class LogicException extends \LogicException implements ExceptionInterface {}
