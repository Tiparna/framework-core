<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Uninstallation;

use Tiparna\Framework\Core\Infrastructure\Logging\ErrorLogLogger;
use Tiparna\Framework\Core\Infrastructure\Logging\GuardedLogger;
use Tiparna\Framework\Core\PluginIdentity;
use Tiparna\Framework\Core\Shared\Exception\RuntimeException;

\defined( 'ABSPATH' ) || exit;

/**
 * Removes a plugin's stored data where a site consents, and its scheduled jobs in every case.
 *
 * @since   2.0.0
 * @version 2.0.1
 *
 * @phpstan-type Footprint array{scheduled_hooks?: list<non-empty-string>, as_groups?: list<non-empty-string>, options?: list<non-empty-string>, option_prefixes?: list<non-empty-string>, transients?: list<non-empty-string>, post_types?: list<non-empty-string>, comment_types?: list<non-empty-string>, meta?: array<string, list<non-empty-string>>, meta_prefixes?: array<string, list<non-empty-string>>, user_meta_site?: list<non-empty-string>, user_meta_site_prefixes?: list<non-empty-string>, user_meta_global?: list<non-empty-string>, user_meta_global_prefixes?: list<non-empty-string>, network_options?: list<non-empty-string>, capabilities?: list<non-empty-string>, tables?: list<non-empty-string>}
 * @phpstan-type Args array{consent?: array{option?: string, constant?: string}, meta_types?: array<string, array{meta_type?: string, meta_tables?: list<non-empty-string>}>, cleanup?: callable(array{scope: 'site'|'network', site_id: int, plugin_file: string}): void}
 */
final class Uninstaller {
	// region FIELDS AND CONSTANTS

	/**
	 * The number of row ids one read takes, so that a key on very many rows clears with flat memory.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     int
	 */
	protected const int ID_PAGE_SIZE = 1000;

	/**
	 * The number of meta rows one statement deletes, so that other requests can write to the table between the batches of a key on very many rows.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     int
	 */
	protected const int META_BATCH_SIZE = 10000;

	/**
	 * The failures of the run so far.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     list<string>
	 */
	protected array $failures = array();

	/**
	 * Whether a site of the run consented, so that its pass may have deleted data.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     bool
	 */
	protected bool $consented = false;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @phpstan-param array<string, list<non-empty-string>> $footprint
	 * @phpstan-param array{meta: array<string, list<non-empty-string>>, meta_prefixes: array<string, list<non-empty-string>>} $meta_footprint
	 * @phpstan-param array{consent: array{option: string, constant: string}, meta_types: array<string, array{meta_type: string, meta_tables: list<non-empty-string>}>, cleanup: (callable(array{scope: 'site'|'network', site_id: int, plugin_file: string}): void)|null} $args
	 *
	 * @param   PluginIdentity       $identity       The plugin's identity.
	 * @param   array<string, mixed> $footprint      The names and prefixes of every kind but the meta kinds, by kind.
	 * @param   array<string, mixed> $meta_footprint The meta keys and meta prefixes, by meta type name.
	 * @param   array<string, mixed> $args           The consent, the meta types by name and the cleanup.
	 */
	protected function __construct(
		protected PluginIdentity $identity,
		protected array $footprint,
		protected array $meta_footprint,
		protected array $args
	) {}

	// endregion

	// region METHODS

