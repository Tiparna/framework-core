<?php declare( strict_types=1 );

namespace DeepWebSolutions\Framework\Core\AdminNotice;

use DeepWebSolutions\Framework\Core\ComponentInterface;
use DeepWebSolutions\Framework\Core\Logging\GuardedLogger;
use DeepWebSolutions\Framework\Core\PluginIdentity;
use DeepWebSolutions\Framework\Shared\Exception\InvalidArgumentException;
use DeepWebSolutions\Framework\Shared\Exception\LogicException;
use Psr\Log\LoggerInterface as PsrLoggerInterface;

\defined( 'ABSPATH' ) || exit;

/**
 * Keeps a plugin's admin notices, shows them in the admin, the post editor included, and lets users dismiss them through a REST endpoint.
 *
 * The slug names the plugin's REST namespace and, in snake case, roots its hooks, while the prefix names the keys that NoticeStore keeps the notices and each viewer's dismissals under. Request notices live in the instance, so components that add them must share it, and a plugin builds one instance, since the slug names its routes.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
final class AdminNotices implements ComponentInterface {
	// region FIELDS AND CONSTANTS

	/**
	 * The scopes in the order their notices show.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     list<NoticeScope>
	 */
	protected const array ORDER = array( NoticeScope::Network, NoticeScope::Site, NoticeScope::User, NoticeScope::Request );

	/**
	 * The store of the plugin's notices and of each viewer's dismissals.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     NoticeStore
	 */
	protected NoticeStore $store;

	/**
	 * Whether this request showed a notice that carries a dismissal nonce.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     bool
	 */
	protected bool $needs_dismissal_script = false;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity     $identity The plugin's identity, whose prefix has no network or hidden segment.
	 * @param   PsrLoggerInterface $logger   The logger that records failures to read, write or filter notices.
	 *
	 * @throws  InvalidArgumentException Thrown when the prefix has a network or hidden segment.
	 */
	public function __construct(
		protected PluginIdentity $identity,
		protected PsrLoggerInterface $logger
	) {
		$this->store  = new NoticeStore( $identity );
		$this->logger = new GuardedLogger( $identity, $logger );
	}

	// endregion

	// region GETTERS

	/**
	 * Returns the scope's unexpired notices for the current site, network or user, in the order they were first added.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope   The scope.
	 * @param   int         $user_id Optional. The user of user notices, where 0 is the current user. Default is 0.
	 *
	 * @throws  InvalidArgumentException Thrown when a user is given for another scope.
	 * @throws  LogicException           Thrown when user notices have no user and nobody is logged in.
	 *
	 * @return  list<Notice>
	 */
	public function get_notices( NoticeScope $scope, int $user_id = 0 ): array {
		return \array_values( $this->store->read( $scope, $this->store->get_owner( $scope, $user_id ) ) );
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
		add_action( 'all_admin_notices', array( $this, 'render_notices' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_delivery_script' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'admin_footer', array( $this, 'enqueue_dismissal_script' ) );
	}

	// endregion

	// region METHODS

	/**
	 * Saves a notice in its scope for the current site, network or user, replacing any notice of the same id there.
	 *
	 * A throw from storage is logged, and the notice is lost.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   Notice $notice  The notice.
	 * @param   int    $user_id Optional. The user of a user notice, where 0 is the current user. Default is 0.
	 *
	 * @throws  InvalidArgumentException Thrown when a user is given for a notice of another scope.
	 * @throws  LogicException           Thrown when a user notice has no user and nobody is logged in.
	 *
	 * @return  void
	 */
	public function add( Notice $notice, int $user_id = 0 ): void {
		if ( NoticeScope::Request === $notice->scope && 0 < did_action( 'all_admin_notices' ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Request notice '$notice->id' was added after the admin notices showed, so it does not show." ), '2.0.0' );
		}

		$owner = $this->store->get_owner( $notice->scope, $user_id );
		try {
			$notices                = $this->store->read( $notice->scope, $owner );
			$notices[ $notice->id ] = $notice;
			$this->store->write( $notice->scope, $owner, $notices );
		} catch ( \Throwable $exception ) {
			$this->log( 'Could not add a {scope} notice: {message}', $notice->scope, $exception );
		}
	}

	/**
	 * Deletes the notice with the given id from its scope for the current site, network or user.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string      $id      The notice's id.
	 * @param   NoticeScope $scope   The notice's scope.
	 * @param   int         $user_id Optional. The user of a user notice, where 0 is the current user. Default is 0.
	 *
	 * @throws  InvalidArgumentException Thrown when a user is given for another scope.
	 * @throws  LogicException           Thrown when a user notice has no user and nobody is logged in.
	 *
	 * @return  void
	 */
	public function remove( string $id, NoticeScope $scope, int $user_id = 0 ): void {
		$this->store->delete( $scope, $this->store->get_owner( $scope, $user_id ), $id );
	}

	// endregion

	// region HOOKS

	/**
	 * Prints the notices the current user sees here, with what a persistent dismissible notice's dismissal needs, and acknowledges the one-shots among them.
	 *
	 * Block-editor screens print nothing, because the editors' styles hide classic notices.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function render_notices(): void {
		if ( \function_exists( 'get_current_screen' ) && true === get_current_screen()?->is_block_editor() ) { // The screen API loads only in the admin.
			return;
		}

		foreach ( $this->select( false ) as $notice ) {
			$attributes = array(
				'data-notices'      => $this->identity->prefix,
				'data-notice-scope' => $notice->scope->value,
				'data-notice-id'    => $notice->id,
			);
			if ( $notice->persistent && $notice->dismissible ) {
				$attributes['data-notice-nonce'] = wp_create_nonce( $this->get_nonce_action( $notice->scope, $notice->id ) );
				$this->needs_dismissal_script    = true;
			}

			wp_admin_notice(
				$this->get_message( $notice ),
				array(
					'type'        => $notice->type->value,
					'dismissible' => $notice->dismissible,
					'id'          => $this->get_dom_id( $notice ),
					'attributes'  => $attributes,
				)
			);
			$this->acknowledge( $notice );
		}
	}

	/**
	 * Registers the dismissal endpoint, POST {namespace}/notices/dismissals, and the block editor's delivery endpoint, POST {namespace}/notices/deliveries.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			$this->get_rest_namespace(),
			'/notices/dismissals',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_dismiss' ),
				'permission_callback' => 'is_user_logged_in',
				'args'                => array(
					'scope' => array(
						'type'     => 'string',
						'enum'     => \array_column( NoticeScope::cases(), 'value' ),
						'required' => true,
					),
					'id'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'nonce' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$this->get_rest_namespace(),
			'/notices/deliveries',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_deliver' ),
				'permission_callback' => 'is_user_logged_in',
			)
		);
	}

	/**
	 * Enqueues, on the post editor, the script that shows the current user's block-editor notices.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function enqueue_delivery_script(): void {
		// The other block editors, such as the site editor while it browses, show no notices, so a one-shot delivered there would be lost.
		$screen = \function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( true !== $screen?->is_block_editor() || 'post' !== $screen->base ) {
			return;
		}

		$handle   = "{$this->identity->prefix}-notice-delivery";
		$settings = wp_json_encode(
			array(
				'prefix'  => $this->identity->prefix,
				'path'    => "{$this->get_rest_namespace()}/notices/deliveries",
				'waiting' => array() !== $this->select( true ),
			)
		);

		wp_register_script( $handle, false, array( 'wp-api-fetch', 'wp-data', 'wp-hooks', 'wp-notices' ), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- A handle without a source loads no file to cache.
		wp_add_inline_script(
			$handle,
			<<<'JS'
			( function ( settings ) {
				function deliver() {
					wp.apiFetch( { path: settings.path, method: 'POST' } ).then( function ( notices ) {
						notices.forEach( function ( notice ) {
							wp.data.dispatch( 'core/notices' ).createNotice( notice.status, notice.content, {
								id: notice.id,
								isDismissible: notice.isDismissible,
								actions: notice.actions
							} );
						} );
					} ).catch( function ( error ) {
						// A throw from an editor.savePost handler reports the save as failed.
						console.error( 'The notice delivery failed.', error );
					} );
				}

				// The page only reports whether one-shots wait, because the meta boxes' save loads this screen in the background and discards it.
				if ( settings.waiting ) {
					deliver();
				}

				// After the meta boxes save at priority 10, so the delivery brings the rejections that save reported.
				wp.hooks.addAction( 'editor.savePost', settings.prefix + '/notices', function ( post, options ) {
					if ( ! ( options && options.isAutosave ) ) {
						deliver();
					}
				}, 20 );
			} )
			JS . '( ' . $settings . ' );'
		);
		wp_enqueue_script( $handle );
	}

	/**
	 * Enqueues the script that posts dismissals through wp-api-fetch, when this request showed a notice that carries a dismissal nonce.
	 *
	 * The script rides a handle without a source, which prints its inline script after wp-api-fetch whether that printed in the head or prints in the footer.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  void
	 */
	public function enqueue_dismissal_script(): void {
		if ( ! $this->needs_dismissal_script ) {
			return;
		}

		$handle   = "{$this->identity->prefix}-notice-dismissal";
		$settings = wp_json_encode(
			array(
				'prefix' => $this->identity->prefix,
				'path'   => "{$this->get_rest_namespace()}/notices/dismissals",
			)
		);

		wp_register_script( $handle, false, array( 'wp-api-fetch' ), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- A handle without a source loads no file to cache.
		wp_add_inline_script(
			$handle,
			<<<'JS'
			( function ( settings ) {
				document.addEventListener( 'click', function ( event ) {
					var button = event.target instanceof Element ? event.target.closest( '.notice-dismiss' ) : null;
					var notice = button ? button.closest( '[data-notice-nonce]' ) : null;
					if ( ! notice || notice.getAttribute( 'data-notices' ) !== settings.prefix ) {
						return;
					}

					wp.apiFetch( {
						path: settings.path,
						method: 'POST',
						data: {
							scope: notice.getAttribute( 'data-notice-scope' ),
							id: notice.getAttribute( 'data-notice-id' ),
							nonce: notice.getAttribute( 'data-notice-nonce' )
						}
					} ).catch( function ( error ) {
						console.error( 'The notice dismissal failed.', error );
					} );
				} );
			} )
			JS . '( ' . $settings . ' );'
		);
		wp_enqueue_script( $handle );
	}

	/**
	 * Dismisses a notice shown to the current user, deleting it when it is shared and otherwise recording the user's dismissal.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   \WP_REST_Request<array{scope: string, id: string, nonce: string}> $request The request, with the notice's scope and id and its dismissal nonce, which the route's schema validates.
	 *
	 * @return  \WP_REST_Response|\WP_Error
	 */
	public function rest_dismiss( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$params  = $request->get_params();
		$scope   = NoticeScope::from( $params['scope'] );
		$id      = $params['id'];
		$user_id = get_current_user_id();

		if ( false === wp_verify_nonce( $params['nonce'], $this->get_nonce_action( $scope, $id ) ) ) {
			return new \WP_Error( 'rest_forbidden', 'The nonce does not match a notice shown to this user.', array( 'status' => 403 ) );
		}

		try {
			$owner  = $this->store->get_owner( $scope, 0 );
			$notice = null;
			if ( NoticeScope::Request !== $scope ) {
				$notice = $this->store->read( $scope, $owner )[ $id ] ?? null;
				if ( \is_null( $notice ) ) {
					return new \WP_Error( 'rest_notice_invalid_id', 'No stored notice has that id.', array( 'status' => 404 ) );
				}

				if ( ! $notice->persistent || ! $notice->dismissible || ( ! \is_null( $notice->capability ) && ! current_user_can( $notice->capability ) ) ) {
					return new \WP_Error( 'rest_forbidden', 'This user cannot dismiss that notice.', array( 'status' => 403 ) );
				}
			}

			$changed = ! \is_null( $notice ) && $notice->is_shared() ? $this->store->delete( $scope, $owner, $id ) : $this->store->hide( $scope, $id, $user_id, 'dismissed' );
		} catch ( \Throwable $exception ) {
			$this->log( 'Could not dismiss a {scope} notice: {message}', $scope, $exception );
			return new \WP_Error( 'rest_notice_store_error', 'The notice store failed.', array( 'status' => 500 ) );
		}

		if ( $changed ) {
			/**
			 * Fires when a user's dismissal takes effect, deleting a shared notice or hiding any other for that user.
			 *
			 * @since   2.0.0
			 * @version 2.0.0
			 *
			 * @param   string $id      The notice's id.
			 * @param   string $scope   The notice's scope.
			 * @param   int    $user_id The user who dismissed it.
			 * @param   int    $owner   The notice's owner: 0 for a request notice, otherwise the user, blog or network id.
			 */
			do_action( "{$this->identity->hook_root}/admin_notice/dismissed", $id, $scope->value, $user_id, $owner );
		}

		return new \WP_REST_Response( array( 'changed' => $changed ) );
	}

	/**
	 * Returns the one-shots the block editor shows the current user, as its notices store takes them, and acknowledges them.
	 *
	 * The store shows a message as plain text, so its links follow it as actions.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  list<array{id: string, status: string, content: string, actions: list<array{label: string, url: string}>, isDismissible: bool}>
	 */
	public function rest_deliver(): array {
		$delivered = array();
		foreach ( $this->select( true ) as $notice ) {
			$content = wp_kses_post( $this->get_message( $notice ) );

			// Each link becomes an action labelled by its text, and wp_kses_post() has stripped any disallowed protocol from its address.
			$actions   = array();
			$url       = null;
			$label     = '';
			$processor = new \WP_HTML_Tag_Processor( $content );
			while ( $processor->next_token() ) {
				if ( '#text' === $processor->get_token_type() ) {
					$label .= $processor->get_modifiable_text();
				} elseif ( 'A' === $processor->get_tag() && ! $processor->is_tag_closer() ) {
					$href  = $processor->get_attribute( 'href' );
					$url   = \is_string( $href ) && '' !== $href ? $href : null;
					$label = '';
				} elseif ( 'A' === $processor->get_tag() ) {
					$label = \trim( (string) \preg_replace( '/\s+/u', ' ', $label ) );
					if ( ! \is_null( $url ) && '' !== $label ) {
						$actions[] = array(
							'label' => $label,
							'url'   => $url,
						);
					}

					$url = null;
				}
			}

			// A space before each block element keeps paragraphs and list items apart once the tags are gone.
			$spaced      = (string) \preg_replace( '#<(?=/?(?:p|br|div|li|ul|ol|h[1-6]|blockquote|pre|t[rdh]|d[ldt]|hr)\b)#i', ' <', $content );
			$delivered[] = array(
				'id'            => $this->get_dom_id( $notice ),
				'status'        => $notice->type->value,
				'content'       => \html_entity_decode( wp_strip_all_tags( $spaced, true ), \ENT_QUOTES | \ENT_HTML5, 'UTF-8' ),
				'actions'       => $actions,
				'isDismissible' => $notice->dismissible,
			);
			$this->acknowledge( $notice );
		}

		return $delivered;
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the notices the current user sees here in scope order, or for the block editor the site, network and user one-shots that name no screens.
	 *
	 * Persistent notices wait for a classic screen, whose dismissal they need, and the block editor's delivery endpoint has no screen a notice could name. A throw while a scope's notices are read or filtered is logged and ends that scope's selection.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   bool $block_editor Whether to select the block editor's notices.
	 *
	 * @return  list<Notice>
	 */
	protected function select( bool $block_editor ): array {
		$user_id = get_current_user_id();
		if ( 0 === $user_id ) {
			return array();
		}

		$selected = array();
		foreach ( self::ORDER as $scope ) {
			$shows_here = match ( true ) {
				$block_editor       => NoticeScope::Request !== $scope,
				is_network_admin() => NoticeScope::Site !== $scope,
				is_user_admin()    => NoticeScope::Request === $scope || NoticeScope::User === $scope,
				default             => is_blog_admin(),
			};
			if ( ! $shows_here ) {
				continue;
			}

			try {
				foreach ( $this->store->read( $scope, $this->store->get_owner( $scope, 0 ) ) as $notice ) {
					if ( $block_editor && ( $notice->persistent || array() !== $notice->screens ) ) {
						continue;
					}

					if ( array() !== $notice->screens && ! \in_array( get_current_screen()?->id, $notice->screens, true ) ) {
						continue;
					}

					if ( ! \is_null( $notice->capability ) && ! current_user_can( $notice->capability ) ) {
						continue;
					}

					if ( $this->store->is_hidden( $notice, $user_id ) ) {
						continue;
					}

					/**
					 * Filters whether a notice shows to the current user, once its screens, its capability and the user's dismissal allow it.
					 *
					 * @since   2.0.0
					 * @version 2.0.0
					 *
					 * @param   bool   $show  Whether the notice shows. Only true shows it.
					 * @param   string $id    The notice's id.
					 * @param   string $scope The notice's scope.
					 */
					if ( true === apply_filters( "{$this->identity->hook_root}/admin_notice/should_show", true, $notice->id, $scope->value ) ) {
						$selected[] = $notice;
					}
				}
			} catch ( \Throwable $exception ) {
				$this->log( 'Could not select the {scope} notices: {message}', $scope, $exception );
			}
		}

		return $selected;
	}

	/**
	 * Records that the current user was shown a one-shot notice, deleting it unless other viewers still need to see it.
	 *
	 * A throw from storage is logged, so the notice may show again.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   Notice $notice The notice as it was selected.
	 *
	 * @return  void
	 */
	protected function acknowledge( Notice $notice ): void {
		if ( $notice->persistent ) {
			return;
		}

		try {
			if ( NoticeScope::Request === $notice->scope || NoticeScope::User === $notice->scope || $notice->is_shared() ) {
				$this->store->delete( $notice->scope, $this->store->get_owner( $notice->scope, 0 ), $notice->id );
			} else {
				$this->store->hide( $notice->scope, $notice->id, get_current_user_id(), 'delivered' );
			}
		} catch ( \Throwable $exception ) {
			$this->log( 'Could not acknowledge a {scope} notice: {message}', $notice->scope, $exception );
		}
	}

	/**
	 * Returns the notice's message as it prints.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   Notice $notice The notice.
	 *
	 * @return  string
	 */
	protected function get_message( Notice $notice ): string {
		/**
		 * Filters a notice's message as it prints, such as to translate it for the viewer or add a link that needs a fresh nonce.
		 *
		 * @since   2.0.0
		 * @version 2.0.0
		 *
		 * @param   string $message The message, as HTML.
		 * @param   string $id      The notice's id.
		 * @param   string $scope   The notice's scope.
		 */
		$message = apply_filters( "{$this->identity->hook_root}/admin_notice/message", $notice->message, $notice->id, $notice->scope->value );
		return \is_string( $message ) ? $message : $notice->message;
	}

	/**
	 * Logs a failure to read, write or filter a scope's notices as an error.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string      $message   The message, with {scope} and {message} placeholders.
	 * @param   NoticeScope $scope     The scope whose notices failed.
	 * @param   \Throwable  $exception The failure.
	 *
	 * @return  void
	 */
	protected function log( string $message, NoticeScope $scope, \Throwable $exception ): void {
		$this->logger->error(
			$message,
			array(
				'scope'     => $scope->value,
				'message'   => $exception->getMessage(),
				'exception' => $exception,
			)
		);
	}

	/**
	 * Returns the id of the notice's element, which the classic screens and the block editor share.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   Notice $notice The notice.
	 *
	 * @return  string
	 */
	protected function get_dom_id( Notice $notice ): string {
		return "{$this->identity->prefix}-{$notice->scope->value}-notice-$notice->id";
	}

	/**
	 * Returns the REST namespace.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @return  non-falsy-string
	 */
	protected function get_rest_namespace(): string {
		return "{$this->identity->slug}/v1";
	}

	/**
	 * Returns the action of a notice's dismissal nonce on the current site.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   NoticeScope $scope The notice's scope.
	 * @param   string      $id    The notice's id.
	 *
	 * @return  string
	 */
	protected function get_nonce_action( NoticeScope $scope, string $id ): string {
		return "{$this->identity->prefix}_dismiss|" . get_current_blog_id() . ":$scope->value:$id";
	}

	// endregion
}
