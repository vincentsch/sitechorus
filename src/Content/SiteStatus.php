<?php
/**
 * Where the site stands: setup, what needs a person, runs and warnings.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\PolylangImportScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\Ui;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\RunProblems;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Markets\MarketGaps;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\Policy;
use SiteChorus\Security\PolicyAction;
use SiteChorus\Seo\Indexability;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\Registry;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Switcher\PlacementService;
use SiteChorus\Switcher\Placements;
use WP_Post;

/**
 * The answer of `GET /status`, `wp sitechorus status` and the Overview
 * screen: the setup checklist (`ux.md` 5.1) while no language besides the
 * main one is live, at most eight things that
 * need a person, the runs working now, the site's warnings, the facts of
 * the "Your site" card and the side stats. Reads cached statuses, counts,
 * the switcher placements' cached answer and the record of the last page
 * that asked for the switcher only; it never segments posts or contacts a
 * translation source.
 *
 * @phpstan-type Action array{label:string,url:string,api:string|null}
 * @phpstan-type Step array{id:string,done:bool,current:bool,available:bool,title:string,text:string,action:Action|null,secondary:Action|null,link:Action|null}
 * @phpstan-type Attention array{kind:string,sentence:string,object:array{kind:string,id:int}|null,edition:string|null,action:Action,secondary?:Action|null}
 */
final class SiteStatus {

	/**
	 * Most entries of `attention`.
	 */
	public const ATTENTION_LIMIT = 8;

	/**
	 * Most runs in `running_jobs`.
	 */
	private const RUNNING_LIMIT = 5;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Coverage counter, shared with the caller so a screen counts once.
	 *
	 * @var Coverage
	 */
	private Coverage $coverage;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null $editions Editions.
	 * @param Coverage|null        $coverage Coverage counter.
	 * @param Policy|null          $policy   Permission policy.
	 */
	public function __construct( ?EditionRegistry $editions = null, ?Coverage $coverage = null, ?Policy $policy = null ) {
		$this->editions = $editions ?? new EditionRegistry();
		$this->coverage = $coverage ?? new Coverage( $this->editions );
		$this->policy   = $policy ?? new Policy();
	}

	/**
	 * The coverage counter this service reads, for screens that also show
	 * the coverage table.
	 *
	 * @return Coverage
	 */
	public function coverage(): Coverage {
		return $this->coverage;
	}

	/**
	 * Everything at once.
	 *
	 * @param Actor    $actor Actor.
	 * @param int|null $limit Most rows of `attention`, cut after they are in order; null for every row, as the Overview asks so it can fold the "not checked yet" rows first.
	 * @return array{setup:array{done:bool,steps:list<Step>}|null,attention:list<Attention>,running_jobs:list<array<string,mixed>>,warnings:list<array{kind:string,sentence:string,edition:string|null,editions?:list<string>,action:Action|null}>,site:array<string,mixed>,stats:array{words_this_month:int,runs_this_week:int,editions_live:int,editions_total:int}}
	 */
	public function status( Actor $actor, ?int $limit = self::ATTENTION_LIMIT ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		if ( PolylangDetector::waiting_for_import() ) {
			// Nothing to set up or attend to before the import: the import is the one thing to do.
			return array(
				'setup'        => null,
				'attention'    => array(),
				'running_jobs' => $this->running_jobs( $actor ),
				'warnings'     => array( self::waiting_warning( $actor ) ),
				'site'         => $this->site( $actor ),
				'stats'        => $this->stats(),
			);
		}

		$totals = $this->totals( $actor );

		return array(
			// Once a language besides the main one is live, the live Overview stays: hidden languages are coverage rows, not a checklist.
			'setup'        => $actor->can( Capabilities::MANAGE ) && ! $this->has_live_language() ? $this->setup( $actor, $totals ) : null,
			'attention'    => $this->attention( $actor, $totals, $limit ),
			'running_jobs' => $this->running_jobs( $actor ),
			'warnings'     => $this->warnings( $actor ),
			'site'         => $this->site( $actor ),
			'stats'        => $this->stats(),
		);
	}

