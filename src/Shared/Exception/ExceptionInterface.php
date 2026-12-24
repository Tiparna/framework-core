<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Shared\Exception;

\defined( 'ABSPATH' ) || exit;

/**
 * Marks the exceptions the framework defines, so a caller can tell the framework's failures apart.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
interface ExceptionInterface extends \Throwable {}
