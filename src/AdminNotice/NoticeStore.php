<?php declare( strict_types=1 );

namespace DeepWebSolutions\Framework\Core\AdminNotice;

use DeepWebSolutions\Framework\Core\PluginIdentity;
use DeepWebSolutions\Framework\Shared\Exception\InvalidArgumentException;
use DeepWebSolutions\Framework\Shared\Exception\LogicException;

\defined( 'ABSPATH' ) || exit;

/**
 * Keeps a plugin's admin notices by scope and owner, and each viewer's dismissals and showings of them.
 *
 * The prefix names the storage keys. Each scope keeps its notices as one array by id: site notices in the {prefix}_notices option, network notices in the {prefix}_network_notices network option, user notices in the {prefix}_notices user option, and request notices in the instance. A viewer's dismissals, and the one-shots shown to them that others still see, are kept in their {prefix}_hidden_notices user option, or for network notices in their {prefix}_network_hidden_notices user meta, keyed by network.
 *
 * @since   2.0.0
 * @version 2.0.0
 *
 * @internal
 */
final class NoticeStore {
	// region FIELDS AND CONSTANTS

	/**
	 * The segments a prefix may not contain, because the storage keys put them after a prefix, so such a prefix could name another plugin's keys.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     list<string>
	 */
	protected const array RESERVED_SEGMENTS = array( 'network', 'hidden' );