	/**
	 * Whether a language besides the main one is live.
	 *
	 * @return bool
	 */
	public function has_live_language(): bool {
		$main = $this->editions->main()->id;

		foreach ( $this->editions->all() as $edition ) {
			if ( $edition->id !== $main && $edition->is_live() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The setup checklist.
	 *
	 * @param Actor                                                                                                                                                 $actor  Actor.
	 * @param array<string,array{total:int,missing:int,draft:int,published:int,outdated:int,words:int,left:int,market_pages:int,not_checked:int,words_missing:int}> $totals Coverage per edition.
	 * @return array{done:bool,steps:list<Step>}
	 */
	public function setup( Actor $actor, ?array $totals = null ): array {
		$totals   = $totals ?? $this->totals( $actor );
		$main     = $this->editions->main();
		$others   = $this->others();
		$target   = $this->setup_language( $others );
		$settings = ( new SettingsStore() )->get()->setup;
		$urls     = EditionUrls::current();
		$all_live = array() === array_filter( $others, static fn ( Edition $edition ): bool => ! $edition->is_live() );

		// Step 1: a language besides the main one.
		$added = null !== $target;
		$steps = array(
			array(
				'id'        => 'add_language',
				'done'      => $added,
				'text'      => $added
					? Labels::address_summary( $target )
					/* translators: %s: Name of the main language. */
					: sprintf( __( 'Your site is in %s. Pick the language to add. It stays hidden until you go live.', 'sitechorus' ), $main->name ),
				'action'    => $added
					? self::action( __( 'Manage', 'sitechorus' ), Screens::url( Screens::LANGUAGES ), 'GET /editions' )
					: self::action( __( 'Add a language', 'sitechorus' ), Screens::url( Screens::LANGUAGES, array( 'view' => 'add' ) ), 'POST /editions' ),
				'secondary' => null,
				'link'      => null,
			),
		);

		// Step 2: nothing counted as content missing or a draft in the language being set up. Items left untranslated on purpose and market pages are settled.
		$row        = null === $target ? null : ( $totals[ $target->id ] ?? null );
		$left       = null === $row ? 0 : $row['left'];
		$market     = null === $row ? 0 : $row['market_pages'];
		$total      = null === $row ? $this->main_total( $actor ) : $row['total'] - $left - $market;
		$drafts     = null === $row ? 0 : $row['draft'];
		$missing    = null === $row ? $total : $row['missing'];
		$translated = null === $row ? 0 : $total - $row['missing'] - $row['draft'];
		$published  = null === $row ? 0 : $row['published'];
		$originals  = $this->coverage->originals( $actor )[ $main->id ] ?? array(
			'posts' => 0,
			'terms' => 0,
			'words' => 0,
		);
		$words      = null === $row ? $originals['words'] : $row['words_missing'];
		$done       = null !== $target && 0 === $missing && 0 === $drafts;
		$name       = null === $target ? '' : $target->name;
		$language   = null === $target ? array() : array( 'edition' => $target->id );
		$settled    = null === $target ? '' : $this->settled( $actor, $target, $market );
		$steps[]    = self::translate_step( $done, $settings['translate_by_hand'], $translated, $drafts, $missing, $total, $words, $name, $settled, $language );

		// Step 3: a switcher placed (stored somewhere, or asked for by a page within the last 30 days), or the person places it.
		$placements = new Placements();
		$found      = $placements->found();
		// A switcher only a page asked for (printed by the theme or a plugin) is stored nowhere, so nothing could open it to change it.
		$seen      = array() === $found ? $placements->seen() : null;
		$suggested = ( new PlacementService() )->suggested();
		$switcher  = array() !== $found || null !== $seen || $settings['switcher_placed'];
		$block     = wp_is_block_theme();
		$steps[]   = array(
			'id'        => 'switcher',
			'done'      => $switcher,
			'text'      => $switcher
				? Labels::switcher_place( array() !== $found ? self::found_place( $found ) : ( null !== $seen ? 'elsewhere' : 'self' ) )
				: match ( $suggested['placement'] ) {
					'header' => __( 'Visitors pick a language with the switcher. SiteChorus can add it to your header.', 'sitechorus' ),
					'menu'   => __( 'Visitors pick a language with the switcher. SiteChorus can add it to your main menu.', 'sitechorus' ),
					default  => __( 'Visitors pick a language with the switcher. Add the block, the menu item or the shortcode [sitechorus_switcher] where you want it.', 'sitechorus' ),
				},
			'action'    => $switcher
				? ( null !== $seen ? null : self::action( __( 'Change', 'sitechorus' ), $block ? admin_url( 'site-editor.php' ) : admin_url( 'nav-menus.php' ), 'GET /switcher/placements' ) )
				: match ( $suggested['placement'] ) {
					'header' => self::action( __( 'Add to the header', 'sitechorus' ), Screens::url( Screens::OVERVIEW ), 'POST /switcher/placements' ),
					'menu'   => self::action( __( 'Add to the main menu', 'sitechorus' ), Screens::url( Screens::OVERVIEW ), 'POST /switcher/placements' ),
					default  => self::action( __( 'Place it myself', 'sitechorus' ), Screens::url( Screens::OVERVIEW ), 'PATCH /settings' ),
				},
			'secondary' => $switcher || 'none' === $suggested['placement'] ? null : self::action( __( 'Place it myself', 'sitechorus' ), Screens::url( Screens::OVERVIEW ), 'PATCH /settings' ),
			'link'      => null,
		);

		// Step 4: every language live.
		$hidden  = null !== $target && ! $target->is_live() ? $target : null;
		$address = null === $hidden ? '' : Labels::address( $hidden->address );
		$steps[] = array(
			'id'        => 'go_live',
			'done'      => $added && $all_live,
			'text'      => null === $hidden
				? __( 'Make the new language live when its pages look right. Search engines see it only then.', 'sitechorus' )
				/* translators: 1: Address, such as "/en/", 2: Language name. */
				: sprintf( __( 'Open the %2$s pages at %1$s while they are hidden and check them. When they look right, make %2$s live. Search engines see it only then.', 'sitechorus' ), $address, $hidden->name ),
			'action'    => null === $hidden ? null : self::action(
				__( 'Go live', 'sitechorus' ),
				Screens::url(
					Screens::LANGUAGES,
					array(
						'view'    => 'launch',
						'edition' => $hidden->id,
					)
				),
				'POST /editions/' . $hidden->id . '/launch'
			),
			'secondary' => null,
			/* translators: %s: Address, such as "/en/". */
			'link'      => null === $hidden ? null : self::action( sprintf( __( 'Open %s', 'sitechorus' ), $address ), $urls->home( $hidden ), null ),
		);

		$current = null;
		foreach ( $steps as $index => $step ) {
			if ( ! $step['done'] ) {
				$current = $index;
				break;
			}
		}

		// The switcher and Go live can be used from the first published page, so a partly translated language can launch on purpose.
		$started = null !== $target && $published > 0;

		$checklist = array();
		foreach ( $steps as $index => $step ) {
			$checklist[] = array(
				'id'        => $step['id'],
				'done'      => $step['done'],
				'current'   => $index === $current,
				'available' => ! $step['done'] && ( $index === $current || ( $started && in_array( $step['id'], array( 'switcher', 'go_live' ), true ) && ( 'go_live' !== $step['id'] || null !== $hidden ) ) ),
				'title'     => Labels::setup_step( $step['id'] ),
				'text'      => $step['text'],
				'action'    => $step['action'],
				'secondary' => $step['secondary'],
				'link'      => $step['link'],
			);
		}

		return array(
			'done'  => $added && $all_live && $steps[1]['done'] && $steps[2]['done'],
			'steps' => $checklist,
		);
	}

	/**
	 * What counts as settled in the language being set up without a
	 * translation, in words: the pages, posts and archives it shows as
	 * market pages, and what is left untranslated there. That stays in the main language
	 * on purpose or, in a language that shows market pages, at the address
	 * of a language that stands in, all of them named, as its card on the
	 * Overview says.
	 * Only what that language has is counted (`Coverage::left_in()`).
	 *
	 * @param Actor   $actor        Who reads.
	 * @param Edition $language     Language.
	 * @param int     $market_pages Pages, posts and archives the language shows as market pages.
	 * @return string Sentences, each after a space; empty when there is nothing.
	 */
	private function settled( Actor $actor, Edition $language, int $market_pages ): string {
		$market = MarketPages::uses_market_pages( $language, $this->editions->document() );
		$left   = array_sum( $this->coverage->left_in( $actor, $language, $market ? LaunchFacts::stand_ins( $language ) : $this->editions->main() ) );
		$text   = '';

		if ( $market_pages > 0 ) {
			/* translators: %s: Number of pages, posts and archives. */
			$text .= ' ' . sprintf( _n( '%s is shown as a market page.', '%s are shown as market pages.', $market_pages, 'sitechorus' ), number_format_i18n( $market_pages ) );
		}

		if ( $left > 0 ) {
			$text .= ' ' . ( $market
				/* translators: 1: Number of items, 2: Name of the language that stands in, such as "German", or "German (Austria) or German". */
				? sprintf( _n( '%1$s stays at its %2$s address.', '%1$s stay at their %2$s address.', $left, 'sitechorus' ), number_format_i18n( $left ), LaunchFacts::stand_in_name( $language ) )
				/* translators: 1: Number of items, 2: Name of the main language. */
				: sprintf( _n( '%1$s stays in %2$s on purpose.', '%1$s stay in %2$s on purpose.', $left, 'sitechorus' ), number_format_i18n( $left ), $this->editions->main()->name ) );
		}

		return $text;
	}

	/**
	 * Step 2 of the checklist. Done when nothing counted as content is
	 * missing or a draft in the language (items left untranslated on
	 * purpose and market pages are settled), so 1 of 38 pages never reads
	 * as finished; the text shows the progress. Drafts are named, so copies
	 * that still hold the original text are never called translated; "I will
	 * translate by hand" only changes the sentence and the action.
	 *
	 * @param bool                 $done       Whether nothing is missing or a draft.
	 * @param bool                 $by_hand    Whether the person chose to translate by hand.
	 * @param int                  $translated Items translated: published, or terms with a version.
	 * @param int                  $drafts     Items whose version in the language is not published.
	 * @param int                  $missing    Items without a version that are not left untranslated.
	 * @param int                  $total      Items to translate, those left untranslated and market pages not counted.
	 * @param int                  $words      Words of the missing items, as a run's estimate counts them.
	 * @param string               $name       Language name.
	 * @param string               $settled    What is settled without a translation, in words (`settled()`).
	 * @param array<string,string> $language   The language as a Translations filter.
	 * @return array{id:string,done:bool,text:string,action:Action|null,secondary:Action|null,link:Action|null}
	 */
	private static function translate_step( bool $done, bool $by_hand, int $translated, int $drafts, int $missing, int $total, int $words, string $name, string $settled, array $language ): array {
		$step = array(
			'id'        => 'translate',
			'done'      => $done,
			'text'      => '',
			'action'    => null,
			'secondary' => null,
			'link'      => null,
		);

		if ( $done ) {
			$step['text'] = 0 === $total
				/* translators: %s: Language name. */
				? sprintf( __( 'There is nothing to translate into %s.', 'sitechorus' ), $name ) . $settled
				/* translators: 1: Number of items translated into the language, 2: Number of items, 3: Language name. */
				: sprintf( _n( '%1$s of %2$s items is translated into %3$s.', '%1$s of %2$s items are translated into %3$s.', $translated, 'sitechorus' ), number_format_i18n( $translated ), number_format_i18n( $total ), $name ) . $settled;

			$step['action'] = self::action( __( 'Open Translations', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $language ), 'GET /content?' . http_build_query( $language ) );

			return $step;
		}

		$filter = $language + array( 'status' => 'draft' );
		$absent = $language + array( 'status' => 'missing' );

		if ( 0 === $translated && $drafts > 0 ) {
			/* translators: %s: Number of drafts. */
			$step['text']   = sprintf( _n( '%s copy is waiting for your translation. None is published yet.', '%s copies are waiting for your translation. None is published yet.', $drafts, 'sitechorus' ), number_format_i18n( $drafts ) );
			$step['action'] = self::action( __( 'Open the drafts', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $filter ), 'GET /content?' . http_build_query( $filter ) );

			return $step;
		}

		if ( $translated > 0 ) {
			/* translators: 1: Number of items translated into the language, 2: Number of items, 3: Language name. */
			$step['text'] = sprintf( _n( '%1$s of %2$s items is translated into %3$s.', '%1$s of %2$s items are translated into %3$s.', $translated, 'sitechorus' ), number_format_i18n( $translated ), number_format_i18n( $total ), $name );

			if ( $missing > 0 ) {
				/* translators: 1: Number of items, 2: Number of words, rounded, such as "about 790 words". */
				$step['text'] .= ' ' . sprintf( _n( '%1$s is missing, %2$s.', '%1$s are missing, %2$s.', $missing, 'sitechorus' ), number_format_i18n( $missing ), Labels::about_words( $words ) );
			}

			if ( $drafts > 0 ) {
				/* translators: %s: Number of drafts. */
				$step['text'] .= ' ' . sprintf( _n( '%s is still a draft.', '%s are still drafts.', $drafts, 'sitechorus' ), number_format_i18n( $drafts ) );
			}

			$step['text'] .= $settled;

			if ( 0 === $missing ) {
				$step['action'] = self::action( __( 'Open the drafts', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $filter ), 'GET /content?' . http_build_query( $filter ) );
			} elseif ( $by_hand ) {
				$step['action'] = self::action( __( 'Open Translations', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $absent ), 'GET /content?' . http_build_query( $absent ) );
			} else {
				$step['action']    = self::action( __( 'Translate', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $absent ), 'POST /jobs' );
				$step['secondary'] = self::action( __( 'I will translate by hand', 'sitechorus' ), Screens::url( Screens::OVERVIEW ), 'PATCH /settings' );
			}

			return $step;
		}//end if

		if ( $by_hand ) {
			/* translators: %s: Language name. */
			$step['text']   = sprintf( __( 'You translate by hand. Copy a page into %s from Translations or the editor, translate it and publish it.', 'sitechorus' ), $name );
			$step['action'] = self::action( __( 'Open Translations', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $absent ), 'GET /content?' . http_build_query( $absent ) );

			return $step;
		}

		$step['text'] = sprintf(
			/* translators: 1: Number of items, 2: Number of words, rounded, such as "about 790 words". */
			_n( 'Posts, pages, categories and tags: %1$s item, %2$s. Translate them in one run, or page by page in the editor.', 'Posts, pages, categories and tags: %1$s items, %2$s. Translate them in one run, or page by page in the editor.', $missing, 'sitechorus' ),
			number_format_i18n( $missing ),
			Labels::about_words( $words )
		) . $settled;
		$step['action']    = self::action( __( 'Translate', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $absent ), 'POST /jobs' );
		$step['secondary'] = self::action( __( 'I will translate by hand', 'sitechorus' ), Screens::url( Screens::OVERVIEW ), 'PATCH /settings' );

		return $step;
	}

	/**
	 * The things that need a person, real problems first, in this order:
	 * WordPress's scheduled tasks off with background work overdue (it
	 * explains other rows, such as an update that waits), automatic updates
	 * and then automatic translations that stopped or could not run, runs
	 * that stopped or have failed items, open decisions, runs that are
	 * paused because their source is down, outdated translations per
	 * language, languages whose instructions changed, which offer to translate
	 * their pages again (`Jobs\TranslateAgainOffers`), a hidden language
	 * with everything translated, one row for missing language files, and
	 * last translations not checked yet per language. The list is cut to
	 * the limit only once it is in this order, so a row that only says a
	 * page was not checked yet never pushes a real problem out. Every
	 * builder runs before the cut; decisions and runs are capped inside
	 * their builders.
	 *
	 * @param Actor                                                                                                                                                      $actor  Actor.
	 * @param array<string,array{total:int,missing:int,draft:int,published:int,outdated:int,words:int,left:int,market_pages:int,not_checked:int,words_missing:int}>|null $totals Coverage per edition.
	 * @param int|null                                                                                                                                                   $limit  Most rows; null for every row.
	 * @return list<Attention>
	 */
	public function attention( Actor $actor, ?array $totals = null, ?int $limit = self::ATTENTION_LIMIT ): array {
		$totals = $totals ?? $this->totals( $actor );
		$items  = array_merge( $this->scheduled_tasks_attention( $actor ), $this->auto_update_problems( $actor ), $this->run_problems( $actor ), $this->decisions( $actor ), $this->paused_runs( $actor ), $this->outdated( $totals ), ( new TranslateAgainOffers( null, null, $this->editions ) )->attention( $actor ), $this->ready_to_launch( $totals ), $this->missing_files_attention( $actor ), $this->not_checked( $totals ) );

		return null === $limit ? $items : array_slice( $items, 0, max( 0, $limit ) );
	}

	/**
	 * The Overview's one row for the page and post translations of every
	 * language that are not checked yet, in place of the row per language
	 * `GET /status` keeps for agents. Its numbers come from the coverage
	 * (each language's `unknown_baseline`, as the Coverage column counts
	 * them), never from the rows, so they are right however many rows
	 * there are. "Check them" opens the Translations list of the language
	 * with the most; "Mark all as up to date" asks once, naming how many it
	 * marks in each language, and marks each language in turn. Null when
	 * nothing is waiting.
	 *
	 * @param Actor $actor Actor.
	 * @return array{kind:string,sentence:string,object:null,edition:string|null,action:Action,secondary:Action,counts:array<string,int>}|null
	 */
	public function not_checked_summary( Actor $actor ): ?array {
		$counts = self::not_checked_counts( $this->totals( $actor ), $this->others() );

		if ( array() === $counts ) {
			return null;
		}

		$total = array_sum( $counts );
		$most  = (string) array_key_first( $counts );

		foreach ( $counts as $edition => $count ) {
			$most = $count > $counts[ $most ] ? $edition : $most;
		}

		$names    = array_map( fn ( string $id ): string => $this->editions->find( $id )->name ?? $id, array_keys( $counts ) );
		$imported = PolylangRecord::stored()->finished();

		if ( 1 === count( $counts ) ) {
			$sentence = $imported
				/* translators: 1: Number of translations, 2: Language name. */
				? sprintf( _n( '%1$s %2$s translation came from Polylang and is not checked yet.', '%1$s %2$s translations came from Polylang and are not checked yet.', $total, 'sitechorus' ), number_format_i18n( $total ), $names[0] )
				/* translators: 1: Number of translations, 2: Language name. */
				: sprintf( _n( '%1$s %2$s translation is not checked yet.', '%1$s %2$s translations are not checked yet.', $total, 'sitechorus' ), number_format_i18n( $total ), $names[0] );
		} else {
			$sentence = $imported
				/* translators: 1: Number of translations, 2: Language names, such as "German and French". */
				? sprintf( _n( '%1$s translation in %2$s came from Polylang and is not checked yet.', '%1$s translations in %2$s came from Polylang and are not checked yet.', $total, 'sitechorus' ), number_format_i18n( $total ), wp_sprintf_l( '%l', $names ) )
				/* translators: 1: Number of translations, 2: Language names, such as "German and French". */
				: sprintf( _n( '%1$s translation in %2$s is not checked yet.', '%1$s translations in %2$s are not checked yet.', $total, 'sitechorus' ), number_format_i18n( $total ), wp_sprintf_l( '%l', $names ) );
		}

		$filter = array(
			'edition' => $most,
			'status'  => TranslationState::STATUS_UNKNOWN_BASELINE,
		);
		$mark   = array(
			'view' => 'mark',
			'all'  => 'not_checked',
		);

		return array(
			'kind'      => 'not_checked',
			'sentence'  => $sentence,
			'object'    => null,
			'edition'   => 1 === count( $counts ) ? $most : null,
			'action'    => self::action( __( 'Check them', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $filter ), 'GET /content?' . http_build_query( $filter ) ),
			'secondary' => self::action(
				__( 'Mark all as up to date', 'sitechorus' ),
				Screens::url( Screens::TRANSLATIONS, 1 === count( $counts ) ? $mark + array( 'edition' => $most ) : $mark ),
				'POST /content/{kind}/{id}/mark-up-to-date'
			),
			'counts'    => $counts,
		);
	}

	/**
	 * Page and post translations not checked yet per language besides the
	 * main one, in display order, from the coverage; languages without any
	 * are left out.
	 *
	 * @param array<string,array{total:int,missing:int,draft:int,published:int,outdated:int,words:int,left:int,market_pages:int,not_checked:int,words_missing:int}> $totals Coverage per edition.
	 * @param Edition[]                                                                                                                                             $others Editions besides the main one, in display order.
	 * @phpstan-param list<Edition> $others
	 * @return array<string,int>
	 */
	private static function not_checked_counts( array $totals, array $others ): array {
		$counts = array();

		foreach ( $others as $edition ) {
			$count = $totals[ $edition->id ]['not_checked'] ?? 0;

			if ( $count > 0 ) {
				$counts[ $edition->id ] = $count;
			}
		}

		return $counts;
	}

	/**
	 * The runs working now, as `GET /jobs` shows them.
	 *
	 * @param Actor $actor Actor.
	 * @return list<array<string,mixed>>
	 */
	public function running_jobs( Actor $actor ): array {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			return array();
		}

		$jobs = new JobService();

		return array_slice( array_merge( $jobs->list( $actor, Job::RUNNING, self::RUNNING_LIMIT, null )['items'], $jobs->list( $actor, Job::QUEUED, self::RUNNING_LIMIT, null )['items'] ), 0, self::RUNNING_LIMIT );
	}

	/**
	 * The one warning while SiteChorus waits for the import from Polylang,
	 * with the import as its action for people who may import.
	 *
	 * @param Actor $actor Actor.
	 * @return array{kind:string,sentence:string,edition:null,action:Action|null}
	 */
	public static function waiting_warning( Actor $actor ): array {
		return array(
			'kind'     => 'waiting_for_import',
			'sentence' => __( 'SiteChorus is waiting for the import from Polylang. Nothing changes for visitors until then.', 'sitechorus' ),
			'edition'  => null,
			'action'   => $actor->can( Capabilities::MANAGE ) ? self::action( __( 'Preview the import', 'sitechorus' ), PolylangImportScreen::url(), 'POST /imports/polylang' ) : null,
		);
	}

	/**
	 * The site's warnings: plain permalinks, search engines discouraged
	 * (language links are off then), and one warning for every language
	 * whose language files are missing, with "Install" when the actor may
	 * install them. For people who manage SiteChorus, the market gaps
	 * (`MarketGaps`) follow. While SiteChorus waits for the import from
	 * Polylang, that is the only warning.
	 *
	 * @param Actor $actor Actor.
	 * @return list<array{kind:string,sentence:string,edition:string|null,editions?:list<string>,action:Action|null}>
	 */
	public function warnings( Actor $actor ): array {
		if ( PolylangDetector::waiting_for_import() ) {
			return array( self::waiting_warning( $actor ) );
		}

		$warnings = array();

		if ( ! EditionUrls::is_pretty_structure( (string) get_option( 'permalink_structure' ) ) ) {
			$warnings[] = array(
				'kind'     => 'plain_permalinks',
				'sentence' => __( 'Your site uses plain permalinks, so languages cannot have readable addresses such as /de/. Until you change that, links add the language at the end of the address. Choose any other permalink structure to give each language its own address.', 'sitechorus' ),
				'edition'  => null,
				'action'   => self::action( __( 'Open the permalink settings', 'sitechorus' ), admin_url( 'options-permalink.php' ), null ),
			);
		}

		if ( Indexability::discouraged() ) {
			$warnings[] = array(
				'kind'     => 'not_public',
				'sentence' => __( 'Search engines are asked not to index this site, so language links are off.', 'sitechorus' ),
				'edition'  => null,
				'action'   => $actor->can( 'manage_options' ) ? self::action( __( 'Open the reading settings', 'sitechorus' ), admin_url( 'options-reading.php' ), null ) : null,
			);
		}

		$missing = self::missing_files( $this->editions );

		if ( array() !== $missing ) {
			$ids        = array_map( static fn ( Edition $edition ): string => $edition->id, $missing );
			$warnings[] = array(
				'kind'     => 'language_files',
				'sentence' => self::missing_files_sentence( $missing ),
				'edition'  => 1 === count( $ids ) ? $ids[0] : null,
				'editions' => $ids,
				'action'   => self::actor_can_install_languages( $actor ) ? self::install_action( $missing ) : null,
			);
		}

		if ( $actor->can( Capabilities::MANAGE ) ) {
			$gaps     = new MarketGaps( $this->editions->document(), ( new SettingsStore() )->get() );
			$warnings = array_merge( $warnings, $gaps->find( $this->policy->can_see_hidden_editions( $actor ) ) );
		}

		return $warnings;
	}

	/**
	 * The languages whose WordPress language files are missing, in
	 * display order. Checks local files only.
	 *
	 * @param EditionRegistry $editions Editions.
	 * @return list<Edition>
	 */
	public static function missing_files( EditionRegistry $editions ): array {
		return array_values( array_filter( $editions->all(), static fn ( Edition $edition ): bool => 'missing' === self::files_state( $edition ) ) );
	}

	/**
	 * The one sentence about missing language files: "Language files for
	 * 4 languages are not installed. WordPress, your theme and plugins show
	 * English texts there." One language is named.
	 *
	 * @param array $missing Languages whose files are missing.
	 * @phpstan-param list<Edition> $missing
	 * @param bool  $short   Only the first sentence, for an attention row.
	 * @return string
	 */
	public static function missing_files_sentence( array $missing, bool $short = false ): string {
		$sentence = 1 === count( $missing )
			/* translators: %s: Language name. */
			? sprintf( __( 'Language files for %s are not installed.', 'sitechorus' ), $missing[0]->name )
			/* translators: %s: Number of languages. */
			: sprintf( _n( 'Language files for %s language are not installed.', 'Language files for %s languages are not installed.', count( $missing ), 'sitechorus' ), number_format_i18n( count( $missing ) ) );

		return $short ? $sentence : $sentence . ' ' . __( 'WordPress, your theme and plugins show English texts there.', 'sitechorus' );
	}

	/**
	 * The label of the button that installs the missing language files:
	 * "Install" for one language, else "Install all".
	 *
	 * @param array $missing Languages whose files are missing.
	 * @phpstan-param list<Edition> $missing
	 * @return string
	 */
	public static function install_label( array $missing ): string {
		return 1 === count( $missing ) ? __( 'Install', 'sitechorus' ) : __( 'Install all', 'sitechorus' );
	}

	/**
	 * The facts of the "Your site" card, and whether each language
	 * translates new pages and posts by itself (`auto_translate_new`, which
	 * the card does not show).
	 *
	 * @param Actor $actor Actor.
	 * @return array{main_edition:array{id:string,name:string,language_files:string},content:array{posts:int,terms:int,words:int,sentence:string},addresses:array{readable:bool,sentence:string},counting:array{done:bool,assigned:int},scheduled_tasks:array{wp_cron:bool,stalled:bool,overdue_since:?string,sentence:string},auto_translate_new:list<array{edition:string,on:bool,source:string|null,sentence:string}>}
	 */
	public function site( Actor $actor ): array {
		$main      = $this->editions->main();
		$originals = $this->coverage->originals( $actor );
		$posts     = 0;
		$terms     = 0;
		$words     = 0;

		foreach ( $originals as $counts ) {
			$posts += $counts['posts'];
			$terms += $counts['terms'];
			$words += $counts['words'];
		}

		$pretty   = EditionUrls::is_pretty_structure( (string) get_option( 'permalink_structure' ) );
		$counting = array() !== ( new Backfill() )->pending();

		return array(
			'main_edition'       => array(
				'id'             => $main->id,
				'name'           => $main->name,
				'language_files' => self::files_state( $main ),
			),
			'content'            => array(
				'posts'    => $posts,
				'terms'    => $terms,
				'words'    => $words,
				'sentence' => Labels::content_counts( $posts, $terms ),
			),
			'addresses'          => array(
				'readable' => $pretty,
				'sentence' => $pretty
					/* translators: %s: An address prefix, such as "/de/". */
					? sprintf( __( 'Readable addresses are on, so languages get addresses like %s.', 'sitechorus' ), Labels::example_prefix( $this->editions ) )
					: __( 'Your site uses plain permalinks, so languages cannot have readable addresses yet.', 'sitechorus' ),
			),
			'counting'           => array(
				'done'     => ! $counting,
				'assigned' => $counting ? ( new IndexTable() )->count() : 0,
			),
			'scheduled_tasks'    => ( new ScheduledTasks() )->state(),
			'auto_translate_new' => $this->auto_translate_new( $actor ),
		);
	}

	/**
	 * Whether each language besides the main one translates new pages and
	 * posts by itself, in display order, with its sentence. Hidden
	 * languages only for people who may see them. Reads the editions only.
	 *
	 * @param Actor $actor Actor.
	 * @return list<array{edition:string,on:bool,source:string|null,sentence:string}>
	 */
	private function auto_translate_new( Actor $actor ): array {
		$document = $this->editions->document();
		$hidden   = $this->policy->can_see_hidden_editions( $actor );
		$entries  = array();

		foreach ( $document->all() as $edition ) {
			if ( $document->is_main( $edition->id ) || ( ! $edition->is_live() && ! $hidden ) ) {
				continue;
			}

			$view      = EditionService::auto_translate_view( $document, $edition );
			$entries[] = array(
				'edition'  => $edition->id,
				'on'       => $view['on'],
				'source'   => $view['source'],
				'sentence' => (string) $view['sentence'],
			);
		}

		return $entries;
	}

	/**
	 * The side stats of the Overview. Words are those of run items that
	 * finished this calendar month (UTC); runs are those started in the
	 * last seven days.
	 *
	 * @return array{words_this_month:int,runs_this_week:int,editions_live:int,editions_total:int}
	 */
	public function stats(): array {
		return array(
			'words_this_month' => ( new JobItemsTable() )->words_done_since( gmdate( 'Y-m-01 00:00:00' ) ),
			'runs_this_week'   => ( new JobsTable() )->started_since( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ),
			'editions_live'    => count( $this->editions->live() ),
			'editions_total'   => count( $this->editions->all() ),
		);
	}

	/**
	 * The state of WordPress's language files for an edition: `built_in`
	 * for English (United States), which WordPress ships, else `installed`
	 * or `missing`. Checks local files only.
	 *
	 * @param Edition $edition Edition.
	 * @return string
	 */
	public static function files_state( Edition $edition ): string {
		if ( 'en_US' === $edition->locale ) {
			return 'built_in';
		}

		return in_array( $edition->locale, get_available_languages(), true ) ? 'installed' : 'missing';
	}

	/**
	 * Whether the current person may install WordPress's language files.
	 *
	 * @return bool
	 */
	public static function can_install_languages(): bool {
		return self::actor_can_install_languages( Actor::current() );
	}

	/**
	 * Whether an actor may install WordPress's language files: the
	 * `install_languages` capability (the trusted command line has it), and
	 * a file system WordPress can write to where that check is loaded.
	 *
	 * @param Actor $actor Actor.
	 * @return bool
	 */
	public static function actor_can_install_languages( Actor $actor ): bool {
		return $actor->can( 'install_languages' ) && ( ! function_exists( 'wp_can_install_language_pack' ) || wp_can_install_language_pack() );
	}

	/**
	 * Coverage summed per edition, site parts left out. `published` counts
	 * the pages and posts visitors can see there, market pages included.
	 *
	 * @param Actor $actor Actor.
	 * @return array<string,array{total:int,missing:int,draft:int,published:int,outdated:int,words:int,left:int,market_pages:int,not_checked:int,words_missing:int}>
	 */
	private function totals( Actor $actor ): array {
		$totals = array();

		foreach ( $this->coverage->rows( $actor ) as $row ) {
			$totals[ $row['edition'] ] ??= array(
				'total'         => 0,
				'missing'       => 0,
				'draft'         => 0,
				'published'     => 0,
				'outdated'      => 0,
				'words'         => 0,
				'left'          => 0,
				'market_pages'  => 0,
				'not_checked'   => 0,
				'words_missing' => 0,
			);

			$totals[ $row['edition'] ]['total']        += $row['total'];
			$totals[ $row['edition'] ]['missing']      += $row['missing'];
			$totals[ $row['edition'] ]['draft']        += $row['draft'];
			$totals[ $row['edition'] ]['left']         += $row['left_untranslated'];
			$totals[ $row['edition'] ]['market_pages'] += $row['market_pages'];

			// Pages and posts visitors can see, market pages included; a term alone shows them nothing.
			if ( ObjectRef::POST === $row['kind'] ) {
				$totals[ $row['edition'] ]['published'] += $row['total'] - $row['missing'] - $row['draft'] - $row['left_untranslated'];
			}

			// Term rows never hold Not checked yet, so this is the Overview's Coverage column.
			$totals[ $row['edition'] ]['not_checked']   += $row['unknown_baseline'];
			$totals[ $row['edition'] ]['outdated']      += $row['outdated'];
			$totals[ $row['edition'] ]['words']         += $row['words_to_translate'];
			$totals[ $row['edition'] ]['words_missing'] += $row['words_to_translate'] - $row['words_outdated'];
		}//end foreach

		return $totals;
	}

	/**
	 * Items of the main edition, when no other edition exists yet.
	 *
	 * @param Actor $actor Actor.
	 * @return int
	 */
	private function main_total( Actor $actor ): int {
		$counts = $this->coverage->originals( $actor )[ $this->editions->main()->id ] ?? array(
			'posts' => 0,
			'terms' => 0,
		);

		return $counts['posts'] + $counts['terms'];
	}

	/**
	 * Every edition except the main one, in display order.
	 *
	 * @return list<Edition>
	 */
	private function others(): array {
		$main = $this->editions->main()->id;

		return array_values( array_filter( $this->editions->all(), static fn ( Edition $edition ): bool => $edition->id !== $main ) );
	}

	/**
	 * The language the checklist is about: the newest hidden language (new
	 * languages go to the end of the order), else the newest language, else
	 * none.
	 *
	 * @param array $others Editions besides the main one.
	 * @phpstan-param list<Edition> $others
	 * @return Edition|null
	 */
	private function setup_language( array $others ): ?Edition {
		$hidden = array_values( array_filter( $others, static fn ( Edition $edition ): bool => ! $edition->is_live() ) );
		$pool   = array() === $hidden ? $others : $hidden;

		usort( $pool, static fn ( Edition $a, Edition $b ): int => $b->order <=> $a->order );

		return $pool[0] ?? null;
	}

	/**
	 * Translations with an open decision, one row each.
	 *
	 * @param Actor $actor Actor.
	 * @return list<Attention>
	 */
	private function decisions( Actor $actor ): array {
		$records = ( new RecordsTable() )->with_conflicts( self::ATTENTION_LIMIT );
		$rows    = array();

		// The originals for their titles and the translations for the edit check, in one query.
		_prime_post_caches( array_merge( array_map( static fn ( $record ): int => $record->source_id, $records ), array_map( static fn ( $record ): int => $record->target_id, $records ) ), false, false );

		foreach ( $records as $record ) {
			$source  = get_post( $record->source_id );
			$edition = $this->editions->find( $record->edition );

			if ( ! $source instanceof WP_Post || null === $edition || ! $actor->can( 'edit_post', $record->target_id ) ) {
				continue;
			}

			$title  = (string) Labels::plain_title( ObjectRef::post( $source->ID ) );
			$rows[] = array(
				'kind'     => 'decision',
				/* translators: 1: Title of the original, 2: Language name. */
				'sentence' => sprintf( __( '"%1$s" in %2$s needs a decision: you edited a part whose original changed.', 'sitechorus' ), $title, $edition->name ),
				'object'   => array(
					'kind' => ObjectRef::POST,
					'id'   => $record->source_id,
				),
				'edition'  => $edition->id,
				'action'   => self::action(
					__( 'Open side by side', 'sitechorus' ),
					Screens::url(
						Screens::COMPARE,
						array(
							'kind'    => ObjectRef::POST,
							'id'      => $record->source_id,
							'edition' => $edition->id,
						)
					),
					'GET /content/post/' . $record->source_id . '/sync?edition=' . $edition->id
				),
			);
		}//end foreach

		return $rows;
	}

	/**
	 * One row per edition with outdated translations.
	 *
	 * @param array<string,array{total:int,missing:int,draft:int,published:int,outdated:int,words:int,left:int,market_pages:int,not_checked:int,words_missing:int}> $totals Coverage per edition.
	 * @return list<Attention>
	 */
	private function outdated( array $totals ): array {
		$rows = array();

		foreach ( $this->others() as $edition ) {
			$count = $totals[ $edition->id ]['outdated'] ?? 0;

			if ( $count < 1 ) {
				continue;
			}

			$rows[] = array(
				'kind'     => 'outdated',
				/* translators: 1: Number of items, 2: Language name. */
				'sentence' => sprintf( _n( '%1$s %2$s page is outdated.', '%1$s %2$s pages are outdated.', $count, 'sitechorus' ), number_format_i18n( $count ), $edition->name ),
				'object'   => null,
				'edition'  => $edition->id,
				'action'   => self::action(
					__( 'See what changed', 'sitechorus' ),
					Screens::url(
						Screens::TRANSLATIONS,
						array(
							'edition' => $edition->id,
							'status'  => 'outdated',
						)
					),
					'GET /content?edition=' . $edition->id . '&status=outdated'
				),
			);
		}//end foreach

		return $rows;
	}

	/**
	 * One row per edition with page and post translations not checked yet
	 * (no baseline: linked by hand, or taken over by an import), with
	 * "Check them" and "Mark all as up to date". Only page and post
	 * translations can be Not checked yet: a term translation is up to date
	 * once it exists.
	 *
	 * @param array<string,array{total:int,missing:int,draft:int,published:int,outdated:int,words:int,left:int,market_pages:int,not_checked:int,words_missing:int}> $totals Coverage per edition.
	 * @return list<Attention>
	 */
	private function not_checked( array $totals ): array {
		$rows     = array();
		$imported = PolylangRecord::stored()->finished();

		foreach ( $this->others() as $edition ) {
			$count = $totals[ $edition->id ]['not_checked'] ?? 0;

			if ( $count < 1 ) {
				continue;
			}

			$filter = array(
				'edition' => $edition->id,
				'status'  => TranslationState::STATUS_UNKNOWN_BASELINE,
			);

			$rows[] = array(
				'kind'      => 'not_checked',
				'sentence'  => $imported
					/* translators: 1: Number of translations, 2: Language name. */
					? sprintf( _n( '%1$s %2$s translation came from Polylang and is not checked yet.', '%1$s %2$s translations came from Polylang and are not checked yet.', $count, 'sitechorus' ), number_format_i18n( $count ), $edition->name )
					/* translators: 1: Number of translations, 2: Language name. */
					: sprintf( _n( '%1$s %2$s translation is not checked yet.', '%1$s %2$s translations are not checked yet.', $count, 'sitechorus' ), number_format_i18n( $count ), $edition->name ),
				'object'    => null,
				'edition'   => $edition->id,
				'action'    => self::action( __( 'Check them', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, $filter ), 'GET /content?' . http_build_query( $filter ) ),
				'secondary' => self::action(
					__( 'Mark all as up to date', 'sitechorus' ),
					Screens::url(
						Screens::TRANSLATIONS,
						array(
							'view'    => 'mark',
							'all'     => 'not_checked',
							'edition' => $edition->id,
						)
					),
					'POST /content/{kind}/{id}/mark-up-to-date'
				),
			);
		}//end foreach

		return $rows;
	}

	/**
	 * One row when WordPress's scheduled tasks are off and background work
	 * is overdue (`Runtime\ScheduledTasks`), for people who manage
	 * SiteChorus, with a link to the page about adding a server cron job.
	 *
	 * @param Actor $actor Actor.
	 * @return list<Attention>
	 */
	private function scheduled_tasks_attention( Actor $actor ): array {
		if ( ! $actor->can( Capabilities::MANAGE ) || ! ( new ScheduledTasks() )->stalled() ) {
			return array();
		}

		return array(
			array(
				'kind'     => 'scheduled_tasks_off',
				'sentence' => ScheduledTasks::stalled_sentence(),
				'object'   => null,
				'edition'  => null,
				'action'   => self::action( __( 'How to add a server cron job', 'sitechorus' ), Ui::DOCS_URL . 'scheduled-tasks/', null ),
			),
		);
	}

	/**
	 * Runs of the last seven days that stopped, or finished with failed
	 * items that are not settled (`Jobs\RunProblems`): at most ten, newest
	 * first. A failed item is settled once a later run translated it or its
	 * page and language are in order now, such as marked as up to date
	 * (`Jobs\FailedItems`), so a run's row goes once its items are in order.
	 * Each row offers "Dismiss" (`POST /jobs/{id}/dismiss`), which removes
	 * it for everyone; the run and Retry stay.
	 *
	 * @param Actor $actor Actor.
	 * @return list<Attention>
	 */
	private function run_problems( Actor $actor ): array {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			return array();
		}

		$rows = array();

		foreach ( ( new RunProblems() )->open() as $problem ) {
			$job    = $problem['job'];
			$count  = $problem['failed'];
			$names  = implode( ', ', array_map( fn ( string $id ): string => $this->editions->find( $id )->name ?? $id, $job->editions ) );
			$rows[] = array(
				'kind'      => Job::FAILED === $job->status ? 'run_stopped' : 'run_failed_items',
				'sentence'  => Job::FAILED === $job->status
					/* translators: 1: Language names, 2: Number of items. */
					? sprintf( _n( 'A run into %1$s stopped. %2$s item was not translated.', 'A run into %1$s stopped. %2$s items were not translated.', max( 1, $count ), 'sitechorus' ), $names, number_format_i18n( max( 1, $count ) ) )
					/* translators: 1: Language names, 2: Number of items. */
					: sprintf( _n( 'A run into %1$s finished, but %2$s item failed.', 'A run into %1$s finished, but %2$s items failed.', $count, 'sitechorus' ), $names, number_format_i18n( $count ) ),
				'object'    => null,
				'edition'   => 1 === count( $job->editions ) ? $job->editions[0] : null,
				'action'    => self::action( __( 'Open the run', 'sitechorus' ), Screens::url( Screens::JOBS, array( 'job' => $job->id ) ), 'GET /jobs/' . $job->id ),
				'secondary' => self::action( __( 'Dismiss', 'sitechorus' ), Screens::url( Screens::OVERVIEW ), 'POST /jobs/' . $job->id . '/dismiss' ),
			);
		}//end foreach

		return $rows;
	}

	/**
	 * Running runs that are paused because their source is down: one row
	 * per source, the source with the newest paused run first. During an
	 * outage every run of the source pauses on its own, automatic ones too,
	 * and a row per run would push the rows after them out of the list.
	 * There is nothing to settle: the row goes once the runs go on, end or
	 * are stopped.
	 *
	 * @param Actor $actor Actor.
	 * @return list<Attention>
	 */
	private function paused_runs( Actor $actor ): array {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			return array();
		}

		$rows    = array();
		$sources = new Registry();

		foreach ( ( new JobsTable() )->paused_by_source() as $paused ) {
			$job   = $paused['newest'];
			$label = $sources->find( $paused['source'] )?->label() ?? $paused['source'];

			if ( 1 === $paused['runs'] ) {
				$rows[] = array(
					'kind'     => 'run_paused',
					'sentence' => sprintf(
						/* translators: 1: Language names, 2: Source name, such as "UnSpar". */
						__( 'A run into %1$s is paused: %2$s cannot translate right now. It goes on by itself when %2$s works again.', 'sitechorus' ),
						implode( ', ', array_map( fn ( string $id ): string => $this->editions->find( $id )->name ?? $id, $job->editions ) ),
						$label
					),
					'object'   => null,
					'edition'  => 1 === count( $job->editions ) ? $job->editions[0] : null,
					'action'   => self::action( __( 'Open the run', 'sitechorus' ), Screens::url( Screens::JOBS, array( 'job' => $job->id ) ), 'GET /jobs/' . $job->id ),
				);
				continue;
			}

			$rows[] = array(
				'kind'     => 'run_paused',
				'sentence' => sprintf(
					/* translators: 1: Number of runs, 2: Source name, such as "UnSpar". */
					_n( '%1$s run is paused: %2$s cannot translate right now. It goes on by itself when %2$s works again.', '%1$s runs are paused: %2$s cannot translate right now. They go on by themselves when %2$s works again.', $paused['runs'], 'sitechorus' ),
					number_format_i18n( $paused['runs'] ),
					$label
				),
				'object'   => null,
				'edition'  => $paused['edition'],
				'action'   => self::action( __( 'Open Jobs', 'sitechorus' ), Screens::url( Screens::JOBS, array( 'status' => Job::RUNNING ) ), 'GET /jobs?status=' . Job::RUNNING ),
			);
		}//end foreach

		return $rows;
	}

