<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core;

use Tiparna\Framework\Bootstrap\AdminNotice;

\defined( 'ABSPATH' ) || exit;

/**
 * Checks what a plugin needs beyond the floors its headers declare, such as another plugin, a PHP extension or a setting, and otherwise tells users who can activate plugins why the plugin stays off.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
final class PluginRequirements {
	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 */
	protected function __construct() {}

	// endregion

	// region METHODS

	/**
	 * Returns whether every requirement is met, and otherwise hooks the notice that names those that are not.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity                $identity     The plugin's identity, whose entry file names the plugin.
	 * @param   array<non-empty-string, bool> $requirements Whether each requirement is met, by its name. A name is not translated, because the check runs before WordPress loads translations.
	 *
	 * @return  bool
	 */
	public static function check( PluginIdentity $identity, array $requirements ): bool {
		$unmet = \array_keys( $requirements, false, true );
		if ( array() === $unmet ) {
			return true;
		}

		add_action(
			'all_admin_notices',
			static function () use ( $identity, $unmet ): void {
				AdminNotice::print(
					\sprintf(
						/* translators: 1: The plugin's name. 2: The unmet requirements, separated by commas. */
						esc_html__( '%1$s needs %2$s, so its features stay off until that is available.', 'tiparna-framework' ),
						esc_html( get_plugin_data( $identity->file, false )['Name'] ),
						esc_html( \implode( ', ', $unmet ) )
					)
				);
			}
		);
		return false;
	}

	// endregion
}
