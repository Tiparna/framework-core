<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Shared\Exception;

\defined( 'ABSPATH' ) || exit;

/**
 * An exception thrown when an argument fails validation.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
class InvalidArgumentException extends \InvalidArgumentException implements ExceptionInterface {}