	/**
	 * The rows of the request notices, by id.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     array<mixed>
	 */
	protected array $request_notices = array();

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity $identity The plugin's identity, whose prefix has no network or hidden segment.
	 *
	 * @throws  InvalidArgumentException Thrown when the prefix has a network or hidden segment.
	 */
	public function __construct(
		protected PluginIdentity $identity
	) {
		if ( array() !== \array_intersect( \explode( '_', $identity->prefix ), self::RESERVED_SEGMENTS ) ) {
			throw new InvalidArgumentException( "Notices prefix '$identity->prefix' has a 'network' or 'hidden' segment." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
		}
	}

	// endregion

	// region GETTERS

	/**
	 * Returns the owner of the scope's notices: 0 for the request, otherwise the user, or the current blog or network, so code inside switch_to_blog() addresses the switched site.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope   The scope.
	 * @param   int         $user_id The user of user notices, where 0 is the current user.
	 *
	 * @throws  InvalidArgumentException Thrown when a user is given for another scope.
	 * @throws  LogicException           Thrown when user notices have no user and nobody is logged in.
	 *
	 * @return  int
	 */
	public function get_owner( NoticeScope $scope, int $user_id ): int {
		if ( NoticeScope::User !== $scope ) {
			if ( 0 !== $user_id ) {
				throw new InvalidArgumentException( "A $scope->value notice belongs to no user, but user '$user_id' was given." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
			}

			return match ( $scope ) {
				NoticeScope::Request => 0,
				NoticeScope::Site    => get_current_blog_id(),
				default              => get_current_network_id(),
			};
		}

		$user_id = $user_id ?: get_current_user_id();
		if ( $user_id < 1 ) {
			throw new LogicException( "A user notice needs a user, but it has user '$user_id'." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
		}

		return $user_id;
	}

	/**
	 * Returns the owner's unexpired notices of the scope by id.
	 *
	 * An entry that is not a valid notice of the scope, or has expired, is left out, and the scope's next write drops it.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope The scope.
	 * @param   int         $owner The owner.
	 *
	 * @return  array<string, Notice>
	 */
	public function read( NoticeScope $scope, int $owner ): array {
		$rows = match ( $scope ) {
			NoticeScope::Request => $this->request_notices,
			NoticeScope::User    => get_user_option( "{$this->identity->prefix}_notices", $owner ),
			NoticeScope::Site    => get_option( "{$this->identity->prefix}_notices" ),
			NoticeScope::Network => get_network_option( $owner, "{$this->identity->prefix}_network_notices" ),
		};

		$notices = array();
		foreach ( \is_array( $rows ) ? $rows : array() as $row ) {
			$notice = \is_array( $row ) ? Notice::from_array( $row ) : null;
			if ( ! \is_null( $notice ) && $scope === $notice->scope && ( \is_null( $notice->expires_at ) || $notice->expires_at > \time() ) ) {
				$notices[ $notice->id ] = $notice;
			}
		}

		return $notices;
	}

	/**
	 * Returns whether the user hid the notice, by dismissing it or, for a one-shot, by being shown it, where a shared notice is hidden from nobody.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   Notice $notice  The notice.
	 * @param   int    $user_id The user.
	 *
	 * @return  bool
	 */
	public function is_hidden( Notice $notice, int $user_id ): bool {
		if ( $notice->is_shared() ) {
			return false;
		}

		$state = $this->get_hidden( $notice->scope, $user_id )[ self::get_hidden_key( $notice->scope, $notice->id ) ]['state'] ?? null;
		return 'dismissed' === $state || ( 'delivered' === $state && ! $notice->persistent );
	}

	// endregion

	// region METHODS

	/**
	 * Writes the owner's notices of the scope, replacing those stored.
	 *
	 * User options go through wp_slash(), because the meta API unslashes what it stores.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope           $scope   The scope.
	 * @param   int                   $owner   The owner.
	 * @param   array<string, Notice> $notices The notices by id.
	 *
	 * @return  void
	 */
	public function write( NoticeScope $scope, int $owner, array $notices ): void {
		$rows = \array_map( static fn ( Notice $notice ): array => $notice->to_array(), $notices );
		match ( $scope ) {
			NoticeScope::Request => $this->request_notices = $rows,
			NoticeScope::User    => update_user_option( $owner, "{$this->identity->prefix}_notices", wp_slash( $rows ) ),
			NoticeScope::Site    => update_option( "{$this->identity->prefix}_notices", $rows, false ),
			NoticeScope::Network => update_network_option( $owner, "{$this->identity->prefix}_network_notices", $rows ),
		};
	}

	/**
	 * Deletes the owner's notice of the scope with the given id, and returns whether it was there.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope The scope.
	 * @param   int         $owner The owner.
	 * @param   string      $id    The notice's id.
	 *
	 * @return  bool
	 */
	public function delete( NoticeScope $scope, int $owner, string $id ): bool {
		$notices = $this->read( $scope, $owner );
		if ( ! isset( $notices[ $id ] ) ) {
			return false;
		}

		unset( $notices[ $id ] );
		$this->write( $scope, $owner, $notices );
		return true;
	}

	/**
	 * Records the user's dismissal or showing of a notice, replacing an earlier one, and returns whether it changed.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope   The notice's scope.
	 * @param   string      $id      The notice's id.
	 * @param   int         $user_id The user.
	 * @param   string      $state   Either 'dismissed' or 'delivered'.
	 *
	 * @return  bool
	 */
	public function hide( NoticeScope $scope, string $id, int $user_id, string $state ): bool {
		$hidden = $this->get_hidden( $scope, $user_id );
		$key    = self::get_hidden_key( $scope, $id );
		if ( ( $hidden[ $key ]['state'] ?? null ) === $state ) {
			return false;
		}

		$hidden[ $key ] = array(
			'state' => $state,
			'at'    => \time(),
		);
		if ( NoticeScope::Network === $scope ) {
			update_user_meta( $user_id, "{$this->identity->prefix}_network_hidden_notices", wp_slash( $hidden ) );
		} else {
			update_user_option( $user_id, "{$this->identity->prefix}_hidden_notices", wp_slash( $hidden ) );
		}

		return true;
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the user's dismissals and showings of the scope's notices, keyed as get_hidden_key() keys them: per site, or installation-wide for network notices.
	 *
	 * The two keys differ in name, because get_user_option() falls back to a network-wide key of the same name. An invalid entry is left out, and the next write drops it.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope   The scope.
	 * @param   int         $user_id The user.
	 *
	 * @return  array<string, array{state: string, at: int}>
	 */
	protected function get_hidden( NoticeScope $scope, int $user_id ): array {
		$stored = NoticeScope::Network === $scope ? get_user_meta( $user_id, "{$this->identity->prefix}_network_hidden_notices", true ) : get_user_option( "{$this->identity->prefix}_hidden_notices", $user_id );

		$hidden = array();
		foreach ( \is_array( $stored ) ? $stored : array() as $key => $entry ) {
			if ( \is_string( $key ) && \is_array( $entry ) && \is_string( $entry['state'] ?? null ) && \is_int( $entry['at'] ?? null ) ) {
				$hidden[ $key ] = array(
					'state' => $entry['state'],
					'at'    => $entry['at'],
				);
			}
		}

		return $hidden;
	}

	/**
	 * Returns the key of a notice's entry among a user's dismissals and showings, which names a network notice's network, because user meta is shared by every network of an installation.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope The notice's scope.
	 * @param   string      $id    The notice's id.
	 *
	 * @return  string
	 */
	protected static function get_hidden_key( NoticeScope $scope, string $id ): string {
		return NoticeScope::Network === $scope ? 'network:' . get_current_network_id() . ":$id" : "$scope->value:$id";
	}

	// endregion
}
