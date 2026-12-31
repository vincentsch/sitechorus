<?php
/**
 * Finding the texts of the active theme and plugins.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use Closure;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\NamedLock;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SplFileInfo;

/**
 * Collects the texts the site shows that are not content, into the
 * catalogue, in the background on Action Scheduler (`sitechorus_scan_strings`).
 *
 * - Sources: the active theme and its parent, every active plugin (not
 *   SiteChorus), and "Texts you added": the filter `sitechorus_strings`
 *   (`array $texts`, each `{ text, context?, domain? }`, the domain
 *   `sitechorus-site` by default).
 * - Per theme or plugin: its shipped `.pot` file when there is one;
 *   otherwise its PHP files (`PhpCalls`), its JavaScript files
 *   (`JsCalls`) and its `block.json` and `theme.json` (`JsonFields`).
 *   Only files inside the source's own folder are read, never run, and
 *   `vendor`, `node_modules` and test folders are left out.
 * - Texts found get `last_seen` set to the scan's start; texts not found
 *   keep theirs and their translations ("not seen").
 * - Language packs: for each edition's locale, which texts an installed
 *   file translates is stored in `sitechorus_strings_packs` (not
 *   autoloaded), so lists count them as translated without copying them.
 *
 * The state (`sitechorus_strings_scan`, not autoloaded) holds the sources
 * still to read and the counts, for the screen's progress and result.
 * Each action reads sources for about 20 seconds, then schedules the next.
 *
 * @phpstan-type ScanState array{status:string,started_at:string,finished_at:string,user:int,channel:string,sources:list<array<string,string>>,next:int,found:int,from_packs:int,packs:array<string,list<int>>}
 */
final class Scanner {

	/**
	 * Action Scheduler hook of a scan step.
	 */
	public const HOOK = 'sitechorus_scan_strings';

	/**
	 * Option with the scan's state. Not autoloaded.
	 */
	public const STATE_OPTION = 'sitechorus_strings_scan';

	/**
	 * Option with the texts language packs translate, by edition. Not autoloaded.
	 */
	public const PACKS_OPTION = 'sitechorus_strings_packs';

	/**
	 * Text domain of "Texts you added" without one.
	 */
	public const SITE_DOMAIN = 'sitechorus-site';

	public const NEVER   = 'never';
	public const QUEUED  = 'queued';
	public const RUNNING = 'running';
	public const DONE    = 'done';

	/**
	 * Seconds one action reads sources.
	 */
	public const BUDGET = 20;

	/**
	 * Seconds after which an unfinished scan counts as abandoned.
	 */
	public const ABANDONED_AFTER = 1800;

	/**
	 * Most files read of one source.
	 */
	private const MAX_FILES = 4000;

	/**
	 * Largest file read, in bytes.
	 */
	private const MAX_BYTES = 1048576;

	/**
	 * Folders never read.
	 */
	private const SKIPPED_FOLDERS = array( 'node_modules', 'vendor', '.git', '.svn', 'tests', 'test', '.github' );

	/**
	 * The catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Installed language files.
	 *
	 * @var LanguagePacks
	 */
	private LanguagePacks $packs;

	/**
	 * The clock, in seconds.
	 *
	 * @var Closure():float
	 */
	private Closure $clock;

	/**
	 * Seconds per action.
	 *
	 * @var float
	 */
	private float $budget;

