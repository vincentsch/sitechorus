<?php
/**
 * What an SEO check looks at, piece by piece.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketGaps;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugin;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sync\SameAsOriginal;
use WP_Post;
use WP_Term;

/**
 * The steps of the SEO check, in this order:
 *
 * 1. `site`: "Discourage search engines", x-default, hidden languages,
 *    kinds of content that are not translated, scheduled tasks, whether the
 *    link index and the image lists are still being built, and the market
 *    gaps (`Markets\MarketGaps`, hidden languages included, without a
 *    query);
 * 2. `language_links`: posts and term archives of live languages whose
 *    fields in the SEO plugin take them out of the language links of their
 *    other versions: a redirect, a canonical address that is not their own,
 *    or a robots setting that keeps a version out of search engines while
 *    its original is in them. Posts are found with one query per meta key;
 *    terms are read through the adapter, because every plugin keeps their
 *    fields differently, among them the terms live markets may show as
 *    market term archives, grouped or not. A redirect or canonical address
 *    counts only when the other versions list the page
 *    (`Alternates::for_objects()`, what the head and the sitemaps read,
 *    which marks the market pages and market term archives among them);
 * 3. `seo_texts`: published translations besides the main language whose
 *    SEO title or description is still the original's text, and adapted
 *    versions whose text is still that of the page they were adapted from
 *    (`Sync\SameAsOriginal`'s rule, without the plugin's variables);
 * 4. `hidden_links`: pages of live languages that link into a hidden one;
 * 5. `reports`: the link, image and title reports of every language besides
 *    the main one.
 *
 * `plan()` lists the work as units with the number of objects each looks
 * at, and `work()` does one batch of a unit, so the check can stop after
 * any of them and go on in the next background action. Only the titles are
 * read at once, in one grouped query. Without an SEO plugin, or with one
 * language, the steps that need them are left out.
 *
 * Everything here reads: it changes no post, term or setting, renders no
 * page and sends no request.
 *
 * @phpstan-type Unit array{step:string,of:string,edition:string,after:int,objects:int}
 * @phpstan-import-type IndexState from LinkReport
 */
final class SeoCheckSteps {

	public const SITE           = 'site';
	public const LANGUAGE_LINKS = 'language_links';
	public const SEO_TEXTS      = 'seo_texts';
	public const HIDDEN_LINKS   = 'hidden_links';
	public const REPORTS        = 'reports';

	/**
	 * The fields of the SEO plugin that take a page out of language links.
	 */
	private const CANONICAL = 'canonical';
	private const REDIRECT  = 'redirect';
	private const NOINDEX   = 'noindex';

	/**
	 * The reports, as units of the step `reports`.
	 */
	private const LINKS  = 'links';
	private const IMAGES = 'images';
	private const TITLES = 'titles';

	/**
	 * The SEO plugin's text fields that are compared. Social titles and
	 * descriptions are left out.
	 */
	private const TEXT_FIELDS = array( 'title', 'description' );

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * The active SEO plugin, or null.
	 *
	 * @var SeoPlugin|null
	 */
	private ?SeoPlugin $plugin;

	/**
	 * Which posts and terms are looked at.
	 *
	 * @var SeoCheckObjects
	 */
	private SeoCheckObjects $objects;

	/**
	 * Whether scheduled tasks run.
	 *
	 * @var ScheduledTasks
	 */
	private ScheduledTasks $tasks;

	/**
	 * Posts, terms or images in a batch.
	 *
	 * @var int
	 */
	private int $batch;

	/**
	 * The IDs of the images a language's pages show, by language. They are
	 * kept while one action works and read again in the next one, never
	 * stored with the check.
	 *
	 * @var array<string,list<int>>
	 */
	private array $images = array();

