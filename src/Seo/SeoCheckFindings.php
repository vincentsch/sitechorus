<?php
/**
 * The findings of an SEO check, in words.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SettingsAddresses;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\Ui;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketGaps;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestLocale;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Support\SuccessNextStep;
use WP_Post;
use WP_Term;

/**
 * Writes what the steps of an SEO check noted (`SeoCheckFacts`) as
 * findings, each with one next step, ordered by severity, then the whole
 * site before its languages in their order, then by code:
 *
 * - `severity`: `error` when search engines get something wrong now,
 *   `warning` when they likely do or a part of the site is left out,
 *   `notice` for what is worth knowing;
 * - `source`: where the fact comes from;
 * - `message`: stands on its own, because the `sitechorus` CLI prints the
 *   next step's command in place of its sentence;
 * - `next_step`: the fields of an error's next step. `cli` only where the
 *   `sitechorus` CLI has a command, `link` where a person fixes it.
 *
 * Codes and sources are open lists: readers must accept new ones. The
 * findings are stored as they are written here, in the site's language,
 * with each object as its kind and ID only (`StoredFinding`): its title
 * and address are built when the check is read (`current()`), so the
 * stored check keeps nothing of a page that was unpublished since.
 *
 * @phpstan-import-type Fact from SeoCheckFacts
 * @phpstan-import-type Counts from SeoCheckState
 * @phpstan-import-type Gap from MarketGaps
 * @phpstan-type StoredItem array{kind:string,id:int}
 * @phpstan-type Item array{kind:string,id:int,type:string,title:string,url:string|null}
 * @phpstan-type Step array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},docs:string,link?:array{label:string,url:string}}
 * @phpstan-type StoredFinding array{code:string,severity:string,edition:string|null,source:string,message:string,count:int,items:list<StoredItem>,next_step:Step}
 * @phpstan-type Finding array{code:string,severity:string,edition:string|null,source:string,message:string,count:int,items:list<Item>,next_step:Step}
 */
final class SeoCheckFindings {

	public const ERROR   = 'error';
	public const WARNING = 'warning';
	public const NOTICE  = 'notice';

	/**
	 * Severities, the most urgent first.
	 */
	public const SEVERITIES = array( self::ERROR, self::WARNING, self::NOTICE );

	public const ALTERNATE_REDIRECTS           = 'alternate_redirects';
	public const CANONICAL_CONFLICT            = 'canonical_conflict';
	public const VERSION_NOINDEX               = 'version_noindex';
	public const SITE_NOT_PUBLIC               = 'site_not_public';
	public const X_DEFAULT_MISSING             = 'x_default_missing';
	public const X_DEFAULT_HIDDEN              = 'x_default_hidden';
	public const EDITION_HIDDEN                = 'edition_hidden';
	public const SHARED_CONTENT                = IndexabilityVerdict::SHARED_CONTENT;
	public const HIDDEN_LANGUAGE_LINKED        = 'hidden_language_linked';
	public const SEO_TEXT_UNTRANSLATED         = 'seo_text_untranslated';
	public const ADAPTED_SEO_TEXT_UNTRANSLATED = 'adapted_seo_text_untranslated';
	public const LINKS_OTHER_LANGUAGE          = 'links_other_language';
	public const IMAGES_ALT_MISSING            = 'images_alt_missing';
	public const IMAGES_VERSION_MISSING        = 'images_version_missing';
	public const TITLES_SHARED                 = 'titles_shared';
	public const INDEX_BUILDING                = 'index_building';
	public const SCHEDULED_TASKS_OFF           = 'scheduled_tasks_off';

	/**
	 * The market gaps, by the kinds `GET /status` gives them.
	 */
	public const MARKET_CURRENCY_UNUSUAL = MarketGaps::CURRENCY_UNUSUAL;
	public const MARKET_PAGES_NO_KINDS   = MarketGaps::PAGES_NO_KINDS;
	public const MARKET_PAGES_NO_SOURCE  = MarketGaps::PAGES_NO_SOURCE;

	public const WORDPRESS       = 'wordpress';
	public const SETTINGS        = 'settings';
	public const LANGUAGES       = 'languages';
	public const SEO_PLUGIN      = 'seo_plugin';
	public const LINK_INDEX      = 'link_index';
	public const IMAGE_LISTS     = 'image_lists';
	public const PAGE_TITLES     = 'titles';
	public const SCHEDULED_TASKS = 'scheduled_tasks';

	/**
	 * Every code with its severity and source. `index_building` comes once
	 * per index, with that index as its source.
	 */
	public const CODES = array(
		self::ALTERNATE_REDIRECTS           => array( self::ERROR, self::SEO_PLUGIN ),
		self::CANONICAL_CONFLICT            => array( self::ERROR, self::SEO_PLUGIN ),
		self::VERSION_NOINDEX               => array( self::NOTICE, self::SEO_PLUGIN ),
		self::SITE_NOT_PUBLIC               => array( self::ERROR, self::WORDPRESS ),
		self::X_DEFAULT_MISSING             => array( self::NOTICE, self::SETTINGS ),
		self::X_DEFAULT_HIDDEN              => array( self::WARNING, self::SETTINGS ),
		self::EDITION_HIDDEN                => array( self::NOTICE, self::LANGUAGES ),
		self::SHARED_CONTENT                => array( self::NOTICE, self::SETTINGS ),
		self::HIDDEN_LANGUAGE_LINKED        => array( self::WARNING, self::LINK_INDEX ),
		self::SEO_TEXT_UNTRANSLATED         => array( self::WARNING, self::SEO_PLUGIN ),
		self::ADAPTED_SEO_TEXT_UNTRANSLATED => array( self::WARNING, self::SEO_PLUGIN ),
		self::LINKS_OTHER_LANGUAGE          => array( self::WARNING, self::LINK_INDEX ),
		self::IMAGES_ALT_MISSING            => array( self::NOTICE, self::IMAGE_LISTS ),
		self::IMAGES_VERSION_MISSING        => array( self::NOTICE, self::IMAGE_LISTS ),
		self::TITLES_SHARED                 => array( self::WARNING, self::PAGE_TITLES ),
		self::INDEX_BUILDING                => array( self::NOTICE, self::LINK_INDEX ),
		self::SCHEDULED_TASKS_OFF           => array( self::WARNING, self::SCHEDULED_TASKS ),
		self::MARKET_CURRENCY_UNUSUAL       => array( self::WARNING, self::LANGUAGES ),
		self::MARKET_PAGES_NO_KINDS         => array( self::WARNING, self::SETTINGS ),
		self::MARKET_PAGES_NO_SOURCE        => array( self::WARNING, self::LANGUAGES ),
	);

