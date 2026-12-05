<?php declare( strict_types=1 );

namespace DeepWebSolutions\Framework\Core\Caching;

use DeepWebSolutions\Framework\Core\Caching\Exceptions\InvalidCacheKeyException;
use DeepWebSolutions\Framework\Core\PluginIdentity;
use DeepWebSolutions\Framework\Shared\Exception\InvalidArgumentException;
use Psr\SimpleCache\CacheInterface as PsrCacheInterface;

\defined( 'ABSPATH' ) || exit;

/**
 * Caches values in a group of the current site's object cache named after a region under the plugin's prefix, and clears them all at once by changing the group's salt.
 *
 * Each entry is named by its key's hash, which never equals the group's last_changed key, and holds the salt it was stored under, so that clear() leaves one entry per key for the object cache to evict.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
final class ObjectCache implements PsrCacheInterface {
	// region FIELDS AND CONSTANTS

	/**
	 * The object cache group: the plugin's prefix, an underscore and the region.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     string
	 */
	protected string $group;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity $identity The identity of the plugin that owns the cache.
	 * @param   string         $region   The cache's region, which follows the plugin's prefix and an underscore in the group's name.
	 *
	 * @throws  InvalidArgumentException Thrown when the group's name is invalid.
	 */
	public function __construct(
		PluginIdentity $identity,
		string $region
	) {
		$this->group = "{$identity->prefix}_$region";
		if ( 1 !== \preg_match( '/\A[a-z][a-z0-9_-]{0,63}\z/', $this->group ) ) {
			throw new InvalidArgumentException( "Group '$this->group' is not a lowercase letter followed by up to 63 lowercase letters, digits, underscores and hyphens." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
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
	public function get( string $key, mixed $default = null ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- PSR-16 names the parameter, and callers may pass it by name.
		$entry = $this->read( $key );
		return \is_null( $entry ) ? $default : $entry[0];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function set( string $key, mixed $value, null|int|\DateInterval $ttl = null ): bool {
		$name     = \md5( CacheEntries::check_key( $key ) );
		$lifetime = CacheEntries::get_lifetime( $ttl );
		if ( ! \is_null( $lifetime ) && $lifetime <= 0 ) {
			return $this->delete( $key );
		}

		return wp_cache_set( $name, CacheEntries::wrap( $value, $this->get_salt() ?? $this->start_salt() ), $this->group, $lifetime ?? 0 );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function delete( string $key ): bool {
		$name = \md5( CacheEntries::check_key( $key ) );
		return wp_cache_delete( $name, $this->group ) || $this->is_absent( $name );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function clear(): bool {
		wp_cache_set_last_changed( $this->group );
		$salt = \bin2hex( \random_bytes( 8 ) ); // The last_changed time repeats within a microsecond, so an entry stored just before it could keep its salt.

		// A persistent cache that loses its server can keep the rest of the request in memory and report each write stored, so only a read past the request's copy shows the salt reached it.
		return wp_cache_set( 'last_changed', $salt, $this->group ) && wp_cache_get( 'last_changed', $this->group, true ) === $salt;
	}

	/**
	 * Returns the values of the keys, keyed by key, with the default for each key that misses.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   iterable<mixed> $keys    The keys, as strings or integers.
	 * @param   mixed           $default Optional. The value of a key that misses. Default is null.
	 *
	 * @throws  InvalidCacheKeyException Thrown when a key is invalid, before any is read.
	 *
	 * @return  array<string, mixed>
	 */
	#[\Override]
	public function getMultiple( iterable $keys, mixed $default = null ): iterable { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- PSR-16 names the parameter, and callers may pass it by name.
		$keys = CacheEntries::get_keys( $keys );
		if ( array() === $keys ) {
			return array();
		}

		$salt = $this->get_salt();
		if ( \is_null( $salt ) ) {
			return \array_fill_keys( $keys, $default );
		}

		$names   = \array_map( 'md5', $keys );
		$entries = wp_cache_get_multiple( $names, $this->group );

		$values = array();
		foreach ( $keys as $index => $key ) {
			$entry          = CacheEntries::unwrap( $entries[ $names[ $index ] ] ?? false, $salt );
			$values[ $key ] = \is_null( $entry ) ? $default : $entry[0];
		}

		return $values;
	}

	/**
	 * Stores the values under their keys and returns whether every one was stored.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   iterable<mixed>        $values The values, keyed by string or integer key.
	 * @param   null|int|\DateInterval $ttl    Optional. The lifetime of each entry, where null keeps it until the object cache evicts it and zero or less deletes it. Default is null.
	 *
	 * @throws  InvalidCacheKeyException Thrown when a key is invalid, before any is written.
	 *
	 * @return  bool
	 */
	#[\Override]
	public function setMultiple( iterable $values, null|int|\DateInterval $ttl = null ): bool {
		$entries = array();
		foreach ( $values as $key => $value ) {
			$entries[ \md5( CacheEntries::check_key( $key ) ) ] = $value;
		}

		$lifetime = CacheEntries::get_lifetime( $ttl );
		if ( ! \is_null( $lifetime ) && $lifetime <= 0 ) {
			return $this->delete_names( \array_keys( $entries ) );
		}

		if ( array() === $entries ) {
			return true;
		}

		$salt = $this->get_salt() ?? $this->start_salt();
		foreach ( $entries as $name => $value ) {
			$entries[ $name ] = CacheEntries::wrap( $value, $salt );
		}

		$stored = wp_cache_set_multiple( $entries, $this->group, $lifetime ?? 0 );
		return \array_all( \array_keys( $entries ), static fn ( string $name ): bool => true === ( $stored[ $name ] ?? false ) );
	}

	/**
	 * Deletes the keys' entries and returns whether every one is gone.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   iterable<mixed> $keys The keys, as strings or integers.
	 *
	 * @throws  InvalidCacheKeyException Thrown when a key is invalid, before any is deleted.
	 *
	 * @return  bool
	 */
	#[\Override]
	public function deleteMultiple( iterable $keys ): bool {
		return $this->delete_names( \array_map( 'md5', CacheEntries::get_keys( $keys ) ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	#[\Override]
	public function has( string $key ): bool {
		return ! \is_null( $this->read( $key ) );
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the stored value of the key wrapped in a list, or null when the key misses.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $key The key.
	 *
	 * @throws  InvalidCacheKeyException Thrown when the key is invalid.
	 *
	 * @return  array{mixed}|null
	 */
	protected function read( string $key ): ?array {
		$name = \md5( CacheEntries::check_key( $key ) );
		$salt = $this->get_salt();
		return \is_null( $salt ) ? null : CacheEntries::unwrap( wp_cache_get( $name, $this->group ), $salt );
	}

	/**
	 * Returns the group's salt, or null when it has none.
	 *
	 * The salt is read directly, because wp_cache_get_last_changed() stores a salt and fires an action for a group without one.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  string|null
	 */
	protected function get_salt(): ?string {
		$salt = wp_cache_get( 'last_changed', $this->group );
		return \is_string( $salt ) && '' !== $salt ? $salt : null;
	}

	/**
	 * Starts a salt for the group and returns it.
	 *
	 * The salt is started through wp_cache_set_last_changed(), because wp_cache_get_last_changed() would return a stored salt that no read accepts.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  string
	 */
	protected function start_salt(): string {
		return wp_cache_set_last_changed( $this->group );
	}

	/**
	 * Deletes the named entries and returns whether every one is gone.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   list<string> $names The entry names.
	 *
	 * @return  bool
	 */
	protected function delete_names( array $names ): bool {
		if ( array() === $names ) {
			return true;
		}

		$deleted = wp_cache_delete_multiple( $names, $this->group );
		return \array_all( $names, fn ( string $name ): bool => true === ( $deleted[ $name ] ?? false ) || $this->is_absent( $name ) );
	}

	/**
	 * Returns whether the group holds nothing under the name.
	 *
	 * The object cache also reports a failed delete for a name it does not hold, which PSR-16 counts as deleted.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $name The entry name.
	 *
	 * @return  bool
	 */
	protected function is_absent( string $name ): bool {
		wp_cache_get( $name, $this->group, false, $found );
		return true !== $found;
	}

	// endregion
}
