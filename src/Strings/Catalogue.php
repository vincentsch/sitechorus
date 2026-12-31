<?php
/**
 * The string catalogue tables.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use SiteChorus\Storage\SchemaManager;
use wpdb;

/**
 * Repository of `sitechorus_strings` (the texts themes, plugins and the
 * site show) and `sitechorus_string_translations` (their translations per
 * edition by people, runs and imports).
 *
 * A text is unique per text domain, context and original (`hash`). Texts
 * whose source no longer has them are kept with their translations; their
 * `last_seen` stays at the last scan that found them. Translations that
 * language packs ship are never stored here.
 *
 * Reads never print a database error: a missing table reads as an empty
 * catalogue.
 */
final class Catalogue {

	public const STRINGS_SUFFIX      = 'strings';
	public const TRANSLATIONS_SUFFIX = 'string_translations';

	/**
	 * Columns and keys of `sitechorus_strings` in dbDelta format.
	 */
	public const STRINGS_DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
domain varchar(191) NOT NULL DEFAULT '',
context text NULL,
original longtext NOT NULL,
plural longtext NULL,
hash char(64) NOT NULL,
source_kind varchar(10) NOT NULL DEFAULT 'theme',
source_slug varchar(191) NOT NULL DEFAULT '',
shown_to_visitors tinyint(1) NOT NULL DEFAULT 1,
first_seen datetime NOT NULL,
last_seen datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY hash (hash),
KEY domain (domain),
KEY source (source_kind, source_slug)";

	/**
	 * Columns and keys of `sitechorus_string_translations` in dbDelta format.
	 */
	public const TRANSLATIONS_DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
string_id bigint(20) unsigned NOT NULL,
edition varchar(32) NOT NULL,
translation longtext NOT NULL,
origin varchar(10) NOT NULL DEFAULT 'person',
updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY string_edition (string_id, edition),
KEY edition (edition)";

	/**
	 * Statuses of the list filter.
	 */
	public const STATUSES = array( 'untranslated', 'translated', 'all' );

	/**
	 * Where texts show, for a list: `visitors` (only texts visitors see) or `all`.
	 */
	public const SHOWN = array( 'visitors', 'all' );

	/**
	 * Most texts written in one statement.
	 */
	private const INSERT_BATCH = 100;

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the repository.
	 *
	 * @param wpdb|null $db Database connection.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Full name of the texts table.
	 *
	 * @return string
	 */
	public function strings_table(): string {
		return $this->db->prefix . SchemaManager::TABLE_PREFIX . self::STRINGS_SUFFIX;
	}

	/**
	 * Full name of the translations table.
	 *
	 * @return string
	 */
	public function translations_table(): string {
		return $this->db->prefix . SchemaManager::TABLE_PREFIX . self::TRANSLATIONS_SUFFIX;
	}