	/**
	 * Findings whose next step opens their first page or image, or, for
	 * SEO texts, also reads its original's parts.
	 */
	public const OPENS_FIRST = array(
		self::ALTERNATE_REDIRECTS,
		self::CANONICAL_CONFLICT,
		self::VERSION_NOINDEX,
		self::SEO_TEXT_UNTRANSLATED,
		self::ADAPTED_SEO_TEXT_UNTRANSLATED,
		self::IMAGES_VERSION_MISSING,
	);

	/**
	 * Kind of an item that is an image of the media library.
	 */
	public const MEDIA = 'media';

	/**
	 * Where each finding is explained.
	 */
	public const DOCS = 'https://www.sitechorus.com/docs/seo-check/#';

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Whether scheduled tasks run.
	 *
	 * @var ScheduledTasks
	 */
	private ScheduledTasks $tasks;

	/**
	 * Create the writer.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param ScheduledTasks|null  $tasks    Whether scheduled tasks run.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?ScheduledTasks $tasks = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->tasks    = $tasks ?? new ScheduledTasks();
	}

	/**
	 * The findings, in order, as they are stored: each object as its kind
	 * and ID, without the pages that are no longer published.
	 *
	 * @param SeoCheckFacts $facts What the steps noted.
	 * @return list<StoredFinding>
	 */
	public function of( SeoCheckFacts $facts ): array {
		$plugin   = SeoPlugins::active()?->name() ?? '';
		$stored   = $facts->to_array();
		$findings = array();
		$gaps     = null;

		$this->load( $stored );

		foreach ( $stored as $fact ) {
			$rule = self::CODES[ $fact['code'] ] ?? null;
			$gap  = null;

			// Nothing to say about an SEO plugin that was turned off since the check started.
			if ( null === $rule || ( self::SEO_PLUGIN === $rule[1] && '' === $plugin ) ) {
				continue;
			}

			// A market gap in the words and with the action `GET /status` gives it; one settled while the check ran is not named.
			if ( in_array( $fact['code'], MarketGaps::KINDS, true ) ) {
				$gaps ??= $this->market_gaps();
				$gap    = $gaps[ $fact['code'] . '|' . $fact['about'] ] ?? null;

				if ( null === $gap ) {
					continue;
				}
			}

			// The links of a language were counted, and none leads to another one.
			if ( self::LINKS_OTHER_LANGUAGE === $fact['code'] && 0 === $fact['count'] ) {
				continue;
			}

			$is_index   = self::INDEX_BUILDING === $fact['code'];
			$items      = self::answered( self::parsed( $fact['items'] ) );
			$findings[] = array(
				'code'      => $fact['code'],
				'severity'  => $rule[0],
				'edition'   => '' === $fact['about'] || $is_index ? null : $fact['about'],
				'source'    => $is_index ? $fact['about'] : $rule[1],
				'message'   => null === $gap ? $this->message( $fact, $plugin ) : $gap['sentence'],
				'count'     => $fact['count'],
				'items'     => self::bare( $items ),
				'next_step' => ( null === $gap ? $this->next_step( $fact, $items[0] ?? null, $plugin ) : self::market_step( $gap ) ) + array( 'docs' => self::DOCS . $fact['code'] ),
			);
		}//end foreach

		$languages = array_flip( $this->registry->document()->ids() );
		$place     = static fn ( array $finding ): array => array(
			(int) array_search( $finding['severity'], self::SEVERITIES, true ),
			null === $finding['edition'] ? -1 : ( $languages[ $finding['edition'] ] ?? count( $languages ) ),
			$finding['code'],
			$finding['source'],
		);

		usort( $findings, static fn ( array $a, array $b ): int => $place( $a ) <=> $place( $b ) );

		return $findings;
	}

	/**
	 * How many findings there are of each severity.
	 *
	 * @param array $findings Findings.
	 * @phpstan-param list<Finding>|list<StoredFinding> $findings
	 * @return Counts
	 */
	public static function counts( array $findings ): array {
		$of = static fn ( string $severity ): int => count( array_filter( $findings, static fn ( array $finding ): bool => $severity === $finding['severity'] ) );

		return array(
			'error'   => $of( self::ERROR ),
			'warning' => $of( self::WARNING ),
			'notice'  => $of( self::NOTICE ),
		);
	}