	/**
	 * Create the steps.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param ScheduledTasks|null  $tasks    Whether scheduled tasks run.
	 * @param int                  $batch    Posts, terms or images in a batch, for tests.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?ScheduledTasks $tasks = null, int $batch = SeoCheckObjects::BATCH ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->plugin   = SeoPlugins::active();
		$this->objects  = new SeoCheckObjects( $this->registry, $batch );
		$this->tasks    = $tasks ?? new ScheduledTasks();
		$this->batch    = $batch;
	}

	/**
	 * The work of a check on this site, in order, each unit with the number
	 * of objects it looks at. The reports read a language's pages three
	 * times; they count them once, with the links.
	 *
	 * @return list<Unit>
	 */
	public function plan(): array {
		$document = $this->registry->document();
		$others   = array_values( array_filter( $document->ids(), static fn ( string $id ): bool => ! $document->is_main( $id ) ) );
		$pages    = $this->objects->pages_by_edition();
		$units    = array( self::unit( self::SITE ) );

		if ( null !== $this->plugin && array() !== $others ) {
			foreach ( $this->plugin->language_link_keys() as $field => $key ) {
				if ( null !== $key ) {
					$units[] = self::unit( self::LANGUAGE_LINKS, $field, '', $this->objects->count_posts_with( $key ) );
				}
			}

			$units[] = self::unit( self::LANGUAGE_LINKS, ObjectRef::TERM, '', $this->objects->count_terms_with_versions() );

			foreach ( $others as $edition ) {
				foreach ( array( ObjectRef::POST, ObjectRef::TERM ) as $kind ) {
					$units[] = self::unit( self::SEO_TEXTS, $kind, $edition, $this->objects->count_translations( $kind, $edition ) );
				}
			}
		}

		if ( array() !== $this->hidden() ) {
			foreach ( $this->registry->live() as $edition ) {
				$units[] = self::unit( self::HIDDEN_LINKS, '', $edition->id, $pages[ $edition->id ] ?? 0 );
			}
		}

		foreach ( $others as $edition ) {
			$units[] = self::unit( self::REPORTS, self::LINKS, $edition, $pages[ $edition ] ?? 0 );
			$units[] = self::unit( self::REPORTS, self::IMAGES, $edition );
			$units[] = self::unit( self::REPORTS, self::TITLES, $edition );
		}

		return $units;
	}

	/**
	 * Do one batch of a unit. A batch that is not full is the last one.
	 *
	 * @param array         $unit  Unit.
	 * @phpstan-param Unit $unit
	 * @param SeoCheckFacts $facts Where what it finds is noted.
	 * @return array<string,mixed>|null What is left of the unit, null when it is done.
	 * @phpstan-return Unit|null
	 */
	public function work( array $unit, SeoCheckFacts $facts ): ?array {
		// A language deleted since the check started has nothing left to look at.
		if ( '' !== $unit['edition'] && ! $this->registry->has( $unit['edition'] ) ) {
			return null;
		}

		switch ( $unit['step'] ) {
			case self::SITE:
				$this->site( $facts );
				return null;

			case self::LANGUAGE_LINKS:
				$looked_at = ObjectRef::TERM === $unit['of'] ? $this->term_links( $unit['after'], $facts ) : $this->post_links( $unit['of'], $unit['after'], $facts );
				break;

			case self::SEO_TEXTS:
				$looked_at = $this->seo_texts( $unit['of'], $unit['edition'], $unit['after'], $facts );
				break;

			case self::HIDDEN_LINKS:
				$looked_at = $this->hidden_links( $unit['edition'], $unit['after'], $facts );
				break;

			case self::REPORTS:
				$looked_at = $this->report( $unit['of'], $unit['edition'], $unit['after'], $facts );
				break;

			default:
				return null;
		}//end switch

		if ( count( $looked_at ) < $this->batch ) {
			return null;
		}

		$unit['after']   = $looked_at[ count( $looked_at ) - 1 ];
		$unit['objects'] = max( 0, $unit['objects'] - count( $looked_at ) );

		return $unit;
	}

