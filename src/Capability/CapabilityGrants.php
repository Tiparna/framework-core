<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Capability;

use Psr\Log\LoggerInterface as PsrLoggerInterface;
use Tiparna\Framework\Core\ComponentInterface;
use Tiparna\Framework\Core\Infrastructure\Logging\GuardedLogger;
use Tiparna\Framework\Core\Infrastructure\Storage\OptionRows;
use Tiparna\Framework\Core\PluginIdentity;
use Tiparna\Framework\Core\Shared\Exception\InvalidArgumentException;
use Tiparna\Framework\Core\Shared\Exception\RuntimeException;

\defined( 'ABSPATH' ) || exit;

/**
 * Grants a plugin's capabilities to the roles that exist on each site, and records each grant in a ledger, so that a role created later still receives them and a pair the plugin stops declaring is revoked.
 *
 * WP_Roles::add_cap() does nothing for a missing role and core fires no action when a role is added, so a grant made once, at install, never reaches a role that appears afterwards.
 *
 * @since   2.0.0
 * @version 2.0.0
 *
 * @phpstan-type Pairs array<non-empty-string, list<non-empty-string>>
 */
final class CapabilityGrants implements ComponentInterface {
	// region FIELDS AND CONSTANTS

	/**
	 * The option that stores, on each site, the fingerprint of the last run and the grants made, autoloaded: the plugin's prefix followed by _capabilities.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     string
	 */
	protected string $ledger_option;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity     $identity The identity of the plugin whose capabilities are granted.
	 * @param   Pairs              $grants   The capabilities to grant, as lists keyed by role name.
	 * @param   PsrLoggerInterface $logger   The logger that records the writes that did not persist.
	 *
	 * @throws  InvalidArgumentException Thrown when the grants are invalid.
	 */
	public function __construct(
		PluginIdentity $identity,
		protected array $grants,
		protected PsrLoggerInterface $logger
	) {
		$this->ledger_option = "{$identity->prefix}_capabilities";
		$this->logger        = new GuardedLogger( $identity, $logger );

		foreach ( $grants as $role => $caps ) {
			if ( ! \is_string( $role ) || '' === $role || ! \is_array( $caps ) || ! \array_is_list( $caps ) || ! \array_all( $caps, static fn ( mixed $cap ): bool => \is_string( $cap ) && '' !== $cap ) ) {
				throw new InvalidArgumentException( "Role '$role' is not a non-empty name with a list of non-empty capability names." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
			}
		}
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
		add_action( 'updated_option', array( $this, 'forget_deleted_roles' ), 10, 3 );
	}

	// endregion

	// region HOOKS

	/**
	 * Revokes each ledgered pair no longer declared and grants each declared pair that its role lacks and the ledger does not list, once the declaration or the declared roles have changed since the last complete run.
	 *
	 * A ledgered pair that its role no longer holds, or holds as denied, was changed by hand, so it is never granted again.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function run(): void {
		$roles       = wp_roles();
		$present     = \array_keys( \array_intersect_key( $this->grants, $roles->roles ) );
		$fingerprint = \md5( (string) wp_json_encode( array( $this->grants, $present ) ) );
		if ( $this->get_row()['fingerprint'] === $fingerprint ) {
			return;
		}

		// The request loaded both autoloaded rows once, at its start, and the run writes each back whole, so it reads them as stored. The roles come first, because a run records its pending grants before it makes them.
		try {
			$stored        = $roles->use_db ? OptionRows::get( $roles->role_key )?->value : null;
			$stored_ledger = OptionRows::get( $this->ledger_option )?->value;
		} catch ( RuntimeException $exception ) {
			$this->logger->warning( 'The roles or ledger row could not be read, so the next request makes the capability changes.', array( 'exception' => $exception ) );
			return;
		}

		// Another request can write its stale copy of the autoloaded options back to a persistent object cache, and every later request would then come here again.
		if ( get_option( $this->ledger_option, null ) !== $stored_ledger ) {
			OptionRows::forget( $this->ledger_option );
		}

		if ( $roles->use_db && get_option( $roles->role_key, null ) !== $stored ) {
			OptionRows::forget( $roles->role_key );
		}

		$row = $this->parse_row( $stored_ledger );
		if ( $row['fingerprint'] === $fingerprint ) {
			return;
		}

		if ( \is_array( $stored ) ) {
			$roles->roles = \array_filter( $stored, 'is_array' );
			$roles->init_roles();
		}

		// WP_Roles::add_cap() and remove_cap() change the roles array but not the role objects, so the array holds what the request has stored.
		$owned = $row['grants'];
		foreach ( $row['pending'] as $role => $caps ) {
			foreach ( $caps as $cap ) {
				// A pending pair that its role holds was granted by a run that did not finish.
				if ( true === ( $this->get_capabilities( $roles->roles, $role )[ $cap ] ?? null ) && ! \in_array( $cap, $owned[ $role ] ?? array(), true ) ) {
					$owned[ $role ][] = $cap;
				}
			}
		}

		$ledger  = array();
		$revoked = array();
		foreach ( $owned as $role => $caps ) {
			$held = $this->get_capabilities( $roles->roles, $role );
			if ( \is_null( $held ) ) {
				continue;
			}

			foreach ( $caps as $cap ) {
				if ( \in_array( $cap, $this->grants[ $role ] ?? array(), true ) ) {
					$ledger[ $role ][] = $cap;
				} elseif ( (bool) ( $held[ $cap ] ?? false ) ) {
					$roles->get_role( $role )?->remove_cap( $cap );
					$revoked[ $role ][] = $cap;
				}
			}
		}

		$granted = array();
		foreach ( $this->grants as $role => $caps ) {
			$held = $this->get_capabilities( $roles->roles, $role );
			if ( \is_null( $held ) ) {
				continue;
			}

			foreach ( $caps as $cap ) {
				if ( ! \in_array( $cap, $ledger[ $role ] ?? array(), true ) && ! \array_key_exists( $cap, $held ) ) {
					$granted[ $role ][] = $cap;
				}
			}
		}

		// The pending write precedes the grants, so a request killed after granting leaves the next run a record that tells its grants from hand grants.
		if ( array() !== $granted ) {
			$this->write_row( '', $ledger, $granted );
			if ( $this->get_row()['pending'] !== $granted ) { // update_option() also returns false for an unchanged value, so the record is read back.
				$this->logger->warning( 'The ledger row did not keep the pending grants, so the next request makes them.' );
				return;
			}

			foreach ( $granted as $role => $caps ) {
				foreach ( $caps as $cap ) {
					$roles->get_role( $role )?->add_cap( $cap );
				}
			}
		}

		// A grant changes the request's copy of the roles even when the row refuses it, so the check reads the option that the next request loads.
		$stored  = get_option( $roles->role_key );
		$failed  = array();
		$pending = array();
		foreach ( $granted as $role => $caps ) {
			foreach ( $caps as $cap ) {
				if ( true === ( $this->get_capabilities( $stored, $role )[ $cap ] ?? null ) ) {
					$ledger[ $role ][] = $cap;
				} else {
					$pending[ $role ][] = $cap;
					$failed[]           = "grant $cap to $role";
				}
			}
		}

		foreach ( $revoked as $role => $caps ) {
			$kept = $this->get_capabilities( $stored, $role );
			foreach ( $caps as $cap ) {
				if ( \is_null( $kept ) || \array_key_exists( $cap, $kept ) ) {
					$ledger[ $role ][] = $cap;
					$failed[]          = "revoke $cap from $role";
				}
			}
		}

		$this->write_row( array() === $failed ? $fingerprint : '', $ledger, $pending );
		if ( array() === $failed ) {
			return;
		}

		$this->logger->warning( 'The roles row did not keep the capability changes {changes}, so the next request makes them again.', array( 'changes' => \implode( ', ', $failed ) ) );
	}

	/**
	 * Forgets the grants of each declared role that a write of the site's roles row deletes, so that the role is granted them again once it exists anew.
	 *
	 * WooCommerce's Reset capabilities tool deletes and recreates its roles within one request, which leaves the role names that the next run compares unchanged.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @param   string $option    The name of the option written.
	 * @param   mixed  $old_value The option's previous value.
	 * @param   mixed  $value     The option's new value.
	 *
	 * @return  void
	 */
	public function forget_deleted_roles( string $option, mixed $old_value, mixed $value ): void {
		global $wpdb;

		if ( $wpdb->get_blog_prefix() . 'user_roles' !== $option || ! \is_array( $old_value ) ) {
			return;
		}

		$deleted = \array_diff_key( \array_intersect_key( $old_value, $this->grants ), \is_array( $value ) ? $value : array() );
		if ( array() === $deleted ) {
			return;
		}

		$row = $this->get_row();
		$this->write_row( '', \array_diff_key( $row['grants'], $deleted ), \array_diff_key( $row['pending'], $deleted ) );
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the request's copy of the stored row.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  array{fingerprint: string, grants: Pairs, pending: Pairs}
	 */
	protected function get_row(): array {
		return $this->parse_row( get_option( $this->ledger_option ) );
	}

	/**
	 * Returns the row that a stored value holds, which reads as empty when the value is missing or is not a valid version 1 row.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed $row The stored value.
	 *
	 * @return  array{fingerprint: string, grants: Pairs, pending: Pairs}
	 */
	protected function parse_row( mixed $row ): array {
		if ( ! \is_array( $row ) || 1 !== ( $row['v'] ?? null ) ) {
			$row = array();
		}

		return array(
			'fingerprint' => \is_string( $row['fingerprint'] ?? null ) ? $row['fingerprint'] : '',
			'grants'      => $this->get_pairs( $row['grants'] ?? null ),
			'pending'     => $this->get_pairs( $row['pending'] ?? null ),
		);
	}

	/**
	 * Writes the row, autoloaded, so that the next run's comparison reads no row from the database.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $fingerprint The fingerprint, or an empty string when the next run has work to do.
	 * @param   Pairs  $grants      The ledger of grants made.
	 * @param   Pairs  $pending     The grants about to be made.
	 *
	 * @return  void
	 */
	protected function write_row( string $fingerprint, array $grants, array $pending ): void {
		update_option(
			$this->ledger_option,
			array(
				'v'           => 1,
				'fingerprint' => $fingerprint,
				'grants'      => $grants,
				'pending'     => $pending,
			),
			true
		);
	}

	/**
	 * Returns the capabilities that a roles array gives the role, or null when it holds no such role.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed  $roles The roles, keyed by name, as WP_Roles holds and stores them.
	 * @param   string $role  The role name.
	 *
	 * @return  array<array-key, mixed>|null
	 */
	protected function get_capabilities( mixed $roles, string $role ): ?array {
		$data = \is_array( $roles ) ? $roles[ $role ] ?? null : null;
		return \is_array( $data ) && \is_array( $data['capabilities'] ?? null ) ? $data['capabilities'] : null;
	}

	/**
	 * Returns the stored pairs that are lists of non-empty capability names keyed by non-empty role names, dropping the rest.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed $value The stored value.
	 *
	 * @return  Pairs
	 */
	protected function get_pairs( mixed $value ): array {
		$pairs = array();
		foreach ( \is_array( $value ) ? $value : array() as $role => $caps ) {
			if ( \is_string( $role ) && '' !== $role && \is_array( $caps ) ) {
				$pairs[ $role ] = \array_values( \array_filter( $caps, static fn ( mixed $cap ): bool => \is_string( $cap ) && '' !== $cap ) );
			}
		}

		return $pairs;
	}

	// endregion
}
