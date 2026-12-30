# framework-core

The plugin kernel. A plugin is composed of small components that load only where they apply, on WordPress's own APIs, with the infrastructure WordPress leaves every plugin to rebuild.

## Requirements

It builds on framework-bootstrap, on the PSR container, log, clock and simple-cache interfaces, and on PHP's filter extension. Its `composer.json` holds its PHP floor under `require.php` and its WordPress floor under `extra.requires-wp`, which a plugin's `Requires PHP` and `Requires at least` headers meet. The kernel builds components through a PSR-11 container the plugin chooses.

## Installation

The packages are not on Packagist, and Composer reads repositories only from the plugin's own `composer.json`, so a plugin lists one `vcs` repository for each package of the stack. It requires the package for development only, because it ships a prefixed copy instead:

```json
{
	"require-dev": {
		"tiparna/framework-core": "^2.0"
	},
	"repositories": [
		{ "type": "vcs", "url": "https://github.com/tiparna/framework-bootstrap" },
		{ "type": "vcs", "url": "https://github.com/tiparna/framework-core" }
	],
	"minimum-stability": "dev",
	"prefer-stable": true
}
```

`prefer-stable` installs the newest release that satisfies `^2.0`, and `minimum-stability` lets Composer take the development branch where no release does.

## Prefixing

WordPress loads every plugin into one PHP process, so each plugin ships the framework prefixed under its own namespace. Two plugins that ship the packages unprefixed fatal with "Cannot redeclare class …" once both load bootstrap's files, and their autoloaded classes resolve to one plugin's copy, chosen by the order the plugins load in, so the other plugin silently runs it. WordPress, WooCommerce (`WC_*`, `wc_*`, `WC()`, `Automattic\WooCommerce\*`) and Action Scheduler (`as_*`, `ActionScheduler*`) symbols stay global, and `Psr\*` is prefixed with the framework, so the plugin's container and logger implement the same prefixed interfaces.

