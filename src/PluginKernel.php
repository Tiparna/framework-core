<?php declare( strict_types=1 );

namespace DeepWebSolutions\Framework\Core;

use DeepWebSolutions\Framework\Shared\Exception\LogicException;
use Psr\Container\ContainerInterface as PsrContainerInterface;

\defined( 'ABSPATH' ) || exit;

/**
 * Constructs a plugin's enabled components through the container, then registers their hooks.
 *
 * The container must build any component class it is given and return one shared instance per entry, because PSR-11 promises neither.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
final class PluginKernel {
	// region FIELDS AND CONSTANTS

	/**
	 * The classes whose gate returned false.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     list<class-string<ComponentInterface>>
	 */
	protected(set) array $skipped = array();

	/**
	 * The classes walked so far, as keys.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     array<class-string, true>
	 */
	protected array $visited = array();

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PsrContainerInterface $container The container that builds each component.
	 */
	public function __construct(
		protected PsrContainerInterface $container
	) {}

	// endregion

	// region METHODS

	/**
	 * Constructs every enabled component, then registers their hooks in walk order.
	 *
	 * Construction finishes before the first registration, so a failing definition or constructor leaves no component hook behind.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   list<class-string> $roots The top-level component classes, in order.
	 *
	 * @throws  LogicException Thrown when a class is not a component, appears twice in the tree, or resolves to an entry of another type.
	 *
	 * @return  void
	 */
	public function boot( array $roots ): void {
		foreach ( $this->resolve( $roots ) as $component ) {
			$component->register_hooks();
		}
	}

	// endregion

	// region HELPERS

	/**
	 * Constructs each enabled class and, depth first, its enabled descendants.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   list<class-string> $classes The classes to walk, in order.
	 *
	 * @throws  LogicException Thrown when a class is not a component, appears twice in the tree, or resolves to an entry of another type.
	 *
	 * @return  list<ComponentInterface>
	 */
	protected function resolve( array $classes ): array {
		$components = array();
		foreach ( $classes as $class ) {
			if ( ! \is_a( $class, ComponentInterface::class, true ) ) {
				throw new LogicException( "Class '$class' does not implement ComponentInterface." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
			}

			if ( isset( $this->visited[ $class ] ) ) {
				throw new LogicException( "Component '$class' appears twice in the tree." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
			}

			$this->visited[ $class ] = true;

			if ( \is_a( $class, ConditionalComponentInterface::class, true ) && ! $class::should_load() ) {
				$this->skipped[] = $class;
				continue;
			}

			$component = $this->container->get( $class );
			if ( ! $component instanceof $class ) {
				throw new LogicException( "The container entry '$class' has type '" . \get_debug_type( $component ) . "', not that class." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
			}

			$components[] = $component;
			if ( \is_a( $class, CompositeComponentInterface::class, true ) ) {
				\array_push( $components, ...$this->resolve( $class::get_child_component_classes() ) ); // Children come from a static method, so the visited set covers every node the walk can reach.
			}
		}

		return $components;
	}

	// endregion
}
