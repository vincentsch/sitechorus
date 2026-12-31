<?php
/**
 * The offer to translate a language again after its instructions changed.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\Settings;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Sync\InstructionsFingerprint;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\WordCounts;
use WP_Post;

/**
 * When a saved change of the settings alters what a language's sources get
 * and the language has translations with a baseline,
 * `Settings\SettingsService::update()` records an offer to translate the
 * language again, in the option `sitechorus_translate_again_offers` (not
 * autoloaded): `{ "<edition>": { "at": "<ISO 8601 UTC>", "by": <user ID or
 * null>, "sources": [ "<edition>", ... ], "causes": [ "notes", "glossary",
 * "market" ] } }`. `causes` says what changed (`causes()`): the lines of
 * the language's translation notes, the glossary entries of one of its
 * pairs, or, recorded by `Editions\EditionService`, its market details
 * where they change its lines; a later change adds its own. An offer
 * stored before causes were kept has none, and its sentence names all
 * three (`sentence()`). What a source gets is the
 * fingerprint reuse compares (`Sync\InstructionsFingerprint::today()`): the
 * lines of the target language's notes and the glossary entries of the
 * pair, read per pair of languages (`changes()`): from the main language
 * into every other language, and from another language into any language,
 * the main one included, where translations with originals in that
 * language exist. `sources` are the languages of the originals whose
 * translations the change concerns; an offer without them, as offers
 * stored before had it, concerns every translation of the language. A
 * newer change takes the offer's time and person and joins its
 * languages; the plugin's own update records nothing. Both calls of
 * `PATCH /settings` name the languages whose instructions change
 * (`notes_changed`, the target languages of `changes()`, the main one
 * included) and say what the change leads to (`change_sentence()`); only
 * the real call records offers.
 *
 * The offer is a Needs attention row (`notes_changed`, for people who may
 * translate) and a notice in the language page's "Translation notes" card.
 * Its count and words are what the run translates again: translations
 * with a baseline whose originals are published and in one of its
 * languages, with the originals' word counts, and the credits UnSpar's
 * stored rate gives, when it is known and every count is finished. Where
 * one of those translations has parts edited by hand, which the run
 * keeps, its words and credits are the most it can take ("Up to about"). Adapted versions, which no run
 * writes, count nowhere here. Whether one run can take them counts
 * what the run selects: every version whose original is published, also
 * those not checked yet, which the run then skips. Its action selects only
 * those originals (the filter `source_edition`). Reading it contacts no
 * source. It costs the option and, when an offer exists, one query for the
 * translations of every language with an offer (`facts_of()`), plus
 * UnSpar's stored connection for the credits when nothing read it yet, and
 * the first count of an original the background count has not reached
 * yet, which is stored (`Sync\WordCounts::parts_of()`), for at most about
 * two seconds of segmenting (`facts_of()`). It
 * goes when a person chooses Not now (`dismiss()`), when a run that
 * translates again into the language starts, or when the language is
 * deleted.
 *
 * @phpstan-type Offer array{at:string,by:int|null,sources:list<string>|null,causes:list<string>}
 * @phpstan-type Facts array{pages:int,words:int,credits:int|null,selection?:int,types?:array<string,int>,edited?:bool,estimated?:bool}
 * @phpstan-type Action array{label:string,url:string,api:string|null}
 */
final class TranslateAgainOffers {

	public const OPTION = 'sitechorus_translate_again_offers';

	/**
	 * What changed: the lines of the language's translation notes.
	 */
	public const CAUSE_NOTES = 'notes';

	/**
	 * What changed: the glossary entries of one of the language's pairs.
	 */
	public const CAUSE_GLOSSARY = 'glossary';

	/**
	 * What changed: the language's market details, where they change its lines.
	 */
	public const CAUSE_MARKET = 'market';

	/**
	 * The causes in the order sentences name them.
	 */
	private const CAUSES = array( self::CAUSE_NOTES, self::CAUSE_GLOSSARY, self::CAUSE_MARKET );

	/**
	 * The Activity kind of a dismissed offer.
	 */
	public const DISMISSED = 'translate_again_offer_dismissed';

	/**
	 * Seconds one read of the facts may spend segmenting originals the
	 * background count has not reached yet (`facts_of()`); the filter
	 * `sitechorus_word_count_budget` changes it.
	 */
	public const SEGMENTING_BUDGET = 2.0;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Create the service.
	 *
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 * @param EditionRegistry|null $editions Editions.
	 */
	public function __construct( ?Policy $policy = null, ?ActivityLog $activity = null, ?EditionRegistry $editions = null ) {
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
		$this->editions = $editions ?? new EditionRegistry();
	}

	/**
	 * The offers, by edition ID.
	 *
	 * @return array<string,Offer>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$offers = array();

		foreach ( is_array( $stored ) ? $stored : array() as $edition => $offer ) {
			if ( is_string( $edition ) && is_array( $offer ) && is_string( $offer['at'] ?? null ) && false !== strtotime( $offer['at'] ) ) {
				$sources = is_array( $offer['sources'] ?? null ) ? array_values( array_filter( $offer['sources'], 'is_string' ) ) : null;

				$offers[ $edition ] = array(
					'at'      => $offer['at'],
					'by'      => is_int( $offer['by'] ?? null ) && $offer['by'] > 0 ? $offer['by'] : null,
					'sources' => $sources,
					'causes'  => is_array( $offer['causes'] ?? null ) ? array_values( array_intersect( self::CAUSES, $offer['causes'] ) ) : array(),
				);
			}
		}

		return $offers;
	}

	/**
	 * The offer of a language, null when there is none.
	 *
	 * @param string $edition Edition ID.
	 * @return Offer|null
	 */
	public static function of( string $edition ): ?array {
		return self::all()[ $edition ] ?? null;
	}