	/**
	 * Facts of the whole site: what WordPress and the settings say, hidden
	 * languages, scheduled tasks and the indexes.
	 *
	 * @param SeoCheckFacts $facts Facts.
	 */
	private function site( SeoCheckFacts $facts ): void {
		$settings = ( new SettingsStore() )->get();

		if ( Indexability::discouraged() ) {
			$facts->note( SeoCheckFindings::SITE_NOT_PUBLIC );
		}

		if ( count( $this->registry->all() ) > 1 ) {
			$x_default = $settings->x_default;

			if ( Settings::X_DEFAULT_NONE === $x_default ) {
				$facts->note( SeoCheckFindings::X_DEFAULT_MISSING );
			} elseif ( null !== $x_default && isset( $this->hidden()[ $x_default ] ) ) {
				$facts->note( SeoCheckFindings::X_DEFAULT_HIDDEN, $x_default );
			}

			$shared = self::shared_types();

			if ( array() !== $shared ) {
				$facts->note( SeoCheckFindings::SHARED_CONTENT, '', array(), implode( ',', $shared ) );
			}
		}

		foreach ( array_keys( $this->hidden() ) as $edition ) {
			$facts->note( SeoCheckFindings::EDITION_HIDDEN, $edition );
		}

		if ( $this->tasks->stalled() ) {
			$facts->note( SeoCheckFindings::SCHEDULED_TASKS_OFF );
		}

		self::note_index( SeoCheckFindings::LINK_INDEX, LinkReport::index_state(), $facts );
		self::note_index( SeoCheckFindings::IMAGE_LISTS, ImageReport::index_state(), $facts );

		// Setting up a market while it is hidden is when a gap matters most.
		foreach ( ( new MarketGaps( $this->registry->document(), $settings ) )->find( true ) as $gap ) {
			$facts->note( $gap['kind'], $gap['edition'] ?? '' );
		}
	}

	/**
	 * The post types with published posts that are not translated, so every
	 * language shows the same ones (`SharedContent`).
	 *
	 * @return list<string>
	 */
	private static function shared_types(): array {
		$types = array_filter( get_post_types(), static fn ( string $type ): bool => is_post_type_viewable( $type ) && SharedContent::is_post_type( $type ) );

		return array_values( array_filter( $types, static fn ( string $type ): bool => (int) ( wp_count_posts( $type )->publish ?? 0 ) > 0 ) );
	}

	/**
	 * Note whether an index is still being built. Every step that reads it
	 * says so again, so the last reading counts.
	 *
	 * @param string        $source Which index.
	 * @param array         $index  Its state.
	 * @phpstan-param IndexState $index
	 * @param SeoCheckFacts $facts  Facts.
	 */
	private static function note_index( string $source, array $index, SeoCheckFacts $facts ): void {
		if ( LinkReport::BUILDING !== $index['state'] ) {
			$facts->drop( SeoCheckFindings::INDEX_BUILDING, $source );
			return;
		}

		$facts->note( SeoCheckFindings::INDEX_BUILDING, $source, null === $index['left'] ? array() : array( 'left' => $index['left'] ) );
	}

	/**
	 * A batch of posts that have a value in one of the SEO plugin's fields.
	 *
	 * @param string        $field Field: `canonical`, `redirect` or `noindex`.
	 * @param int           $after The last post of the previous batch.
	 * @param SeoCheckFacts $facts Facts.
	 * @return list<int> The posts looked at.
	 */
	private function post_links( string $field, int $after, SeoCheckFacts $facts ): array {
		$key = null === $this->plugin ? null : $this->plugin->language_link_keys()[ $field ] ?? null;
		$ids = null === $key ? array() : $this->objects->posts_with( $key, $after );

		_prime_post_caches( $ids, true, true );

		$versions = self::versions( array_map( array( ObjectRef::class, 'post' ), $ids ) );

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( $post instanceof WP_Post ) {
				$this->look_at( $post, $field, $versions[ ObjectRef::post( $id )->key() ] ?? array(), $facts );
			}
		}