	/**
	 * Add texts a scan found, or mark them seen again. A text keeps its ID
	 * and translations; its source becomes the one that found it now.
	 *
	 * @param array  $texts Texts, unique by key.
	 * @phpstan-param list<FoundText> $texts
	 * @param string $kind  Source kind.
	 * @param string $slug  Source slug.
	 * @param string $seen  Scan time (UTC, MySQL format).
	 * @return array<string,int> Catalogue IDs by key.
	 */
	public function record( array $texts, string $kind, string $slug, string $seen ): array {
		$ids = array();

		foreach ( array_chunk( $texts, self::INSERT_BATCH ) as $batch ) {
			$rows   = array();
			$hashes = array();

			foreach ( $batch as $text ) {
				// The empty plural is the marker for "none", turned into NULL below.
				$rows[]   = (string) $this->db->prepare( '(%s, %s, %s, %s, %s, %s, %s, %d, %s, %s)', $text->domain, $text->context, $text->original, $text->plural ?? '', $text->hash(), $kind, $slug, $text->shown_to_visitors ? 1 : 0, $seen, $seen );
				$hashes[] = (string) $this->db->prepare( '%s', $text->hash() );
			}

			// Every scan decides again whether visitors see a text.
			$insert = (string) $this->db->prepare( 'INSERT INTO %i (domain, context, original, plural, hash, source_kind, source_slug, shown_to_visitors, first_seen, last_seen) VALUES ', $this->strings_table() )
				. implode( ', ', $rows )
				. " ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), source_kind = VALUES(source_kind), source_slug = VALUES(source_slug), shown_to_visitors = VALUES(shown_to_visitors), plural = IF(VALUES(plural) = '', plural, VALUES(plural))";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own catalogue.
			$this->db->query( $insert );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Normalises the marker of the statement above.
			$this->db->query( (string) $this->db->prepare( "UPDATE %i SET plural = NULL WHERE plural = '' AND last_seen = %s", $this->strings_table(), $seen ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the IDs of the rows just written.
			$found = $this->db->get_results( (string) $this->db->prepare( 'SELECT id, hash FROM %i WHERE hash IN ', $this->strings_table() ) . '(' . implode( ', ', $hashes ) . ')', ARRAY_A );

			foreach ( is_array( $found ) ? $found : array() as $row ) {
				$ids[ (string) $row['hash'] ] = (int) $row['id'];
			}
		}//end foreach

		return $ids;
	}

	/**
	 * Texts by their catalogue key, without adding any.
	 *
	 * @param array $hashes Keys (`CatalogueString::hash()`).
	 * @phpstan-param list<string> $hashes
	 * @return array<string,CatalogueString> By key.
	 */
	public function find_by_hash( array $hashes ): array {
		$found = array();

		foreach ( array_chunk( array_values( array_unique( $hashes ) ), self::INSERT_BATCH ) as $batch ) {
			$quoted = implode( ', ', array_map( fn ( string $hash ): string => (string) $this->db->prepare( '%s', $hash ), $batch ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
			$rows = $this->quietly( fn () => $this->db->get_results( (string) $this->db->prepare( 'SELECT * FROM %i WHERE hash IN ', $this->strings_table() ) . '(' . $quoted . ')', ARRAY_A ) );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$entry                          = self::string( $row );
				$found[ (string) $row['hash'] ] = $entry;
			}
		}

		return $found;
	}

	/**
	 * One text.
	 *
	 * @param int $id Catalogue ID.
	 * @return CatalogueString|null
	 */
	public function find( int $id ): ?CatalogueString {
		return $this->find_many( array( $id ) )[ $id ] ?? null;
	}

	/**
	 * Texts by ID.
	 *
	 * @param array $ids Catalogue IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int,CatalogueString>
	 */
	public function find_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
		$rows  = $this->quietly( fn () => $this->db->get_results( (string) $this->db->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->strings_table(), ...$ids ), ARRAY_A ) );
		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entry               = self::string( $row );
			$found[ $entry->id ] = $entry;
		}

		return $found;
	}