	/**
	 * Stored findings as they are answered: their `items` with their titles
	 * and addresses as they are now, without the pages that are no longer
	 * published, and without the terms and images that no longer exist,
	 * since the check. Each address is the object's own, in its own
	 * language, also when the check is read on a market language's page.
	 * `count`, `message` and the counts stay as counted; they name no page.
	 * When the first object of a finding whose next step opens it is left
	 * out, the step opens the next one that is left, or none. The objects
	 * load together, with their languages.
	 *
	 * @param array $findings Stored findings.
	 * @phpstan-param list<StoredFinding> $findings
	 * @return list<Finding>
	 */
	public static function current( array $findings ): array {
		$ids    = array(
			ObjectRef::POST => array(),
			ObjectRef::TERM => array(),
		);
		$images = array();

		foreach ( $findings as $finding ) {
			foreach ( $finding['items'] as $item ) {
				$ids[ ObjectRef::TERM === $item['kind'] ? ObjectRef::TERM : ObjectRef::POST ][ $item['id'] ] = $item['id'];

				if ( self::MEDIA === $item['kind'] ) {
					$images[ $item['id'] ] = $item['id'];
				}
			}
		}

		if ( array() !== $ids[ ObjectRef::POST ] ) {
			_prime_post_caches( array_values( $ids[ ObjectRef::POST ] ), false, false );
			( new EditionTerms() )->defer_relationships( EditionTerms::POST_TAXONOMY, array_values( $ids[ ObjectRef::POST ] ) );
		}

		// An image's address comes from its meta, so the meta of all of them loads at once.
		if ( array() !== $images ) {
			update_postmeta_cache( array_values( $images ) );
		}

		if ( array() !== $ids[ ObjectRef::TERM ] ) {
			_prime_term_caches( array_values( $ids[ ObjectRef::TERM ] ), false );
			( new ObjectEditions() )->prime_terms( array_values( array_filter( array_map( 'get_term', array_values( $ids[ ObjectRef::TERM ] ) ), static fn ( mixed $term ): bool => $term instanceof WP_Term ) ) );
		}

		$answered = array();

		foreach ( $findings as $finding ) {
			$items  = self::answered( $finding['items'] );
			$stored = $finding['items'][0] ?? null;
			$first  = $items[0] ?? null;
			$step   = $finding['next_step'];

			if ( null !== $stored && in_array( $finding['code'], self::OPENS_FIRST, true ) && ( null === $first || $first['kind'] !== $stored['kind'] || $first['id'] !== $stored['id'] ) ) {
				$step = self::opening( $finding, $first );
			}

			$answered[] = array(
				'code'      => $finding['code'],
				'severity'  => $finding['severity'],
				'edition'   => $finding['edition'],
				'source'    => $finding['source'],
				'message'   => $finding['message'],
				'count'     => $finding['count'],
				'items'     => $items,
				'next_step' => $step,
			);
		}//end foreach

		return $answered;
	}

	/**
	 * Whether a post of a finding may be named: a page or post while it is
	 * published, an image while it is not in the trash.
	 *
	 * @param WP_Post|null $post Post.
	 * @param string       $kind `post` or `media`.
	 * @return bool
	 */
	private static function is_named( ?WP_Post $post, string $kind ): bool {
		return null !== $post && ( self::MEDIA === $kind ? 'trash' !== $post->post_status : 'publish' === $post->post_status );
	}

