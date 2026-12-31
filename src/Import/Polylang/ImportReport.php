<?php
/**
 * The report of an import from Polylang.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Options\SiteTexts;
use WP_Term;

/**
 * What an import would do, in one report the admin page, the API and
 * WP-CLI all show: what the site has, what stays the same, what changes
 * (with the addresses that change), what is not taken over, the items
 * skipped with their reasons, what blocks the import and how to go back.
 * Every count comes from the one plan and one read of SiteChorus's state.
 * Computed fresh for each preview; an import keeps the copy it started
 * with, which holds IDs and counts, never translated texts.
 */
final class ImportReport {

	/**
	 * The report of a plan.
	 *
	 * @param ImportPlan   $plan  Plan.
	 * @param ContentState $state SiteChorus's state.
	 * @return array<string,mixed>
	 */
	public static function build( ImportPlan $plan, ContentState $state ): array {
		$data     = $plan->data;
		$old      = null === $plan->rename ? '' : $plan->rename['from'];
		$skipped  = array();
		$pending  = 0;
		$repairs  = 0;
		$content  = self::content( $plan );
		$editions = array();
		$members  = new Members();
		$moved    = array();

		// The repairs the import makes (`ImportPlanner::may_repair()`), with a language as it is stored now, judged with the types the import translates once its first step added Polylang's.
		$stored = static fn ( string $edition ): string => '' !== $old && $plan->main === $edition ? $old : $edition;
		$types  = ImportPlanner::types_after( $plan );

		foreach ( $plan->units as $unit ) {
			$result = ImportPlanner::evaluate( $unit, $state, $plan->main, $old );

			if ( 'write' === $result['action'] ) {
				++$pending;
			}

			// The moves first, then who keeps the language visitors see, as `ImportRunner::keep_one_language()` decides them.
			foreach ( array( true, false ) as $moves ) {
				foreach ( $result['repair'] as $repair ) {
					$to = $stored( $repair['edition'] );

					if ( ( $state->edition( $unit['kind'], $repair['id'] ) !== $to ) === $moves && ImportPlanner::may_repair( $unit['kind'], $repair['id'], $to, $state, $members, $stored( $repair['polylang'] ), $types, $moved[ $unit['kind'] ] ?? array() ) ) {
						++$repairs;

						if ( $moves ) {
							$moved[ $unit['kind'] ][ $repair['id'] ] = true;
						}
					}
				}
			}

			foreach ( $result['skipped'] as $item ) {
				$skipped[] = self::skipped_item( $unit['kind'], $item );
			}
		}//end foreach

		foreach ( $data->unassigned as $object ) {
			$languages = $state->editions( $object['kind'], $object['id'] );

			if ( array() === $languages ) {
				++$pending;
			} elseif ( count( $languages ) > 1 ) {
				// Without a language in Polylang, it keeps the one visitors see.
				$repairs += ImportPlanner::may_repair( $object['kind'], $object['id'], (string) $state->edition( $object['kind'], $object['id'] ), $state, $members, '', $types, $moved[ $object['kind'] ] ?? array() ) ? 1 : 0;
			}
		}

		// Objects with two languages that the plan does not reach keep the one visitors see, where no other member of their group has it too.
		foreach ( ImportPlanner::other_repairs( $plan, $state, $old, $types ) as $object ) {
			$repairs += ImportPlanner::may_repair( $object['kind'], $object['id'], $stored( $object['edition'] ), $state, $members, '', $types, $moved[ $object['kind'] ] ?? array() ) ? 1 : 0;
		}

		foreach ( $plan->editions as $edition ) {
			$editions[ $edition['slug'] ] = $edition['edition'];
		}

		$menus   = self::menus( $plan );
		$strings = self::strings( $plan );
		$media   = self::media( $plan );
		$nothing = $plan->runnable() && 0 === $pending && 0 === $repairs && null === $plan->rename && array() === $plan->post_types && array() === $plan->taxonomies
			&& array() === array_filter( $plan->editions, static fn ( array $edition ): bool => 'unchanged' !== $edition['action'] || $edition['launch'] )
			&& 0 === $menus['pending'] && 0 === $strings['pending'] && 0 === $media['pending'];

		return array(
			'source'            => 'polylang',
			'polylang_active'   => $plan->polylang_active,
			'nothing_to_import' => $nothing,
			'languages'         => self::languages( $plan ),
			'content'           => $content,
			'menus'             => $menus['menus'],
			'strings'           => $strings['counts'],
			'media'             => $media['counts'],
			'stays_the_same'    => self::stays_the_same( $plan, $editions ),
			'changes'           => self::changes( $plan, $editions, $content, $nothing, $repairs ),
			'outside_changes'   => self::outside_changes( $plan, $menus['menus'] ),
			'not_taken_over'    => self::not_taken_over( $plan, $media['counts'] ),
			'skipped'           => $skipped,
			'blocking'          => $plan->blocking,
			'going_back'        => __( 'To go back, deactivate SiteChorus and activate Polylang again. The import never changes Polylang\'s data, so its languages, translations, menus and texts are all still there.', 'sitechorus' ),
		);
	}