	/**
	 * Record an offer for a language. A newer change takes an earlier
	 * offer's time and person and joins its languages (`joined()`) and its
	 * causes (`joined_causes()`).
	 *
	 * @param string            $edition Edition ID.
	 * @param int|null          $by      Who changed the notes, null for SiteChorus or the command line.
	 * @param string[]          $causes  What changed: `notes`, `glossary` or `market`.
	 * @phpstan-param list<string> $causes
	 * @param list<string>|null $sources Languages of the originals whose translations the change concerns; null for every translation.
	 */
	public static function record( string $edition, ?int $by, array $causes, ?array $sources = null ): void {
		$offers             = self::all();
		$offers[ $edition ] = array(
			'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'by'      => null !== $by && $by > 0 ? $by : null,
			'sources' => self::joined( $edition, $sources ),
			'causes'  => self::joined_causes( $edition, $causes ),
		);
		ksort( $offers );

		update_option( self::OPTION, $offers, false );
	}

	/**
	 * The languages of an offer once a change joins it: those of the
	 * change and those of the language's offer, in display order. Null,
	 * every translation of the language, when either concerns every one.
	 *
	 * @param string            $edition Edition ID.
	 * @param list<string>|null $sources Languages of the change.
	 * @return list<string>|null
	 */
	private static function joined( string $edition, ?array $sources ): ?array {
		$offer = self::of( $edition );

		if ( null === $sources || ( null !== $offer && null === $offer['sources'] ) ) {
			return null;
		}

		$all = array_merge( null === $offer ? array() : (array) $offer['sources'], $sources );
		$ids = array_map( static fn ( Edition $known ): string => $known->id, ( new EditionRegistry() )->all() );

		// Languages deleted since stay out; the others keep the display order.
		return array_values( array_intersect( $ids, $all ) );
	}

	/**
	 * The causes of an offer once a change joins it: those of the change
	 * and those of the language's offer, in the order sentences name them.
	 * An offer stored before causes were kept stays without them, so its
	 * sentence still names every cause it may have had.
	 *
	 * @param string   $edition Edition ID.
	 * @param string[] $causes  Causes of the change.
	 * @phpstan-param list<string> $causes
	 * @return list<string>
	 */
	private static function joined_causes( string $edition, array $causes ): array {
		$offer = self::of( $edition );

		if ( null !== $offer && array() === $offer['causes'] ) {
			return array();
		}

		return array_values( array_intersect( self::CAUSES, array_merge( null === $offer ? array() : $offer['causes'], $causes ) ) );
	}

	/**
	 * Forget who changed the notes of the offers one person caused; the
	 * offers stay.
	 *
	 * @param int $user_id User ID.
	 * @return int Offers changed.
	 */
	public static function forget_person( int $user_id ): int {
		$offers  = self::all();
		$changed = 0;

		foreach ( $offers as $edition => $offer ) {
			if ( $user_id === $offer['by'] ) {
				$offers[ $edition ]['by'] = null;
				++$changed;
			}
		}

		if ( $changed > 0 ) {
			update_option( self::OPTION, $offers, false );
		}

		return $changed;
	}

	/**
	 * Remove a language's offer; the option goes with the last one.
	 *
	 * @param string $edition Edition ID.
	 * @return bool Whether there was one.
	 */
	public static function forget( string $edition ): bool {
		$offers = self::all();

		if ( ! isset( $offers[ $edition ] ) ) {
			return false;
		}

		unset( $offers[ $edition ] );

		if ( array() === $offers ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $offers, false );
		}