		return $ids;
	}

	/**
	 * A batch of terms with versions, of live languages, and of the terms
	 * live markets may show as market term archives, whose fields the SEO
	 * plugin's own storage holds.
	 *
	 * @param int           $after The last term of the previous batch.
	 * @param SeoCheckFacts $facts Facts.
	 * @return list<int> The terms looked at.
	 */
	private function term_links( int $after, SeoCheckFacts $facts ): array {
		if ( null === $this->plugin ) {
			return array();
		}

		$ids   = $this->objects->terms_with_versions( $after );
		$found = array();

		_prime_term_caches( $ids, true );

		foreach ( $ids as $id ) {
			$term = get_term( $id );

			if ( ! $term instanceof WP_Term ) {
				continue;
			}

			$fields = array_keys(
				array_filter(
					array(
						self::CANONICAL => '' !== $this->plugin->canonical( $term ),
						self::REDIRECT  => '' !== $this->plugin->redirect( $term ),
						self::NOINDEX   => $this->plugin->excludes_term( $id ),
					)
				)
			);

			if ( array() !== $fields ) {
				$found[ $id ] = array( $term, $fields );
			}
		}//end foreach

		$versions = self::versions( array_map( array( ObjectRef::class, 'term' ), array_keys( $found ) ) );

		foreach ( $found as $id => [ $term, $fields ] ) {
			foreach ( $fields as $field ) {
				$this->look_at( $term, $field, $versions[ ObjectRef::term( $id )->key() ] ?? array(), $facts );
			}
		}

		return $ids;
	}

	/**
	 * What a field of the SEO plugin does to a page's language links.
	 *
	 * @param WP_Post|WP_Term $item     Post or term.
	 * @param string          $field    Field: `canonical`, `redirect` or `noindex`.
	 * @param Alternate[]     $versions Its versions, itself marked current.
	 * @phpstan-param list<Alternate> $versions
	 * @param SeoCheckFacts   $facts    Facts.
	 */
	private function look_at( WP_Post|WP_Term $item, string $field, array $versions, SeoCheckFacts $facts ): void {
		$own = null;

		foreach ( $versions as $version ) {
			$own = $version->current ? $version : $own;
		}

		if ( null === $this->plugin || null === $own || $own->hidden() || ! $own->viewable || null === $own->object_ref ) {
			return;
		}

		if ( self::NOINDEX === $field ) {
			$this->look_at_noindex( $own, $versions, $facts );
			return;
		}

		// The versions whose language links name this page. Its own market pages are the same post: they redirect with it, but have a canonical address of their own.
		$listed_by = array();

		foreach ( Hreflang::set( $versions ) as $version ) {
			if ( ! $version->current && ( self::CANONICAL === $field || $version->object_ref?->key() !== $own->object_ref->key() ) ) {
				$listed_by[] = $version->edition->id;
			}
		}

		$address = self::REDIRECT === $field ? $this->plugin->redirect( $item ) : $this->plugin->canonical( $item );

		if ( array() === $listed_by || '' === $address || self::same_address( $address, $own->url ) ) {
			return;
		}

		if ( self::REDIRECT === $field ) {
			$facts->add( SeoCheckFindings::ALTERNATE_REDIRECTS, $own->edition->id, $own->object_ref->key(), $listed_by );
			return;
		}

		$original = self::original_of( $versions );
		$named    = null !== $original && ! $original->current && self::same_address( $address, $original->url );

		$facts->add( SeoCheckFindings::CANONICAL_CONFLICT, $own->edition->id, $own->object_ref->key(), $named ? array( $original->edition->id ) : array(), array( 'original' => $named ? 1 : 0 ) );
	}

	/**
	 * A version the SEO plugin keeps out of search engines while its
	 * original is in them. A version whose own setting does it is found
	 * through that setting. One without a setting of its own, which the
	 * plugin's general settings keep out, is found through the original's,
	 * which lets the original in. A post shown as a market page is found
	 * as the post it is, not once more per market.
	 *
	 * @param Alternate     $own      The page with the setting.
	 * @param Alternate[]   $versions Its versions, itself included.
	 * @phpstan-param list<Alternate> $versions
	 * @param SeoCheckFacts $facts    Facts.
	 */
	private function look_at_noindex( Alternate $own, array $versions, SeoCheckFacts $facts ): void {
		$original = self::original_of( $versions );

		if ( null === $original || ! $original->indexable() ) {
			return;
		}

		foreach ( $original->current ? $versions : array( $own ) as $version ) {
			$ref = $version->object_ref;

			if ( null === $ref || IndexabilityVerdict::SEO_PLUGIN !== $version->verdict->reason || ! $version->viewable || ( ! $version->current && ( $version->market_page || $this->has_robots_setting( $ref ) ) ) ) {
				continue;
			}

			$facts->add( SeoCheckFindings::VERSION_NOINDEX, $version->edition->id, $ref->key(), array( $original->edition->id ) );
		}
	}

	/**
	 * Whether a post has a robots setting of its own in the SEO plugin, by
	 * the rule that finds such posts (`SeoCheckObjects::posts_with()`).
	 *
	 * @param ObjectRef $ref Post.
	 * @return bool
	 */
	private function has_robots_setting( ObjectRef $ref ): bool {
		$stored = null === $this->plugin || ! $ref->is_post() ? '' : get_post_meta( $ref->id, $this->plugin->language_link_keys()['noindex'], true );

		return is_array( $stored ) || ( is_scalar( $stored ) && ! in_array( (string) $stored, array( '', '0' ), true ) );
	}

	/**
	 * A batch of published translations whose SEO title or description may
	 * still be the original's text, and of adapted versions whose text may
	 * still be that of the page they were adapted from. Two variants of one
	 * language are left alone, as their texts are meant to agree.
	 *
	 * @param string        $kind       `post` or `term`.
	 * @param string        $edition_id The translations' language.
	 * @param int           $after      The last translation of the previous batch.
	 * @param SeoCheckFacts $facts      Facts.
	 * @return list<int> The translations looked at.
	 */
	private function seo_texts( string $kind, string $edition_id, int $after, SeoCheckFacts $facts ): array {
		if ( null === $this->plugin ) {
			return array();
		}

		$edition = $this->registry->get( $edition_id );
		$rows    = $this->objects->translations( $kind, $edition_id, $after );
		$ids     = array_merge( array_column( $rows, 'id' ), array_column( $rows, 'source' ) );

		if ( ObjectRef::POST === $kind ) {
			_prime_post_caches( $ids, false, true );
		} else {
			_prime_term_caches( $ids, true );
		}

		foreach ( $rows as $row ) {
			$source = $this->registry->find( $row['edition'] );

			// The texts of two variants of one language are meant to agree.
			if ( null === $source || SameAsOriginal::variants( $source->language, $edition->language ) ) {
				continue;
			}

			$compared = $this->texts( $kind, $row['source'] );
			// An adapted version is not translated again; its own texts are edited.
			$code = $row['adapted'] ? SeoCheckFindings::ADAPTED_SEO_TEXT_UNTRANSLATED : SeoCheckFindings::SEO_TEXT_UNTRANSLATED;

			foreach ( $this->texts( $kind, $row['id'] ) as $field => $text ) {
				if ( $this->is_left_over( $compared[ $field ] ?? '', $text ) ) {
					$facts->add( $code, $edition_id, $kind . ':' . $row['id'], array( $source->id ) );
					break;
				}
			}
		}

		return array_column( $rows, 'id' );
	}

	/**
	 * The SEO title and description of a post or term that have a text.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Post or term ID.
	 * @return array<string,string> By field name.
	 */
	private function texts( string $kind, int $id ): array {
		$term = ObjectRef::TERM === $kind ? get_term( $id ) : null;

		$fields = match ( true ) {
			null === $this->plugin     => array(),
			ObjectRef::POST === $kind  => $this->plugin->read_post( $id ),
			$term instanceof WP_Term   => $this->plugin->read_term( $term ),
			default                    => array(),
		};

		return array_intersect_key( $fields, array_flip( self::TEXT_FIELDS ) );
	}

	/**
	 * Whether a translation's text is still the original's: the same text
	 * with at least three words, not counting the SEO plugin's variables.
	 *
	 * @param string $original    The original's text.
	 * @param string $translation The translation's text.
	 * @return bool
	 */
	private function is_left_over( string $original, string $translation ): bool {
		$text = SameAsOriginal::normalized( $translation );

		if ( '' === $text || SameAsOriginal::normalized( $original ) !== $text ) {
			return false;
		}

		$variables = $this->plugin?->variables();

		return SameAsOriginal::words( null === $variables ? $text : (string) preg_replace( $variables, ' ', $text ) ) >= SameAsOriginal::MIN_WORDS;
	}

	/**
	 * A batch of the pages of a live language that may link into hidden
	 * ones.
	 *
	 * @param string        $edition The pages' language.
	 * @param int           $after   The last page of the previous batch.
	 * @param SeoCheckFacts $facts   Facts.
	 * @return list<int> The pages looked at.
	 */
	private function hidden_links( string $edition, int $after, SeoCheckFacts $facts ): array {
		$links = ( new LinkReport( null, $this->registry ) )->into_hidden( Actor::system(), $edition, SeoCheckFacts::ITEMS, $after, $this->batch );

		foreach ( $links['found'] as $hidden => $pages ) {
			$facts->count( SeoCheckFindings::HIDDEN_LANGUAGE_LINKED, (string) $hidden, $pages['count'], self::keys( ObjectRef::POST, $pages['first'] ) );
		}

		self::note_index( SeoCheckFindings::LINK_INDEX, LinkReport::index_state(), $facts );

		return $links['looked_at'];
	}

	/**
	 * A batch of one report of a language.
	 *
	 * @param string        $report  `links`, `images` or `titles`.
	 * @param string        $edition Language.
	 * @param int           $after   The last page or image of the previous batch.
	 * @param SeoCheckFacts $facts   Facts.
	 * @return list<int> The pages or images looked at.
	 */
	private function report( string $report, string $edition, int $after, SeoCheckFacts $facts ): array {
		return match ( $report ) {
			self::LINKS  => $this->links( $edition, $after, $facts ),
			self::IMAGES => $this->images( $edition, $after, $facts ),
			default      => $this->titles( $edition, $facts ),
		};
	}

	/**
	 * Links to pages in another language without a version in this one, from
	 * a batch of pages. A batch without one still adds the number of its
	 * links, because the finding says how many of all links they are.
	 *
	 * @param string        $edition Language.
	 * @param int           $after   The last page of the previous batch.
	 * @param SeoCheckFacts $facts   Facts.
	 * @return list<int> The pages looked at.
	 */
	private function links( string $edition, int $after, SeoCheckFacts $facts ): array {
		$found  = ( new LinkReport( null, $this->registry ) )->with_pages( Actor::system(), $edition, SeoCheckFacts::ITEMS, $after, $this->batch );
		$report = $found['report'];

		$facts->count(
			SeoCheckFindings::LINKS_OTHER_LANGUAGE,
			$edition,
			$found['pages']['count'],
			self::keys( ObjectRef::POST, $found['pages']['first'] ),
			array(),
			array(
				'links'          => $report['links'],
				'other_language' => $report['other_language'],
			)
		);

		self::note_index( SeoCheckFindings::LINK_INDEX, $report['index'], $facts );

		return $found['looked_at'];
	}

	/**
	 * Images without an alt text in a language, and images with a version
	 * in another language only, from a batch of images.
	 *
	 * @param string        $edition Language.
	 * @param int           $after   The last image of the previous batch.
	 * @param SeoCheckFacts $facts   Facts.
	 * @return list<int> The images looked at.
	 */
	private function images( string $edition, int $after, SeoCheckFacts $facts ): array {
		$report = new ImageReport( null, $this->registry );

		$this->images[ $edition ] ??= $report->ids( Actor::system(), $edition, $this->batch );

		$ids  = array_slice( array_values( array_filter( $this->images[ $edition ], static fn ( int $id ): bool => $id > $after ) ), 0, $this->batch );
		$gaps = $report->gaps( Actor::system(), $edition, $ids );

		if ( array() !== $gaps['alt'] ) {
			$facts->count( SeoCheckFindings::IMAGES_ALT_MISSING, $edition, count( $gaps['alt'] ), self::keys( SeoCheckFindings::MEDIA, $gaps['alt'] ) );
		}

		if ( array() !== $gaps['version'] ) {
			$facts->count( SeoCheckFindings::IMAGES_VERSION_MISSING, $edition, count( $gaps['version'] ), self::keys( SeoCheckFindings::MEDIA, $gaps['version'] ), $gaps['sources'] );
		}

		self::note_index( SeoCheckFindings::IMAGE_LISTS, $gaps['index'], $facts );

		return $ids;
	}

	/**
	 * Titles several pages of a language share, all in one batch.
	 *
	 * @param string        $edition Language.
	 * @param SeoCheckFacts $facts   Facts.
	 * @return list<int> Empty: nothing is left to look at.
	 */
	private function titles( string $edition, SeoCheckFacts $facts ): array {
		$report = ( new TitleReport( null, $this->registry ) )->for_edition( Actor::system(), $edition, SeoCheckFacts::ITEMS );

		if ( $report['titles'] > 0 ) {
			$pages = array_merge( array(), ...array_column( $report['items'], 'pages' ) );

			$facts->note( SeoCheckFindings::TITLES_SHARED, $edition, array(), $report['sentence'] );
			$facts->count( SeoCheckFindings::TITLES_SHARED, $edition, $report['titles'], self::keys( ObjectRef::POST, array_column( $pages, 'id' ) ) );
		}

		return array();
	}

	/**
	 * The versions of posts or terms, with the fields of every version
	 * loaded together first.
	 *
	 * @param ObjectRef[] $refs Posts or terms.
	 * @phpstan-param list<ObjectRef> $refs
	 * @return array<string,list<Alternate>> By object key.
	 */
	private static function versions( array $refs ): array {
		if ( array() === $refs ) {
			return array();
		}

		$ids = array();

		foreach ( ( new Counterparts() )->of( $refs ) as $members ) {
			$ids = array_merge( $ids, array_column( $members, 'id' ) );
		}

		update_meta_cache( $refs[0]->kind, array_values( array_unique( $ids ) ) );

		return ( new Alternates() )->for_objects( $refs );
	}

	/**
	 * The version that is the original of its group, or null. An original
	 * shown as a market page or market term archive has several versions:
	 * the page itself when it is the current one, else the one in its own
	 * language.
	 *
	 * @param Alternate[] $versions Versions.
	 * @phpstan-param list<Alternate> $versions
	 * @return Alternate|null
	 */
	private static function original_of( array $versions ): ?Alternate {
		$found = null;

		foreach ( $versions as $version ) {
			if ( null === $version->object_ref || GroupMeta::ROLE_ORIGINAL !== GroupMeta::read( $version->object_ref )['role'] ) {
				continue;
			}

			if ( $version->current || ! $version->market_page ) {
				return $version;
			}

			$found ??= $version;
		}

		return $found;
	}

	/**
	 * Whether an address from the SEO plugin is a page's own, with or
	 * without the trailing slash. One that starts with a slash is on this
	 * site. The scheme, the host's case and a leading `www.` do not count:
	 * behind a proxy that speaks HTTPS, `home` may say `http://` while the
	 * plugin stores the address visitors see.
	 *
	 * @param string $address Address as stored.
	 * @param string $url     The page's address.
	 * @return bool
	 */
	private static function same_address( string $address, string $url ): bool {
		$address = trim( $address );

		if ( str_starts_with( $address, '/' ) && ! str_starts_with( $address, '//' ) ) {
			$parts   = wp_parse_url( $url );
			$parts   = is_array( $parts ) ? $parts : array();
			$address = '//' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $address;
		}

		return self::comparable( $address ) === self::comparable( $url );
	}

	/**
	 * An address as `same_address()` compares it: its host in lower case
	 * without `www.`, its port, and its path and query decoded, without the
	 * slash at the end and without the scheme.
	 *
	 * @param string $address Address.
	 * @return string
	 */
	private static function comparable( string $address ): string {
		$parts = wp_parse_url( $address );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return untrailingslashit( rawurldecode( $address ) );
		}

		$host = strtolower( $parts['host'] );

		return ( str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host )
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
			. untrailingslashit( rawurldecode( $parts['path'] ?? '' ) )
			. ( isset( $parts['query'] ) ? '?' . rawurldecode( $parts['query'] ) : '' );
	}

	/**
	 * The hidden languages, by ID.
	 *
	 * @return array<string,Edition>
	 */
	private function hidden(): array {
		$document = $this->registry->document();
		$hidden   = array();

		foreach ( $document->all() as $edition ) {
			if ( ! $edition->is_live() && ! $document->is_main( $edition->id ) ) {
				$hidden[ $edition->id ] = $edition;
			}
		}

		return $hidden;
	}

	/**
	 * A unit of work.
	 *
	 * @param string $step    Step.
	 * @param string $of      Which part of the step.
	 * @param string $edition Language, '' for all.
	 * @param int    $objects Objects it looks at.
	 * @return Unit
	 */
	private static function unit( string $step, string $of = '', string $edition = '', int $objects = 0 ): array {
		return array(
			'step'    => $step,
			'of'      => $of,
			'edition' => $edition,
			'after'   => 0,
			'objects' => $objects,
		);
	}

	/**
	 * Objects as facts name them.
	 *
	 * @param string $kind `post`, `term` or `media`.
	 * @param int[]  $ids  IDs.
	 * @phpstan-param list<int> $ids
	 * @return list<string>
	 */
	private static function keys( string $kind, array $ids ): array {
		return array_map( static fn ( int $id ): string => $kind . ':' . $id, $ids );
	}
}