	/**
	 * A stored or fresh report as callers read it: the sentences of skipped
	 * items and the names of menus filled in from their IDs now, so stored
	 * copies hold no titles.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return array<string,mixed>
	 */
	public static function view( array $report ): array {
		if ( is_array( $report['skipped'] ?? null ) ) {
			$report['skipped'] = array_map(
				static fn ( mixed $item ): mixed => is_array( $item ) ? $item + array( 'message' => self::skipped_message( $item ) ) : $item,
				$report['skipped']
			);
		}

		if ( is_array( $report['menus'] ?? null ) ) {
			foreach ( $report['menus'] as $index => $menu ) {
				if ( ! is_array( $menu ) ) {
					continue;
				}

				$report['menus'][ $index ]['menu_name'] = self::menu_name( (int) ( $menu['menu'] ?? 0 ) );

				foreach ( is_array( $menu['versions'] ?? null ) ? $menu['versions'] : array() as $position => $version ) {
					if ( is_array( $version ) ) {
						$report['menus'][ $index ]['versions'][ $position ]['menu_name'] = self::menu_name( (int) ( $version['menu'] ?? 0 ) );
					}
				}
			}
		}

		return $report;
	}

	/**
	 * A skipped item as stored: the object, both sides and the reason.
	 *
	 * @param string                                                                         $kind `post` or `term`.
	 * @param array{id:int,reason:string,polylang:string,sitechorus:string,linked:list<int>} $item Item.
	 * @return array{object:array{kind:string,id:int},reason:string,polylang:array{edition:string},sitechorus:array{edition:string,linked:list<array{kind:string,id:int}>}}
	 */
	public static function skipped_item( string $kind, array $item ): array {
		return array(
			'object'     => ( new ObjectRef( $kind, $item['id'] ) )->to_array(),
			'reason'     => $item['reason'],
			'polylang'   => array( 'edition' => $item['polylang'] ),
			'sitechorus' => array(
				'edition' => $item['sitechorus'],
				'linked'  => array_map( static fn ( int $id ): array => ( new ObjectRef( $kind, $id ) )->to_array(), $item['linked'] ),
			),
		);
	}

