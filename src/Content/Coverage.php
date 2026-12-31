<?php
/**
 * How far each language is translated.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Markets\SamePath;
use SiteChorus\Media\MediaCoverage;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Security\PolicyAction;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\WordCounts;
use WP_Post;
use WP_Term;
use wpdb;

/**
 * Counts, per target edition (and per post type or taxonomy), the same
 * items `GET /content?edition=<e>&status=...` lists: the originals and
 * unlinked objects of other editions, by the status of their member in the
 * target edition. Values come from the statuses cached in the records and
 * from the cached word counts (the raw count of a post the background count
 * has not reached yet), never from segmenting posts, so coverage is right
 * straight after an upgrade.
 *
 * Posts and terms have rows of their own; a term is `missing` (or
 * `left_untranslated`) without a translation and `up_to_date` with one,
 * so "Not checked yet" only ever holds page and post translations. Site parts (templates, template
 * parts, synced patterns and navigation menus) are not content and are
 * left out of every count unless a caller that lists them asks for them
 * (`TranslatableTypes::counts_as_content()`). Hidden editions are counted
 * only for callers who may see them. Only published originals are
 * counted: a draft, pending, private or scheduled original is not missing
 * anywhere, so it adds nothing to `missing` or `words_to_translate`. Lists
 * that show unpublished originals (the Translations screen, for people
 * who may edit them) ask for them too. A translation counts as translated
 * only when it is published: an unpublished one is a `draft`. An item
 * without a version that is left untranslated on purpose there (a post kept
 * only in its own language, an item that is marked, or a type kept in its
 * own language; `LeftUntranslated`)
 * counts as `left_untranslated`, not `missing`, and adds no words. An
 * outdated adapted version counts as `outdated` like a translation, but
 * not in `needs_update` or `words_outdated`: no run updates it. In a
 * language that shows market pages, a post it shows as a market page and a
 * term whose archive it shows count as `market_pages`
 * (`Markets\MarketPages`, `Markets\MarketTerms`, public view), marked or
 * not, and what it does not show as `left_untranslated`; neither adds
 * words. The statuses of a row add up
 * to its `total`: `total = up_to_date + outdated + unknown_baseline +
 * draft + missing + left_untranslated + market_pages`. Words are the words a new
 * translation sends (`WordCounts::of()`, `WordCounts::of_term()`), the
 * same count as a run's estimate; until a post is counted, its words are
 * those of its raw fields (`WordCounts::raw_of()`).
 *
 * @phpstan-type Row array{edition:string,kind:string,type:?string,total:int,up_to_date:int,outdated:int,missing:int,draft:int,unknown_baseline:int,left_untranslated:int,market_pages:int,needs_update:int,conflicts:int,words_to_translate:int,words_outdated:int}
 * @phpstan-type Item array{id:int,type:string,edition:string,group:string,role:string,words:int,published:bool}
 * @phpstan-type ItemMember array{id:int,published:bool,baseline:bool,needs_update:bool,conflicts:int,words:int,adapted:bool}
 * @phpstan-type Loaded array{posts:list<Item>,terms:list<Item>,members:array<string,array<string,array<string,ItemMember>>>,marks:array<string,array<int,list<string>>>,kept:array{post:list<string>,term:list<string>},markets:array<int,list<string>>,same_path:array<int,list<string>>,market_terms:array<string,array<int,true>>}
 */
final class Coverage {

	public const BY_EDITION = 'edition';
	public const BY_TYPE    = 'type';

	public const GROUPINGS = array( self::BY_EDITION, self::BY_TYPE );

	/**
	 * Post statuses left out, as in the content list.
	 */
	private const SKIPPED_POST_STATUSES = array( 'auto-draft', 'trash', 'inherit' );

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Index table.
	 *
	 * @var IndexTable
	 */
	private IndexTable $index;

	/**
	 * Records table.
	 *
	 * @var RecordsTable
	 */
	private RecordsTable $records;

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Items and members read once per instance, by the actor's user ID, so
	 * one screen asking for several groupings scans the content once.
	 *
	 * @var array<string,Loaded>
	 */
	private array $loaded = array();

