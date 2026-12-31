<?php
/**
 * Reads Polylang's data straight from the database.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use wpdb;

/**
 * Reads what Polylang stores, without calling Polylang's code, so the
 * importer works the same whether Polylang is active, inactive or deleted.
 * Only reads; never writes. The storage it reads (confirmed against a site
 * built with the pinned Polylang, see `architecture.md` → Import):
 *
 * - languages: terms of the `language` taxonomy (name, slug = code,
 *   `term_group` = order, the description a serialised array with
 *   `locale`, `rtl`, `flag_code` and, for inactive languages, `active`);
 * - the language of a post: its relationship to a `language` term; of a
 *   term: the relationship of its term ID to a `term_language` term
 *   (`pll_<slug>`);
 * - translation groups: `post_translations` and `term_translations` terms,
 *   whose description is a serialised map of language code to object ID;
 * - settings: the `polylang` option;
 * - translated texts: the term meta `_pll_strings_translations` of each
 *   language term, a list of `[original, translation]` pairs (sites that
 *   never upgraded from Polylang before 3.4 keep the same list on a
 *   `polylang_mo` post, `polylang_mo_<term ID>`, which is read as well);
 * - language switcher menu items: menu items whose address is `#pll_switcher`.
 *
 * On a network, only the current site's tables are read.
 */
final class PolylangReader {

	public const LANGUAGE_TAXONOMY      = 'language';
	public const TERM_LANGUAGE_TAXONOMY = 'term_language';
	public const POST_GROUP_TAXONOMY    = 'post_translations';
	public const TERM_GROUP_TAXONOMY    = 'term_translations';
	public const OPTION                 = 'polylang';
	public const STRINGS_META           = '_pll_strings_translations';
	public const STRINGS_POST_TYPE      = 'polylang_mo';
	public const SWITCHER_URL           = '#pll_switcher';
	public const SWITCHER_META          = '_pll_menu_item';

	/**
	 * The settings of free Polylang that the importer knows. Any other key
	 * comes from Polylang Pro or an add-on and is named, never guessed at.
	 */
	public const KNOWN_SETTINGS = array( 'force_lang', 'domains', 'hide_default', 'rewrite', 'redirect_lang', 'browser', 'media_support', 'post_types', 'taxonomies', 'sync', 'default_lang', 'nav_menus', 'first_activation', 'previous_version', 'version' );

	/**
	 * Polylang's own taxonomies.
	 */
	public const TAXONOMIES = array( self::LANGUAGE_TAXONOMY, self::TERM_LANGUAGE_TAXONOMY, self::POST_GROUP_TAXONOMY, self::TERM_GROUP_TAXONOMY );