	/**
	 * The sentence of a skipped item, with both sides.
	 *
	 * @param array<mixed> $item Stored item.
	 * @return string
	 */
	public static function skipped_message( array $item ): string {
		$object   = is_array( $item['object'] ?? null ) ? $item['object'] : array();
		$ref      = new ObjectRef( 'term' === ( $object['kind'] ?? '' ) ? ObjectRef::TERM : ObjectRef::POST, (int) ( $object['id'] ?? 0 ) );
		$label    = ucfirst( Labels::object( $ref ) );
		$polylang = self::language_name( is_array( $item['polylang'] ?? null ) ? (string) ( $item['polylang']['edition'] ?? '' ) : '' );
		$side     = is_array( $item['sitechorus'] ?? null ) ? $item['sitechorus'] : array();
		$ours     = self::language_name( (string) ( $side['edition'] ?? '' ) );
		$linked   = array();

		foreach ( is_array( $side['linked'] ?? null ) ? $side['linked'] : array() as $other ) {
			if ( is_array( $other ) ) {
				$linked[] = Labels::object( new ObjectRef( 'term' === ( $other['kind'] ?? '' ) ? ObjectRef::TERM : ObjectRef::POST, (int) ( $other['id'] ?? 0 ) ) );
			}
		}

		return match ( (string) ( $item['reason'] ?? '' ) ) {
			/* translators: 1: Post or term, such as "The page "Contact"", 2: Language in Polylang, 3: Language in SiteChorus. */
			'language_differs'    => sprintf( __( '%1$s is in %2$s in Polylang, but in %3$s in SiteChorus. SiteChorus keeps it in %3$s.', 'sitechorus' ), $label, $polylang, $ours ),
			'linked_differently'  => array() === $linked
				/* translators: 1: Post or term, 2: Language in Polylang. */
				? sprintf( __( '%1$s (%2$s in Polylang) is a translation of other pages in Polylang than in SiteChorus. SiteChorus keeps its own links.', 'sitechorus' ), $label, $polylang )
				/* translators: 1: Post or term, 2: Language in Polylang, 3: List of posts or terms it is linked to in SiteChorus. */
				: sprintf( __( '%1$s (%2$s in Polylang) is linked to %3$s in SiteChorus, which Polylang does not link it to. SiteChorus keeps its own links.', 'sitechorus' ), $label, $polylang, wp_sprintf_l( '%l', $linked ) ),
			/* translators: %s: Post or term. */
			'types_differ'        => sprintf( __( '%s is a translation of a different kind of content in Polylang. Translations in SiteChorus are always of one kind.', 'sitechorus' ), $label ),
			/* translators: %s: Post or term. */
			'type_not_registered' => sprintf( __( '%s is of a kind of content no active theme or plugin provides now.', 'sitechorus' ), $label ),
			/* translators: 1: Post or term, 2: The reason. */
			default               => sprintf( __( '%1$s was not taken over: %2$s', 'sitechorus' ), $label, (string) ( $item['detail'] ?? $item['reason'] ?? '' ) ),
		};
	}

	/**
	 * The languages: Polylang's code, name, locale and address, and the
	 * edition each becomes.
	 *
	 * @param ImportPlan $plan Plan.
	 * @return list<array<string,mixed>>
	 */
	private static function languages( ImportPlan $plan ): array {
		$languages = array();

		foreach ( $plan->editions as $entry ) {
			$language    = $plan->data->languages[ $entry['slug'] ];
			$edition     = $entry['edition'];
			$languages[] = array(
				'code'    => $language->slug,
				'name'    => $language->name,
				'locale'  => $language->locale,
				'address' => $entry['polylang_address'],
				'main'    => $entry['main'],
				'action'  => 'create' === $entry['action'] ? 'create' : 'reuse',
				'state'   => $edition->state,
				'edition' => array(
					'id'             => $edition->id,
					'language'       => $edition->language,
					'name'           => $edition->name,
					'address'        => $edition->address->to_array(),
					'address_text'   => Labels::address( $edition->address ),
					'state'          => $edition->state,
					'content_policy' => $edition->content_policy,
				),
			);
		}//end foreach

		return $languages;
	}

	/**
	 * Counts per post type and taxonomy and per language: items, published
	 * items and drafts (never counted as translated), groups, and linked
	 * pairs whose translation visitors see.
	 *
	 * @param ImportPlan $plan Plan.
	 * @return array{types:list<array<string,mixed>>,totals:array<string,int>}
	 */
	private static function content( ImportPlan $plan ): array {
		$types  = array();
		$totals = array(
			'items'            => 0,
			'published'        => 0,
			'drafts'           => 0,
			'groups'           => 0,
			'linked_pairs'     => 0,
			'draft_pairs'      => 0,
			'linked_pages'     => 0,
			'without_language' => count( $plan->data->unassigned ),
		);

		foreach ( $plan->units as $unit ) {
			$key = $unit['kind'] . ':' . $unit['type'];

			$types[ $key ] ??= array(
				'kind'             => $unit['kind'],
				'type'             => $unit['type'],
				'label'            => Labels::content_type( $unit['kind'], $unit['type'] ),
				'languages'        => array(),
				'groups'           => 0,
				'linked_pairs'     => 0,
				'draft_pairs'      => 0,
				'without_language' => 0,
			);

			foreach ( $unit['members'] as $position => $member ) {
				$published = 'term' === $unit['kind'] || 'publish' === $member['status'];
				$counts    = $types[ $key ]['languages'][ $member['edition'] ] ?? array(
					'items'     => 0,
					'published' => 0,
					'drafts'    => 0,
				);

				++$counts['items'];
				$counts[ $published ? 'published' : 'drafts' ]   += 1;
				$types[ $key ]['languages'][ $member['edition'] ] = $counts;

				++$totals['items'];
				++$totals[ $published ? 'published' : 'drafts' ];

				if ( $unit['group'] > 0 && $position > 0 ) {
					$pair = $published ? 'linked_pairs' : 'draft_pairs';
					++$types[ $key ][ $pair ];
					++$totals[ $pair ];
				}

				if ( $unit['group'] > 0 && $published && 'post' === $unit['kind'] ) {
					++$totals['linked_pages'];
				}
			}//end foreach

			if ( $unit['group'] > 0 ) {
				++$types[ $key ]['groups'];
				++$totals['groups'];
			}
		}//end foreach

		foreach ( $plan->data->unassigned as $object ) {
			$key = $object['kind'] . ':' . $object['type'];

			$types[ $key ] ??= array(
				'kind'             => $object['kind'],
				'type'             => $object['type'],
				'label'            => Labels::content_type( $object['kind'], $object['type'] ),
				'languages'        => array(),
				'groups'           => 0,
				'linked_pairs'     => 0,
				'draft_pairs'      => 0,
				'without_language' => 0,
			);
			++$types[ $key ]['without_language'];
		}

		return array(
			'types'  => array_values( $types ),
			'totals' => $totals,
		);
	}

