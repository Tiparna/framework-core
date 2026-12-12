# wp-framework-core

The plugin kernel. A plugin is composed of small components that load only where they apply, on WordPress's own APIs, with the infrastructure WordPress leaves every plugin to rebuild.

## Requirements

It builds on wp-framework-bootstrap and wp-framework-shared, on the PSR container, log, clock and simple-cache interfaces, and on PHP's filter extension. Its `composer.json` holds its PHP floor under `require.php` and its WordPress floor under `extra.requires-wp`, which a plugin's `Requires PHP` and `Requires at least` headers meet. The kernel builds components through a PSR-11 container the plugin chooses.

## Installation

The packages are not on Packagist, and Composer reads repositories only from the plugin's own `composer.json`, so a plugin lists one `vcs` repository for each package of the stack. It requires the package for development only, because it ships a prefixed copy instead:

```json
{
	"require-dev": {
		"ahegyes/wp-framework-core": "^2.0"
	},
	"repositories": [
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-bootstrap" },
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-shared" },
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-core" }
	],
	"minimum-stability": "dev",
	"prefer-stable": true
}
```

`prefer-stable` installs the newest release that satisfies `^2.0`, and `minimum-stability` lets Composer take the development branch where no release does.

## Prefixing

WordPress loads every plugin into one PHP process, so each plugin ships the framework prefixed under its own namespace. Two plugins that ship the packages unprefixed fatal with "Cannot redeclare class …" once both load bootstrap's files, and their autoloaded classes resolve to one plugin's copy, chosen by the order the plugins load in, so the other plugin silently runs it. WordPress, WooCommerce (`WC_*`, `wc_*`, `WC()`, `Automattic\WooCommerce\*`) and Action Scheduler (`as_*`, `ActionScheduler*`) symbols stay global, and `Psr\*` is prefixed with the framework, so the plugin's container and logger implement the same prefixed interfaces.

