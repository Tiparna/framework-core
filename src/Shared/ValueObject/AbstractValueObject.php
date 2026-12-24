<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Shared\ValueObject;

\defined( 'ABSPATH' ) || exit;

/**
 * Optional base that compares every property of two value objects of the same class.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
abstract readonly class AbstractValueObject implements ValueObjectInterface {
	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	final public function equals( ValueObjectInterface $other ): bool {
		return static::class === $other::class && self::are_equal( (array) $this, (array) $other ); // An array cast holds every property, including the private ones of parent classes.
	}

	// endregion

	// region HELPERS

	/**
	 * Returns whether two values are equal, recursing into arrays.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed $value The value on this object.
	 * @param   mixed $other The value on the other object.
	 *
	 * @return  bool
	 */
	private static function are_equal( mixed $value, mixed $other ): bool {
		return match ( true ) {
			$value instanceof ValueObjectInterface => $other instanceof ValueObjectInterface && $value::class === $other::class && $value->equals( $other ),
			$value instanceof \DateTimeInterface   => $other instanceof \DateTimeInterface && $value->format( 'U.u' ) === $other->format( 'U.u' ),
			\is_array( $value )                    => \is_array( $other ) && \array_keys( $value ) === \array_keys( $other ) && \array_all( $value, static fn ( mixed $item, int|string $key ): bool => self::are_equal( $item, $other[ $key ] ) ),
			default                                => $value === $other,
		};
	}

	// endregion
}