	/**
	 * The menu locations, and how many of their parts still need writing.
	 *
	 * @param ImportPlan $plan Plan.
	 * @return array{menus:list<array<string,mixed>>,pending:int}
	 */
	private static function menus( ImportPlan $plan ): array {
		$menus   = array();
		$pending = 0;

		foreach ( $plan->menus as $location ) {
			$pending += $location['set_location'] ? 1 : 0;
			$pending += count( array_filter( $location['versions'], static fn ( array $version ): bool => 'link' === $version['action'] ) );
			$menus[]  = array(
				'location'       => $location['location'],
				'location_name'  => $location['label'],
				'menu'           => $location['menu'],
				'set_location'   => $location['set_location'],
				'versions'       => $location['versions'],
				'switcher_items' => $location['switchers'],
				'problem'        => $location['problem'],
			);
		}

		return array(
			'menus'   => $menus,
			'pending' => $pending,
		);
	}

	/**
	 * How many texts become site texts and catalogue entries.
	 *
	 * @param ImportPlan $plan Plan.
	 * @return array{counts:array<string,int>,pending:int}
	 */
	private static function strings( ImportPlan $plan ): array {
		$stored  = SiteTexts::stored();
		$pending = 0;
		$kept    = 0;

		foreach ( $plan->site_texts as $text ) {
			$current = $stored->text( $text['edition'], $text['key'] );

			if ( null === $current ) {
				++$pending;
			} elseif ( $current !== $text['text'] ) {
				++$kept;
			}
		}

		$catalogue = new ImportedStrings();
		$states    = $catalogue->states( $plan->strings );

		return array(
			'counts'  => array(
				'site_texts'      => count( $plan->site_texts ),
				'catalogue'       => count( $plan->strings ),
				'site_texts_kept' => $kept,
				'catalogue_kept'  => $states['kept'],
			),
			'pending' => $pending + $states['pending'],
		);
	}

	/**
	 * How many media files give their texts, and how many stay apart.
	 *
	 * @param ImportPlan $plan Plan.
	 * @return array{counts:array<string,int>,pending:int}
	 */
	private static function media( ImportPlan $plan ): array {
		$pending = 0;

		foreach ( $plan->media as $entry ) {
			if ( array() !== ImportedMedia::changes( $entry ) ) {
				++$pending;
			}
		}

		return array(
			'counts'  => array(
				'texts'       => count( $plan->media ),
				'files'       => $plan->media_files,
				'extra_files' => count( $plan->media ),
			),
			'pending' => $pending,
		);
	}