	/**
	 * Create the scanner.
	 *
	 * @param Catalogue|null       $catalogue Catalogue.
	 * @param EditionRegistry|null $registry  Editions.
	 * @param LanguagePacks|null   $packs     Installed language files.
	 * @param Closure|null         $clock     The clock, for tests.
	 * @phpstan-param (Closure():float)|null $clock
	 * @param float|null           $budget    Seconds per action, for tests.
	 */
	public function __construct( ?Catalogue $catalogue = null, ?EditionRegistry $registry = null, ?LanguagePacks $packs = null, ?Closure $clock = null, ?float $budget = null ) {
		$this->catalogue = $catalogue ?? new Catalogue();
		$this->registry  = $registry ?? new EditionRegistry();
		$this->packs     = $packs ?? new LanguagePacks();
		$this->clock     = $clock ?? static fn (): float => microtime( true );
		$this->budget    = $budget ?? (float) self::BUDGET;
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled' ), 10, 0 );
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run_scheduled(): void {
		( new self() )->step();
	}

	/**
	 * The scan's state.
	 *
	 * @return ScanState
	 */
	public static function state(): array {
		$stored = get_option( self::STATE_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$packs  = array();

		foreach ( is_array( $stored['packs'] ?? null ) ? $stored['packs'] : array() as $edition => $ids ) {
			$packs[ (string) $edition ] = is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
		}

		return array(
			'status'      => is_string( $stored['status'] ?? null ) ? $stored['status'] : self::NEVER,
			'started_at'  => is_string( $stored['started_at'] ?? null ) ? $stored['started_at'] : '',
			'finished_at' => is_string( $stored['finished_at'] ?? null ) ? $stored['finished_at'] : '',
			'user'        => (int) ( $stored['user'] ?? 0 ),
			'channel'     => is_string( $stored['channel'] ?? null ) ? $stored['channel'] : Actor::CHANNEL_SYSTEM,
			'sources'     => is_array( $stored['sources'] ?? null ) ? array_values( array_filter( $stored['sources'], 'is_array' ) ) : array(),
			'next'        => (int) ( $stored['next'] ?? 0 ),
			'found'       => (int) ( $stored['found'] ?? 0 ),
			'from_packs'  => (int) ( $stored['from_packs'] ?? 0 ),
			'packs'       => $packs,
		);
	}

	/**
	 * The texts a language pack translates in an edition, from the last scan.
	 *
	 * @param string $edition Edition ID.
	 * @return list<int>
	 */
	public static function pack_ids( string $edition ): array {
		$stored = get_option( self::PACKS_OPTION, array() );

		return is_array( $stored ) && is_array( $stored[ $edition ] ?? null ) ? array_values( array_map( 'intval', $stored[ $edition ] ) ) : array();
	}

	/**
	 * Start a scan in the background; a scan already queued or running
	 * keeps going instead, unless it has not finished for so long that its
	 * work was lost (a step that died), when a new one starts.
	 *
	 * @param Actor $actor Who started it.
	 * @return ScanState
	 */
	public function start( Actor $actor ): array {
		$state = self::state();

		if ( self::is_busy( $state ) ) {
			$this->schedule();
			return $state;
		}

		$sources   = array_map( static fn ( StringSource $source ): array => $source->to_array(), StringSource::active() );
		$sources[] = array(
			'kind' => CatalogueString::FROM_SITE,
			'slug' => 'site',
			'name' => __( 'Texts you added', 'sitechorus' ),
		);

		$state = array(
			'status'      => self::QUEUED,
			// Seconds are the resolution of last_seen, so a scan never starts within its predecessor's second.
			'started_at'  => gmdate( 'Y-m-d H:i:s', max( time(), (int) strtotime( $state['started_at'] . ' UTC' ) + 1 ) ),
			'finished_at' => '',
			'user'        => $actor->user_id,
			'channel'     => $actor->channel,
			'sources'     => $sources,
			'next'        => 0,
			'found'       => 0,
			'from_packs'  => 0,
			'packs'       => array(),
		);

		$this->save( $state );
		$this->schedule();

		return $state;
	}

	/**
	 * Whether a scan is queued or running and not abandoned: one that has
	 * not finished after half an hour lost its work and may start again.
	 *
	 * @param array $state State.
	 * @phpstan-param ScanState $state
	 * @return bool
	 */
	public static function is_busy( array $state ): bool {
		if ( ! in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true ) ) {
			return false;
		}

		return (int) strtotime( $state['started_at'] . ' UTC' ) > time() - self::ABANDONED_AFTER;
	}

	/**
	 * Read sources while the budget lasts; schedule the next step or finish.
	 *
	 * @param bool $schedule Whether to schedule the next step when the budget runs out (WP-CLI keeps going itself).
	 * @return ScanState
	 */
	public function step( bool $schedule = true ): array {
		$lock = new NamedLock( 'strings_scan', 0 );

		if ( ! $lock->acquire( 'scan' ) ) {
			return self::state();
		}

		try {
			$state = self::state();

			if ( ! in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true ) ) {
				return $state;
			}

			$state['status'] = self::RUNNING;
			$start           = ( $this->clock )();

			$total = count( $state['sources'] );

			while ( $state['next'] < $total ) {
				if ( ( $this->clock )() - $start >= $this->budget ) {
					$this->save( $state );

					if ( $schedule ) {
						$this->schedule( true );
					}

					return $state;
				}

				$state = $this->read_source( $state, $state['sources'][ $state['next'] ] );
				++$state['next'];
				$this->save( $state );
			}

			return $this->finish( $state );
		} finally {
			$lock->release( 'scan' );
		}//end try
	}