	/**
	 * Automatic updates that stopped, or could not run for a source and
	 * language, then automatic translations of new pages and posts that
	 * stopped or could not run for a language (`Jobs\AutoUpdates`, whose
	 * store holds both).
	 *
	 * @param Actor $actor Actor.
	 * @return list<Attention>
	 */
	private function auto_update_problems( Actor $actor ): array {
		return ( new AutoUpdates() )->attention( $actor );
	}

	/**
	 * Hidden languages with every item translated: published, no draft
	 * and nothing missing. Items left untranslated on purpose and market
	 * pages are settled.
	 *
	 * @param array<string,array{total:int,missing:int,draft:int,published:int,outdated:int,words:int,left:int,market_pages:int,not_checked:int,words_missing:int}> $totals Coverage per edition.
	 * @return list<Attention>
	 */
	private function ready_to_launch( array $totals ): array {
		$rows = array();

		foreach ( $this->others() as $edition ) {
			$market = $totals[ $edition->id ]['market_pages'] ?? 0;
			$total  = ( $totals[ $edition->id ]['total'] ?? 0 ) - ( $totals[ $edition->id ]['left'] ?? 0 ) - $market;

			if ( $edition->is_live() || $total + $market < 1 || 0 !== ( $totals[ $edition->id ]['missing'] ?? 1 ) || 0 !== ( $totals[ $edition->id ]['draft'] ?? 1 ) ) {
				continue;
			}

			/* translators: %s: Number of market pages. */
			$pages    = sprintf( _n( '%s market page', '%s market pages', $market, 'sitechorus' ), number_format_i18n( $market ) );
			$sentence = 0 === $market
				/* translators: 1: Language name, 2: Number of items. */
				? sprintf( _n( '%1$s is hidden with %2$s item translated.', '%1$s is hidden with %2$s items translated.', $total, 'sitechorus' ), $edition->name, number_format_i18n( $total ) )
				/* translators: 1: Language name, 2: Number of market pages, such as "76 market pages", 3: Number of translated items. */
				: sprintf( _n( '%1$s is hidden with %2$s and %3$s item translated.', '%1$s is hidden with %2$s and %3$s items translated.', $total, 'sitechorus' ), $edition->name, $pages, number_format_i18n( $total ) );

			$rows[] = array(
				'kind'     => 'ready_to_launch',
				'sentence' => $sentence,
				'object'   => null,
				'edition'  => $edition->id,
				'action'   => self::action(
					__( 'Go live', 'sitechorus' ),
					Screens::url(
						Screens::LANGUAGES,
						array(
							'view'    => 'launch',
							'edition' => $edition->id,
						)
					),
					'POST /editions/' . $edition->id . '/launch'
				),
			);
		}//end foreach

		return $rows;
	}