[wordpress-configs](https://github.com/ahegyes/wordpress-configs) prefixes the packages and the plugin's container with php-scoper into `vendor-prefixed/` after every development install, and a later `composer install --no-dev` keeps that output, so a build runs both, in that order. It also replaces the framework's text domain with the plugin's `extra.text-domain`, failing the build if any of the framework's survives. PHP-DI accepts `laravel/serializable-closure` releases that the scoper refuses, so with PHP-DI as the container the plugin also requires a newer one. The plugin adds to its `composer.json`:

```json
{
	"require-dev": {
		"ahegyes/wordpress-configs": "^2.0",
		"humbug/php-scoper": "^0.18",
		"laravel/serializable-closure": "^2.1",
		"php-di/php-di": "^7.1.1"
	},
	"repositories": [
		{ "type": "vcs", "url": "https://github.com/ahegyes/wordpress-configs" }
	],
	"autoload": {
		"psr-4": { "Acme\\PersonaCore\\": "src/" },
		"files": [ "vendor-prefixed/scoper-autoload.php" ]
	},
	"scripts": {
		"post-autoload-dump": [ "DeepWebSolutions\\Config\\Composer\\ScopePhpDependencies::postAutoloadDump" ]
	},
	"extra": {
		"scoping-prefix": "Acme\\PersonaCore\\Scoped",
		"text-domain": "acme-persona-core"
	}
}
```

Its `scoper.inc.php` names the packages to prefix:

```php
return ( require __DIR__ . '/vendor/ahegyes/wordpress-configs/php/php-scoper/scoper-base.inc.php' )( __DIR__, 'ahegyes/wp-framework-*', 'php-di/php-di' );
```

## Usage

`PluginBoot` runs a plugin's composition inside the boot error boundary, and `PluginKernel` registers its components, each a `ComponentInterface` that `ConditionalComponentInterface` gates and `CompositeComponentInterface` groups. `AdminNotice/` holds the notices, `Asset/` the script and style registration, `Caching/` two PSR-16 caches, `Clock/` a PSR-20 clock, `Logging/` the PSR-3 loggers, `Migration/` the migration runner, `Permission/` the capability grants, `Scheduling/` the scheduler with its hook and recurrence types, `Storage/` the lock and the option rows, and `Uninstall/` the engine `uninstall.php` runs.

The plugin's main file defines its file constant and loads bootstrap's prefixed copy as bootstrap's README shows, then requires its autoloader and `functions.php` once the floor check passes.

Its `functions.php` defines the accessor, an `@api` function that returns the composition root while the root's members stay internal, and boots the plugin from a static closure on `plugins_loaded` at priority 15, after WooCommerce and Action Scheduler have loaded:

```php
add_action(
	'plugins_loaded',
	static function (): void {
		acme_pc_plugin()->boot();

// ...

function acme_pc_plugin(): Plugin {
	static $plugin = null;
	if ( ! $plugin instanceof Plugin ) {
		$plugin = new Plugin();
	}

	return $plugin;
}
```

One composition root builds the plugin. It builds one `PluginIdentity` from the entry file, the slug and the prefix, and hands it to every framework class it builds, in place of those strings: the slug, with underscores for its dashes, roots the plugin's hook names and names its REST namespace, and the prefix starts every option, transient and meta name the framework stores for the plugin. The container defines the identity, so a component that builds a settings page or form takes it by constructor. `PluginBoot` runs its composition and, when it throws, logs the failure and tells administrators instead of breaking the site, rethrowing only in local and development environments. The composition registers the migration runner, over the steps that the plugin's final `Migrations` class returns as first-class callables to its protected statics, then boots the kernel, which builds each top-level component through the container, the scheduler first, and registers its hooks:

```php
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\AdminNotice\AdminNotices;
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\Logging\ErrorLogLogger;
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\Migration\MigrationRunner;
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\PluginBoot;
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\PluginIdentity;
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\PluginKernel;
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\Scheduling\Scheduler;
use Acme\PersonaCore\Scoped\DeepWebSolutions\Framework\Core\Scheduling\SchedulerInterface;
use Acme\PersonaCore\Scoped\DI\ContainerBuilder;
use Acme\PersonaCore\Scoped\Psr\Log\LoggerInterface as PsrLoggerInterface;

// ...

final class Plugin {
	// ...

	public const array COMPONENTS = array(
		Scheduler::class,
		AdminNotices::class,
		Greeting::class,
	);

	// ...

	public function __construct() {
		$this->identity  = new PluginIdentity( ACME_PC_FILE, self::SLUG, self::PREFIX );
		$this->logger    = new ErrorLogLogger( $this->identity );
		$this->scheduler = new Scheduler( $this->identity );
		$this->boundary  = new PluginBoot( $this->identity, $this->logger );
	}

	// ...

	public function boot(): void {
		$this->boundary->run( $this->compose( ... ) );
	}

	// ...

	protected function compose(): bool {
		$this->migrations = new MigrationRunner( $this->identity, Migrations::get_steps(), $this->logger, $this->scheduler );
		$this->migrations->register_hooks();

		$this->kernel = new PluginKernel( new ContainerBuilder()->addDefinitions( $this->get_definitions( $this->identity, $this->logger, $this->scheduler ) )->build() );
		$this->kernel->boot( self::COMPONENTS );

		return true;
	}

	// ...

	protected function get_definitions( PluginIdentity $identity, PsrLoggerInterface $logger, Scheduler $scheduler ): array {
		return array(
			PluginIdentity::class     => static fn (): PluginIdentity => $identity,
			PsrLoggerInterface::class => static fn (): PsrLoggerInterface => $logger,
			Scheduler::class          => static fn (): Scheduler => $scheduler,
			SchedulerInterface::class => static fn (): Scheduler => $scheduler,
			AdminNotices::class       => static fn (): AdminNotices => new AdminNotices( $identity, $logger ),
		);
	}

	// ...
}
```

A component is a final class whose `register_hooks()` adds its WordPress hooks:

```php
final class Greeting implements ComponentInterface {
	// ...

	#[\Override]
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_shortcode' ) );
	}

	// ...
}
```

`Assets`, built as `new Assets( $identity )` and defined once in the container, registers the plugin's wp-scripts builds with the dependencies and version each file's `.asset.php` gives, a `style-{entry}.css` chunk reading its entry's. `register_script()` loads a script's translations, under the plugin's slug, from its `languages/` directory when its build lists `wp-i18n`, and `register_style()` gives a stylesheet the right-to-left variant wp-scripts writes beside it. Only wp-scripts builds are supported. As a best effort, a file without an `.asset.php` registers with its modification time as its version and no dependencies, so a script gets no translations, and a stylesheet without a `-rtl.css` keeps its own file on right-to-left sites.

The plugin's `uninstall.php` hands its footprint, a constant of its composition root, to `Uninstaller::run()`, which unschedules the plugin's jobs on every site, deletes the rest of the footprint on each site that consents and, once any site consented, empties the object cache, as a WordPress core update does. The footprint names the plugin's data by kind; `Uninstaller`'s `Footprint` type lists the kinds. A site consents through an option that holds `yes` or a constant defined as `true`. The file loads the engine as the main file does, builds the plugin's identity from the root's constants, and on a site below the floors or with an incomplete build it keeps the data:

```php
	public const array FOOTPRINT = array(
		'option_prefixes'           => array( self::PREFIX . '_' ),
		'user_meta_site_prefixes'   => array( self::PREFIX . '_' ),
		'user_meta_global_prefixes' => array( self::PREFIX . '_' ),
		'network_options'           => array( 'acme_pc_network_notices' ),
		'cron_hooks'                => array( 'acme_persona_core/migration/run' ),
		'as_groups'                 => array( self::PREFIX ),
	);
```

```php
Uninstaller::run(
	$acme_pc_identity,
	$acme_pc_footprint,
	array(
		'consent' => array( 'option' => $acme_pc_consent ),
	)
);
```

## Contract and versioning

The five packages release together under one version, which the [changelog](https://github.com/ahegyes/wordpress-framework/blob/trunk/CHANGELOG.md) records.

The 2.x contract is every public class, interface, enum, method, property and constant, the protected members of non-final classes, and the hook and priority each public callback method is registered on, unless tagged `@internal`. A `protected(set)` property is contract for reading, by its name and declared type. `@internal`, `private` and protected-on-final members are not contract, and an `@internal` symbol serves only its own package, because a caret edge installs a package beside an older or newer release of another. Hook names and their arguments, option and meta keys, REST routes and the path of bootstrap's `load.php` are contract too.

The `DeepWebSolutions\Framework\Core\Scheduling\Backends\` namespace is internal, so a class there is internal even without its tag.

Releases follow SemVer on this contract from the first tag: a break of it ships as the next major, and internals change in any release. Plugins on different majors run side by side, because each ships its own prefixed copy.

This package is developed in the [wordpress-framework](https://github.com/ahegyes/wordpress-framework) monorepo, which holds its issues and pull requests.