	/**
	 * Run a whole scan now, as WP-CLI does.
	 *
	 * @param Actor $actor Who runs it.
	 * @return ScanState
	 */
	public function run( Actor $actor ): array {
		$this->start( $actor );

		do {
			$state = $this->step( false );
		} while ( in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true ) );

		return $state;
	}

	/**
	 * The texts of a theme or plugin: its `.pot` file, or else its PHP,
	 * JavaScript, `block.json` and `theme.json` files, plus the titles and
	 * descriptions of a theme's patterns. A theme's texts are marked as
	 * shown to visitors or not (`ShownToVisitors`); a plugin's always show.
	 *
	 * @param StringSource $source Source.
	 * @return list<FoundText>
	 */
	public function texts_of( StringSource $source ): array {
		$pot      = $this->pot_file( $source );
		$visitors = CatalogueString::FROM_THEME === $source->kind && ! $source->is_single_file() ? new ShownToVisitors( $source->path ) : null;

		if ( null !== $pot ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the template the theme or plugin ships.
			return FoundText::unique( PotFile::read( (string) file_get_contents( $pot ), $source->domain, null === $visitors ? null : array( $visitors, 'shows_entry' ) ) );
		}

		$texts = array();
		$block = JsonFields::schema( JsonFields::BLOCK_SCHEMA );
		$theme = JsonFields::schema( JsonFields::THEME_SCHEMA );
		$root  = $source->is_single_file() ? '' : (string) realpath( $source->path );
		$files = $source->is_single_file() ? array( new SplFileInfo( $source->path ) ) : $this->files( $source->path );
		$hide  = static fn ( FoundText $text ): FoundText => $text->not_shown();

		foreach ( $files as $file ) {
			$path = $file->getPathname();

			if ( $file->getSize() > self::MAX_BYTES || ! is_readable( $path ) ) {
				continue;
			}

			$name = $file->getFilename();

			// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the theme's or plugin's own files, never runs them.
			if ( str_ends_with( $name, '.php' ) ) {
				$found = PhpCalls::find( (string) file_get_contents( $path ) );

				if ( null !== $visitors ) {
					// A pattern no template uses shows only in the editors; its title and description always do.
					$found = $visitors->is_unused_pattern( $path ) ? array_map( $hide, $found ) : $found;
					$found = array_merge( $found, $visitors->pattern_metadata( $path, $source->domain ) );
				}

				$texts = array_merge( $texts, $found );
			} elseif ( str_ends_with( $name, '.js' ) ) {
				$texts = array_merge( $texts, JsCalls::find( (string) file_get_contents( $path ) ) );
			} elseif ( 'block.json' === $name ) {
				$data  = json_decode( (string) file_get_contents( $path ), true );
				$texts = array_merge( $texts, JsonFields::find( $data, $block, is_array( $data ) && is_string( $data['textdomain'] ?? null ) ? $data['textdomain'] : $source->domain ) );
			} elseif ( 'theme.json' === $name && CatalogueString::FROM_THEME === $source->kind && dirname( (string) realpath( $path ) ) === $root ) {
				// Palette, gradient, font size and style variation names show only in the editors.
				$texts = array_merge( $texts, array_map( $hide, JsonFields::find( json_decode( (string) file_get_contents( $path ), true ), $theme, $source->domain ) ) );
			}
			// phpcs:enable
		}//end foreach

		return FoundText::unique( $texts );
	}

	/**
	 * "Texts you added": the texts the site registers with the filter
	 * `sitechorus_strings`, each `{ text, context?, domain? }`.
	 *
	 * @return list<FoundText>
	 */
	public static function site_texts(): array {
		/**
		 * Texts of the site's own code to translate per language under
		 * SiteChorus → Strings. Show them with `__( $text, $domain )` (or
		 * `_x()` with the context); the domain is `sitechorus-site` unless
		 * one is given.
		 *
		 * @param array $texts Texts, each `array( 'text' => …, 'context' => …, 'domain' => … )`.
		 */
		$registered = apply_filters( 'sitechorus_strings', array() );
		$texts      = array();

		foreach ( is_array( $registered ) ? $registered : array() as $entry ) {
			$text    = is_array( $entry ) ? ( $entry['text'] ?? null ) : $entry;
			$context = is_array( $entry ) && is_string( $entry['context'] ?? null ) ? $entry['context'] : '';
			$domain  = is_array( $entry ) && is_string( $entry['domain'] ?? null ) && '' !== $entry['domain'] ? $entry['domain'] : self::SITE_DOMAIN;

			if ( is_string( $text ) && '' !== trim( $text ) ) {
				$texts[] = new FoundText( $domain, $text, $context );
			}
		}

		return FoundText::unique( $texts );
	}

	/**
	 * The progress of a scan in one sentence: "Reading texts from
	 * Birkenhof theme and 3 plugins…".
	 *
	 * @param array $state State.
	 * @phpstan-param ScanState $state
	 * @return string
	 */
	public static function progress_sentence( array $state ): string {
		$themes  = array();
		$plugins = 0;

		foreach ( $state['sources'] as $source ) {
			if ( CatalogueString::FROM_THEME === ( $source['kind'] ?? '' ) ) {
				$themes[] = (string) ( $source['name'] ?? '' );
			} elseif ( CatalogueString::FROM_PLUGIN === ( $source['kind'] ?? '' ) ) {
				++$plugins;
			}
		}

		/* translators: %s: Theme name, such as "Birkenhof". */
		$theme = array() === $themes ? '' : sprintf( __( '%s theme', 'sitechorus' ), $themes[0] );

		if ( '' === $theme ) {
			/* translators: %d: Number of plugins. */
			return sprintf( _n( 'Reading texts from %d plugin…', 'Reading texts from %d plugins…', $plugins, 'sitechorus' ), $plugins );
		}

		if ( 0 === $plugins ) {
			/* translators: %s: Theme, such as "Birkenhof theme". */
			return sprintf( __( 'Reading texts from %s…', 'sitechorus' ), $theme );
		}

		/* translators: 1: Theme, such as "Birkenhof theme", 2: Number of plugins. */
		return sprintf( _n( 'Reading texts from %1$s and %2$d plugin…', 'Reading texts from %1$s and %2$d plugins…', $plugins, 'sitechorus' ), $theme, $plugins );
	}

	/**
	 * The result of a scan in one sentence: "Found 252 texts, 40 already
	 * translated by language packs.".
	 *
	 * @param array $state State.
	 * @phpstan-param ScanState $state
	 * @return string
	 */
	public static function result_sentence( array $state ): string {
		$found = $state['found'];

		if ( 0 === $state['from_packs'] ) {
			/* translators: %s: Number of texts. */
			return sprintf( _n( 'Found %s text.', 'Found %s texts.', $found, 'sitechorus' ), number_format_i18n( $found ) );
		}

		return sprintf(
			/* translators: 1: Number of texts, 2: Number of texts with a language pack translation. */
			_n( 'Found %1$s text, %2$s already translated by language packs.', 'Found %1$s texts, %2$s already translated by language packs.', $found, 'sitechorus' ),
			number_format_i18n( $found ),
			number_format_i18n( $state['from_packs'] )
		);
	}

	/**
	 * Read one source into the catalogue and note which of its texts the
	 * language packs translate.
	 *
	 * @param array                $state  State.
	 * @phpstan-param ScanState $state
	 * @param array<string,string> $source The source as stored.
	 * @return ScanState
	 */
	private function read_source( array $state, array $source ): array {
		$kind = (string) ( $source['kind'] ?? '' );

		if ( CatalogueString::FROM_SITE === $kind ) {
			$texts = self::site_texts();
			$slug  = 'site';
		} else {
			$found = StringSource::from_array( $source );

			if ( '' === $found->path || ( ! is_dir( $found->path ) && ! is_file( $found->path ) ) ) {
				return $state;
			}

			$texts = $this->texts_of( $found );
			$slug  = $found->slug;
		}

		if ( array() === $texts ) {
			return $state;
		}

		$ids             = $this->catalogue->record( $texts, $kind, $slug, $state['started_at'] );
		$state['found'] += count( $ids );

		if ( CatalogueString::FROM_SITE === $kind ) {
			return $state;
		}

		foreach ( $this->registry->all() as $edition ) {
			$locale = '' === $edition->locale ? get_locale() : $edition->locale;

			foreach ( $texts as $text ) {
				$id = $ids[ $text->hash() ] ?? 0;

				if ( $id > 0 && null !== $this->packs->translation( new CatalogueString( $id, $text->domain, $text->context, $text->original, $text->plural, $kind, $slug ), $locale ) ) {
					$state['packs'][ $edition->id ][] = $id;
				}
			}
		}

		return $state;
	}

	/**
	 * End a scan: store which texts language packs translate, and record it.
	 *
	 * @param array $state State.
	 * @phpstan-param ScanState $state
	 * @return ScanState
	 */
	private function finish( array $state ): array {
		$packs = array();
		$any   = array();

		foreach ( $state['packs'] as $edition => $ids ) {
			$packs[ $edition ] = array_values( array_unique( $ids ) );
			$any              += array_fill_keys( $packs[ $edition ], true );
		}

		update_option( self::PACKS_OPTION, $packs, false );

		$state['status']      = self::DONE;
		$state['finished_at'] = gmdate( 'Y-m-d H:i:s' );
		$state['found']       = $this->catalogue->count_seen_since( $state['started_at'] );
		$state['from_packs']  = count( $any );
		$state['packs']       = array();
		$this->save( $state );

		( new ActivityLog() )->record(
			Actor::initiator( $state['user'], $state['channel'] ),
			'strings_scanned',
			self::result_sentence( $state ),
			null,
			'',
			'',
			array(
				'texts'      => $state['found'],
				'from_packs' => $state['from_packs'],
				'sources'    => count( $state['sources'] ),
			)
		);

		// Files that waited for the folder are written with the next change; a scan is one.
		if ( Compiler::is_pending() ) {
			( new Compiler( $this->catalogue, $this->registry, $this->packs ) )->compile();
		}

		return $state;
	}

	/**
	 * The `.pot` file a theme or plugin ships: `<domain>.pot` in its
	 * translations folder, else the only template there.
	 *
	 * @param StringSource $source Source.
	 * @return string|null
	 */
	private function pot_file( StringSource $source ): ?string {
		$folder = $source->languages_dir();

		if ( ! self::inside( $folder, $source->is_single_file() ? dirname( $source->path ) : $source->path ) ) {
			return null;
		}

		$named = $folder . '/' . $source->domain . '.pot';

		if ( is_readable( $named ) ) {
			return $named;
		}

		$found = glob( $folder . '/*.pot' );
		$found = false === $found ? array() : $found;

		return 1 === count( $found ) && is_readable( $found[0] ) ? $found[0] : null;
	}

	/**
	 * The PHP, JavaScript and JSON files inside a folder, not following
	 * links out of it and leaving out dependency and test folders.
	 *
	 * @param string $folder Folder.
	 * @return list<SplFileInfo>
	 */
	private function files( string $folder ): array {
		$root = realpath( $folder );

		if ( false === $root || ! is_dir( $root ) ) {
			return array();
		}

		$directory = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS );
		$filter    = new RecursiveCallbackFilterIterator(
			$directory,
			static function ( SplFileInfo $file ) use ( $root ): bool {
				if ( $file->isDir() ) {
					return ! in_array( strtolower( $file->getFilename() ), self::SKIPPED_FOLDERS, true ) && ! $file->isLink();
				}

				$name = $file->getFilename();

				return ( str_ends_with( $name, '.php' ) || str_ends_with( $name, '.js' ) || str_ends_with( $name, '.json' ) ) && self::inside( (string) $file->getRealPath(), $root );
			}
		);

		$files = array();

		foreach ( new RecursiveIteratorIterator( $filter ) as $file ) {
			if ( $file instanceof SplFileInfo ) {
				$files[] = $file;
			}

			if ( count( $files ) >= self::MAX_FILES ) {
				break;
			}
		}

		return $files;
	}

	/**
	 * Whether a path is inside a folder.
	 *
	 * @param string $path   Path.
	 * @param string $folder Folder.
	 * @return bool
	 */
	private static function inside( string $path, string $folder ): bool {
		$real   = realpath( $path );
		$parent = realpath( $folder );

		return false !== $real && false !== $parent && ( $real === $parent || str_starts_with( $real, rtrim( $parent, '/' ) . '/' ) );
	}

	/**
	 * Forget who started the last scan once it has ended, for the erasure
	 * of their personal data. A scan that still works keeps them: it acts
	 * as that person until it ends.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether the scan forgot them.
	 */
	public static function forget_starter( int $user_id ): bool {
		$state = self::state();

		if ( $user_id <= 0 || $user_id !== $state['user'] || in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true ) ) {
			return false;
		}

		$stored         = get_option( self::STATE_OPTION, array() );
		$stored         = is_array( $stored ) ? $stored : array();
		$stored['user'] = 0;
		update_option( self::STATE_OPTION, $stored, false );

		return true;
	}

	/**
	 * Store the state.
	 *
	 * @param array $state State.
	 * @phpstan-param ScanState $state
	 */
	private function save( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Queue the next step.
	 *
	 * @param bool $from_step Whether a step schedules its successor.
	 */
	private function schedule( bool $from_step = false ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		if ( ! $from_step && false !== as_next_scheduled_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP, ! $from_step );
	}
}