[tiparna/configs](https://github.com/tiparna/configs) prefixes the packages and the plugin's container with php-scoper into `vendor-prefixed/` after every development install, and a later `composer install --no-dev` keeps that output, so a build runs both, in that order. It also replaces the framework's text domain with the plugin's `extra.text-domain`, failing the build if any of the framework's survives. PHP-DI accepts `laravel/serializable-closure` releases that the scoper refuses, so with PHP-DI as the container the plugin also requires a newer one. The plugin adds to its `composer.json`:

```json
{
	"require-dev": {
		"humbug/php-scoper": "^0.18",
		"laravel/serializable-closure": "^2.1",
		"php-di/php-di": "^7.1.1",
		"tiparna/configs": "^2.0"
	},
	"autoload": {
		"psr-4": { "Acme\\PersonaCore\\": "src/" },
		"files": [ "vendor-prefixed/scoper-autoload.php" ]
	},
	"scripts": {
		"post-autoload-dump": [ "Tiparna\\Config\\Composer\\ScopePhpDependencies::postAutoloadDump" ]
	},
	"extra": {
		"scoping-prefix": "Acme\\PersonaCore\\Scoped",
		"text-domain": "acme-persona-core"
	}
}
```

Its `scoper.inc.php` names the packages to prefix:

```php
return ( require __DIR__ . '/vendor/tiparna/configs/php/php-scoper/scoper-base.inc.php' )( __DIR__, 'tiparna/framework-*', 'php-di/php-di' );
```

## Usage

`PluginBoot` runs a plugin's composition inside the boot error boundary, `PluginRequirements` checks what the plugin needs to run, and `PluginKernel` registers its components, each a `ComponentInterface` that `ConditionalComponentInterface` gates and `CompositeComponentInterface` groups. `AdminNotice/` holds the notices, `Asset/` the script and style registration, `Capability/` the capability grants, `Migration/` the migration runner and `Uninstallation/` the engine `uninstall.php` runs.

`Infrastructure/` holds the services that these and a plugin's own components call: `Caching/` two PSR-16 caches, `Locking/` a lock, `Logging/` the PSR-3 loggers, `Scheduling/` the scheduler with its hook and recurrence types and `Storage/` the option rows. `Shared/` holds plain PHP that calls no WordPress and uses no other part of core: a PSR-20 clock, a base for value objects that compare by their values, `AbstractResult` with its outcomes `Success` and `Failure` for an operation whose caller branches on why it failed, `ArrayableInterface` for an object that round-trips through an array any store keeps, whatever prefix scopes its class, and the framework's own exceptions, which extend PHP's `InvalidArgumentException`, `LogicException` and `RuntimeException` and share `ExceptionInterface`, so one `catch` takes them all; for an unknown log level the loggers throw PSR-3's exception instead.

The plugin's main file defines its file constant and loads bootstrap's prefixed copy as bootstrap's README shows. Once the floor check passes, it requires its autoloader and `functions.php`, boots the plugin from a static closure on `plugins_loaded` at priority 15, after WooCommerce and Action Scheduler have loaded, and unschedules the plugin's jobs on deactivation:

```php
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/functions.php';

add_action(
	'plugins_loaded',
	static function (): void {
		acme_pc_plugin()->boot();
	},
	15
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		acme_pc_plugin()->deactivate();
	}
);
```

Its `functions.php` holds functions and hooks nothing. It defines the accessor, an `@api` function that returns the composition root while the root's members stay internal:

```php
function acme_pc_plugin(): Plugin {
	static $plugin = null;
	if ( ! $plugin instanceof Plugin ) {
		$plugin = new Plugin();
	}

	return $plugin;
}
```

One composition root builds the plugin. It builds one `PluginIdentity` from the entry file, the slug and the prefix, and hands it to every framework class it builds, in place of those strings: the slug names the plugin's REST namespace and, with underscores for its dashes, roots its hook names, and the prefix starts every option, transient and meta name the framework stores for the plugin. The container defines the identity, so a component that builds a settings page or form takes it by constructor. `PluginBoot` runs its composition and, when it throws, logs the failure and tells administrators instead of breaking the site, rethrowing only in local and development environments. The composition first checks what the plugin needs beyond the floors its headers declare: `PluginRequirements::check()` takes each need, such as another plugin at a version, a PHP extension or a setting, by a name and whether it is met, and shows a notice that names those that are not. The composition then returns `false`, which leaves the plugin off without an error. A need of one feature goes into its component's `should_load()` instead, which shows no notice. The composition next registers the migration runner, over the steps that the plugin's final `Migrations` class returns as first-class callables to its protected statics, then boots the kernel, which builds each top-level component through the container, the scheduler first, and registers its hooks:

```php
use Acme\PersonaCore\Scoped\DI\Container;
use Acme\PersonaCore\Scoped\Psr\Log\LoggerInterface as PsrLoggerInterface;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\AdminNotice\AdminNotices;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\Capability\CapabilityGrants;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\Infrastructure\Logging\ErrorLogLogger;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\Infrastructure\Scheduling\Scheduler;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\Infrastructure\Scheduling\SchedulerInterface;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\Migration\MigrationRunner;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\PluginBoot;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\PluginIdentity;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\PluginKernel;
use Acme\PersonaCore\Scoped\Tiparna\Framework\Core\PluginRequirements;

// ...

final class Plugin {
	// ...

	public const array COMPONENTS = array(
		Scheduler::class,
		AdminNotices::class,
		CapabilityGrants::class,
		Greeting::class,
	);

	// ...

	public function __construct() {
		$this->identity  = new PluginIdentity( ACME_PC_FILE, self::SLUG, self::PREFIX );
		$this->logger    = new ErrorLogLogger( $this->identity );
		$this->scheduler = new Scheduler( $this->identity, $this->logger );
		$this->boundary  = new PluginBoot( $this->identity, $this->logger );
	}

	// ...

	public function boot(): void {
		$this->boundary->run( $this->compose( ... ) );
	}

	// ...

	public function deactivate(): void {
		$this->scheduler->unschedule_footprint( self::FOOTPRINT );
	}

	// ...

	protected function compose(): bool {
		if ( ! PluginRequirements::check( $this->identity, array( 'PHP extension mbstring' => \extension_loaded( 'mbstring' ) ) ) ) {
			return false;
		}

		$this->migrations = new MigrationRunner( $this->identity, Migrations::get_steps(), $this->logger, $this->scheduler );
		$this->migrations->register_hooks();

		$this->kernel = new PluginKernel( new Container( $this->get_definitions() ) );
		$this->kernel->boot( self::COMPONENTS );

		return true;
	}

	// ...

	protected function get_definitions(): array {
		return array(
			PluginIdentity::class     => $this->identity,
			PsrLoggerInterface::class => $this->logger,
			CapabilityGrants::class   => new CapabilityGrants( $this->identity, Capabilities::GRANTS, $this->logger ),
			Scheduler::class          => $this->scheduler,
			SchedulerInterface::class => $this->scheduler,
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

`CapabilityGrants`, one of the components above, gives the plugin's capabilities to the roles of each site, and to a role that is added later. The container builds it from the plugin's list, whose names the footprint below repeats for uninstall, and the plugin checks them as any other capability:

```php
final class Capabilities {
	// ...

	public const string VIEW_GREETING = 'acme_pc_view_greeting';

	// ...

	public const array GRANTS = array(
		'administrator' => array( self::VIEW_GREETING ),
		'editor'        => array( self::VIEW_GREETING ),
	);

	// ...
}
```

A migration step that has to touch many records is a class of its own beside the callables, which the runner calls batch by batch from its scheduled hook. It hands each batch the last id that is done and keeps the one the batch returns, until a batch returns null:

```php
final class GreetingMove implements BatchedMigrationStepInterface {
	// ...

	#[\Override]
	public function process_batch( int $last_id ): ?int {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$wpdb->flush();
		$user_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE meta_key = %s AND user_id > %d ORDER BY user_id LIMIT 100', $wpdb->usermeta, 'acme_greeting', $last_id ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no query for the users after an id.
		if ( '' !== $wpdb->last_error ) { // A failed query returns an empty list too, which would end the step with greetings left behind.
			throw new \RuntimeException( "The users with a greeting could not be read: $wpdb->last_error" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}

		foreach ( \array_map( 'absint', $user_ids ) as $user_id ) {
			if ( ! metadata_exists( 'user', $user_id, 'acme_pc_greeting' ) && false === add_metadata( 'user', $user_id, 'acme_pc_greeting', wp_slash( get_metadata( 'user', $user_id, 'acme_greeting', true ) ), true ) ) {
				throw new \RuntimeException( "The greeting of user $user_id could not be stored." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
			}

			delete_metadata( 'user', $user_id, 'acme_greeting' );
			$last_id = $user_id;
		}

		return array() === $user_ids ? null : $last_id;
	}

	// ...
}
```

`Assets`, which the container builds from the identity, registers the plugin's wp-scripts builds with the dependencies and version each file's `.asset.php` gives, a `style-{entry}.css` chunk reading its entry's. A build lists only what a script imports, so both methods also take the handles of WordPress's or a plugin's other scripts and stylesheets. `register_script()` loads a script's translations, under the plugin's slug, from its `languages/` directory when `wp-i18n` is among its dependencies, and `register_style()` gives a stylesheet the right-to-left variant wp-scripts writes beside it. Only wp-scripts builds are supported. As a best effort, a file without an `.asset.php` registers with its modification time as its version and only the dependencies it is given, and a stylesheet without a `-rtl.css` keeps its own file on right-to-left sites.

The footprint, a constant of the composition root, names by kind the data the plugin itself stores; `Uninstaller`'s `Footprint` type lists the kinds. The framework's options all start with the plugin's prefix and an underscore, so the first entry of `option_prefixes` below covers them. The framework adds every other name it stores or schedules under, so a footprint leaves these out: the migration runner's hook, the scheduler's Action Scheduler group, the network's notices, and each user's notices and dismissals. On deactivation `Scheduler::unschedule_footprint()` unschedules those jobs, and every hook and group the footprint names under `scheduled_hooks` and `as_groups`, on the current site, in WP-Cron and in Action Scheduler, and logs each name it cannot. The scheduler's group goes as a whole, along with any action whose hook nobody listed, so a plugin recreates a one-off job from its stored data once it is active again. The plugin's `uninstall.php` hands it to `Uninstaller::run()`, which unschedules the plugin's jobs on every site, deletes the rest of the footprint on each site that consents and, once any site consented, empties the object cache. A site consents through an option that holds `yes` or a constant defined as `true`. The file loads the engine as the main file does, builds the plugin's identity from the root's constants, and on a site below the floors or with an incomplete build it keeps the data:

```php
	public const array FOOTPRINT = array(
		'option_prefixes'  => array( self::PREFIX . '_', '_transient_' . self::PREFIX . '_', '_transient_timeout_' . self::PREFIX . '_' ),
		'user_meta_global' => array( 'acme_greeting' ),
		'capabilities'     => array( Capabilities::VIEW_GREETING ),
	);
```

```php
try {
	Uninstaller::run(
		$acme_pc_identity,
		$acme_pc_footprint,
		array(
			'consent' => array( 'option' => $acme_pc_consent ),
		)
	);
} catch ( RuntimeException $exception ) {
	if ( defined( 'WP_CLI' ) && true === WP_CLI ) {
		throw $exception;
	}

	// wp_die() ends the request before WordPress deletes the files, so the next uninstall retries, and shows the reason where a throw shows only the critical-error page.
	wp_die( esc_html( $exception->getMessage() ), '', array( 'response' => 500 ) );
}
```

## Limitations

A plugin built on the package meets these limitations:

1. A throw in `register_hooks()` leaves earlier hooks live, and side effects are never undone. A restriction a plugin relaxes on `{root}/boot/succeeded` stays in force, because that action never fires. Gates evaluate once, at `plugins_loaded`. Components gated on the data revision switch on one request after the migrating request. The request that activates the plugin does not boot it, because WordPress includes the plugin's file after `plugins_loaded`, so its post types and endpoints first register on the next request. Deactivation and recovery mode unload safeguards, as for any plugin, so a plugin whose data would leak without them hides it at the data level.
2. A request killed mid-migration holds the lock until 10 minutes after the step or batch it was running began, and until then the notice's "Run the update now" link does nothing. Then the step re-runs, a batched one after the last id its finished batches returned, and the error row names the step that did not finish. One primary database is assumed. A failing step re-runs 10 minutes after the failure, or as soon as a user clicks the notice's link, which only a batched step's notice carries. In local and development environments, and where the error row cannot be stored or read, every request re-runs a failing plain step and every queue run a failing batched one. While a batched step is pending, a request outside the runner's hook takes no lock and only schedules that hook where it is not scheduled already, once the wait after a failure is over. While the plugin's boot fails, a pending batched step waits unscheduled, and its notice's "Run the update now" link does nothing. A WP-CLI process is one request, so once it has spent the runner's time budget, a long `wp action-scheduler run` stops running the migration, and the next request or process continues it. After a rollback, older code runs on newer data until the plugin is upgraded again; the written-back revision then re-runs the newer steps, batched ones from their start. A batched step that the rollback interrupted at the older code's own revision, which is not written back, goes on after its last id instead, so it misses what the older code changed before that id. The `{prefix}_revision` option holds the data revision, `{prefix}_revision_high_water` the highest one reached, and `{prefix}_revision_first_run` the time of the runner's first run on the site. Mixed-version rolling deploys may re-run steps, which converge.
3. Uninstall visits every site of a network and cleans each one that consents. The engine needs the plugin's PHP and WordPress floors, so where a site fell below them a web request deletes the plugin's files and leaves its data and cron events until the plugin is installed and deleted again on a compliant runtime, while WP-CLI fails and keeps the files. A throw from another plugin's hook ends that site's pass, and the rest of its footprint and its consent row wait for the next uninstall. A web request on a large network refuses and names `wp plugin uninstall`; on a network of thousands of sites, or on a single site whose footprint holds many posts or comments, a web request can still exceed the server's time limit, and a retry or `wp plugin uninstall` completes it. Meta goes without WordPress's meta hooks, so a filter cannot refuse its delete, and a plugin that copies a public key elsewhere, such as into a search index, learns of the delete at its next full sync. The plugin's capabilities go from roles only, so one that a single user was given by hand stays with that user, where it does nothing until the plugin is installed again. Where the object cache cannot flush its runtime cache, every visited site's options stay in memory until the request ends. Network options and network-global user meta go only on a single site or on the consent constant. Exact `options` and `transients` names match under the database collation, as WordPress's option API matches them, and so do `network_options` names on a single site, while on a network they match exactly, so another plugin's network option that differs only in letter case stays. `option_prefixes` reach only the transient rows the options table holds, which behind a persistent object cache are those kept from before it. A run in which a site consented flushes the whole object cache once it ends, as a WordPress core update does, which takes the plugin's cached entries and transients and leaves every site sharing that cache to refill it; a drop-in whose flush does nothing keeps them until they expire. An `option_prefixes` or `user_meta_global_prefixes` entry that the table prefix starts with, such as `wp_` on a default install, also deletes the site's roles or every user's capabilities respectively, which WordPress names after the table prefix; WordPress reserves `wp_` for itself. On an installation of several networks, the large-network bound counts the current network's sites, and the network pass deletes every network's options but clears only the current network's cached values. Action Scheduler actions stay queued when it is not loaded at uninstall, and fail once it runs them, since no callback is registered; on a site without its tables, unscheduling logs a database error and does nothing else; a cancel Action Scheduler's default store cannot write repeats until the request's time limit; a job that cannot be unscheduled is logged and left.
4. Scheduling and one-shot notices are best effort. Either scheduler can run an invocation twice or not at all, and work advances only with site traffic, Action Scheduler's admin dispatch, or a system cron or WP-CLI runner. A database write that keeps failing keeps Action Scheduler's bulk cancel looping until the request's time limit. On hosts that replace WP-Cron's store, the WP-Cron backend still reads only the `cron` option, so it may not see the host's events. Action Scheduler compares hook names and arguments under the database collation, so identities that differ only in letter case are one there. Action Scheduler stores a string argument holding invalid UTF-8 with those bytes replaced, which its callbacks then receive, while WP-Cron's write of it fails, because WordPress refuses invalid UTF-8 in the options table. Two concurrent renders can both show a one-shot notice, a request that dies after output shows it again, and a block-editor delivery whose response the editor never receives, as when the user leaves during it, loses its one-shots. Block-editor screens hide classic notices: the post editor fetches the site, network and user one-shots that name no screens as it loads and after each save that is not an autosave, while persistent and screen-limited notices wait for a classic screen, as every stored notice does on the other block editors, and a request notice never shows on a block-editor screen. The post editor shows a notice's message as plain text with its links as actions after it, dropping its other markup, and reads it aloud through `wp.a11y.speak()`, which drops text between angle brackets, so a literal angle-bracketed placeholder in a message goes unspoken. A dismissal, or a one-shot's showing, applies to the notice's id rather than to the copy the page showed, so a notice saved again under that id after the page showed it is deleted or hidden too. Two writes to one scope's notices, or to one viewer's dismissals, at the same moment can lose one of them: a notice added then never shows, a dismissal is undone, or a consumed one-shot shows once more. A notice whose write fails is lost, and logged only when the write throws.
5. Capability grants act on `wp_loaded` after the declaration changes or a declared role appears or is deleted, and the current user sees a grant or revocation from the next request. A granted capability removed or denied by hand stays so; a declared role deleted and created again is granted again, unless it was deleted while the plugin was inactive, which then reads as a hand removal. WP_Roles writes the whole roles row from the request's copy, which a run with changes to make first rebuilds from the stored row, so only another request's role write between that read and the run's own write is lost. A change the row does not keep is logged and made again on every request, which never ends on a site whose roles are defined in code (`$wp_user_roles`) or locked.
6. `TransientCache` and `ObjectCache` are best effort. On the options table a value holding invalid UTF-8 is refused and `set()` returns false. `getMultiple()` returns a decimal-string key as an integer, as PHP arrays do. `clear()` leaves earlier entries in place until they expire or the object cache evicts them, and behind a multi-node object cache that is not coherent, a node may read the old generation or salt until the new one reaches it. The first read of a cache starts its generation or salt, so a value worked out after a miss never reads back once another request's `clear()` fell between the miss and the `set()`, unless `wp_cache_flush_runtime()` ran between them too. Another request's `delete()` gives no such protection, and a request that loaded its data before a `clear()` but first reads the cache after it stores a value from the old data as current. Behind a drop-in that serves the rest of a request from memory once its server refuses a call, a later `set()` or `delete()` in that request returns true though the server never changes, so a deleted entry can be read again until it expires. Without a persistent object cache, `ObjectCache` entries last one request, and an entry outlives its TTL until the request ends; some Memcached drop-ins keep a TTL over 30 days until eviction. Concurrent misses all recompute; nothing locks a key.
7. The framework's queries name tables through `%i`, so a `wpdb` replacement whose `prepare()` predates WordPress 6.2 breaks them. A `Lock` lives in the current site's options table, and a hold is judged by the TTL its holder wrote. A holder learns of a takeover only at its next `refresh()`, so data the lock protects is written with a compare-and-swap, such as `OptionRows::replace()`, where a stale write matters.

## Contract and versioning

Each framework package has a version of its own and is released without the others; this one's [changelog](CHANGELOG.md) records its releases. A package's `composer.json` names the lowest version it needs of the package below it, so a plugin may update one and keep another.

The 2.x contract is every public class, interface, enum, method, property and constant, the protected members of non-final classes, and the hook and priority each public callback method is registered on, unless tagged `@internal`. A `protected(set)` property is contract for reading, by its name and declared type. `@internal`, `private` and protected-on-final members are not contract, and an `@internal` symbol serves only its own package, because a caret edge installs a package beside an older or newer release of another. Hook names and their arguments and the path of bootstrap's `load.php` are contract too, and so are the array shapes that a public method takes or returns, with the names of their PHPStan types, each error code that a public method's docblock names, and each option key, meta key and REST route that a package's README names.

The `Tiparna\Framework\Core\Infrastructure\Scheduling\Backends\` namespace is internal, so a class there is internal even without its tag.

Releases follow SemVer on this contract from the first tag: a break of it ships as the next major, and internals change in any release. Plugins on different majors run side by side, because each ships its own prefixed copy.

This package is developed in the [framework](https://github.com/tiparna/framework) monorepo, which holds its issues and pull requests.