	/**
	 * Sentences for what stays as it is.
	 *
	 * @param ImportPlan            $plan     Plan.
	 * @param array<string,Edition> $editions Editions by Polylang code.
	 * @return list<string>
	 */
	private static function stays_the_same( ImportPlan $plan, array $editions ): array {
		$codes     = array_keys( $editions );
		$live      = array_keys( array_filter( $editions, static fn ( Edition $edition ): bool => $edition->is_live() ) );
		$sentences = array();

		if ( array() === self::address_changes( $plan, $editions ) ) {
			$sentences[] = __( 'Every page and post keeps its address and ID.', 'sitechorus' );
		} else {
			$sentences[] = __( 'Every page, post, category and tag keeps its ID.', 'sitechorus' );
		}

		$sentences[] = __( 'Every menu and menu item keeps its ID.', 'sitechorus' );

		if ( array() !== $codes ) {
			/* translators: %s: Language codes, such as "en and de". */
			$sentences[] = sprintf( __( 'The language codes stay %s, so your theme and snippets that use them keep working.', 'sitechorus' ), wp_sprintf_l( '%l', $codes ) );
		}

		if ( count( $live ) > 1 ) {
			$tags = array_values( array_unique( array_map( static fn ( string $code ): string => $editions[ $code ]->language, $live ) ) );
			/* translators: %s: Language tags, such as "en and de". */
			$sentences[] = sprintf( __( 'The language links for search engines keep their languages: %s.', 'sitechorus' ), wp_sprintf_l( '%l', $tags ) );
		}

		$sentences[] = __( 'Polylang\'s languages, translations, menus and texts stay in the database. Nothing is deleted.', 'sitechorus' );

		return $sentences;
	}

	/**
	 * How long the import takes, and what visitors may notice meanwhile:
	 * pages of the other live languages that are not placed yet may not show.
	 *
	 * @param string   $duration `seconds`, `minute` or `minutes` (`ImportPlan::duration_for()`).
	 * @param string[] $names    Names of the live languages other than the main one.
	 * @phpstan-param list<string> $names
	 * @return string
	 */
	public static function duration_sentence( string $duration, array $names ): string {
		$names = wp_sprintf_l( '%l', $names );

		return match ( $duration ) {
			/* translators: %s: Language names, such as "German and French". */
			'seconds' => sprintf( __( 'The import takes a few seconds. During it, some %s pages may not show yet.', 'sitechorus' ), $names ),
			/* translators: %s: Language names, such as "German and French". */
			'minute'  => sprintf( __( 'The import takes about a minute. During it, some %s pages may not show yet.', 'sitechorus' ), $names ),
			/* translators: %s: Language names, such as "German and French". */
			default   => sprintf( __( 'The import takes a few minutes. During it, some %s pages may not show yet.', 'sitechorus' ), $names ),
		};
	}

	/**
	 * Objects a report's import works through: every item with a language
	 * and every item without one.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return int
	 */
	public static function object_count( array $report ): int {
		$totals = is_array( $report['content']['totals'] ?? null ) ? $report['content']['totals'] : array();

		return (int) ( $totals['items'] ?? 0 ) + (int) ( $totals['without_language'] ?? 0 );
	}