	/**
	 * At most one row for missing language files, for actors who may
	 * install them.
	 *
	 * @param Actor $actor Actor.
	 * @return list<Attention>
	 */
	private function missing_files_attention( Actor $actor ): array {
		$missing = self::missing_files( $this->editions );

		if ( array() === $missing || ! self::actor_can_install_languages( $actor ) ) {
			return array();
		}

		return array(
			array(
				'kind'     => 'language_files',
				'sentence' => self::missing_files_sentence( $missing, true ),
				'object'   => null,
				'edition'  => 1 === count( $missing ) ? $missing[0]->id : null,
				'action'   => self::install_action( $missing ),
			),
		);
	}

	/**
	 * The action that installs the missing language files on Languages.
	 *
	 * @param array $missing Languages whose files are missing.
	 * @phpstan-param list<Edition> $missing
	 * @return Action
	 */
	private static function install_action( array $missing ): array {
		return self::action( self::install_label( $missing ), Screens::url( Screens::LANGUAGES ), null );
	}

	/**
	 * Where a found switcher is: `header`, `menu` or `elsewhere`.
	 *
	 * @param list<array<string,mixed>> $found Placements found.
	 * @return string
	 */
	private static function found_place( array $found ): string {
		foreach ( $found as $place ) {
			if ( 'header' === ( $place['template_part'] ?? null ) ) {
				return 'header';
			}
		}

		foreach ( $found as $place ) {
			if ( 'menu_item' === ( $place['kind'] ?? null ) ) {
				return 'menu';
			}
		}

		return 'elsewhere';
	}

	/**
	 * An action: its label, the screen it lives on, and the API route
	 * that does the same.
	 *
	 * @param string      $label Label.
	 * @param string      $url   Screen address.
	 * @param string|null $api   Method and route, null when the action has none.
	 * @return Action
	 */
	private static function action( string $label, string $url, ?string $api ): array {
		return array(
			'label' => $label,
			'url'   => $url,
			'api'   => $api,
		);
	}
}