	/**
	 * Removes the plugin's footprint, and the user meta and network option of its notices, from every site that consents, and unschedules its jobs on every site.
	 *
	 * Failures are thrown once every site was visited, and a site that failed keeps its consent row, so WordPress keeps the plugin's files and the next uninstall retries the pass.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @phpstan-param Footprint $footprint
	 * @phpstan-param Args      $args
	 *
	 * @param   PluginIdentity       $identity  The plugin's identity.
	 * @param   array<string, mixed> $footprint The plugin's stored data by kind.
	 * @param   array<string, mixed> $args      Optional. The consent (an option or a constant), the meta types the meta kinds may name beside post, term and comment, and the cleanup. Default is none, which keeps the footprint.
	 *
	 * @throws  RuntimeException Thrown when a web request runs on a large network, before any change, or when a read or delete, a site's pass or the cleanup failed, once every site was visited.
	 *
	 * @return  void
	 */
	public static function run( PluginIdentity $identity, array $footprint, array $args = array() ): void {
		$args            += array(
			'consent'    => array(),
			'meta_types' => array(),
			'cleanup'    => null,
		);
		$args['consent'] += array(
			'option'   => '',
			'constant' => '',
		);

		$args['meta_types'] = array(
			'post'    => array( 'meta_type' => 'post' ),
			'term'    => array( 'meta_type' => 'term' ),
			'comment' => array( 'meta_type' => 'comment' ),
		) + $args['meta_types'];

		$meta_types = array();
		foreach ( $args['meta_types'] as $name => $definition ) {
			// A user meta type would delete rows that belong to every site of a network during one site's pass.
			if ( \in_array( $definition['meta_type'] ?? '', array( '', 'post', 'term', 'comment' ), true ) ) {
				$meta_types[ $name ] = array(
					'meta_type'   => $definition['meta_type'] ?? '',
					'meta_tables' => self::get_strings( $definition['meta_tables'] ?? null ),
				);
			}
		}

		$args['meta_types'] = $meta_types;

		$uninstaller = new self(
			$identity,
			// The framework's own names, which no plugin lists, but for its options, which the footprint's option prefixes cover.
			array(
				'scheduled_hooks'  => array( "$identity->hook_root/migration/run", ...self::get_strings( $footprint['scheduled_hooks'] ?? null ) ),
				'as_groups'        => array( $identity->prefix, ...self::get_strings( $footprint['as_groups'] ?? null ) ),
				'user_meta_site'   => array( "{$identity->prefix}_notices", "{$identity->prefix}_hidden_notices", ...self::get_strings( $footprint['user_meta_site'] ?? null ) ),
				'user_meta_global' => array( "{$identity->prefix}_network_hidden_notices", ...self::get_strings( $footprint['user_meta_global'] ?? null ) ),
				'network_options'  => array( "{$identity->prefix}_network_notices", ...self::get_strings( $footprint['network_options'] ?? null ) ),
			) + \array_map(
				self::get_strings( ... ),
				\array_diff_key(
					$footprint,
					array(
						'meta'          => true,
						'meta_prefixes' => true,
					)
				)
			),
			array(
				'meta'          => self::get_meta_strings( $footprint['meta'] ?? null, $meta_types ),
				'meta_prefixes' => self::get_meta_strings( $footprint['meta_prefixes'] ?? null, $meta_types ),
			),
			$args
		);
		if ( ! is_multisite() ) {
			$uninstaller->uninstall_site();
		} else {
			if ( wp_is_large_network() && ! self::is_constant_true( 'WP_CLI' ) ) { // A web request could not finish sweeping a large network within the server's time limit, which WP-CLI does not have.
				throw new RuntimeException( 'Uninstall does not sweep a large network in a web request; run `wp plugin uninstall` instead.' );
			}

			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( $site_id );
				try {
					$uninstaller->uninstall_site();
				} finally {
					restore_current_blog();
					if ( wp_cache_supports( 'flush_runtime' ) ) { // WordPress keeps every visited site's options in its runtime cache, so the sweep's memory would grow with each site.
						wp_cache_flush_runtime();
					}
				}
			}

			if ( self::is_constant_true( $args['consent']['constant'] ) ) {
				try {
					if ( $uninstaller->run_cleanup( 'network' ) ) {
						$uninstaller->delete_network_footprint();
					}
				} catch ( \Throwable $exception ) {
					$uninstaller->failures[] = "network: {$exception->getMessage()}";
				}
			}
		}

		// Behind a persistent object cache the plugin's cached entries and transients outlive its data, and WordPress lists an option whose delete failed as missing, so a run in which a site consented empties the object cache, as a core update does.
		if ( $uninstaller->consented ) {
			wp_cache_flush();
		}