	/**
	 * A finding's next step for its new first object, whose edit screen or
	 * side by side it opens; without one, a step that opens nothing. The
	 * sentences stay as stored, in the site's language.
	 *
	 * @param array      $finding Finding as stored.
	 * @phpstan-param StoredFinding $finding
	 * @param array|null $first   Its first object that is left.
	 * @phpstan-param Item|null $first
	 * @return Step
	 */
	private static function opening( array $finding, ?array $first ): array {
		$stored = $finding['next_step'];
		$fresh  = array();

		if ( null !== $first ) {
			// The labels of the new link in the language of the stored ones.
			$switched = switch_to_locale( RequestLocale::site_locale() );

			try {
				$fresh = match ( $finding['code'] ) {
					self::SEO_TEXT_UNTRANSLATED  => null === $finding['edition'] ? array() : self::translate_step( $first, $finding['edition'], $finding['count'] ),
					self::IMAGES_VERSION_MISSING => array( 'link' => self::link( 1 === $finding['count'] ? __( 'Open the image', 'sitechorus' ) : __( 'Open the first image', 'sitechorus' ), self::edit_url( $first ) ) ),
					default                      => array( 'link' => self::edit_link( $first, $finding['count'] ) ),
				};
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
		}

		$step = array( 'text' => $stored['text'] );

		// The commands of SEO texts read the first page's original; the others name no page.
		foreach ( array( 'cli', 'wp_cli', 'api' ) as $field ) {
			$value = self::SEO_TEXT_UNTRANSLATED === $finding['code'] ? $fresh[ $field ] ?? null : $stored[ $field ] ?? null;

			if ( null !== $value ) {
				$step[ $field ] = $value;
			}
		}

		$step['docs'] = $stored['docs'];

		if ( isset( $fresh['link'] ) ) {
			$step['link'] = $fresh['link'];
		}

		return $step;
	}

	/**
	 * A finding as it was stored, or null when it cannot be read. Its
	 * objects are their kinds and IDs; a title, type or address a check
	 * stored before is not read.
	 *
	 * @param array<mixed> $value Stored finding.
	 * @return StoredFinding|null
	 */
	public static function stored( array $value ): ?array {
		$step  = $value['next_step'] ?? null;
		$items = array();

		if ( ! is_string( $value['code'] ?? null ) || ! in_array( $value['severity'] ?? null, self::SEVERITIES, true ) || ! is_string( $value['message'] ?? null ) || ! is_array( $step ) || ! is_string( $step['text'] ?? null ) ) {
			return null;
		}

		foreach ( is_array( $value['items'] ?? null ) ? $value['items'] : array() as $item ) {
			if ( is_array( $item ) && is_string( $item['kind'] ?? null ) && is_int( $item['id'] ?? null ) ) {
				$items[] = array(
					'kind' => $item['kind'],
					'id'   => $item['id'],
				);
			}
		}

		$next = array( 'text' => $step['text'] );

		foreach ( array( 'cli', 'wp_cli' ) as $command ) {
			if ( is_string( $step[ $command ] ?? null ) ) {
				$next[ $command ] = $step[ $command ];
			}
		}

		if ( is_array( $step['api'] ?? null ) && is_string( $step['api']['method'] ?? null ) && is_string( $step['api']['path'] ?? null ) ) {
			$next['api'] = array(
				'method' => $step['api']['method'],
				'path'   => $step['api']['path'],
			);
		}

		$next['docs'] = is_string( $step['docs'] ?? null ) ? $step['docs'] : self::DOCS . $value['code'];

		if ( is_array( $step['link'] ?? null ) && is_string( $step['link']['label'] ?? null ) && is_string( $step['link']['url'] ?? null ) ) {
			$next['link'] = array(
				'label' => $step['link']['label'],
				'url'   => $step['link']['url'],
			);
		}

		return array(
			'code'      => $value['code'],
			'severity'  => (string) $value['severity'],
			'edition'   => is_string( $value['edition'] ?? null ) ? $value['edition'] : null,
			'source'    => is_string( $value['source'] ?? null ) ? $value['source'] : '',
			'message'   => $value['message'],
			'count'     => (int) ( $value['count'] ?? 0 ),
			'items'     => $items,
			'next_step' => $next,
		);
	}

	/**
	 * What a finding says.
	 *
	 * @param array  $fact   Fact.
	 * @phpstan-param Fact $fact
	 * @param string $plugin Name of the SEO plugin.
	 * @return string
	 */
	private function message( array $fact, string $plugin ): string {
		$count    = $fact['count'];
		$number   = number_format_i18n( $count );
		$language = Labels::language( $fact['about'] );
		// The one other language the fact names, or null when there are several, or none.
		$other = 1 === count( $fact['languages'] ) ? Labels::language( $fact['languages'][0] ) : null;

		switch ( $fact['code'] ) {
			case self::ALTERNATE_REDIRECTS:
				return null === $other
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name. */
					? sprintf( _n( '%1$s %2$s page redirects elsewhere in %3$s, but its versions in other languages list it as their %2$s version, so search engines miss the links back.', '%1$s %2$s pages redirect elsewhere in %3$s, but their versions in other languages list them as their %2$s versions, so search engines miss the links back.', $count, 'sitechorus' ), $number, $language, $plugin )
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name, 4: Language name of the other version, such as "German". */
					: sprintf( _n( '%1$s %2$s page redirects elsewhere in %3$s, but its %4$s page lists it as its %2$s version, so search engines miss the link back.', '%1$s %2$s pages redirect elsewhere in %3$s, but their %4$s pages list them as their %2$s versions, so search engines miss the links back.', $count, 'sitechorus' ), $number, $language, $plugin, $other );

			case self::CANONICAL_CONFLICT:
				// "Often" holds when at least half of them name their original.
				return null === $other || 2 * ( $fact['numbers']['original'] ?? 0 ) < $count
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name. */
					? sprintf( _n( '%1$s %2$s page names another address as its canonical address in %3$s, so search engines treat it as a copy and ignore its language links.', '%1$s %2$s pages name another address as their canonical address in %3$s, so search engines treat them as copies and ignore their language links.', $count, 'sitechorus' ), $number, $language, $plugin )
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name, 4: Language name of the originals, such as "German". */
					: sprintf( _n( '%1$s %2$s page names another address as its canonical address in %3$s, its %4$s original, so search engines treat it as a copy and ignore its language links.', '%1$s %2$s pages name another address as their canonical address in %3$s, often their %4$s original, so search engines treat them as copies and ignore their language links.', $count, 'sitechorus' ), $number, $language, $plugin, $other );

			case self::VERSION_NOINDEX:
				return null === $other
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name. */
					? sprintf( _n( '%3$s keeps %1$s %2$s page out of search engines, while its original is in them, so the original lists no %2$s version.', '%3$s keeps %1$s %2$s pages out of search engines, while their originals are in them, so the originals list no %2$s version.', $count, 'sitechorus' ), $number, $language, $plugin )
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name, 4: Language name of the originals, such as "German". */
					: sprintf( _n( '%3$s keeps %1$s %2$s page out of search engines, while its %4$s original is in them, so the %4$s page lists no %2$s version.', '%3$s keeps %1$s %2$s pages out of search engines, while their %4$s originals are in them, so the %4$s pages list no %2$s version.', $count, 'sitechorus' ), $number, $language, $plugin, $other );

			case self::SEO_TEXT_UNTRANSLATED:
				return null === $other
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name. */
					? sprintf( _n( '%1$s %2$s page still has the SEO title or description of its original in %3$s.', '%1$s %2$s pages still have the SEO title or description of their originals in %3$s.', $count, 'sitechorus' ), $number, $language, $plugin )
					/* translators: 1: Number of pages, 2: Language name, such as "English", 3: SEO plugin name, 4: Language name of the originals, such as "German". */
					: sprintf( _n( '%1$s %2$s page has the %4$s SEO title or description in %3$s.', '%1$s %2$s pages have the %4$s SEO title or description in %3$s.', $count, 'sitechorus' ), $number, $language, $plugin, $other );

			case self::ADAPTED_SEO_TEXT_UNTRANSLATED:
				return null === $other
					/* translators: 1: Number of adapted versions, 2: Language name, such as "German (Austria)", 3: SEO plugin name. */
					? sprintf( _n( '%1$s %2$s adapted version still has the SEO title or description of the page it was adapted from in %3$s, in another language.', '%1$s %2$s adapted versions still have the SEO title or description of the pages they were adapted from in %3$s, in other languages.', $count, 'sitechorus' ), $number, $language, $plugin )
					/* translators: 1: Number of adapted versions, 2: Language name, such as "German (Austria)", 3: SEO plugin name, 4: Language name of the pages they were adapted from, such as "English". */
					: sprintf( _n( '%1$s %2$s adapted version has the %4$s SEO title or description in %3$s.', '%1$s %2$s adapted versions have the %4$s SEO title or description in %3$s.', $count, 'sitechorus' ), $number, $language, $plugin, $other );

			case self::SITE_NOT_PUBLIC:
				return __( 'Search engines are asked not to index this site, so language links are off.', 'sitechorus' );

			case self::X_DEFAULT_MISSING:
				return __( 'No language is set as the default for search engines (x-default).', 'sitechorus' );

			case self::X_DEFAULT_HIDDEN:
				/* translators: %s: Language name, such as "English". */
				return sprintf( __( '%1$s is hidden. Pages get no x-default link until %1$s goes live.', 'sitechorus' ), $language );

			case self::SHARED_CONTENT:
				$kinds = array_map( static fn ( string $type ): string => Labels::content_type( ObjectRef::POST, $type ), explode( ',', $fact['text'] ) );

				/* translators: 1: Kinds of content in plural, such as "Products" or "Products and Events", 2: Name of the main language, such as "English". */
				return sprintf( __( '%1$s are not translated, so every language shows the same pages. Search engines list them once, at their %2$s addresses.', 'sitechorus' ), wp_sprintf_l( '%l', $kinds ), $this->registry->document()->main()->name );

			case self::EDITION_HIDDEN:
				/* translators: %s: Language name, such as "French". */
				return sprintf( __( '%s is hidden, so search engines see none of its pages yet.', 'sitechorus' ), $language );

			case self::HIDDEN_LANGUAGE_LINKED:
				/* translators: 1: Number of pages, 2: Language name, such as "French". */
				return sprintf( _n( '%1$s published page links to %2$s pages, but %2$s is hidden, so visitors and search engines get an error there.', '%1$s published pages link to %2$s pages, but %2$s is hidden, so visitors and search engines get an error there.', $count, 'sitechorus' ), $number, $language );

			case self::LINKS_OTHER_LANGUAGE:
				$links = $fact['numbers']['other_language'] ?? 0;
				$all   = number_format_i18n( $fact['numbers']['links'] ?? $links );

				return $this->shows_market_pages( $fact['about'] )
					/* translators: 1: Number of links that lead there, 2: Number of all links, 3: Language name, such as "German (Austria)". */
					? sprintf( _n( '%1$s of %2$s links on %3$s\'s own pages leads to a page without a version in %3$s.', '%1$s of %2$s links on %3$s\'s own pages lead to pages without a version in %3$s.', $links, 'sitechorus' ), number_format_i18n( $links ), $all, $language )
					/* translators: 1: Number of links that lead there, 2: Number of all links, 3: Language name, such as "English". */
					: sprintf( _n( '%1$s of %2$s links on %3$s pages leads to a page without a version in %3$s.', '%1$s of %2$s links on %3$s pages lead to pages without a version in %3$s.', $links, 'sitechorus' ), number_format_i18n( $links ), $all, $language );

			case self::IMAGES_ALT_MISSING:
				return $this->shows_market_pages( $fact['about'] )
					/* translators: 1: Number of images, 2: Language name, such as "German (Austria)". */
					? sprintf( _n( '%1$s image on %2$s\'s own pages has no %2$s alt text.', '%1$s images on %2$s\'s own pages have no %2$s alt text.', $count, 'sitechorus' ), $number, $language )
					/* translators: 1: Number of images, 2: Language name, such as "English". */
					: sprintf( _n( '%1$s image on %2$s pages has no %2$s alt text.', '%1$s images on %2$s pages have no %2$s alt text.', $count, 'sitechorus' ), $number, $language );

			case self::IMAGES_VERSION_MISSING:
				if ( $this->shows_market_pages( $fact['about'] ) ) {
					return null === $other
						/* translators: 1: Number of images, 2: Language name of the pages, such as "German (Austria)". */
						? sprintf( _n( '%1$s image on %2$s\'s own pages has a version in another language, but not in %2$s.', '%1$s images on %2$s\'s own pages have a version in another language, but not in %2$s.', $count, 'sitechorus' ), $number, $language )
						/* translators: 1: Number of images, 2: Language name of the pages, such as "German (Austria)", 3: Language name of the version, such as "German". */
						: sprintf( _n( '%1$s image on %2$s\'s own pages has a version in %3$s, but not in %2$s.', '%1$s images on %2$s\'s own pages have a version in %3$s, but not in %2$s.', $count, 'sitechorus' ), $number, $language, $other );
				}

				return null === $other
					/* translators: 1: Number of images, 2: Language name of the pages, such as "English". */
					? sprintf( _n( '%1$s image on %2$s pages has a version in another language, but not in %2$s.', '%1$s images on %2$s pages have a version in another language, but not in %2$s.', $count, 'sitechorus' ), $number, $language )
					/* translators: 1: Number of images, 2: Language name of the pages, such as "English", 3: Language name of the version, such as "German". */
					: sprintf( _n( '%1$s image on %2$s pages has a version in %3$s, but not in %2$s.', '%1$s images on %2$s pages have a version in %3$s, but not in %2$s.', $count, 'sitechorus' ), $number, $language, $other );

			case self::INDEX_BUILDING:
				return self::building( $fact );

			case self::SCHEDULED_TASKS_OFF:
				return ScheduledTasks::stalled_sentence();

			default:
				return $fact['text'];
		}//end switch
	}

	/**
	 * What the check says while an index it reads is still being built.
	 *
	 * @param array $fact Fact.
	 * @phpstan-param Fact $fact
	 * @return string
	 */
	private static function building( array $fact ): string {
		$left = $fact['numbers']['left'] ?? null;

		if ( null === $left ) {
			return __( 'SiteChorus has not read the links of your pages yet, so the link findings are not complete.', 'sitechorus' );
		}

		return self::IMAGE_LISTS === $fact['about']
			/* translators: %s: Number of pages and posts. */
			? sprintf( _n( 'SiteChorus is still reading the images of %s page, so the image findings are not complete yet.', 'SiteChorus is still reading the images of %s pages, so the image findings are not complete yet.', $left, 'sitechorus' ), number_format_i18n( $left ) )
			/* translators: %s: Number of pages and posts. */
			: sprintf( _n( 'SiteChorus is still reading the links of %s page, so the link findings are not complete yet.', 'SiteChorus is still reading the links of %s pages, so the link findings are not complete yet.', $left, 'sitechorus' ), number_format_i18n( $left ) );
	}

	/**
	 * What to do about a finding, without the address of its explanation.
	 *
	 * @param array      $fact   Fact.
	 * @phpstan-param Fact $fact
	 * @param array|null $first  Its first object that is left.
	 * @phpstan-param Item|null $first
	 * @param string     $plugin Name of the SEO plugin.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},link?:array{label:string,url:string}}
	 */
	private function next_step( array $fact, ?array $first, string $plugin ): array {
		$edition = $fact['about'];

		switch ( $fact['code'] ) {
			case self::ALTERNATE_REDIRECTS:
				return self::with_link( SuccessNextStep::of( __( 'Remove the redirect, or unlink the page from its translations.', 'sitechorus' ) ), self::edit_link( $first, $fact['count'] ) );

			case self::CANONICAL_CONFLICT:
				/* translators: %s: SEO plugin name. */
				return self::with_link( SuccessNextStep::of( sprintf( __( 'Remove the canonical address in each page\'s %s settings.', 'sitechorus' ), $plugin ) ), self::edit_link( $first, $fact['count'] ) );

			case self::VERSION_NOINDEX:
				/* translators: %s: SEO plugin name. */
				return self::with_link( SuccessNextStep::of( sprintf( __( 'If the page is ready, let search engines index it in %s.', 'sitechorus' ), $plugin ) ), self::edit_link( $first, $fact['count'] ) );

			case self::SEO_TEXT_UNTRANSLATED:
				return self::translate_step( $first, $edition, $fact['count'] );

			case self::ADAPTED_SEO_TEXT_UNTRANSLATED:
				/* translators: %s: SEO plugin name. */
				return self::with_link( SuccessNextStep::of( sprintf( _n( 'Write the adapted version\'s own SEO title and description in %s.', 'Write each adapted version\'s own SEO title and description in %s.', $fact['count'], 'sitechorus' ), $plugin ) ), self::edit_link( $first, $fact['count'] ) );

			case self::SITE_NOT_PUBLIC:
				return self::with_link( SuccessNextStep::of( __( 'Turn off "Discourage search engines from indexing this site" when the site is ready.', 'sitechorus' ) ), self::link( __( 'Open the reading settings', 'sitechorus' ), admin_url( 'options-reading.php' ) ) );

			case self::X_DEFAULT_MISSING:
				return self::with_link( SuccessNextStep::of( __( 'Choose a language under Settings → Addresses, "Default version for search engines".', 'sitechorus' ), null, null, 'PATCH', '/settings' ), self::x_default_link() );

			case self::X_DEFAULT_HIDDEN:
				/* translators: %s: Language name, such as "English". */
				return self::with_link( SuccessNextStep::of( sprintf( __( 'Make %s live, or choose another language under Settings → Addresses.', 'sitechorus' ), Labels::language( $edition ) ), null, null, 'PATCH', '/settings' ), self::x_default_link() );

			case self::SHARED_CONTENT:
				return self::with_link( SuccessNextStep::of( __( 'If that is intended, there is nothing to do. What is translated is chosen under Settings → Content.', 'sitechorus' ), null, null, 'PATCH', '/settings' ), self::link( __( 'Choose what is translated', 'sitechorus' ), SettingsScreen::url( array( 'tab' => 'content' ) ) ) );

			case self::EDITION_HIDDEN:
				/* translators: %s: Language name, such as "French". */
				return self::launch_step( sprintf( __( 'Go live when %s is ready.', 'sitechorus' ), Labels::language( $edition ) ), $edition );

			case self::HIDDEN_LANGUAGE_LINKED:
				/* translators: %s: Language name, such as "French". */
				return self::launch_step( sprintf( __( 'Make %s live, or change the links.', 'sitechorus' ), Labels::language( $edition ) ), $edition );

			case self::LINKS_OTHER_LANGUAGE:
				return self::report_step( __( 'Translate the pages they lead to, or change the links.', 'sitechorus' ), 'links', $edition );

			case self::IMAGES_ALT_MISSING:
				return self::with_link( self::report_step( __( 'Translate the image texts.', 'sitechorus' ), 'images', $edition ), self::link( __( 'Translate the image texts', 'sitechorus' ), TranslateRequest::missing_media( array( $edition ) )->url() ) );

			case self::IMAGES_VERSION_MISSING:
				return self::with_link(
					/* translators: %s: Language name, such as "English". */
					self::report_step( sprintf( __( 'If the image shows text, add a version in %s in its Languages box.', 'sitechorus' ), Labels::language( $edition ) ), 'images', $edition ),
					null === $first ? null : self::link( 1 === $fact['count'] ? __( 'Open the image', 'sitechorus' ) : __( 'Open the first image', 'sitechorus' ), self::edit_url( $first ) )
				);

			case self::TITLES_SHARED:
				return self::report_step( __( 'Give each page its own title.', 'sitechorus' ), 'titles', $edition );

			case self::INDEX_BUILDING:
				// Without scheduled tasks nothing finishes the index, so that comes first.
				return $this->tasks->stalled() ? self::scheduled_tasks_step() : SuccessNextStep::of( __( 'Check again when it is done.', 'sitechorus' ), null, 'wp sitechorus seo check --again', 'POST', '/seo/check' );

			default:
				return self::scheduled_tasks_step();
		}//end switch
	}

	/**
	 * Whether a language shows market pages. Its reports read its own
	 * pages only, because a market page is checked as the post it is, under
	 * that post's language, so its findings say "own pages".
	 *
	 * @param string $edition Language ID.
	 * @return bool
	 */
	private function shows_market_pages( string $edition ): bool {
		$found = $this->registry->find( $edition );

		return null !== $found && MarketPages::uses_market_pages( $found, $this->registry->document() );
	}

	/**
	 * The market gaps as they are now, by kind and the language they are
	 * about ('' when several share one). Finding them makes no query.
	 *
	 * @return array<string,Gap>
	 */
	private function market_gaps(): array {
		$found = array();

		foreach ( ( new MarketGaps( $this->registry->document(), ( new SettingsStore() )->get() ) )->find( true ) as $gap ) {
			$found[ $gap['kind'] . '|' . ( $gap['edition'] ?? '' ) ] = $gap;
		}

		return $found;
	}

	/**
	 * What to do about a market gap: its action, as `GET /status` gives it,
	 * with the route that does the same.
	 *
	 * @param array $gap The gap.
	 * @phpstan-param Gap $gap
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},link?:array{label:string,url:string}}
	 */
	private static function market_step( array $gap ): array {
		$language = null === $gap['edition'] ? '' : Labels::language( $gap['edition'] );
		$api      = explode( ' ', (string) $gap['action']['api'], 2 );

		$text = match ( $gap['kind'] ) {
			/* translators: %s: Language name, such as "German (Switzerland)". */
			self::MARKET_CURRENCY_UNUSUAL => sprintf( __( 'Choose the currency of %s in the Market group of its page.', 'sitechorus' ), $language ),
			/* translators: %s: Language name, such as "German (Austria)". */
			self::MARKET_PAGES_NO_SOURCE  => sprintf( __( 'Choose a language under "Falls back to" on the page of %s.', 'sitechorus' ), $language ),
			default                       => __( 'Choose kinds of pages under Settings → Content, "Market pages".', 'sitechorus' ),
		};

		return self::with_link( SuccessNextStep::of( $text, null, null, $api[0], $api[1] ?? null ), self::link( $gap['action']['label'], $gap['action']['url'] ) );
	}

	/**
	 * A step with a link, when there is one.
	 *
	 * @param array      $step Step.
	 * @phpstan-param array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}} $step
	 * @param array|null $link Link.
	 * @phpstan-param array{label:string,url:string}|null $link
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},link?:array{label:string,url:string}}
	 */
	private static function with_link( array $step, ?array $link ): array {
		return null === $link ? $step : $step + array( 'link' => $link );
	}

	/**
	 * A link.
	 *
	 * @param string $label Label.
	 * @param string $url   Address.
	 * @return array{label:string,url:string}
	 */
	private static function link( string $label, string $url ): array {
		return array(
			'label' => $label,
			'url'   => $url,
		);
	}

	/**
	 * The edit screen of the first page of a finding.
	 *
	 * @param array|null $first Its first object.
	 * @phpstan-param Item|null $first
	 * @param int        $count How many it is about.
	 * @return array{label:string,url:string}|null
	 */
	private static function edit_link( ?array $first, int $count ): ?array {
		return null === $first ? null : self::link( 1 === $count ? __( 'Edit the page', 'sitechorus' ) : __( 'Edit the first page', 'sitechorus' ), self::edit_url( $first ) );
	}

	/**
	 * The settings field "Default version for search engines".
	 *
	 * @return array{label:string,url:string}
	 */
	private static function x_default_link(): array {
		return self::link( __( 'Choose a language', 'sitechorus' ), SettingsScreen::url( array( 'tab' => SettingsAddresses::TAB ) ) );
	}

	/**
	 * The step that makes a hidden language live.
	 *
	 * @param string $text    What to do.
	 * @param string $edition Hidden language.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},link?:array{label:string,url:string}}
	 */
	private static function launch_step( string $text, string $edition ): array {
		return self::with_link(
			SuccessNextStep::of( $text, 'sitechorus editions launch ' . $edition, 'wp sitechorus editions launch ' . $edition, 'POST', '/editions/' . rawurlencode( $edition ) . '/launch' ),
			self::link(
				__( 'Go live', 'sitechorus' ),
				Screens::url(
					Screens::LANGUAGES,
					array(
						'view'    => 'launch',
						'edition' => $edition,
					)
				)
			)
		);
	}

	/**
	 * The step of a finding a report lists in full.
	 *
	 * @param string $text    What to do.
	 * @param string $report  `links`, `images` or `titles`.
	 * @param string $edition Language.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}
	 */
	private static function report_step( string $text, string $report, string $edition ): array {
		return SuccessNextStep::of( $text, 'sitechorus seo ' . $report . ' --edition ' . $edition, 'wp sitechorus seo ' . $report . ' --edition=' . $edition, 'GET', '/seo/' . $report . '?edition=' . rawurlencode( $edition ) );
	}

	/**
	 * What to do about scheduled tasks that do not run.
	 *
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},link?:array{label:string,url:string}}
	 */
	private static function scheduled_tasks_step(): array {
		return self::with_link( SuccessNextStep::of( __( 'Turn scheduled tasks on, or add a server cron job.', 'sitechorus' ) ), self::link( __( 'How to add a server cron job', 'sitechorus' ), Ui::DOCS_URL . 'scheduled-tasks/' ) );
	}

	/**
	 * The step that translates SEO texts: the first page's parts, which the
	 * commands and the route read from its original. Terms have no side by
	 * side view, and the `sitechorus` CLI reads only posts' parts.
	 *
	 * @param array|null $first   The first page that has the original's text.
	 * @phpstan-param Item|null $first
	 * @param string     $edition Its language.
	 * @param int        $count   How many there are.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},link?:array{label:string,url:string}}
	 */
	private static function translate_step( ?array $first, string $edition, int $count ): array {
		$text     = __( 'Translate the SEO title and description side by side, or translate the pages again.', 'sitechorus' );
		$original = null === $first ? null : self::original_of( new ObjectRef( $first['kind'], $first['id'] ) );

		if ( null === $first || null === $original ) {
			return SuccessNextStep::of( $text );
		}

		$is_post = ObjectRef::POST === $first['kind'];

		return self::with_link(
			SuccessNextStep::of(
				$text,
				$is_post ? 'sitechorus segments get ' . $original . ' --edition ' . $edition : null,
				'wp sitechorus segments get ' . $original . ' --edition=' . $edition . ( $is_post ? '' : ' --kind=term' ),
				'GET',
				'/content/' . $first['kind'] . '/' . $original . '/segments?edition=' . rawurlencode( $edition )
			),
			$is_post ? self::link(
				1 === $count ? __( 'Open the page side by side', 'sitechorus' ) : __( 'Open the first page side by side', 'sitechorus' ),
				Screens::url(
					Screens::COMPARE,
					array(
						'kind'    => ObjectRef::POST,
						'id'      => $original,
						'edition' => $edition,
					)
				)
			) : self::edit_link( $first, $count )
		);
	}

	/**
	 * The original of a translation.
	 *
	 * @param ObjectRef $ref Translation.
	 * @return int|null
	 */
	private static function original_of( ObjectRef $ref ): ?int {
		foreach ( ( new Counterparts() )->members( $ref ) as $member ) {
			if ( GroupMeta::ROLE_ORIGINAL === GroupMeta::read( new ObjectRef( $ref->kind, $member['id'] ) )['role'] ) {
				return $member['id'];
			}
		}

		return null;
	}

	/**
	 * Load the posts, terms and images of every finding together.
	 *
	 * @param array $facts Facts.
	 * @phpstan-param list<Fact> $facts
	 */
	private function load( array $facts ): void {
		$posts = array();
		$terms = array();

		foreach ( array_merge( array(), ...array_column( $facts, 'items' ) ) as $key ) {
			[ $kind, $id ] = self::parse( $key );

			if ( ObjectRef::TERM === $kind ) {
				$terms[] = $id;
			} else {
				$posts[] = $id;
			}
		}

		_prime_post_caches( $posts, true, true );
		_prime_term_caches( $terms, true );
	}

	/**
	 * The objects facts name (`post:12`, `term:3`, `media:7`), by kind and ID.
	 *
	 * @param string[] $keys Objects as facts name them.
	 * @phpstan-param list<string> $keys
	 * @return list<StoredItem>
	 */
	private static function parsed( array $keys ): array {
		$items = array();

		foreach ( $keys as $key ) {
			[ $kind, $id ] = self::parse( $key );

			$items[] = array(
				'kind' => $kind,
				'id'   => $id,
			);
		}

		return $items;
	}

	/**
	 * Objects of a finding with their type, title and own address, without
	 * the pages that are not published and the terms and images that are
	 * gone. A post or term is named in its own language (the main one for
	 * an object without an index row), at its address there, whatever
	 * language the request is served in; an image at its file's address.
	 *
	 * @param array $items Objects by kind and ID.
	 * @phpstan-param list<StoredItem> $items
	 * @return list<Item>
	 */
	private static function answered( array $items ): array {
		$urls  = EditionUrls::current();
		$found = array();

		foreach ( $items as $item ) {
			$ref    = new ObjectRef( ObjectRef::TERM === $item['kind'] ? ObjectRef::TERM : ObjectRef::POST, $item['id'] );
			$object = $ref->is_post() ? get_post( $item['id'] ) : get_term( $item['id'] );

			if ( ! $object instanceof WP_Term && ! ( $object instanceof WP_Post && self::is_named( $object, $item['kind'] ) ) ) {
				continue;
			}

			$url = match ( true ) {
				self::MEDIA === $item['kind'] => wp_get_attachment_url( $item['id'] ),
				$object instanceof WP_Term    => $urls->own_term_address( $object ),
				default                       => $urls->own_post_address( $object ),
			};

			$found[] = array(
				'kind'  => $item['kind'],
				'id'    => $item['id'],
				'type'  => $object instanceof WP_Term ? $object->taxonomy : $object->post_type,
				'title' => (string) Labels::plain_title( $ref ),
				'url'   => is_string( $url ) && '' !== $url ? $url : null,
			);
		}//end foreach

		return $found;
	}

	/**
	 * Objects as a finding stores them: their kind and ID only.
	 *
	 * @param array $items Objects.
	 * @phpstan-param list<Item> $items
	 * @return list<StoredItem>
	 */
	private static function bare( array $items ): array {
		return array_map(
			static fn ( array $item ): array => array(
				'kind' => $item['kind'],
				'id'   => $item['id'],
			),
			$items
		);
	}

	/**
	 * An object as facts name it: its kind and ID.
	 *
	 * @param string $key Such as `post:12`.
	 * @return array{string,int}
	 */
	private static function parse( string $key ): array {
		$parts = explode( ':', $key, 2 );

		return array( $parts[0], (int) ( $parts[1] ?? 0 ) );
	}

	/**
	 * The edit screen of an object. WordPress's own functions answer it only
	 * for a logged-in user who may edit it, and a check has none.
	 *
	 * @param array $item Object.
	 * @phpstan-param Item $item
	 * @return string
	 */
	public static function edit_url( array $item ): string {
		return ObjectRef::TERM === $item['kind']
			? admin_url( 'term.php?taxonomy=' . rawurlencode( $item['type'] ) . '&tag_ID=' . $item['id'] )
			: admin_url( 'post.php?post=' . $item['id'] . '&action=edit' );
	}
}