	/**
	 * Create the counter.
	 *
	 * @param EditionRegistry|null   $registry Editions.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @param Policy|null            $policy   Permission policy.
	 * @param IndexTable|null        $index    Index table.
	 * @param RecordsTable|null      $records  Records table.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?TranslatableTypes $types = null, ?Policy $policy = null, ?IndexTable $index = null, ?RecordsTable $records = null ) {
		global $wpdb;

		$this->registry = $registry ?? new EditionRegistry();
		$this->types    = $types ?? new TranslatableTypes();
		$this->policy   = $policy ?? new Policy();
		$this->index    = $index ?? new IndexTable();
		$this->records  = $records ?? new RecordsTable();
		$this->db       = $wpdb;
	}

	/**
	 * The coverage rows.
	 *
	 * @param Actor    $actor       Actor.
	 * @param string   $by          `edition` or `type`.
	 * @param bool     $site_parts  Whether to count site parts too, for lists that show them.
	 * @param bool     $unpublished Whether to count originals that are not published too, for lists that show them.
	 * @param string[] $sources     Count only the originals and unlinked objects written in these editions, as a list narrowed by `source_edition` shows them; empty for every edition.
	 * @phpstan-param list<string> $sources
	 * @return list<Row>
	 * @throws ServiceError When `by` is not valid.
	 */
	public function rows( Actor $actor, string $by = self::BY_EDITION, bool $site_parts = false, bool $unpublished = false, array $sources = array() ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		if ( ! in_array( $by, self::GROUPINGS, true ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Group coverage by "edition" or "type".', 'sitechorus' ),
				array( 'params' => array( 'by' => __( 'Use "edition" or "type".', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		$hidden   = $this->policy->can_see_hidden_editions( $actor );
		$loaded   = $this->load( $actor );
		$document = $this->registry->document();
		$rows     = array();

		foreach ( $this->registry->all() as $edition ) {
			if ( ! $edition->is_live() && ! $hidden ) {
				continue;
			}

			$stand_ins = self::stand_ins( $edition, $document );

			foreach ( array(
				ObjectRef::POST => $loaded['posts'],
				ObjectRef::TERM => $loaded['terms'],
			) as $kind => $items ) {
				$types = ObjectRef::POST === $kind ? $this->types->post_types() : $this->types->taxonomies();
				$types = ObjectRef::POST === $kind && ! $site_parts ? array_values( array_filter( $types, array( TranslatableTypes::class, 'counts_as_content' ) ) ) : $types;
				sort( $types );

				if ( array() === $types ) {
					continue;
				}

				$keys = self::BY_TYPE === $by ? $types : array( null );
				$part = array();

				foreach ( $keys as $type ) {
					$part[ (string) $type ] = self::row( $edition->id, $kind, $type );
				}

				foreach ( $items as $item ) {
					if ( $item['edition'] === $edition->id || ( self::BY_TYPE === $by && ! isset( $part[ $item['type'] ] ) ) || ( ObjectRef::POST === $kind && ! $site_parts && ! TranslatableTypes::counts_as_content( $item['type'] ) ) || ( ! $unpublished && ! $item['published'] ) || ( array() !== $sources && ! in_array( $item['edition'], $sources, true ) ) ) {
						continue;
					}

					$key          = self::BY_TYPE === $by ? $item['type'] : '';
					$standing     = self::standing( $item, $kind, $edition->id, $stand_ins, $loaded );
					$part[ $key ] = $this->count( $part[ $key ], $item, $standing['member'], $standing['left'], $standing['market_page'] );
				}

				$rows = array_merge( $rows, array_values( $part ) );
			}//end foreach
		}//end foreach

		return $rows;
	}

	/**
	 * What the rows count, for the readers of `GET /coverage`: the post
	 * types that count as content (every translatable one but the site
	 * parts), the translatable taxonomies, and the rule in a few sentences
	 * in the site's language that name the site's own types: published
	 * originals, pages and posts apart from categories and tags, site parts
	 * and unpublished originals left out, which the content list shows.
	 *
	 * @return array{post_types:list<string>,taxonomies:list<string>,sentence:string}
	 */
	public function counted(): array {
		$post_types = array_values( array_filter( $this->types->post_types(), array( TranslatableTypes::class, 'counts_as_content' ) ) );
		$taxonomies = $this->types->taxonomies();
		$posts      = self::type_names( $post_types, ObjectRef::POST );
		$terms      = self::type_names( $taxonomies, ObjectRef::TERM );

		$first = match ( true ) {
			'' !== $posts && '' !== $terms => sprintf(
				/* translators: 1: Post types, such as "pages, posts and products", 2: Taxonomies, such as "categories and tags". */
				__( 'Counts published %1$s, and %2$s, in rows of their own.', 'sitechorus' ),
				$posts,
				$terms
			),
			/* translators: %s: Post types, such as "pages, posts and products". */
			'' !== $posts => sprintf( __( 'Counts published %s.', 'sitechorus' ), $posts ),
			/* translators: %s: Taxonomies, such as "categories and tags". */
			'' !== $terms => sprintf( __( 'Counts %s.', 'sitechorus' ), $terms ),
			default => __( 'Counts nothing: no post type or taxonomy is translatable.', 'sitechorus' ),
		};

		$sentence = $first . ' ' . __( 'Site parts such as templates and menus, and unpublished originals, are not counted. The content list shows them.', 'sitechorus' );

		if ( MarketPages::site_has_markets( EditionUrls::current()->document() ) ) {
			$sentence .= ' ' . __( 'A language that shows market pages counts them as market pages, neither translated nor missing.', 'sitechorus' );
		}

		return array(
			'post_types' => $post_types,
			'taxonomies' => $taxonomies,
			'sentence'   => $sentence,
		);
	}

	/**
	 * The images per language other than the main one: how many images the
	 * published content shows there by the rule runs follow, and how many
	 * of them miss a text there that the main language has
	 * (`Media\MediaCoverage`). A list of its own, never rows of `rows()`,
	 * whose totals are added up per language. Images are counted, not their
	 * words. Hidden languages are counted only for callers who may see them.
	 *
	 * @param Actor $actor Actor.
	 * @return list<array{edition:string,images:int,missing:int}>
	 */
	public function media( Actor $actor ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		$hidden  = $this->policy->can_see_hidden_editions( $actor );
		$counter = new MediaCoverage( $this->registry, $this->types, $this->index );
		$list    = array();

		foreach ( $this->registry->all() as $edition ) {
			if ( $this->registry->document()->is_main( $edition->id ) || ( ! $edition->is_live() && ! $hidden ) ) {
				continue;
			}

			$counts = $counter->of( $edition->id );
			$list[] = array(
				'edition' => $edition->id,
				'images'  => count( $counts['images'] ),
				'missing' => count( $counts['missing'] ),
			);
		}

		return $list;
	}

	/**
	 * Post types or taxonomies named in words, as WordPress labels them:
	 * "pages, posts and products".
	 *
	 * @param string[] $names Post types or taxonomies.
	 * @phpstan-param list<string> $names
	 * @param string   $kind  `post` for post types, `term` for taxonomies.
	 * @return string
	 */
	private static function type_names( array $names, string $kind ): string {
		$labels = array();

		foreach ( $names as $name ) {
			$type  = ObjectRef::POST === $kind ? get_post_type_object( $name ) : get_taxonomy( $name );
			$label = is_object( $type ) ? (string) ( $type->labels->name ?? '' ) : '';

			$labels[] = '' === $label ? $name : mb_strtolower( $label );
		}

		return array() === $labels ? '' : wp_sprintf_l( '%l', $labels );
	}

	/**
	 * What each edition has of its own: originals and unlinked objects, as
	 * the coverage rows of the other editions count them. The main
	 * edition's line on the Overview ("48 items, 31,200 words") and the
	 * site's content counts come from here. Site parts are not counted.
	 *
	 * @param Actor $actor Actor.
	 * @return array<string,array{posts:int,terms:int,words:int}> By edition ID, every edition.
	 */
	public function originals( Actor $actor ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		$loaded = $this->load( $actor );
		$counts = array();

		foreach ( $this->registry->all() as $edition ) {
			$counts[ $edition->id ] = array(
				'posts' => 0,
				'terms' => 0,
				'words' => 0,
			);
		}

		foreach ( array(
			'posts' => $loaded['posts'],
			'terms' => $loaded['terms'],
		) as $kind => $items ) {
			foreach ( $items as $item ) {
				if ( isset( $counts[ $item['edition'] ] ) && $item['published'] && ( 'terms' === $kind || TranslatableTypes::counts_as_content( $item['type'] ) ) ) {
					++$counts[ $item['edition'] ][ $kind ];
					$counts[ $item['edition'] ]['words'] += $item['words'];
				}
			}
		}

		return $counts;
	}

	/**
	 * How many of the items a language leaves untranslated are published in
	 * another language, or in one of several, for the sentences that say
	 * where they stay. A page that exists only in English is left
	 * untranslated in German (Austria) too, but is not one of the "430 pages
	 * and posts" that "stay at their German address"; in German
	 * (Switzerland), which falls back to German (Austria) and then German,
	 * a page with a version in either stays at its German (Austria) or
	 * German address.
	 *
	 * @param Actor             $actor     Actor.
	 * @param Edition           $edition   The language that leaves them untranslated.
	 * @param Edition|Edition[] $languages The language the sentence names, or the languages it names (`LaunchFacts::stand_ins()`).
	 * @phpstan-param Edition|list<Edition> $languages
	 * @return array{posts:int,terms:int}
	 */
	public function left_in( Actor $actor, Edition $edition, Edition|array $languages ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		$ids       = array_map( static fn ( Edition $language ): string => $language->id, $languages instanceof Edition ? array( $languages ) : $languages );
		$loaded    = $this->load( $actor );
		$stand_ins = self::stand_ins( $edition, $this->registry->document() );
		$counts    = array(
			'posts' => 0,
			'terms' => 0,
		);

		foreach ( array(
			'posts' => ObjectRef::POST,
			'terms' => ObjectRef::TERM,
		) as $key => $kind ) {
			foreach ( $loaded[ $key ] as $item ) {
				if ( $item['edition'] === $edition->id || ! $item['published'] || ( ObjectRef::POST === $kind && ! TranslatableTypes::counts_as_content( $item['type'] ) ) ) {
					continue;
				}

				$standing = self::standing( $item, $kind, $edition->id, $stand_ins, $loaded );
				$members  = '' === $item['group'] ? array() : ( $loaded['members'][ $kind ][ $item['group'] ] ?? array() );
				$there    = in_array( $item['edition'], $ids, true ) || array() !== array_filter( $ids, static fn ( string $id ): bool => $members[ $id ]['published'] ?? false );

				if ( null === $standing['member'] && $standing['left'] && $there ) {
					++$counts[ $key ];
				}
			}
		}//end foreach

		return $counts;
	}

	/**
	 * Unlinked objects written in an edition, which the Translations
	 * screen's "All" lists beside the originals of the other editions.
	 * A list narrowed to originals in other editions (`source_edition`)
	 * does not show them.
	 *
	 * @param Actor    $actor   Actor.
	 * @param string   $edition Edition ID.
	 * @param string   $kind    `post`, `term`, or empty for both.
	 * @param string   $type    Post type or taxonomy, empty for every one.
	 * @param string[] $sources Editions the list's originals are written in; empty for every edition.
	 * @phpstan-param list<string> $sources
	 * @return int
	 */
	public function unlinked_in( Actor $actor, string $edition, string $kind = '', string $type = '', array $sources = array() ): int {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		if ( array() !== $sources && ! in_array( $edition, $sources, true ) ) {
			return 0;
		}

		$loaded = $this->load( $actor );
		$count  = 0;

		foreach ( array(
			ObjectRef::POST => $loaded['posts'],
			ObjectRef::TERM => $loaded['terms'],
		) as $items_kind => $items ) {
			if ( '' !== $kind && $kind !== $items_kind ) {
				continue;
			}

			foreach ( $items as $item ) {
				if ( '' === $item['group'] && $item['edition'] === $edition && ( '' === $type || $item['type'] === $type ) ) {
					++$count;
				}
			}
		}

		return $count;
	}

	/**
	 * Items and members for an actor, read once per instance.
	 *
	 * @param Actor $actor Actor.
	 * @return Loaded
	 */
	private function load( Actor $actor ): array {
		$key = $actor->channel . ':' . $actor->user_id;

		if ( ! isset( $this->loaded[ $key ] ) ) {
			$document = $this->registry->document();
			$markets  = MarketPages::markets( $document );
			$archives = array();

			// The terms whose archives each market language shows, one query per language that shows any.
			foreach ( $markets as $market ) {
				$archives[ $market->id ] = MarketTerms::counted( $market, $document );
			}

			$this->loaded[ $key ] = array(
				'posts'        => $this->post_items( $actor ),
				'terms'        => $this->term_items(),
				'members'      => $this->members(),
				'marks'        => array(
					ObjectRef::POST => LeftUntranslated::marks( ObjectRef::POST ),
					ObjectRef::TERM => LeftUntranslated::marks( ObjectRef::TERM ),
				),
				'kept'         => LeftUntranslated::kept_types( $this->types->settings() ),
				// Marks "Leave out of …" and posts with the same path, read only on sites with a language that shows market pages.
				'markets'      => array() === $markets ? array() : MarketPages::marks(),
				'same_path'    => SamePath::by_post(),
				'market_terms' => $archives,
			);
		}//end if

		return $this->loaded[ $key ];
	}

	/**
	 * An empty row.
	 *
	 * @param string      $edition Edition ID.
	 * @param string      $kind    `post` or `term`.
	 * @param string|null $type    Post type or taxonomy, null for the whole kind.
	 * @return Row
	 */
	private static function row( string $edition, string $kind, ?string $type ): array {
		return array(
			'edition'            => $edition,
			'kind'               => $kind,
			'type'               => $type,
			'total'              => 0,
			'up_to_date'         => 0,
			'outdated'           => 0,
			'missing'            => 0,
			'draft'              => 0,
			'unknown_baseline'   => 0,
			'left_untranslated'  => 0,
			'market_pages'       => 0,
			'needs_update'       => 0,
			'conflicts'          => 0,
			'words_to_translate' => 0,
			'words_outdated'     => 0,
		);
	}

	/**
	 * Count one item into a row by the status of its member in the edition.
	 *
	 * @param array<string,mixed>                                                                             $row    Row.
	 * @phpstan-param Row $row
	 * @param array{id:int,type:string,edition:string,group:string,role:string,words:int,published:bool}      $item Item.
	 * @param array{published:bool,baseline:bool,needs_update:bool,conflicts:int,words:int,adapted:bool}|null $member Its member in the edition.
	 * @param bool                                                                                            $left   Whether it is left untranslated there on purpose.
	 * @param bool                                                                                            $market_page Whether it is shown there as a market page.
	 * @return Row
	 */
	private function count( array $row, array $item, ?array $member, bool $left = false, bool $market_page = false ): array {
		++$row['total'];

		if ( null === $member && $left ) {
			++$row['left_untranslated'];

			return $row;
		}

		if ( null === $member && $market_page ) {
			++$row['market_pages'];

			return $row;
		}

		if ( null === $member ) {
			++$row['missing'];
			$row['words_to_translate'] += $item['words'];

			return $row;
		}

		if ( ObjectRef::TERM === $row['kind'] ) {
			++$row['up_to_date'];

			return $row;
		}

		if ( ! $member['published'] ) {
			++$row['draft'];
		} elseif ( ! $member['baseline'] ) {
			++$row['unknown_baseline'];
		} elseif ( $member['needs_update'] ) {
			++$row['outdated'];
		} else {
			++$row['up_to_date'];
		}

		// No run updates an adapted version, so it adds no work and no words: a person follows What changed.
		if ( $member['baseline'] && $member['needs_update'] && ! $member['adapted'] ) {
			++$row['needs_update'];
			$row['words_outdated']     += $member['words'];
			$row['words_to_translate'] += $member['words'];
		}

		if ( $member['baseline'] && $member['conflicts'] > 0 ) {
			++$row['conflicts'];
		}

		return $row;
	}

	/**
	 * The languages a language shows market pages from, nearest first
	 * (public view); empty for every other language.
	 *
	 * @param Edition          $edition  Language.
	 * @param EditionsDocument $document Editions.
	 * @return list<string>
	 */
	private static function stand_ins( Edition $edition, EditionsDocument $document ): array {
		return MarketPages::uses_market_pages( $edition, $document ) ? MarketPages::stand_ins( $edition, $document, true ) : array();
	}

	/**
	 * Where an original or unlinked item stands in another language: its
	 * member there, or whether it is left untranslated there on purpose or
	 * shown there as a market page. A market page is one, marked or not:
	 * visitors see it there.
	 *
	 * @param array{id:int,type:string,edition:string,group:string,role:string,words:int,published:bool} $item      Item.
	 * @param string                                                                                     $kind      `post` or `term`.
	 * @param string                                                                                     $edition   The other language's ID.
	 * @param string[]                                                                                   $stand_ins Languages it shows market pages from (`stand_ins()`).
	 * @phpstan-param list<string> $stand_ins
	 * @param array<string,mixed>                                                                        $loaded    Items and members (`load()`).
	 * @phpstan-param Loaded $loaded
	 * @return array{member:ItemMember|null,left:bool,market_page:bool}
	 */
	private static function standing( array $item, string $kind, string $edition, array $stand_ins, array $loaded ): array {
		$members = '' === $item['group'] ? array() : ( $loaded['members'][ $kind ][ $item['group'] ] ?? array() );
		$member  = $members[ $edition ] ?? null;
		$market  = match ( true ) {
			null !== $member, array() === $stand_ins => null,
			ObjectRef::TERM === $kind => isset( $loaded['market_terms'][ $edition ][ $item['id'] ] ) ? TranslationState::STATUS_MARKET_PAGE : MarketPages::BY_MARKET,
			default => self::market_standing( $item, $members, $edition, $stand_ins, MarketPages::types(), $loaded['markets'], $loaded['same_path'] ),
		};
		$shown = TranslationState::STATUS_MARKET_PAGE === $market;

		return array(
			'member'      => $member,
			'left'        => ! $shown && ( MarketPages::BY_MARKET === $market || GroupMeta::ROLE_MARKET_ONLY === $item['role'] || in_array( $edition, $loaded['marks'][ $kind ][ $item['id'] ] ?? array(), true ) || in_array( $item['type'], $loaded['kept'][ $kind ], true ) ),
			'market_page' => $shown,
		);
	}

	/**
	 * Where an original or unlinked post without a member in a language
	 * that shows market pages stands there, by the market-page rule
	 * (`Markets\MarketPages::standing()`) on the loaded rows: `market` when
	 * its type is not shown as market pages, it is left out, or another page
	 * has the address of the version to show, `market_page` when a language
	 * of the market's base language has a published version to show (the
	 * post kept only in its own market never is), else null (missing).
	 *
	 * @param array{id:int,type:string,edition:string,group:string,role:string,words:int,published:bool}                      $item      Item.
	 * @param array<string,array{id:int,published:bool,baseline:bool,needs_update:bool,conflicts:int,words:int,adapted:bool}> $members   Its group's members by edition.
	 * @param string                                                                                                          $market    Market language ID.
	 * @param string[]                                                                                                        $stand_ins Languages it shows from, nearest first.
	 * @phpstan-param list<string> $stand_ins
	 * @param string[]                                                                                                        $chosen    Post types shown as market pages.
	 * @phpstan-param list<string> $chosen
	 * @param array<int,list<string>>                                                                                         $marks     Markets each post is left out of, by post ID.
	 * @param array<int,list<string>>                                                                                         $same_path Languages with another post at a post's path, by post ID (`SamePath::by_post()`).
	 * @return string|null
	 */
	private static function market_standing( array $item, array $members, string $market, array $stand_ins, array $chosen, array $marks, array $same_path ): ?string {
		if ( ! in_array( $item['type'], $chosen, true ) || in_array( $market, $marks[ $item['id'] ] ?? array(), true ) ) {
			return MarketPages::BY_MARKET;
		}

		if ( MarketPages::ROLE_MARKET_ONLY === $item['role'] ) {
			return null;
		}

		// The languages the market address reaches before each stand-in language.
		$before = array( $market );

		foreach ( $stand_ins as $stand_in ) {
			$alone     = '' === $item['group'] && $item['edition'] === $stand_in;
			$published = $alone ? $item['published'] : ( $members[ $stand_in ]['published'] ?? false );

			if ( $published ) {
				$shown = $alone ? $item['id'] : $members[ $stand_in ]['id'];

				return array() === array_intersect( SamePath::in_the_way( $before ), $same_path[ $shown ] ?? array() ) ? TranslationState::STATUS_MARKET_PAGE : MarketPages::BY_MARKET;
			}

			$before[] = $stand_in;
		}

		return null;
	}

	/**
	 * Posts that are originals or unlinked, with their edition, group and
	 * words, readable by the actor.
	 *
	 * @param Actor $actor Actor.
	 * @return list<array{id:int,type:string,edition:string,group:string,role:string,words:int,published:bool}>
	 */
	private function post_items( Actor $actor ): array {
		$types = $this->types->post_types();

		if ( array() === $types ) {
			return array();
		}

		$db  = $this->db;
		$sql = $db->prepare(
			"SELECT p.ID AS id, p.post_type AS type, p.post_status AS status, p.post_name AS slug, COALESCE(i.edition, %s) AS edition, COALESCE(i.group_id, '') AS group_id, COALESCE(i.role, '') AS role, m.meta_value AS words FROM %i AS p LEFT JOIN %i AS i ON i.object_type = 'post' AND i.object_id = p.ID LEFT JOIN %i AS m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type IN ",
			$this->registry->main()->id,
			$db->posts,
			$this->index->name(),
			$db->postmeta,
			WordCounts::META
		) . '(' . $this->in_list( $types ) . ') AND p.post_status NOT IN (' . $this->in_list( self::SKIPPED_POST_STATUSES ) . ') ORDER BY p.ID';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the posts of the translated types with their index rows in one query.
		$rows    = $db->get_results( $sql, ARRAY_A );
		$items   = array();
		$counted = array();
		$raw     = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id = (int) $row['id'];

			if ( ( GroupMeta::ROLE_ORIGINAL !== $row['role'] && '' !== $row['group_id'] ) || ( 'publish' !== $row['status'] && ! $actor->can( 'edit_post', $id ) ) ) {
				continue;
			}

			$stored = maybe_unserialize( (string) $row['words'] );

			if ( is_array( $stored ) && isset( $stored['words'] ) ) {
				$counted[ $id ] = WordCounts::with_slug( (int) $stored['words'], (string) $row['slug'], (string) $row['type'] );
			} else {
				$raw[] = $id;
			}

			$items[ $id ] = array(
				'id'        => $id,
				'type'      => (string) $row['type'],
				'edition'   => (string) $row['edition'],
				'group'     => (string) $row['group_id'],
				'role'      => (string) $row['role'],
				'words'     => 0,
				'published' => 'publish' === $row['status'],
			);
		}//end foreach

		// Posts the background count has not reached yet: the words of their raw fields, so totals never segment a whole site at once. The query above found no count for them, so none is read again.
		foreach ( array_chunk( $raw, 100 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );

			foreach ( $chunk as $id ) {
				$post           = get_post( $id );
				$counted[ $id ] = $post instanceof WP_Post ? WordCounts::raw_of( $post ) : 0;
			}
		}

		foreach ( $items as $id => $item ) {
			$items[ $id ]['words'] = $counted[ $id ] ?? 0;
		}

		return array_values( $items );
	}

	/**
	 * Terms that are originals or unlinked, with their edition, group and words.
	 *
	 * @return list<array{id:int,type:string,edition:string,group:string,role:string,words:int,published:bool}>
	 */
	private function term_items(): array {
		$taxonomies = $this->types->taxonomies();

		if ( array() === $taxonomies ) {
			return array();
		}

		$db  = $this->db;
		$sql = $db->prepare(
			"SELECT tt.term_id AS id, tt.taxonomy AS type, COALESCE(i.edition, %s) AS edition, COALESCE(i.group_id, '') AS group_id, COALESCE(i.role, '') AS role FROM %i AS tt INNER JOIN %i AS t ON t.term_id = tt.term_id LEFT JOIN %i AS i ON i.object_type = 'term' AND i.object_id = tt.term_id WHERE tt.taxonomy IN ",
			$this->registry->main()->id,
			$db->term_taxonomy,
			$db->terms,
			$this->index->name()
		) . '(' . $this->in_list( $taxonomies ) . ') ORDER BY tt.term_id';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the terms of the translated taxonomies with their index rows in one query.
		$rows  = $db->get_results( $sql, ARRAY_A );
		$rows  = array_values( array_filter( is_array( $rows ) ? $rows : array(), static fn ( array $row ): bool => GroupMeta::ROLE_ORIGINAL === $row['role'] || '' === $row['group_id'] ) );
		$items = array();

		// The terms and their meta (SEO fields are parts) in one query each, then counted as a run's estimate counts them.
		foreach ( array_chunk( array_map( static fn ( array $row ): int => (int) $row['id'], $rows ), 200 ) as $chunk ) {
			_prime_term_caches( $chunk, true );
		}

		foreach ( $rows as $row ) {
			$term = get_term( (int) $row['id'] );

			$items[] = array(
				'id'        => (int) $row['id'],
				'type'      => (string) $row['type'],
				'edition'   => (string) $row['edition'],
				'group'     => (string) $row['group_id'],
				'role'      => (string) $row['role'],
				'words'     => $term instanceof WP_Term ? WordCounts::of_term( $term ) : 0,
				'published' => true,
			);
		}

		return $items;
	}

	/**
	 * Group members by kind, group and edition, with the cached state of
	 * post translations. A translation in the trash is left out: it does
	 * not count as the page's version, as when the page is translated
	 * (`TrashedVersions`). An adapted version in the trash stays: it keeps
	 * its language, so the page is not missing there and no run fills it.
	 *
	 * @return array<string,array<string,array<string,array{id:int,published:bool,baseline:bool,needs_update:bool,conflicts:int,words:int,adapted:bool}>>>
	 */
	private function members(): array {
		$db  = $this->db;
		$sql = $db->prepare(
			"SELECT i.object_type, i.object_id, i.group_id, i.edition, i.role, p.post_status, r.baseline_id, r.needs_update, r.conflicts, r.words FROM %i AS i LEFT JOIN %i AS p ON i.object_type = 'post' AND p.ID = i.object_id LEFT JOIN %i AS r ON i.object_type = 'post' AND r.target_id = i.object_id WHERE i.group_id <> ''",
			$this->index->name(),
			$db->posts,
			$this->records->name()
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index and records.
		$rows    = $db->get_results( (string) $sql, ARRAY_A );
		$members = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( 'trash' === $row['post_status'] && GroupMeta::ROLE_ADAPTATION !== $row['role'] ) {
				continue;
			}

			$members[ (string) $row['object_type'] ][ (string) $row['group_id'] ][ (string) $row['edition'] ] = array(
				'id'           => (int) $row['object_id'],
				'published'    => 'term' === $row['object_type'] || 'publish' === $row['post_status'],
				'baseline'     => '' !== (string) $row['baseline_id'],
				'needs_update' => 1 === (int) $row['needs_update'],
				'conflicts'    => (int) $row['conflicts'],
				'words'        => (int) $row['words'],
				'adapted'      => GroupMeta::ROLE_ADAPTATION === $row['role'],
			);
		}

		return $members;
	}

	/**
	 * Values for an IN list, prepared with one placeholder each; a quoted
	 * empty string when there are none.
	 *
	 * @param string[] $values Values.
	 * @phpstan-param list<string> $values
	 * @return string
	 */
	private function in_list( array $values ): string {
		$values = array() === $values ? array( '' ) : array_values( $values );

		return (string) $this->db->prepare( implode( ', ', array_fill( 0, count( $values ), '%s' ) ), ...$values );
	}
}