	/**
	 * Post statuses that are not content: never imported or counted.
	 */
	private const SKIPPED_STATUSES = array( 'auto-draft', 'trash' );

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the reader.
	 *
	 * @param wpdb|null $db Database connection.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Whether the site has any Polylang language. One small query; callers
	 * cache it (`PolylangDetector`).
	 *
	 * @return bool
	 */
	public function has_languages(): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Polylang may be inactive, so its taxonomy is not registered; PolylangDetector caches the answer.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT term_taxonomy_id FROM %i WHERE taxonomy = %s LIMIT 1', $this->db->term_taxonomy, self::LANGUAGE_TAXONOMY ) );
	}

	/**
	 * Read everything in one pass.
	 *
	 * @return PolylangData
	 */
	public function read(): PolylangData {
		$languages = $this->languages();
		$settings  = $this->settings();
		$by_tt     = array();
		$by_term   = array();

		foreach ( $languages as $language ) {
			$by_tt[ $language->term_taxonomy_id ] = $language->slug;

			if ( $language->term_language_id > 0 ) {
				$by_term[ $language->term_language_id ] = $language->slug;
			}
		}

		$posts   = $this->posts( $by_tt );
		$terms   = $this->terms( $by_term );
		$extras  = $this->extras( $settings, $languages );
		$data    = new PolylangData( $languages, $settings, $posts, $terms, array(), array(), array(), array(), array(), array() );
		$strings = $this->strings( $languages );

		return new PolylangData(
			$languages,
			$settings,
			$posts,
			$terms,
			$this->groups( self::POST_GROUP_TAXONOMY ),
			$this->groups( self::TERM_GROUP_TAXONOMY ),
			$strings,
			$this->switchers(),
			$this->unassigned( $data->post_types(), $data->taxonomies(), $posts, $terms ),
			$extras
		);
	}

	/**
	 * Languages in Polylang's order.
	 *
	 * @return array<string,PolylangLanguage>
	 */
	private function languages(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads Polylang's terms without its code; it may be inactive.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.description FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s ORDER BY t.term_group, t.term_id', $this->db->terms, $this->db->term_taxonomy, self::LANGUAGE_TAXONOMY ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above, for the terms that hold the language of terms.
		$term_rows = $this->db->get_results( $this->db->prepare( 'SELECT t.slug, tt.term_taxonomy_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s', $this->db->terms, $this->db->term_taxonomy, self::TERM_LANGUAGE_TAXONOMY ), ARRAY_A );
		$term_ids  = array();

		foreach ( is_array( $term_rows ) ? $term_rows : array() as $row ) {
			$term_ids[ (string) $row['slug'] ] = (int) $row['term_taxonomy_id'];
		}

		$languages = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$slug = (string) $row['slug'];
			$meta = self::unserialize( (string) $row['description'] );

			$languages[ $slug ] = new PolylangLanguage(
				(int) $row['term_id'],
				(int) $row['term_taxonomy_id'],
				$term_ids[ 'pll_' . $slug ] ?? 0,
				$slug,
				(string) $row['name'],
				is_string( $meta['locale'] ?? null ) ? $meta['locale'] : '',
				! empty( $meta['rtl'] ),
				is_string( $meta['flag_code'] ?? null ) ? $meta['flag_code'] : '',
				(int) $row['term_group'],
				! array_key_exists( 'active', $meta ) || ! empty( $meta['active'] ),
				array_values( array_diff( array_map( 'strval', array_keys( $meta ) ), PolylangLanguage::KNOWN_FIELDS ) )
			);
		}

		return $languages;
	}

	/**
	 * The `polylang` option, read from the table so no filter of Polylang runs.
	 *
	 * @return array<string,mixed>
	 */
	private function settings(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored value without Polylang's option filters.
		$raw = $this->db->get_var( $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db->options, self::OPTION ) );

		return self::unserialize( is_string( $raw ) ? $raw : '' );
	}

	/**
	 * Posts with a language, by ID: language, post type, status and the
	 * publication date (GMT).
	 *
	 * @param array<int,string> $by_tt Language slugs by term taxonomy ID.
	 * @return array<int,array{language:string,type:string,status:string,date:string}>
	 */
	private function posts( array $by_tt ): array {
		if ( array() === $by_tt ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One pass over Polylang's relationships.
		$rows  = $this->db->get_results( $this->db->prepare( 'SELECT tr.object_id, tr.term_taxonomy_id, p.post_type, p.post_status, p.post_date_gmt FROM %i AS tr INNER JOIN %i AS p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id IN (' . implode( ', ', array_fill( 0, count( $by_tt ), '%d' ) ) . ') ORDER BY tr.object_id', $this->db->term_relationships, $this->db->posts, ...array_keys( $by_tt ) ), ARRAY_A );
		$posts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( in_array( (string) $row['post_status'], self::SKIPPED_STATUSES, true ) || 'revision' === $row['post_type'] ) {
				continue;
			}

			$posts[ (int) $row['object_id'] ] = array(
				'language' => $by_tt[ (int) $row['term_taxonomy_id'] ],
				'type'     => (string) $row['post_type'],
				'status'   => (string) $row['post_status'],
				'date'     => (string) $row['post_date_gmt'],
			);
		}

		return $posts;
	}

	/**
	 * Terms with a language, by term ID. The relationship's object is the
	 * term ID (not its term taxonomy ID).
	 *
	 * @param array<int,string> $by_term Language slugs by the term taxonomy ID of their `term_language` term.
	 * @return array<int,array{language:string,taxonomy:string}>
	 */
	private function terms( array $by_term ): array {
		if ( array() === $by_term ) {
			return array();
		}

		$own = implode( ', ', array_map( fn ( string $taxonomy ): string => (string) $this->db->prepare( '%s', $taxonomy ), self::TAXONOMIES ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One pass over Polylang's relationships.
		$rows  = $this->db->get_results( $this->db->prepare( 'SELECT tr.object_id, tr.term_taxonomy_id, tt.taxonomy FROM %i AS tr INNER JOIN %i AS tt ON tt.term_id = tr.object_id WHERE tr.term_taxonomy_id IN (' . implode( ', ', array_fill( 0, count( $by_term ), '%d' ) ) . ')', $this->db->term_relationships, $this->db->term_taxonomy, ...array_keys( $by_term ) ) . ' AND tt.taxonomy NOT IN (' . $own . ') ORDER BY tr.object_id', ARRAY_A );
		$terms = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$terms[ (int) $row['object_id'] ] ??= array(
				'language' => $by_term[ (int) $row['term_taxonomy_id'] ],
				'taxonomy' => (string) $row['taxonomy'],
			);
		}

		return $terms;
	}

	/**
	 * Translation groups of one kind, in the order Polylang created them.
	 *
	 * @param string $taxonomy `post_translations` or `term_translations`.
	 * @return list<array{id:int,members:array<string,int>}>
	 */
	private function groups( string $taxonomy ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads Polylang's group terms without its code.
		$rows   = $this->db->get_results( $this->db->prepare( 'SELECT term_taxonomy_id, description FROM %i WHERE taxonomy = %s ORDER BY term_taxonomy_id', $this->db->term_taxonomy, $taxonomy ), ARRAY_A );
		$groups = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$members = array();

			foreach ( self::unserialize( (string) $row['description'] ) as $slug => $id ) {
				if ( is_string( $slug ) && is_numeric( $id ) && (int) $id > 0 ) {
					$members[ $slug ] = (int) $id;
				}
			}

			if ( count( $members ) > 1 ) {
				$groups[] = array(
					'id'      => (int) $row['term_taxonomy_id'],
					'members' => $members,
				);
			}
		}

		return $groups;
	}

	/**
	 * Translated texts by language slug: original => translation, without
	 * empty pairs.
	 *
	 * @param array<string,PolylangLanguage> $languages Languages.
	 * @return array<string,array<string,string>>
	 */
	private function strings( array $languages ): array {
		$strings = array();

		foreach ( $languages as $language ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the language term's texts without Polylang's code.
			$raw = $this->db->get_var( $this->db->prepare( 'SELECT meta_value FROM %i WHERE term_id = %d AND meta_key = %s LIMIT 1', $this->db->termmeta, $language->term_id, self::STRINGS_META ) );

			if ( ! is_string( $raw ) || '' === $raw ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The storage of Polylang before 3.4.
				$raw = $this->db->get_var( $this->db->prepare( 'SELECT m.meta_value FROM %i AS p INNER JOIN %i AS m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_title = %s AND m.meta_key = %s LIMIT 1', $this->db->posts, $this->db->postmeta, self::STRINGS_POST_TYPE, 'polylang_mo_' . $language->term_id, self::STRINGS_META ) );
			}

			$pairs = array();

			foreach ( self::unserialize( is_string( $raw ) ? $raw : '' ) as $pair ) {
				if ( is_array( $pair ) && is_string( $pair[0] ?? null ) && is_string( $pair[1] ?? null ) && '' !== $pair[0] && '' !== $pair[1] ) {
					$pairs[ $pair[0] ] = $pair[1];
				}
			}

			if ( array() !== $pairs ) {
				$strings[ $language->slug ] = $pairs;
			}
		}//end foreach

		return $strings;
	}

	/**
	 * Language switcher menu items, counted by menu term ID.
	 *
	 * @return array<int,int>
	 */
	private function switchers(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts Polylang's switcher items without its code.
		$rows      = $this->db->get_results( $this->db->prepare( 'SELECT tt.term_id, COUNT(*) AS items FROM %i AS m INNER JOIN %i AS p ON p.ID = m.post_id INNER JOIN %i AS tr ON tr.object_id = p.ID INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = %s AND p.post_status <> %s AND tt.taxonomy = %s GROUP BY tt.term_id', $this->db->postmeta, $this->db->posts, $this->db->term_relationships, $this->db->term_taxonomy, '_menu_item_url', self::SWITCHER_URL, 'nav_menu_item', 'trash', 'nav_menu' ), ARRAY_A );
		$switchers = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$switchers[ (int) $row['term_id'] ] = (int) $row['items'];
		}

		return $switchers;
	}

	/**
	 * Posts and terms of the translated types and taxonomies that Polylang
	 * gave no language.
	 *
	 * @param string[]                        $post_types Translated post types.
	 * @phpstan-param list<string> $post_types
	 * @param string[]                        $taxonomies Translated taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @param array<int,array<string,string>> $posts      Posts with a language.
	 * @param array<int,array<string,string>> $terms      Terms with a language.
	 * @return list<array{kind:string,type:string,id:int}>
	 */
	private function unassigned( array $post_types, array $taxonomies, array $posts, array $terms ): array {
		$found   = array();
		$quoted  = fn ( array $names ): string => implode( ', ', array_map( fn ( string $name ): string => (string) $this->db->prepare( '%s', $name ), $names ) );
		$skipped = $quoted( array_merge( self::SKIPPED_STATUSES, array( 'inherit' ) ) );

		if ( array() !== $post_types ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One pass over the posts of the translated types.
			$rows = $this->db->get_results( $this->db->prepare( 'SELECT ID, post_type FROM %i WHERE post_type IN ', $this->db->posts ) . '(' . $quoted( $post_types ) . ') AND post_status NOT IN (' . $skipped . ') ORDER BY ID', ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( ! isset( $posts[ (int) $row['ID'] ] ) ) {
					$found[] = array(
						'kind' => 'post',
						'type' => (string) $row['post_type'],
						'id'   => (int) $row['ID'],
					);
				}
			}
		}

		if ( array() !== $taxonomies ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One pass over the terms of the translated taxonomies.
			$rows = $this->db->get_results( $this->db->prepare( 'SELECT term_id, taxonomy FROM %i WHERE taxonomy IN ', $this->db->term_taxonomy ) . '(' . $quoted( $taxonomies ) . ') ORDER BY term_id', ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( ! isset( $terms[ (int) $row['term_id'] ] ) ) {
					$found[] = array(
						'kind' => 'term',
						'type' => (string) $row['taxonomy'],
						'id'   => (int) $row['term_id'],
					);
				}
			}
		}

		return $found;
	}

	/**
	 * Data from Polylang Pro and add-ons that has no SiteChorus meaning,
	 * counted: settings free Polylang does not have, extra fields of
	 * languages, Polylang for WooCommerce's settings, and other Polylang
	 * fields on posts and terms.
	 *
	 * @param array<string,mixed>            $settings  The `polylang` option.
	 * @param array<string,PolylangLanguage> $languages Languages.
	 * @return array<string,int> Kind => count. Kinds: `settings:<key>`, `language_fields:<key>`, `woocommerce`, `post_fields:<key>`, `term_fields:<key>`.
	 */
	private function extras( array $settings, array $languages ): array {
		$extras = array();

		foreach ( array_diff( array_map( 'strval', array_keys( $settings ) ), self::KNOWN_SETTINGS ) as $key ) {
			$extras[ 'settings:' . $key ] = 1;
		}

		foreach ( $languages as $language ) {
			foreach ( $language->extra_fields as $field ) {
				$extras[ 'language_fields:' . $field ] = ( $extras[ 'language_fields:' . $field ] ?? 0 ) + 1;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether Polylang for WooCommerce stored its settings.
		if ( null !== $this->db->get_var( $this->db->prepare( 'SELECT option_id FROM %i WHERE option_name = %s LIMIT 1', $this->db->options, 'polylang-wc' ) ) ) {
			$extras['woocommerce'] = 1;
		}

		foreach ( array(
			'post' => $this->db->postmeta,
			'term' => $this->db->termmeta,
		) as $kind => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts Polylang's other fields without its code.
			$rows = $this->db->get_results( $this->db->prepare( 'SELECT meta_key, COUNT(*) AS n FROM %i WHERE meta_key LIKE %s AND meta_key NOT IN (%s, %s) GROUP BY meta_key ORDER BY meta_key', $table, $this->db->esc_like( '_pll_' ) . '%', self::STRINGS_META, self::SWITCHER_META ), ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$extras[ $kind . '_fields:' . (string) $row['meta_key'] ] = (int) $row['n'];
			}
		}

		return $extras;
	}

	/**
	 * A stored serialised array, without objects; anything else reads as empty.
	 *
	 * @param string $raw Stored value.
	 * @return array<mixed>
	 */
	public static function unserialize( string $raw ): array {
		if ( '' === $raw || ! is_serialized( $raw ) ) {
			return array();
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Polylang stores PHP arrays; objects are refused.
		$value = unserialize( trim( $raw ), array( 'allowed_classes' => false ) );

		return is_array( $value ) ? $value : array();
	}
}