		return true;
	}

	/**
	 * What a change of the settings gives other instructions: by target
	 * language, the languages of the originals whose sources get another
	 * fingerprint (`InstructionsFingerprint::today()`, the lines of the
	 * target's notes and the glossary entries of the pair), both in display
	 * order. Each pair from the main language into another language is
	 * compared, and each pair from another language into any language, the
	 * main one included, that has translations. Both calls of
	 * `PATCH /settings` read it; nothing is recorded. One query.
	 *
	 * @param Settings $before Settings before.
	 * @param Settings $after  Settings after.
	 * @return array<string,list<string>>
	 */
	public function changes( Settings $before, Settings $after ): array {
		$main    = $this->editions->main();
		$all     = $this->editions->all();
		$reached = self::translated_pairs();
		$changes = array();

		foreach ( $all as $target ) {
			foreach ( $all as $source ) {
				$compared = $source->id !== $target->id && ( $source->id === $main->id || isset( $reached[ $source->id . '|' . $target->id ] ) );

				if ( $compared && InstructionsFingerprint::today( $before, $source, $target, $main->id ) !== InstructionsFingerprint::today( $after, $source, $target, $main->id ) ) {
					$changes[ $target->id ][] = $source->id;
				}
			}
		}

		return $changes;
	}

	/**
	 * The languages whose sources get other instructions after a change of
	 * the settings, by edition ID in display order: the target languages of
	 * `changes()`, the main language too when translations into it reach it.
	 *
	 * @param Settings $before Settings before.
	 * @param Settings $after  Settings after.
	 * @return list<string>
	 */
	public function changed_languages( Settings $before, Settings $after ): array {
		return array_keys( $this->changes( $before, $after ) );
	}

	/**
	 * What a change of the settings changed for each language of
	 * `changes()`: `notes` when the lines of its notes differ, `glossary`
	 * when the glossary entries of one of its pairs differ, compared as the
	 * fingerprint compares them, so a change that gives a language other
	 * lines but the same glossary entries names only its notes. Nothing is
	 * read from the database.
	 *
	 * @param Settings                   $before  Settings before.
	 * @param Settings                   $after   Settings after.
	 * @param array<string,list<string>> $changes By target language, the languages of the originals concerned, as `changes()` returns them.
	 * @return array<string,list<string>>
	 */
	public function causes( Settings $before, Settings $after, array $changes ): array {
		$main   = $this->editions->main()->id;
		$causes = array();

		foreach ( $changes as $target => $sources ) {
			$edition = $this->editions->find( (string) $target );

			if ( null === $edition ) {
				continue;
			}

			$lines    = static fn ( Settings $settings ): string => InstructionsFingerprint::of( TranslationNotes::lines( $settings->translation_note( $edition->id ), $edition ), array() );
			$glossary = static fn ( Settings $settings, string $source ): string => InstructionsFingerprint::of( array(), SegmentBatch::glossary( $settings, $source, $edition->id, $main ) );
			$found    = $lines( $before ) !== $lines( $after ) ? array( self::CAUSE_NOTES ) : array();

			foreach ( $sources as $source ) {
				if ( $glossary( $before, $source ) !== $glossary( $after, $source ) ) {
					$found[] = self::CAUSE_GLOSSARY;
					break;
				}
			}

			$causes[ $edition->id ] = $found;
		}

		return $causes;
	}

	/**
	 * The pairs of languages that have translations: the language of an
	 * original and the language of a translation in its group, as
	 * `<original>|<translation>`. Adapted versions, which no run writes, make
	 * no pair. One query on SiteChorus's own index.
	 *
	 * @return array<string,true>
	 */
	private static function translated_pairs(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index, once per change of the notes or the glossary.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT o.edition AS source, t.edition AS target FROM %i AS t INNER JOIN %i AS o ON o.object_type = t.object_type AND o.group_id = t.group_id AND o.role = %s WHERE t.group_id <> %s AND t.role = %s AND t.edition <> o.edition', ( new IndexTable() )->name(), ( new IndexTable() )->name(), GroupMeta::ROLE_ORIGINAL, '', GroupMeta::ROLE_TRANSLATION ), ARRAY_A );
		$pairs = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pairs[ $row['source'] . '|' . $row['target'] ] = true;
		}

		return $pairs;
	}

	/**
	 * Record an offer for each language a saved change gave other
	 * instructions (`changes()`), when it has translations with a baseline.
	 * An offer the language has already is joined.
	 *
	 * @param Actor $actor   Who saved the change.
	 * @param array $changes By target language, the languages of the originals concerned; null for every translation of the language, as after a change of its market details.
	 * @phpstan-param array<string,list<string>|null> $changes
	 * @param array $causes  By target language, what changed: `notes` and `glossary` from `causes()`, or `market`.
	 * @phpstan-param array<string,list<string>> $causes
	 * @return list<string> The languages offered.
	 */
	public function record_changes( Actor $actor, array $changes, array $causes ): array {
		$recorded = array();
		$registry = new EditionRegistry();

		foreach ( $changes as $edition => $sources ) {
			// Only a language ID names an offer; a plain list of languages names none.
			if ( ! is_string( $edition ) || null === $registry->find( $edition ) || ! self::has_tracked( $edition ) ) {
				continue;
			}

			self::record( $edition, $actor->user_id > 0 ? $actor->user_id : null, $causes[ $edition ] ?? array(), $sources );
			$recorded[] = $edition;
		}

		return $recorded;
	}

	/**
	 * What a change of the notes or the glossary leads to, for the answer
	 * of `PATCH /settings`: "From now on, English and French pages are
	 * translated with the new instructions. SiteChorus offers to translate
	 * their 415 pages again under Needs attention."; on a dry run "From now
	 * on, English and French pages would be translated with the new
	 * instructions, and SiteChorus would offer to translate their 415 pages
	 * again." The pages are those `facts_of()` counts for the offer the
	 * change leaves (`joined()`), of the languages whose offer Needs
	 * attention shows (one with a page to translate again); the others get
	 * only the first half. Without a language: "No language's translation
	 * instructions change." Reading it costs the query of `facts_of()` when
	 * a language changed, without words, so it segments and stores nothing,
	 * also on a dry run.
	 *
	 * @param array<string,list<string>> $changes By target language, the languages of the originals concerned, as `changes()` returns them.
	 * @param bool                       $dry_run Whether nothing changes yet.
	 * @return string
	 */
	public function change_sentence( array $changes, bool $dry_run ): string {
		$changed = array_values( array_filter( $this->editions->all(), static fn ( Edition $edition ): bool => isset( $changes[ $edition->id ] ) ) );

		if ( array() === $changed ) {
			return __( 'No language\'s translation instructions change.', 'sitechorus' );
		}

		$sources = array();

		foreach ( $changed as $edition ) {
			$sources[ $edition->id ] = self::joined( $edition->id, $changes[ $edition->id ] );
		}

		$facts   = self::facts_of( array_keys( $sources ), $sources, false );
		$offered = array_values( array_filter( $changed, static fn ( Edition $edition ): bool => $facts[ $edition->id ]['pages'] > 0 ) );
		$pages   = array_sum( array_map( static fn ( Edition $edition ): int => $facts[ $edition->id ]['pages'], $offered ) );
		$names   = static fn ( array $editions ): string => wp_sprintf_l( '%l', array_map( static fn ( Edition $edition ): string => $edition->name, $editions ) );

		if ( array() === $offered ) {
			return $dry_run
				/* translators: %s: Language names, such as "English and French". */
				? sprintf( __( 'From now on, %s pages would be translated with the new instructions.', 'sitechorus' ), $names( $changed ) )
				/* translators: %s: Language names, such as "English and French". */
				: sprintf( __( 'From now on, %s pages are translated with the new instructions.', 'sitechorus' ), $names( $changed ) );
		}

		$every = count( $offered ) === count( $changed );

		if ( $dry_run ) {
			return $every
				/* translators: 1: Language names, such as "English and French", 2: Number of pages. */
				? sprintf( _n( 'From now on, %1$s pages would be translated with the new instructions, and SiteChorus would offer to translate their %2$s page again.', 'From now on, %1$s pages would be translated with the new instructions, and SiteChorus would offer to translate their %2$s pages again.', $pages, 'sitechorus' ), $names( $changed ), number_format_i18n( $pages ) )
				/* translators: 1: Language names, such as "English and French", 2: Number of pages, 3: Names of the languages with pages to translate again, such as "English". */
				: sprintf( _n( 'From now on, %1$s pages would be translated with the new instructions, and SiteChorus would offer to translate the %2$s %3$s page again.', 'From now on, %1$s pages would be translated with the new instructions, and SiteChorus would offer to translate the %2$s %3$s pages again.', $pages, 'sitechorus' ), $names( $changed ), number_format_i18n( $pages ), $names( $offered ) );
		}

		/* translators: %s: Language names, such as "English and French". */
		$sentence = sprintf( __( 'From now on, %s pages are translated with the new instructions.', 'sitechorus' ), $names( $changed ) );

		return $sentence . ' ' . ( $every
			/* translators: %s: Number of pages. */
			? sprintf( _n( 'SiteChorus offers to translate their %s page again under Needs attention.', 'SiteChorus offers to translate their %s pages again under Needs attention.', $pages, 'sitechorus' ), number_format_i18n( $pages ) )
			/* translators: 1: Number of pages, 2: Names of the languages with pages to translate again, such as "English". */
			: sprintf( _n( 'SiteChorus offers to translate the %1$s %2$s page again under Needs attention.', 'SiteChorus offers to translate the %1$s %2$s pages again under Needs attention.', $pages, 'sitechorus' ), number_format_i18n( $pages ), $names( $offered ) ) );
	}

	/**
	 * Whether a language has translations with a baseline that runs may
	 * translate again, so adapted versions do not count.
	 *
	 * @param string $edition Edition ID.
	 * @return bool
	 */
	private static function has_tracked( string $edition ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own records table, once per saved change.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i AS r LEFT JOIN %i AS t ON t.object_type = 'post' AND t.object_id = r.target_id WHERE r.edition = %s AND r.baseline_id <> %s AND COALESCE(t.role, '') <> %s LIMIT 1", ( new RecordsTable() )->name(), ( new IndexTable() )->name(), $edition, '', GroupMeta::ROLE_ADAPTATION ) );
	}

	/**
	 * What translating a language again would take: the translations with
	 * a baseline whose originals are published (translatable content, not
	 * site parts), the words of their originals' counts (`_sitechorus_words`,
	 * without the slug, which is never translated again; an original the
	 * background count has not reached yet is counted now and its count
	 * stored, `WordCounts::parts_of()`), the credits at UnSpar's stored
	 * rate when UnSpar is connected and the rate is known, `selection`, the
	 * pairs the run's filter selects and counts toward its limit (every
	 * version whose original is published, also those not checked yet),
	 * and `edited`, whether one of those translations has parts edited or
	 * removed by hand, which the run keeps, so its words are at most these.
	 * A version in the trash counts in none of them, as the run leaves it
	 * alone. With an offer that names the languages of its originals, only
	 * translations of originals in those languages count. One query, and
	 * the first count of each original not counted yet, within the time
	 * `facts_of()` gives it.
	 *
	 * @param string $edition Edition ID.
	 * @return Facts
	 */
	public static function facts( string $edition ): array {
		$sources = self::of( $edition )['sources'] ?? null;

		return self::facts_of( array( $edition ), null === $sources ? array() : array( $edition => $sources ) )[ $edition ];
	}

	/**
	 * The facts of several languages, by edition ID, in one query however
	 * many there are, so Needs attention reads every offer for the cost of
	 * one.
	 *
	 * Originals the background count has not reached yet are segmented
	 * and their counts stored for about two seconds per read
	 * (`SEGMENTING_BUDGET`, filter `sitechorus_word_count_budget`), which
	 * a request makes once: the first Overview after counts went missing
	 * on a large site would otherwise segment thousands of posts and run
	 * out of time. The rest count the words of their raw fields
	 * (`WordCounts::raw_parts_of()`), stored nowhere, so each later read
	 * counts and stores the next ones until every count is stored. That
	 * stand-in can be lower or higher than the parts' count, so a language
	 * whose words include it is `estimated`: its sentence says "About" also
	 * where parts edited by hand stay, because "Up to about" would promise
	 * a most the stand-in cannot give, and it has no credits, because a
	 * page whose text sits in custom fields counts far too low that way.
	 * The credits come back with the finished count.
	 *
	 * @param array $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @param array $sources  By edition ID, the languages of the originals whose translations count; every translation of a language not named here counts.
	 * @phpstan-param array<string,list<string>|null> $sources
	 * @param bool  $words    Whether to count words and credits; without, `words` is 0 and `credits` null, and nothing is segmented or stored.
	 * @return array<string,Facts>
	 */
	public static function facts_of( array $editions, array $sources = array(), bool $words = true ): array {
		global $wpdb;

		$facts = array();

		foreach ( $editions as $edition ) {
			$facts[ $edition ] = array(
				'pages'     => 0,
				'words'     => 0,
				'credits'   => null,
				'selection' => 0,
				'types'     => array(),
				'edited'    => false,
				'estimated' => false,
			);
		}

		if ( array() === $facts ) {
			return $facts;
		}

		$ids          = array_keys( $facts );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );

		// The translations with a baseline whose originals are published, with their originals' words and languages, and every version whose original is published (the run's selection), both without adapted versions. Versions in the trash do not count, as in the run. The language of a translation's original is its group's original's, as the run and its pairs read it, also for one made from another version (an adapted version that became a translation keeps that version as its record's source); a group has one original, so no row counts twice.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One read of SiteChorus's own records and index with their originals, only while an offer exists; $placeholders is one %s per edition, all values are prepared.
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT 1 AS tracked, r.edition AS edition, p.post_type AS type, m.meta_value AS words, r.source_id AS post, COALESCE(so.edition, si.edition, %s) AS source, COALESCE(r.locks, '') NOT IN ('', '[]', '{}') AS kept FROM %i AS r INNER JOIN %i AS p ON p.ID = r.source_id AND p.post_status = 'publish' INNER JOIN %i AS v ON v.ID = r.target_id AND v.post_status <> 'trash' LEFT JOIN %i AS m ON m.post_id = r.source_id AND m.meta_key = %s LEFT JOIN %i AS a ON a.object_type = 'post' AND a.object_id = r.target_id LEFT JOIN %i AS so ON so.object_type = a.object_type AND so.group_id = a.group_id AND so.group_id <> %s AND so.role = %s LEFT JOIN %i AS si ON si.object_type = 'post' AND si.object_id = r.source_id WHERE r.edition IN ({$placeholders}) AND r.baseline_id <> %s AND COALESCE(a.role, '') <> %s UNION ALL SELECT 0 AS tracked, t.edition AS edition, o.post_type AS type, NULL AS words, 0 AS post, s.edition AS source, 0 AS kept FROM %i AS t INNER JOIN %i AS s ON s.object_type = t.object_type AND s.group_id = t.group_id AND s.role = %s AND s.edition <> t.edition INNER JOIN %i AS o ON o.ID = s.object_id AND o.post_status = 'publish' INNER JOIN %i AS w ON w.ID = t.object_id AND w.post_status <> 'trash' WHERE t.object_type = 'post' AND t.group_id <> '' AND t.role = %s AND t.edition IN ({$placeholders})", ...array_merge( array( ( new EditionRegistry() )->main()->id, ( new RecordsTable() )->name(), $wpdb->posts, $wpdb->posts, $wpdb->postmeta, WordCounts::META, ( new IndexTable() )->name(), ( new IndexTable() )->name(), '', GroupMeta::ROLE_ORIGINAL, ( new IndexTable() )->name() ), array_map( 'strval', $ids ), array( '', GroupMeta::ROLE_ADAPTATION, ( new IndexTable() )->name(), ( new IndexTable() )->name(), GroupMeta::ROLE_ORIGINAL, $wpdb->posts, $wpdb->posts, GroupMeta::ROLE_TRANSLATION ), array_map( 'strval', $ids ) ) ), ARRAY_A );
		$types     = ( new TranslatableTypes() )->post_types();
		$uncounted = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$edition = (string) $row['edition'];
			$type    = (string) $row['type'];
			$only    = $sources[ $edition ] ?? null;

			// Runs translate only translatable content, so the offer counts nothing else; an offer that names its originals' languages counts only theirs.
			if ( ! isset( $facts[ $edition ] ) || ! TranslatableTypes::counts_as_content( $type ) || ! in_array( $type, $types, true ) || ( null !== $only && ! in_array( (string) $row['source'], $only, true ) ) ) {
				continue;
			}

			if ( '1' !== (string) $row['tracked'] ) {
				++$facts[ $edition ]['selection'];
				continue;
			}

			++$facts[ $edition ]['pages'];
			$facts[ $edition ]['types'][ $type ] = ( $facts[ $edition ]['types'][ $type ] ?? 0 ) + 1;
			$facts[ $edition ]['edited']         = $facts[ $edition ]['edited'] || '1' === (string) $row['kept'];
			$stored                              = maybe_unserialize( (string) $row['words'] );

			if ( ! $words ) {
				continue;
			}

			if ( is_array( $stored ) && isset( $stored['words'] ) ) {
				$facts[ $edition ]['words'] += (int) $stored['words'];
			} else {
				$uncounted[ (int) $row['post'] ][] = $edition;
			}
		}//end foreach

		if ( ! $words ) {
			return $facts;
		}

		// Originals the background count has not reached yet: their parts counted now, as the run's estimate counts what it sends, and stored, so the next reader segments nothing; once the time for it is used up, the rest count their raw fields.
		if ( array() !== $uncounted ) {
			_prime_post_caches( array_keys( $uncounted ), false, true );

			/**
			 * Filters the seconds one read of the "Translate again" offers may spend counting the words of originals the background count has not reached yet.
			 *
			 * @param float $budget Seconds, 2 by default.
			 */
			$budget = (float) apply_filters( 'sitechorus_word_count_budget', self::SEGMENTING_BUDGET );
			$start  = microtime( true );

			foreach ( $uncounted as $post_id => $languages ) {
				$post      = get_post( $post_id );
				$count     = 0;
				$estimated = false;

				if ( $post instanceof WP_Post ) {
					$estimated = microtime( true ) - $start >= $budget;
					$count     = $estimated ? WordCounts::raw_parts_of( $post ) : WordCounts::parts_of( $post );
				}

				foreach ( $languages as $edition ) {
					if ( isset( $facts[ $edition ] ) ) {
						$facts[ $edition ]['words']    += $count;
						$facts[ $edition ]['estimated'] = $facts[ $edition ]['estimated'] || $estimated;
					}
				}
			}
		}//end if

		$unspar = null;

		foreach ( $facts as $edition => $one ) {
			// A stand-in count can be far too low where text sits in custom fields, so the credits wait for the finished count.
			if ( $one['words'] < 1 || $one['estimated'] ) {
				continue;
			}

			// UnSpar's stored connection is read once, for the first language with words.
			$unspar ??= UnSparSource::readiness( new Connection() )->ready ? new UnSparSource() : false;

			if ( $unspar instanceof UnSparSource ) {
				$credits                      = $unspar->approximate_credits( $one['words'] );
				$facts[ $edition ]['credits'] = null === $credits ? null : max( 1, $credits );
			}
		}

		return $facts;
	}

	/**
	 * The offer in a sentence: "The translation notes for German changed on
	 * 15 December. 2 pages were translated before that. Translate them
	 * again? About 14 words." It opens with what changed (`opening()`).
	 * With UnSpar connected, its price: "About 366,000 words, about 370
	 * credits with UnSpar." Pages and posts are counted in their own words,
	 * as every count of what is translated (`JobView::count_phrase()`).
	 * Above the 500 items of a run, it adds where to choose them.
	 *
	 * @param Edition $edition The language.
	 * @param array   $offer   Its offer.
	 * @phpstan-param Offer $offer
	 * @param array   $facts   What translating it again takes.
	 * @phpstan-param Facts $facts
	 * @return string
	 */
	public static function sentence( Edition $edition, array $offer, array $facts ): string {
		$when     = strtotime( $offer['at'] );
		$date     = (string) wp_date( 'j F', false === $when ? time() : $when );
		$pages    = $facts['pages'];
		$words    = Labels::rounded( $facts['words'] );
		$sentence = self::opening( $edition, $offer['causes'], $date );

		/* translators: %s: Pages and posts, such as "2 pages" or "1 post and 1 page". */
		$sentence .= ' ' . sprintf( _n( '%s was translated before that.', '%s were translated before that.', $pages, 'sitechorus' ), JobView::count_phrase( $pages, 0, JobView::tally( $facts['types'] ?? array() ), array() ) );
		$sentence .= ' ' . _n( 'Translate it again?', 'Translate them again?', $pages, 'sitechorus' );
		$sentence .= ' ' . self::amount_sentence( $words, $facts['credits'], ( $facts['edited'] ?? false ) && ! ( $facts['estimated'] ?? false ) );

		if ( self::too_large( $facts ) && self::on_translations( $edition ) ) {
			/* translators: %s: Most items one run takes, such as "500". */
			$sentence .= ' ' . sprintf( __( 'One run takes at most %s: choose them on Translations.', 'sitechorus' ), number_format_i18n( SelectionResolver::MAX_ITEMS ) );
		}

		return $sentence;
	}

	/**
	 * The words and credits of the offer: "About 14 words.", with UnSpar
	 * connected "About 14 words, about 2 credits with UnSpar."; where parts
	 * edited by hand stay as they are, the most the run takes: "Up to about
	 * 14 words." and "Up to about 14 words, up to about 2 credits with
	 * UnSpar." The words are that most, and the credits are named, only
	 * when every original's parts were counted (`facts_of()`, `estimated`).
	 *
	 * @param int      $words   Words, rounded.
	 * @param int|null $credits Credits with UnSpar, null when unknown.
	 * @param bool     $edited  Whether parts edited by hand stay as they are, and the words are the most the run takes.
	 * @return string
	 */
	private static function amount_sentence( int $words, ?int $credits, bool $edited ): string {
		if ( null === $credits ) {
			return $edited
				/* translators: %s: Number of words, rounded, such as "14" or "366,000". */
				? sprintf( _n( 'Up to about %s word.', 'Up to about %s words.', $words, 'sitechorus' ), number_format_i18n( $words ) )
				/* translators: %s: Number of words, rounded, such as "14" or "366,000". */
				: sprintf( _n( 'About %s word.', 'About %s words.', $words, 'sitechorus' ), number_format_i18n( $words ) );
		}

		return $edited
			/* translators: 1: Number of words, rounded, such as "366,000", 2: Credits, such as "370 credits". */
			? sprintf( _n( 'Up to about %1$s word, up to about %2$s with UnSpar.', 'Up to about %1$s words, up to about %2$s with UnSpar.', $words, 'sitechorus' ), number_format_i18n( $words ), Labels::amount( $credits, 'credits' ) )
			/* translators: 1: Number of words, rounded, such as "366,000", 2: Credits, such as "370 credits". */
			: sprintf( _n( 'About %1$s word, about %2$s with UnSpar.', 'About %1$s words, about %2$s with UnSpar.', $words, 'sitechorus' ), number_format_i18n( $words ), Labels::amount( $credits, 'credits' ) );
	}

	/**
	 * What changed, as the offer's sentence opens: one sentence for each
	 * cause and each pair of causes ("The market details of German changed
	 * on 23 December."), and, for an offer stored before causes were kept,
	 * one that names all three.
	 *
	 * @param Edition  $edition The language.
	 * @param string[] $causes  The offer's causes, in the order sentences name them.
	 * @phpstan-param list<string> $causes
	 * @param string   $date    When, such as "23 December".
	 * @return string
	 */
	private static function opening( Edition $edition, array $causes, string $date ): string {
		switch ( implode( ' ', $causes ) ) {
			case self::CAUSE_NOTES:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'The translation notes for %1$s changed on %2$s.', 'sitechorus' ), $edition->name, $date );
			case self::CAUSE_GLOSSARY:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'The glossary for %1$s changed on %2$s.', 'sitechorus' ), $edition->name, $date );
			case self::CAUSE_MARKET:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'The market details of %1$s changed on %2$s.', 'sitechorus' ), $edition->name, $date );
			case self::CAUSE_NOTES . ' ' . self::CAUSE_GLOSSARY:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'The translation notes and the glossary for %1$s changed on %2$s.', 'sitechorus' ), $edition->name, $date );
			case self::CAUSE_NOTES . ' ' . self::CAUSE_MARKET:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'The translation notes for %1$s and its market details changed on %2$s.', 'sitechorus' ), $edition->name, $date );
			case self::CAUSE_GLOSSARY . ' ' . self::CAUSE_MARKET:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'The glossary for %1$s and its market details changed on %2$s.', 'sitechorus' ), $edition->name, $date );
			case self::CAUSE_NOTES . ' ' . self::CAUSE_GLOSSARY . ' ' . self::CAUSE_MARKET:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'The translation notes, the glossary and the market details for %1$s changed on %2$s.', 'sitechorus' ), $edition->name, $date );
			default:
				/* translators: 1: Language name, such as "German", 2: Date, such as "15 December". */
				return sprintf( __( 'What SiteChorus tells %1$s\'s translation sources changed on %2$s: its translation notes, glossary or market details.', 'sitechorus' ), $edition->name, $date );
		}//end switch
	}

	/**
	 * "Translate again": the Translate dialog with the language's versions
	 * of the offer's originals and "Translate again" ticked, or, above the
	 * 500 items of a run, the Translations screen of the language with the
	 * same filter. The main language has no column on Translations, so its
	 * offer always opens the dialog.
	 *
	 * @param Edition           $edition The language.
	 * @param array             $facts   What translating it again takes.
	 * @phpstan-param Facts $facts
	 * @param list<string>|null $sources The offer's languages of the originals; null for every translation.
	 * @return Action
	 */
	public static function action( Edition $edition, array $facts, ?array $sources = null ): array {
		$filter = array( 'edition' => $edition->id ) + ( null === $sources ? array() : array( 'source_edition' => implode( ',', $sources ) ) );

		if ( self::too_large( $facts ) && self::on_translations( $edition ) ) {
			return array(
				'label' => __( 'Translate again', 'sitechorus' ),
				'url'   => Screens::url( Screens::TRANSLATIONS, $filter ),
				'api'   => 'GET /content?edition=' . $edition->id . '&status=any' . ( null === $sources ? '' : '&source_edition=' . implode( ',', $sources ) ),
			);
		}

		return array(
			'label' => __( 'Translate again', 'sitechorus' ),
			'url'   => self::request( $edition, $sources, 'overview' )->url(),
			'api'   => 'POST /jobs',
		);
	}

	/**
	 * The Translate dialog's request for an offer: every version in the
	 * language of the offer's originals, with "Translate again" ticked.
	 *
	 * @param Edition           $edition The language.
	 * @param list<string>|null $sources The offer's languages of the originals; null for every translation.
	 * @param string            $from    Screen the dialog is opened from.
	 * @return TranslateRequest
	 */
	public static function request( Edition $edition, ?array $sources, string $from ): TranslateRequest {
		$args = array(
			'edition' => $edition->id,
			'from'    => $from,
		);

		if ( null !== $sources ) {
			$args['source_edition'] = implode( ',', $sources );
		}

		return TranslateRequest::from_args( $args, new EditionRegistry() )->with_again( true );
	}

	/**
	 * Whether the Translations screen lists the language's versions: every
	 * language but the main one.
	 *
	 * @param Edition $edition The language.
	 * @return bool
	 */
	private static function on_translations( Edition $edition ): bool {
		return ( new EditionRegistry() )->main()->id !== $edition->id;
	}

	/**
	 * Whether one run cannot take the language: what its filter selects, or
	 * at least the pages it translates again, is more than a run takes.
	 *
	 * @param array $facts What translating it again takes.
	 * @phpstan-param Facts $facts
	 * @return bool
	 */
	private static function too_large( array $facts ): bool {
		return max( $facts['pages'], $facts['selection'] ?? 0 ) > SelectionResolver::MAX_ITEMS;
	}

	/**
	 * "Not now".
	 *
	 * @param Edition $edition The language.
	 * @return Action
	 */
	public static function not_now( Edition $edition ): array {
		return array(
			'label' => __( 'Not now', 'sitechorus' ),
			'url'   => Screens::url( Screens::OVERVIEW ),
			'api'   => 'POST /editions/' . $edition->id . '/dismiss-offer',
		);
	}

	/**
	 * The Needs attention rows of the offers (`notes_changed`), for people
	 * who may translate, in display order of the languages. A language
	 * without a page to translate again has none.
	 *
	 * @param Actor $actor Who reads.
	 * @return list<array{kind:string,sentence:string,object:null,edition:string,action:Action,secondary:Action}>
	 */
	public function attention( Actor $actor ): array {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			return array();
		}

		$offers = self::all();

		if ( array() === $offers ) {
			return array();
		}

		$rows      = array();
		$offered   = array_values( array_filter( $this->editions->all(), static fn ( Edition $edition ): bool => isset( $offers[ $edition->id ] ) ) );
		$all_facts = self::facts_of( array_map( static fn ( Edition $edition ): string => $edition->id, $offered ), array_map( static fn ( array $offer ): ?array => $offer['sources'], $offers ) );

		foreach ( $offered as $edition ) {
			$facts = $all_facts[ $edition->id ];

			if ( $facts['pages'] < 1 ) {
				continue;
			}

			$rows[] = array(
				'kind'      => 'notes_changed',
				'sentence'  => self::sentence( $edition, $offers[ $edition->id ], $facts ),
				'object'    => null,
				'edition'   => $edition->id,
				'action'    => self::action( $edition, $facts, $offers[ $edition->id ]['sources'] ),
				'secondary' => self::not_now( $edition ),
			);
		}

		return $rows;
	}

	/**
	 * "Not now": remove a language's offer, for everyone (`POST
	 * /editions/{id}/dismiss-offer`, `wp sitechorus editions dismiss-offer`,
	 * the Overview and the language's page). Without an offer it changes
	 * nothing and says so.
	 *
	 * @param Actor  $actor   Who dismisses it.
	 * @param string $edition Edition ID.
	 * @param bool   $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,edition:string,summary:list<string>}
	 * @throws \SiteChorus\Support\ServiceError `sitechorus_edition_not_found`, or `sitechorus_forbidden` for people who may not translate.
	 */
	public function dismiss( Actor $actor, string $edition, bool $dry_run = false ): array {
		$this->policy->require_run_translations( $actor );

		$language = $this->editions->get( $edition );
		$offered  = null !== self::of( $language->id );
		$answer   = array(
			'action'  => 'dismiss_offer',
			'dry_run' => $dry_run,
			'changed' => $offered,
			'edition' => $language->id,
			'summary' => array( __( 'Nothing to dismiss.', 'sitechorus' ) ),
		);

		if ( ! $offered ) {
			return $answer;
		}

		$answer['summary'] = array(
			$dry_run
				/* translators: %s: Language name, such as "English". */
				? sprintf( __( 'Remove the offer to translate %s again from Needs attention, for everyone. Its pages can still be translated again from Translations.', 'sitechorus' ), $language->name )
				/* translators: %s: Language name, such as "English". */
				: sprintf( __( 'Removed the offer to translate %s again from Needs attention, for everyone. Its pages can still be translated again from Translations.', 'sitechorus' ), $language->name ),
		);

		if ( $dry_run ) {
			return $answer;
		}

		self::forget( $language->id );

		$this->activity->record(
			$actor,
			self::DISMISSED,
			/* translators: %s: Language name, such as "English". */
			sprintf( __( 'Dismissed the offer to translate %s again.', 'sitechorus' ), $language->name ),
			null,
			$language->id
		);

		return $answer;
	}
}