	/**
	 * Which of some texts have a translation in an edition.
	 *
	 * @param array  $ids     Catalogue IDs.
	 * @phpstan-param list<int> $ids
	 * @param string $edition Edition ID.
	 * @return array<int,true> The IDs that have one.
	 */
	public function translated_in( array $ids, string $edition ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
		$found = $this->quietly( fn () => $this->db->get_col( (string) $this->db->prepare( 'SELECT string_id FROM %i WHERE edition = %s AND string_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->translations_table(), $edition, ...$ids ) ) );

		return array_fill_keys( array_map( 'intval', is_array( $found ) ? $found : array() ), true );
	}

	/**
	 * One page of texts with their translation in an edition, by ID.
	 *
	 * @param string $edition Edition ID.
	 * @param string $status  `untranslated`, `translated` or `all`.
	 * @param string $domain  Text domain or source slug; empty for every text.
	 * @param string $search  Words in the original or the translation; empty for none.
	 * @param array  $packs   Texts a language pack translates in the edition.
	 * @phpstan-param list<int> $packs
	 * @param int    $limit   Most texts.
	 * @param int    $after   Last ID of the previous page, 0 for the first.
	 * @param bool   $visitors_only Only texts shown to visitors.
	 * @param string $context Words in the text's gettext context, matched as `search` matches the text; empty for any.
	 * @return list<array{string:CatalogueString,translation:StringTranslation|null}>
	 */
	public function page( string $edition, string $status, string $domain, string $search, array $packs, int $limit, int $after = 0, bool $visitors_only = false, string $context = '' ): array {
		$where = $this->conditions( $status, $domain, $search, $packs, $visitors_only, $context );
		$sql   = (string) $this->db->prepare( 'SELECT s.*, t.translation AS t_translation, t.origin AS t_origin, t.updated_by AS t_updated_by, t.updated_at AS t_updated_at, t.id AS t_id FROM %i AS s LEFT JOIN %i AS t ON t.string_id = s.id AND t.edition = %s WHERE s.id > %d', $this->strings_table(), $this->translations_table(), $edition, $after )
			. $where
			. (string) $this->db->prepare( ' ORDER BY s.id LIMIT %d', $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
		$rows  = $this->quietly( fn () => $this->db->get_results( $sql, ARRAY_A ) );
		$items = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entry   = self::string( $row );
			$items[] = array(
				'string'      => $entry,
				'translation' => null === $row['t_id'] ? null : new StringTranslation(
					$entry->id,
					$edition,
					StringTranslation::forms_of( (string) $row['t_translation'], $entry->has_plural() ),
					$entry->has_plural(),
					(string) $row['t_origin'],
					(int) $row['t_updated_by'],
					(string) $row['t_updated_at']
				),
			);
		}

		return $items;
	}

	/**
	 * How many texts are translated (by a person, a run, an import or a
	 * language pack) and untranslated in an edition.
	 *
	 * @param string $edition Edition ID.
	 * @param string $domain  Text domain or source slug; empty for every text.
	 * @param string $search  Words in the original or the translation.
	 * @param array  $packs   Texts a language pack translates in the edition.
	 * @phpstan-param list<int> $packs
	 * @param bool   $visitors_only Only texts shown to visitors.
	 * @param string $context Words in the text's gettext context, matched as `search` matches the text; empty for any.
	 * @return array{untranslated:int,translated:int,all:int}
	 */
	public function counts( string $edition, string $domain, string $search, array $packs, bool $visitors_only = false, string $context = '' ): array {
		$where = $this->conditions( 'all', $domain, $search, $packs, $visitors_only, $context );
		$sql   = 'SELECT COUNT(*) AS total, SUM(CASE WHEN t.id IS NOT NULL' . $this->pack_condition( $packs, 'OR' )
			. (string) $this->db->prepare( ' THEN 1 ELSE 0 END) AS translated FROM %i AS s LEFT JOIN %i AS t ON t.string_id = s.id AND t.edition = %s WHERE 1 = 1', $this->strings_table(), $this->translations_table(), $edition )
			. $where;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts SiteChorus's own catalogue.
		$row        = $this->quietly( fn () => $this->db->get_row( $sql, ARRAY_A ) );
		$total      = is_array( $row ) ? (int) $row['total'] : 0;
		$translated = is_array( $row ) ? (int) $row['translated'] : 0;

		return array(
			'untranslated' => $total - $translated,
			'translated'   => $translated,
			'all'          => $total,
		);
	}

	/**
	 * The IDs a filter lists, at most so many.
	 *
	 * @param string $edition Edition ID.
	 * @param string $status  Status filter.
	 * @param string $domain  Text domain or source slug.
	 * @param string $search  Search words.
	 * @param array  $packs   Texts a language pack translates in the edition.
	 * @phpstan-param list<int> $packs
	 * @param int    $limit   Most IDs.
	 * @param bool   $visitors_only Only texts shown to visitors.
	 * @param string $context Words in the text's gettext context, matched as `search` matches the text; empty for any.
	 * @return list<int>
	 */
	public function ids( string $edition, string $status, string $domain, string $search, array $packs, int $limit, bool $visitors_only = false, string $context = '' ): array {
		return array_map( static fn ( array $item ): int => $item['string']->id, $this->page( $edition, $status, $domain, $search, $packs, $limit, 0, $visitors_only, $context ) );
	}

	/**
	 * The translation of a text in an edition.
	 *
	 * @param CatalogueString $entry  Text.
	 * @param string          $edition Edition ID.
	 * @return StringTranslation|null
	 */
	public function translation( CatalogueString $entry, string $edition ): ?StringTranslation {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE string_id = %d AND edition = %s', $this->translations_table(), $entry->id, $edition ), ARRAY_A ) );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return new StringTranslation(
			$entry->id,
			$edition,
			StringTranslation::forms_of( (string) $row['translation'], $entry->has_plural() ),
			$entry->has_plural(),
			(string) $row['origin'],
			(int) $row['updated_by'],
			(string) $row['updated_at']
		);
	}

	/**
	 * Store a translation, replacing the one there was.
	 *
	 * @param StringTranslation $translation Translation.
	 */
	public function save( StringTranslation $translation ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own catalogue in one statement.
		$this->db->query(
			(string) $this->db->prepare(
				'INSERT INTO %i (string_id, edition, translation, origin, updated_by, updated_at) VALUES (%d, %s, %s, %s, %d, %s) ON DUPLICATE KEY UPDATE translation = VALUES(translation), origin = VALUES(origin), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
				$this->translations_table(),
				$translation->string_id,
				$translation->edition,
				$translation->stored(),
				$translation->origin,
				$translation->updated_by,
				'' === $translation->updated_at ? gmdate( 'Y-m-d H:i:s' ) : $translation->updated_at
			)
		);
	}

	/**
	 * Remove a translation.
	 *
	 * @param int    $string_id Catalogue ID.
	 * @param string $edition   Edition ID.
	 * @return bool Whether there was one.
	 */
	public function remove( int $string_id, string $edition ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own catalogue.
		return (int) $this->db->delete(
			$this->translations_table(),
			array(
				'string_id' => $string_id,
				'edition'   => $edition,
			),
			array( '%d', '%s' )
		) > 0;
	}

	/**
	 * Every translation of an edition and text domain, for its file.
	 *
	 * @param string $edition Edition ID.
	 * @param string $domain  Text domain.
	 * @return list<array{string:CatalogueString,translation:StringTranslation}>
	 */
	public function for_file( string $edition, string $domain ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue to write a translation file.
		$rows  = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT s.*, t.translation AS t_translation, t.origin AS t_origin FROM %i AS s INNER JOIN %i AS t ON t.string_id = s.id WHERE t.edition = %s AND s.domain = %s ORDER BY s.id', $this->strings_table(), $this->translations_table(), $edition, $domain ), ARRAY_A ) );
		$items = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entry   = self::string( $row );
			$items[] = array(
				'string'      => $entry,
				'translation' => new StringTranslation( $entry->id, $edition, StringTranslation::forms_of( (string) $row['t_translation'], $entry->has_plural() ), $entry->has_plural(), (string) $row['t_origin'] ),
			);
		}

		return $items;
	}

	/**
	 * One page of the texts that have a translation, with their translations
	 * in every edition, by ID, for the export. It does not read who wrote a
	 * translation or what the last scan saw.
	 *
	 * @param int $limit Most texts.
	 * @param int $after Last ID of the previous page, 0 for the first.
	 * @return array<int,array{string:CatalogueString,translations:list<StringTranslation>}> By catalogue ID.
	 */
	public function translated_page( int $limit, int $after = 0 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
		$rows  = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT s.id, s.domain, s.context, s.original, s.plural, s.source_kind, s.source_slug FROM %i AS s WHERE s.id > %d AND EXISTS ( SELECT 1 FROM %i AS t WHERE t.string_id = s.id ) ORDER BY s.id LIMIT %d', $this->strings_table(), $after, $this->translations_table(), $limit ), ARRAY_A ) );
		$texts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entry               = self::string( $row );
			$texts[ $entry->id ] = $entry;
		}

		if ( array() === $texts ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
		$rows         = $this->quietly( fn () => $this->db->get_results( (string) $this->db->prepare( 'SELECT string_id, edition, translation, origin, updated_at FROM %i WHERE string_id IN (' . implode( ', ', array_fill( 0, count( $texts ), '%d' ) ) . ')', $this->translations_table(), ...array_keys( $texts ) ), ARRAY_A ) );
		$translations = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entry = $texts[ (int) $row['string_id'] ];

			$translations[ $entry->id ][] = new StringTranslation(
				$entry->id,
				(string) $row['edition'],
				StringTranslation::forms_of( (string) $row['translation'], $entry->has_plural() ),
				$entry->has_plural(),
				(string) $row['origin'],
				0,
				(string) $row['updated_at']
			);
		}

		return array_map(
			static fn ( CatalogueString $entry ): array => array(
				'string'       => $entry,
				'translations' => $translations[ $entry->id ] ?? array(),
			),
			$texts
		);
	}