	/**
	 * Sentences for every difference, addresses that change included.
	 *
	 * @param ImportPlan            $plan     Plan.
	 * @param array<string,Edition> $editions Editions by Polylang code.
	 * @param array<string,mixed>   $content  Content counts.
	 * @param bool                  $nothing  Whether there is nothing to import.
	 * @param int                   $repairs  Objects with two languages the import leaves one.
	 * @return list<string>
	 */
	private static function changes( ImportPlan $plan, array $editions, array $content, bool $nothing, int $repairs = 0 ): array {
		if ( $nothing ) {
			return array( __( 'Nothing to import; everything matches.', 'sitechorus' ) );
		}

		$sentences = array();
		$data      = $plan->data;

		if ( $plan->polylang_active ) {
			$sentences[] = __( 'Polylang will be switched off first: while both plugins are active, both would change addresses and which content pages list.', 'sitechorus' );
		}

		$tags = array();

		foreach ( $editions as $code => $edition ) {
			$before = $data->languages[ $code ]->polylang_tag();

			if ( '' !== $before && $before !== $edition->language ) {
				/* translators: 1: Old language tag, such as "en-US", 2: New language tag, such as "en". */
				$tags[] = sprintf( __( '%1$s becomes %2$s', 'sitechorus' ), $before, $edition->language );
			}
		}

		if ( array() !== $tags ) {
			/* translators: %s: Changes, such as "en-US becomes en and de-DE becomes de". */
			$sentences[] = sprintf( __( 'Pages tell browsers their language with the short code: %s. The language links for search engines stay as they are.', 'sitechorus' ), wp_sprintf_l( '%l', $tags ) );
		}

		$others = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => $edition->id !== $plan->main ) );
		$main   = $editions[ $plan->main ] ?? null;

		if ( null !== $main ) {
			foreach ( $others as $other ) {
				$sentences[] = Labels::content_policy_text( $other->content_policy, $other->name, $main->name );
			}
		}

		$live = array_values( array_map( static fn ( Edition $edition ): string => $edition->name, array_filter( $others, static fn ( Edition $edition ): bool => $edition->is_live() ) ) );

		if ( array() !== $live ) {
			$sentences[] = self::duration_sentence( $plan->duration(), $live );
		}

		foreach ( $editions as $edition ) {
			if ( ! $edition->is_live() ) {
				/* translators: %s: Language name. */
				$sentences[] = sprintf( __( '%s stays hidden, as it is inactive in Polylang: only people who work on translations see it.', 'sitechorus' ), $edition->name );
			}
		}

		if ( $content['totals']['linked_pairs'] + $content['totals']['draft_pairs'] > 0 ) {
			$sentences[] = __( 'Linked translations start as "Not checked yet". SiteChorus does not update them until a person checks them.', 'sitechorus' );
		}

		if ( $content['totals']['drafts'] > 0 ) {
			/* translators: %s: Number of drafts. */
			$sentences[] = sprintf( _n( '%s draft stays a draft and is not counted as translated.', '%s drafts stay drafts and are not counted as translated.', $content['totals']['drafts'], 'sitechorus' ), number_format_i18n( $content['totals']['drafts'] ) );
		}

		if ( null !== $plan->rename ) {
			/* translators: 1: New language ID, 2: Current language ID. */
			$sentences[] = sprintf( __( 'The main language\'s ID in SiteChorus becomes %1$s (it is %2$s now), Polylang\'s code for it.', 'sitechorus' ), $plan->rename['to'], $plan->rename['from'] );
		}

		if ( $repairs > 0 ) {
			/* translators: %s: Number of pages, posts, categories and tags. */
			$sentences[] = sprintf( _n( '%s item has two languages. The import leaves it only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', '%s items have two languages. The import leaves each only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $repairs, 'sitechorus' ), number_format_i18n( $repairs ) );
		}

		if ( $content['totals']['without_language'] > 0 && null !== $main ) {
			/* translators: 1: Number of pages, posts, categories and tags, 2: Main language name. */
			$sentences[] = sprintf( _n( '%1$s item without a language in Polylang belongs to %2$s, as new content does.', '%1$s items without a language in Polylang belong to %2$s, as new content does.', $content['totals']['without_language'], 'sitechorus' ), number_format_i18n( $content['totals']['without_language'] ), $main->name );
		}

		$types = array_merge(
			array_map( static fn ( string $type ): string => Labels::content_type( 'post', $type ), $plan->post_types ),
			array_map( static fn ( string $type ): string => Labels::content_type( 'term', $type ), $plan->taxonomies )
		);

		if ( array() !== $types ) {
			/* translators: %s: Content types, such as "Products and Brands". */
			$sentences[] = sprintf( __( 'SiteChorus translates %s from now on, as Polylang did.', 'sitechorus' ), wp_sprintf_l( '%l', $types ) );
		}

		foreach ( self::address_changes( $plan, $editions ) as $sentence ) {
			$sentences[] = $sentence;
		}

		return array_merge( $sentences, self::outside_changes( $plan, self::menus( $plan )['menus'] ) );
	}

	/**
	 * The three changes outside SiteChorus's own data, each when it happens:
	 * Polylang switched off, a menu set at a theme location, the address
	 * rules refreshed.
	 *
	 * @param ImportPlan                $plan  Plan.
	 * @param list<array<string,mixed>> $menus Menu locations.
	 * @return list<string>
	 */
	private static function outside_changes( ImportPlan $plan, array $menus ): array {
		$sentences = array();

		if ( $plan->polylang_active ) {
			$sentences[] = __( 'Polylang is switched off on the Plugins screen.', 'sitechorus' );
		}

		foreach ( $menus as $menu ) {
			if ( true === $menu['set_location'] ) {
				/* translators: 1: Menu name, 2: Theme location name, such as "Primary menu". */
				$sentences[] = sprintf( __( 'The menu "%1$s" is placed at the theme location "%2$s", where another menu is now.', 'sitechorus' ), self::menu_name( (int) $menu['menu'] ), (string) $menu['location_name'] );
			}
		}

		$sentences[] = __( 'WordPress\'s address rules are refreshed after the import.', 'sitechorus' );

		return $sentences;
	}

	/**
	 * Sentences for the addresses that change.
	 *
	 * @param ImportPlan            $plan     Plan.
	 * @param array<string,Edition> $editions Editions by Polylang code.
	 * @return list<string>
	 */
	private static function address_changes( ImportPlan $plan, array $editions ): array {
		$data      = $plan->data;
		$sentences = array();

		foreach ( $editions as $code => $edition ) {
			$language = $data->languages[ $code ];
			$prefix   = EditionAddress::PREFIX === $edition->address->mode ? '/' . $edition->address->prefix . '/' : '';

			if ( PolylangData::MODE_CONTENT === $data->mode() && '' !== $prefix ) {
				$sentences[] = sprintf(
					/* translators: 1: Language name, 2: Address prefix, such as "/de/", 3: Language code. */
					__( 'Addresses that change: %1$s pages and posts move to addresses under %2$s. Links with ?lang=%3$s keep working.', 'sitechorus' ),
					$edition->name,
					$prefix,
					$language->slug
				);
			} elseif ( PolylangData::MODE_DIRECTORY === $data->mode() && ! $data->flag( 'rewrite' ) && '' !== $prefix ) {
				$sentences[] = sprintf(
					/* translators: 1: Language name, 2: Old address, such as "/language/de/", 3: New address, such as "/de/". */
					__( 'Addresses that change: %1$s moves from %2$s to %3$s.', 'sitechorus' ),
					$edition->name,
					'/language/' . $language->slug . '/',
					$prefix
				);
			}
		}//end foreach

		return $sentences;
	}

	/**
	 * Sentences for what has no SiteChorus equivalent.
	 *
	 * @param ImportPlan        $plan  Plan.
	 * @param array<string,int> $media Media counts.
	 * @return list<string>
	 */
	private static function not_taken_over( ImportPlan $plan, array $media ): array {
		$data      = $plan->data;
		$sentences = array();

		if ( $data->flag( 'browser' ) ) {
			$sentences[] = __( 'Polylang sends visitors to their browser\'s language. SiteChorus never redirects by browser language; it can suggest the visitor\'s language instead (Settings → Addresses).', 'sitechorus' );
		}

		$sync = array_map( array( self::class, 'sync_label' ), $data->names( 'sync' ) );

		if ( array() !== $sync ) {
			/* translators: %s: What Polylang keeps the same between translations, such as "categories and tags and the page order". */
			$sentences[] = sprintf( __( 'Polylang keeps %s the same between translations. SiteChorus does not keep them in step; its rules apply when a person copies a page into another language.', 'sitechorus' ), wp_sprintf_l( '%l', $sync ) );
		}

		foreach ( $plan->other_themes as $theme ) {
			/* translators: %s: Theme folder name. */
			$sentences[] = sprintf( __( 'The menus Polylang keeps for the theme "%s" are not taken over; only the active theme\'s are.', 'sitechorus' ), $theme );
		}

		foreach ( $plan->menus as $menu ) {
			if ( 'no_main_menu' === $menu['problem'] ) {
				/* translators: %s: Theme location name. */
				$sentences[] = sprintf( __( 'Polylang has no menu in the default language at "%s", so its other menus there are not taken over.', 'sitechorus' ), $menu['label'] );
			}

			foreach ( $menu['versions'] as $version ) {
				if ( in_array( $version['action'], array( 'version_differs', 'menu_is_version', 'menu_missing' ), true ) ) {
					/* translators: 1: Language name, 2: Theme location name. */
					$sentences[] = sprintf( __( 'The %1$s menu at "%2$s" is not taken over: SiteChorus already has another menu for it there, or the menu is gone.', 'sitechorus' ), self::language_name( $version['edition'] ), $menu['label'] );
				}
			}
		}

		if ( $media['extra_files'] > 0 ) {
			/* translators: %s: Number of media files. */
			$sentences[] = sprintf( _n( 'SiteChorus gives media files no language: %s translated media file gives its texts to the original file and stays in the media library as it is.', 'SiteChorus gives media files no language: %s translated media files give their texts to the original files and stay in the media library as they are.', $media['extra_files'], 'sitechorus' ), number_format_i18n( $media['extra_files'] ) );
		} elseif ( $media['files'] > 0 ) {
			/* translators: %s: Number of media files. */
			$sentences[] = sprintf( _n( 'SiteChorus gives media files no language: %s media file stays in the media library as it is.', 'SiteChorus gives media files no language: %s media files stay in the media library as they are.', $media['files'], 'sitechorus' ), number_format_i18n( $media['files'] ) );
		}

		if ( array() !== $plan->unregistered ) {
			/* translators: %s: Names of post types or taxonomies. */
			$sentences[] = sprintf( __( 'Content of %s is not taken over: no active theme or plugin provides it now.', 'sitechorus' ), wp_sprintf_l( '%l', $plan->unregistered ) );
		}

		$extras = array();

		foreach ( $data->extras as $kind => $count ) {
			$extras[] = self::extra_label( $kind, $count );
		}

		if ( array() !== $extras ) {
			/* translators: %s: List of things, such as "the Polylang setting "media" and 3 Polylang fields "_pll_duplicate"". */
			$sentences[] = sprintf( __( 'Polylang Pro and add-ons stored data SiteChorus has no use for, which is not taken over: %s.', 'sitechorus' ), wp_sprintf_l( '%l', $extras ) );
		}

		return $sentences;
	}

	/**
	 * What one synchronised setting of Polylang keeps in step.
	 *
	 * @param string $key Setting value, such as `taxonomies`.
	 * @return string
	 */
	private static function sync_label( string $key ): string {
		return match ( $key ) {
			'taxonomies'     => __( 'categories and tags', 'sitechorus' ),
			'post_meta'      => __( 'custom fields', 'sitechorus' ),
			'comment_status' => __( 'whether comments are open', 'sitechorus' ),
			'ping_status'    => __( 'whether pings are allowed', 'sitechorus' ),
			'sticky_posts'   => __( 'sticky posts', 'sitechorus' ),
			'post_date'      => __( 'publication dates', 'sitechorus' ),
			'post_format'    => __( 'post formats', 'sitechorus' ),
			'post_parent'    => __( 'parent pages', 'sitechorus' ),
			'_wp_page_template' => __( 'page templates', 'sitechorus' ),
			'menu_order'     => __( 'the page order', 'sitechorus' ),
			'_thumbnail_id'  => __( 'featured images', 'sitechorus' ),
			default          => $key,
		};
	}

	/**
	 * What an add-on's data is, for the list of what is not taken over.
	 *
	 * @param string $kind  Kind from `PolylangReader`.
	 * @param int    $count How many.
	 * @return string
	 */
	private static function extra_label( string $kind, int $count ): string {
		$parts = explode( ':', $kind, 2 );
		$name  = $parts[1] ?? '';

		return match ( $parts[0] ) {
			/* translators: %s: Setting name. */
			'settings'        => sprintf( __( 'the Polylang setting "%s"', 'sitechorus' ), $name ),
			/* translators: 1: Number of languages, 2: Field name. */
			'language_fields' => sprintf( _n( 'the field "%2$s" of %1$s language', 'the field "%2$s" of %1$s languages', $count, 'sitechorus' ), number_format_i18n( $count ), $name ),
			'woocommerce'     => __( 'the settings of Polylang for WooCommerce', 'sitechorus' ),
			/* translators: 1: Number of fields, 2: Field name. */
			'post_fields'     => sprintf( _n( '%1$s field "%2$s" on pages, posts or other content', '%1$s fields "%2$s" on pages, posts or other content', $count, 'sitechorus' ), number_format_i18n( $count ), $name ),
			/* translators: 1: Number of fields, 2: Field name. */
			default           => sprintf( _n( '%1$s field "%2$s" on categories, tags or menus', '%1$s fields "%2$s" on categories, tags or menus', $count, 'sitechorus' ), number_format_i18n( $count ), $name ),
		};
	}

	/**
	 * The name of a language by its ID.
	 *
	 * @param string $id Edition ID.
	 * @return string
	 */
	private static function language_name( string $id ): string {
		$edition = ( new EditionRegistry() )->find( $id );

		return null === $edition ? ( '' === $id ? __( 'no language', 'sitechorus' ) : $id ) : $edition->name;
	}

	/**
	 * A menu's name, or its ID when it is gone.
	 *
	 * @param int $menu Menu term ID.
	 * @return string
	 */
	private static function menu_name( int $menu ): string {
		$term = $menu > 0 ? get_term( $menu, MenuVersions::TAXONOMY ) : null;

		/* translators: %d: Menu ID. */
		return $term instanceof WP_Term ? $term->name : sprintf( __( 'menu %d', 'sitechorus' ), $menu );
	}
}