		if ( array() !== $uninstaller->failures ) {
			throw new RuntimeException( 'Uninstall could not remove everything: ' . \rtrim( \implode( '; ', $uninstaller->failures ), '.' ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}
	}

	// endregion

	// region HELPERS

	/**
	 * Runs the uninstall pass on the current site, which unschedules the plugin's jobs and, only where the site consents, runs the cleanup and deletes the footprint.
	 *
	 * @since   2.0.0
	 * @version 2.0.1
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @return  void
	 */
	protected function uninstall_site(): void {
		global $wpdb;

		$failures_before = \count( $this->failures );
		try {
			foreach ( $this->footprint['scheduled_hooks'] ?? array() as $hook ) {
				$wpdb->flush();
				try {
					$result = wp_unschedule_hook( $hook, true );
				} catch ( \Throwable $exception ) {
					$result = $exception;
				}

				$this->record_failure( "cron hook $hook", $result );
			}

			if ( \function_exists( 'as_unschedule_all_actions' ) ) { // Action Scheduler is loaded only while a plugin that bundles it is active.
				$jobs = array();
				foreach ( $this->footprint['scheduled_hooks'] ?? array() as $hook ) {
					$jobs[ "Action Scheduler hook $hook" ] = array( $hook );
				}

				foreach ( $this->footprint['as_groups'] ?? array() as $group ) {
					$jobs[ "Action Scheduler group $group" ] = array( '', array(), $group );
				}

				foreach ( $jobs as $subject => $arguments ) {
					$wpdb->flush();
					try {
						as_unschedule_all_actions( ...$arguments ); // Action Scheduler's hybrid store, which it runs while it migrates its data, throws when it fails to cancel an action.
						$result = null;
					} catch ( \Throwable $exception ) {
						$result = $exception;
					}

					$this->record_failure( $subject, $result );
				}
			}

			// A job that cannot be unscheduled only ever fires into a missing callback, so it is logged and never holds the uninstall back.
			$unscheduling = \array_splice( $this->failures, $failures_before );
			if ( array() !== $unscheduling ) {
				new GuardedLogger( $this->identity, new ErrorLogLogger( $this->identity ) )->error( 'Uninstall could not unschedule: {jobs}', array( 'jobs' => \implode( '; ', $unscheduling ) ) );
			}

			if ( 'yes' !== get_option( $this->args['consent']['option'] ) && ! self::is_constant_true( $this->args['consent']['constant'] ) ) {
				return;
			}

			$this->consented = true;

			if ( ! $this->run_cleanup( 'site' ) ) { // A failed cleanup keeps the footprint, so its retry still finds every row it reads.
				return;
			}

			$options = $this->footprint['options'] ?? array();
			foreach ( $this->footprint['option_prefixes'] ?? array() as $prefix ) {
				$options = \array_merge( $options, $this->get_names_by_prefix( $wpdb->options, 'option_name', $prefix ) );
			}

			foreach ( \array_diff( \array_unique( $options ), array( $this->args['consent']['option'] ) ) as $option ) {
				$wpdb->flush();
				$this->record_failure( "option $option", delete_option( $option ) );
			}

			foreach ( $this->footprint['transients'] ?? array() as $transient ) {
				$wpdb->flush();
				$this->record_failure( "transient $transient", delete_transient( $transient ) );
			}

			foreach ( $this->footprint['post_types'] ?? array() as $post_type ) {
				// A relationship carries no object type, so only post taxonomies are read, which leaves a link's or a user's terms under the same id alone.
				$taxonomies = get_object_taxonomies( array( $post_type, ...get_post_types() ) );
				foreach ( $this->get_matching_ids( $wpdb->posts, 'ID', 'post_type', $post_type ) as $post_id ) {
					$wpdb->flush();
					// WordPress removes only the terms of the taxonomies registered for the post's type, which its inactive plugin registered, so the rest go once the post is gone.
					if ( ! $this->record_failure( "post $post_id of type $post_type", $this->confirm_deleted( wp_delete_post( $post_id, true ) ) ) ) {
						wp_delete_object_term_relationships( $post_id, $taxonomies );
					}
				}
			}

			foreach ( $this->footprint['comment_types'] ?? array() as $comment_type ) {
				foreach ( $this->get_matching_ids( $wpdb->comments, 'comment_ID', 'comment_type', $comment_type ) as $comment_id ) {
					$wpdb->flush();
					$this->record_failure( "comment $comment_id of type $comment_type", $this->confirm_deleted( wp_delete_comment( $comment_id, true ) ) );
				}
			}

			$meta_keys     = $this->meta_footprint['meta'];
			$meta_prefixes = $this->meta_footprint['meta_prefixes'];
			foreach ( \array_keys( $meta_keys + $meta_prefixes ) as $name ) {
				$meta_type = $this->args['meta_types'][ $name ];

				$tables = array();
				foreach ( $meta_type['meta_tables'] as $table ) {
					$wpdb->flush();
					$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $table ) ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A schema read.
					if ( ! $this->record_failure( "the table $wpdb->prefix$table", $found ) && ! \is_null( $found ) ) {
						$tables[] = $found; // Any listed name counts, since some servers store table names in lower case, whatever letters the prefix has.
					}
				}

				$keys   = $meta_keys[ $name ] ?? array();
				$tables = '' === $meta_type['meta_type'] ? $tables : array( (string) _get_meta_table( $meta_type['meta_type'] ), ...$tables );
				foreach ( $meta_prefixes[ $name ] ?? array() as $prefix ) {
					foreach ( $tables as $table ) {
						$keys = \array_merge( $keys, $this->get_names_by_prefix( $table, 'meta_key', $prefix ) );
					}
				}

				$keys = \array_values( \array_unique( $keys ) );
				foreach ( $tables as $table ) {
					$this->delete_meta_keys( $table, $keys );
				}
			}

			$blog_prefix = $wpdb->get_blog_prefix(); // Site user meta keys carry the site's table prefix, as update_user_option() writes them.
			$this->delete_meta_keys( $wpdb->usermeta, \array_map( static fn ( string $key ): string => $blog_prefix . $key, $this->footprint['user_meta_site'] ?? array() ) );
			foreach ( $this->footprint['user_meta_site_prefixes'] ?? array() as $prefix ) {
				$this->delete_meta_keys( $wpdb->usermeta, $this->get_names_by_prefix( $wpdb->usermeta, 'meta_key', $blog_prefix . $prefix ) );
			}

			foreach ( $this->footprint['capabilities'] ?? array() as $capability ) {
				foreach ( wp_roles()->role_objects as $role ) {
					$wpdb->flush();
					$role->remove_cap( $capability );
					$this->record_failure( "capability $capability of role $role->name", null );
				}
			}

			foreach ( $this->footprint['tables'] ?? array() as $table ) {
				$wpdb->flush();
				$this->record_failure( "table $table", $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ?? '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A plugin's own table, which no WordPress API drops.
			}

			if ( ! is_multisite() ) {
				$this->delete_network_footprint();
			}

			// The consent row goes last and only after a clean pass, so an interrupted or failed run still consents on its retry.
			if ( '' !== $this->args['consent']['option'] && \count( $this->failures ) === $failures_before ) {
				$wpdb->flush();
				$this->record_failure( "option {$this->args['consent']['option']}", delete_option( $this->args['consent']['option'] ) );
			}
		} catch ( \Throwable $exception ) {
			$this->failures[] = 'site ' . get_current_blog_id() . ": {$exception->getMessage()}";
		}
	}

	/**
	 * Deletes the footprint's network options, on every network of a multisite, and network-wide user meta, which a single site keeps as its own.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @return  void
	 */
	protected function delete_network_footprint(): void {
		global $wpdb;

		$options = $this->footprint['network_options'] ?? array();
		if ( is_multisite() ) {
			// WordPress's delete_network_option() matches keys under the column's collation, which would also delete another plugin's key that differs only in letter case.
			$this->delete_meta_keys( (string) $wpdb->sitemeta, $options ); // Null only on a single site.
			foreach ( $options as $option ) {
				wp_cache_delete( get_current_network_id() . ":$option", 'site-options' );
			}
		} else {
			foreach ( $options as $option ) {
				$wpdb->flush();
				$this->record_failure( "network option $option", delete_option( $option ) );
			}
		}

		$this->delete_meta_keys( $wpdb->usermeta, $this->footprint['user_meta_global'] ?? array() );
		foreach ( $this->footprint['user_meta_global_prefixes'] ?? array() as $prefix ) {
			$this->delete_meta_keys( $wpdb->usermeta, $this->get_names_by_prefix( $wpdb->usermeta, 'meta_key', $prefix ) );
		}
	}

	/**
	 * Deletes every row of each meta key, whatever object it belongs to, a batch at a time and without WordPress's meta hooks.
	 *
	 * WordPress's delete_metadata() reads every row's id into memory first and matches keys under the column's collation, which would also delete another plugin's key that differs only in letter case.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @param   string       $table The meta table.
	 * @param   list<string> $keys  The meta keys.
	 *
	 * @return  void
	 */
	protected function delete_meta_keys( string $table, array $keys ): void {
		global $wpdb;

		foreach ( $keys as $key ) {
			do {
				$wpdb->flush();
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s AND CAST( meta_key AS BINARY ) = CAST( %s AS BINARY ) LIMIT %d', $table, $key, $key, self::META_BATCH_SIZE ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No WordPress function deletes a key in batches, and the run ends with a flush of the object cache.
			} while ( ! $this->record_failure( "$table rows of key $key", $deleted ) && self::META_BATCH_SIZE === $deleted );
		}
	}

	/**
	 * Runs the plugin's cleanup, if any, for one pass on the current site, and returns whether it did not fail.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @phpstan-param 'site'|'network' $scope
	 *
	 * @param   string $scope The pass's scope, 'site' or 'network'.
	 *
	 * @return  bool
	 */
	protected function run_cleanup( string $scope ): bool {
		global $wpdb;

		if ( \is_null( $this->args['cleanup'] ) ) {
			return true;
		}

		$wpdb->flush();
		try {
			( $this->args['cleanup'] )(
				array(
					'scope'       => $scope,
					'site_id'     => get_current_blog_id(),
					'plugin_file' => $this->identity->file,
				)
			);
			$result = null;
		} catch ( \Throwable $exception ) {
			$result = $exception;
		}

		return ! $this->record_failure( 'cleanup', $result );
	}

	/**
	 * Records the failure of an operation that ran after the database's last error was flushed, and returns whether it failed.
	 *
	 * WordPress's delete functions return false both for a missing row and for a failed query, so only the database error tells a failure apart.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @param   string $subject What the operation removes or reads, for the failure's message.
	 * @param   mixed  $result  The operation's return value, or its throw.
	 *
	 * @return  bool
	 */
	protected function record_failure( string $subject, mixed $result ): bool {
		global $wpdb;

		if ( $result instanceof \Throwable ) {
			$this->failures[] = "$subject: {$result->getMessage()}";
		} elseif ( $result instanceof \WP_Error ) {
			$this->failures[] = "$subject: {$result->get_error_message()}";
		} elseif ( '' !== $wpdb->last_error ) {
			$this->failures[] = "$subject: $wpdb->last_error";
		} else {
			return false;
		}

		return true;
	}

	/**
	 * Returns the column's distinct values that start with the prefix, and records a failed read.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @param   string $table  The table.
	 * @param   string $column The column.
	 * @param   string $prefix The prefix, matched byte for byte.
	 *
	 * @return  list<string>
	 */
	protected function get_names_by_prefix( string $table, string $column, string $prefix ): array {
		global $wpdb;

		$wpdb->flush();
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT CAST( %i AS BINARY ) FROM %i WHERE %i LIKE %s', $column, $table, $column, $wpdb->esc_like( $prefix ) . '%' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress lists no option or meta key by prefix.
		if ( $this->record_failure( "the names under $prefix in $table", $names ) ) {
			return array();
		}

		// The collation also matches names that differ from the prefix in letter case or accents, and would fold such twins into one distinct name, hence the bytes.
		return \array_values( \array_filter( $names, static fn ( mixed $name ): bool => \is_string( $name ) && \str_starts_with( $name, $prefix ) ) );
	}

	/**
	 * Returns the ids of the rows whose column holds exactly the value, read a page at a time after the last id read, and records a failed read.
	 *
	 * The caller deletes each page's rows before the next page is read, so memory stays flat however many rows match.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @global  \wpdb $wpdb The WordPress database connection.
	 *
	 * @param   string $table     The table.
	 * @param   string $id_column The id column.
	 * @param   string $column    The column to match.
	 * @param   string $value     The value, matched byte for byte.
	 *
	 * @return  \Generator<int, int>
	 */
	protected function get_matching_ids( string $table, string $id_column, string $column, string $value ): \Generator {
		global $wpdb;

		$last = 0;
		do {
			$wpdb->flush();
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS id, %i AS value FROM %i WHERE %i = %s AND %i > %d ORDER BY %i LIMIT %d', $id_column, $column, $table, $column, $value, $id_column, $last, $id_column, self::ID_PAGE_SIZE ) ?? '', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads every row, trashed posts and auto-drafts included.
			if ( $this->record_failure( "the $value rows of $table", $rows ) ) {
				return;
			}

			$rows = (array) $rows;
			$full = self::ID_PAGE_SIZE === \count( $rows );
			foreach ( $rows as $row ) {
				if ( \is_array( $row ) && \is_numeric( $row['id'] ?? null ) ) {
					$last = (int) $row['id'];
					// The column's collation also matches values that differ in letter case or accents.
					if ( ( $row['value'] ?? null ) === $value ) {
						yield $last;
					}
				}
			}
		} while ( $full );
	}

	/**
	 * Returns an error when a WordPress delete that reports its outcome by its return value did not delete, and otherwise the value.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   \WP_Post|bool|null $deleted The delete function's return value.
	 *
	 * @return  \WP_Post|true|\WP_Error
	 */
	protected function confirm_deleted( mixed $deleted ): mixed {
		return \is_null( $deleted ) || false === $deleted ? new \WP_Error( 'not_deleted', 'It was not deleted.' ) : $deleted;
	}

	/**
	 * Returns whether the constant is defined as true.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $name The constant's name.
	 *
	 * @return  bool
	 */
	protected static function is_constant_true( string $name ): bool {
		return \defined( $name ) && true === \constant( $name );
	}

	/**
	 * Returns the value's strings other than '' and '0', or none when it is not an array.
	 *
	 * An empty name or prefix would match every row, Action Scheduler reads either as no name and cancels every plugin's pending actions, and a non-string would throw under strict types.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed $value The value.
	 *
	 * @return  list<non-empty-string>
	 */
	protected static function get_strings( mixed $value ): array {
		return \array_values( \array_filter( \is_array( $value ) ? $value : array(), static fn ( mixed $item ): bool => \is_string( $item ) && '' !== $item && '0' !== $item ) );
	}

	/**
	 * Returns a meta kind's strings for each of the meta types the run knows, or none when it is not an array.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed                $value      The meta kind's entries, by meta type name.
	 * @param   array<string, mixed> $meta_types The run's meta types, by name.
	 *
	 * @return  array<string, list<non-empty-string>>
	 */
	protected static function get_meta_strings( mixed $value, array $meta_types ): array {
		return \array_map( self::get_strings( ... ), \array_intersect_key( \is_array( $value ) ? $value : array(), $meta_types ) );
	}

	// endregion
}
