<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Shared\Serialization;

\defined( 'ABSPATH' ) || exit;

/**
 * An object that round-trips through an array of scalars, null and arrays of them, which any store keeps whatever namespace the object's class is scoped under.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
interface ArrayableInterface {
	/**
	 * Returns the object's values as scalars, null and arrays of them.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  array<mixed>
	 */
	public function to_array(): array;

	/**
	 * Returns the object that a row describes, or null when the class cannot read the row.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   array<mixed> $row The row.
	 *
	 * @return  static|null
	 */
	public static function from_array( array $row ): ?static;
}