	/**
	 * Every edition and text domain that has translations.
	 *
	 * @return list<array{edition:string,domain:string}>
	 */
	public function translated_pairs(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue to write translation files.
		$rows  = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT DISTINCT t.edition, s.domain FROM %i AS t INNER JOIN %i AS s ON s.id = t.string_id ORDER BY t.edition, s.domain', $this->translations_table(), $this->strings_table() ), ARRAY_A ) );
		$pairs = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pairs[] = array(
				'edition' => (string) $row['edition'],
				'domain'  => (string) $row['domain'],
			);
		}

		return $pairs;
	}

	/**
	 * The sources and text domains of the catalogue, with how many texts each has.
	 *
	 * @return list<array{source_kind:string,source_slug:string,domain:string,count:int}>
	 */
	public function sources(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own catalogue.
		$rows    = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT source_kind, source_slug, domain, COUNT(*) AS texts FROM %i GROUP BY source_kind, source_slug, domain ORDER BY source_kind, source_slug, domain', $this->strings_table() ), ARRAY_A ) );
		$sources = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sources[] = array(
				'source_kind' => (string) $row['source_kind'],
				'source_slug' => (string) $row['source_slug'],
				'domain'      => (string) $row['domain'],
				'count'       => (int) $row['texts'],
			);
		}

		return $sources;
	}

	/**
	 * Number of texts.
	 *
	 * @return int
	 */
	public function count(): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts SiteChorus's own catalogue.
		return (int) $this->quietly( fn () => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i', $this->strings_table() ) ) );
	}

	/**
	 * Whether a person was the last to change any theme or plugin text's
	 * translation (`updated_by`), which stays when their personal data is
	 * erased.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_editor( int $user_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own translations of texts once per erasure.
		return null !== $this->quietly( fn () => $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE updated_by = %d LIMIT 1', $this->translations_table(), $user_id ) ) );
	}

	/**
	 * Number of texts a scan since a time found.
	 *
	 * @param string $since Scan start (UTC, MySQL format).
	 * @return int
	 */
	public function count_seen_since( string $since ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts SiteChorus's own catalogue.
		return (int) $this->quietly( fn () => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE last_seen >= %s', $this->strings_table(), $since ) ) );
	}

	/**
	 * The WHERE conditions of a list after its first one, prepared.
	 *
	 * @param string $status Status filter.
	 * @param string $domain Text domain or source slug.
	 * @param string $search Search words.
	 * @param array  $packs  Texts a language pack translates.
	 * @phpstan-param list<int> $packs
	 * @param bool   $visitors_only Only texts shown to visitors.
	 * @param string $context Words in the text's gettext context, matched as `search` matches the text; empty for any.
	 * @return string
	 */
	private function conditions( string $status, string $domain, string $search, array $packs, bool $visitors_only = false, string $context = '' ): string {
		$where = $visitors_only ? ' AND s.shown_to_visitors = 1' : '';

		if ( 'translated' === $status ) {
			$where .= ' AND (t.id IS NOT NULL' . $this->pack_condition( $packs, 'OR' ) . ')';
		} elseif ( 'untranslated' === $status ) {
			$where .= ' AND t.id IS NULL' . $this->pack_condition( $packs, 'AND NOT' );
		}

		if ( '' !== $domain ) {
			$where .= (string) $this->db->prepare( ' AND (s.domain = %s OR s.source_slug = %s)', $domain, $domain );
		}

		if ( '' !== $search ) {
			$like   = '%' . $this->db->esc_like( $search ) . '%';
			$where .= (string) $this->db->prepare( ' AND (s.original LIKE %s OR s.plural LIKE %s OR t.translation LIKE %s)', $like, $like, $like );
		}

		if ( '' !== $context ) {
			$where .= (string) $this->db->prepare( ' AND s.context LIKE %s', '%' . $this->db->esc_like( $context ) . '%' );
		}

		return $where;
	}

	/**
	 * The condition on texts a language pack translates, prepared.
	 *
	 * @param array  $packs    IDs.
	 * @phpstan-param list<int> $packs
	 * @param string $operator `OR` or `AND NOT`.
	 * @return string
	 */
	private function pack_condition( array $packs, string $operator ): string {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $packs ), static fn ( int $id ): bool => $id > 0 ) ) );

		return array() === $ids ? '' : ' ' . $operator . (string) $this->db->prepare( ' s.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids );
	}

	/**
	 * Run a read without printing database errors.
	 *
	 * @param callable $query Query.
	 * @return mixed
	 */
	private function quietly( callable $query ): mixed {
		$suppressed = $this->db->suppress_errors( true );

		try {
			return $query();
		} finally {
			$this->db->suppress_errors( $suppressed );
		}
	}

	/**
	 * A text from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return CatalogueString
	 */
	private static function string( array $row ): CatalogueString {
		return new CatalogueString(
			(int) $row['id'],
			(string) $row['domain'],
			(string) ( $row['context'] ?? '' ),
			(string) $row['original'],
			is_string( $row['plural'] ?? null ) && '' !== $row['plural'] ? $row['plural'] : null,
			(string) $row['source_kind'],
			(string) $row['source_slug'],
			(string) ( $row['first_seen'] ?? '' ),
			(string) ( $row['last_seen'] ?? '' ),
			// Rows from before the column count as shown until the next scan.
			! isset( $row['shown_to_visitors'] ) || 0 !== (int) $row['shown_to_visitors']
		);
	}
}
