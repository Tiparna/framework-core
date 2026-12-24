<?php declare( strict_types=1 );

namespace Tiparna\Framework\Core\Asset;

use Tiparna\Framework\Core\PluginIdentity;

\defined( 'ABSPATH' ) || exit;

/**
 * Registers a plugin's built scripts and styles with the dependencies and version that wp-scripts writes beside each.
 *
 * @since   2.0.0
 * @version 2.0.0
 */
final class Assets {
	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   PluginIdentity $identity The plugin's identity, whose entry file's directory holds the built files and languages/, and whose slug is its text domain.
	 */
	public function __construct(
		protected PluginIdentity $identity
	) {}

	// endregion

	// region METHODS

	/**
	 * Registers a built script with the given and its build's script dependencies and its build's version, and loads its translations from the plugin's languages/ directory where wp-i18n is among them, and returns whether WordPress registered it.
	 *
	 * A build lists only the packages a script imports, so a script that uses another of WordPress's or a plugin's scripts, such as selectWoo, names it here.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @phpstan-param array{strategy?: 'async'|'defer', in_footer?: bool, fetchpriority?: 'auto'|'low'|'high'} $args
	 *
	 * @param   non-empty-string       $handle       The script's handle.
	 * @param   non-empty-string       $path         The built script's path, relative to the plugin's directory.
	 * @param   list<non-empty-string> $dependencies Optional. The handles of the scripts to load first beside those its build lists. Default is none.
	 * @param   array<string, mixed>   $args         Optional. How the script loads, as wp_register_script() takes it. Default is none, which loads it in the head.
	 *
	 * @return  bool
	 */
	public function register_script( string $handle, string $path, array $dependencies = array(), array $args = array() ): bool {
		$asset = $this->get_asset( $path );

		// Script modules the build imports are not script handles, so they stay out of the dependencies.
		$dependencies = \array_values( \array_unique( array( ...$dependencies, ...\array_filter( $asset['dependencies'], 'is_string' ) ) ) );
		$registered   = wp_register_script( $handle, plugin_dir_url( $this->identity->file ) . $path, $dependencies, $asset['version'], $args );

		// Translations make WordPress load wp-i18n with the script, which a script that does not use it has no need for.
		if ( $registered && \in_array( 'wp-i18n', $dependencies, true ) ) {
			wp_set_script_translations( $handle, $this->identity->slug, plugin_dir_path( $this->identity->file ) . 'languages' );
		}

		return $registered;
	}

	/**
	 * Registers a built stylesheet with its build's version, and with the right-to-left variant wp-scripts writes beside it where that file exists, and returns whether WordPress registered it.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   non-empty-string       $handle       The stylesheet's handle.
	 * @param   non-empty-string       $path         The built stylesheet's path, relative to the plugin's directory.
	 * @param   list<non-empty-string> $dependencies Optional. The handles of the stylesheets to load first, which no build lists. Default is none.
	 *
	 * @return  bool
	 */
	public function register_style( string $handle, string $path, array $dependencies = array() ): bool {
		$registered = wp_register_style( $handle, plugin_dir_url( $this->identity->file ) . $path, $dependencies, $this->get_asset( $path )['version'] );
		if ( $registered && \is_readable( plugin_dir_path( $this->identity->file ) . \str_replace( '.css', '-rtl.css', $path ) ) ) {
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}

		return $registered;
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the dependencies and version that wp-scripts writes for a built file, or no dependencies and the file's modification time where it wrote none.
	 *
	 * The style-{entry}.css chunk that wp-scripts makes of a style.scss import has no asset file of its own, since its version sits in the entry's. A file built outside wp-scripts has none at all, so it is versioned by its own time, as a best effort.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $path The built file's path, relative to the plugin's directory.
	 *
	 * @return  array{dependencies: list<non-empty-string|array{id: non-empty-string, import?: 'static'|'dynamic'}>, version: string}
	 */
	protected function get_asset( string $path ): array {
		$file       = plugin_dir_path( $this->identity->file ) . $path;
		$directory  = \dirname( $file );
		$name       = \pathinfo( $file, \PATHINFO_FILENAME );
		$asset_file = "$directory/$name.asset.php";
		if ( ! \is_readable( $asset_file ) && \str_starts_with( $name, 'style-' ) && \str_ends_with( $file, '.css' ) ) {
			$asset_file = "$directory/" . \substr( $name, \strlen( 'style-' ) ) . '.asset.php';
		}

		if ( ! \is_readable( $asset_file ) ) {
			return array(
				'dependencies' => array(),
				'version'      => (string) \filemtime( $file ),
			);
		}

		/**
		 * The build's dependencies and version.
		 *
		 * @var array{dependencies: list<non-empty-string|array{id: non-empty-string, import?: 'static'|'dynamic'}>, version: string} $asset
		 */
		$asset = require $asset_file;
		return $asset;
	}

	// endregion
}
