<?php
/**
 * A site with a market language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;

/**
 * English at the root (the test suite's main language), German at /de/ and
 * German (Austria) at /at/, which falls back to German, has market details
 * and shows pages as market pages.
 */
abstract class MarketsTestCase extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();

		MarketPages::forget();
		MarketTerms::forget();
		$this->add_german();
		$this->add_austria();
		$this->choose_types( array( 'page' ) );
	}

	public function tear_down(): void {
		$this->remove_page_taxonomies();
		MarketPages::forget();
		MarketTerms::forget();

		parent::tear_down();
	}

	/**
	 * Add German (Austria) at /at/.
	 *
	 * @param bool                $live   Whether it is live.
	 * @param array<string,mixed> $fields More fields.
	 */
	protected function add_austria( bool $live = true, array $fields = array() ): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			$live,
			$fields + array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'units'    => 'metric',
					'data'     => array( 'partner_tag' => 'at-21' ),
				),
				'content_policy'   => 'market_pages',
			)
		);
	}

	/**
	 * Choose the post types shown as market pages.
	 *
	 * @param list<string> $types Post types.
	 */
	protected function choose_types( array $types ): void {
		( new SettingsService() )->update( Actor::system(), array( 'market_page_post_types' => $types ) );
		MarketPages::forget();
		MarketTerms::forget();
	}

	/**
	 * Choose the taxonomies whose archives are shown in market languages.
	 *
	 * @param list<string> $taxonomies Taxonomies.
	 */
	protected function choose_taxonomies( array $taxonomies ): void {
		( new SettingsService() )->update( Actor::system(), array( 'market_page_taxonomies' => $taxonomies ) );
		MarketTerms::forget();
	}

	/**
	 * Add German (Switzerland) at /ch/, which falls back to German (Austria)
	 * and shows its pages and the German ones as market pages.
	 */
	protected function add_switzerland(): void {
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			true,
			array(
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'ch',
				),
				'fallback_edition' => 'de-at',
				'market'           => array( 'country' => 'CH' ),
				'content_policy'   => 'market_pages',
			)
		);
	}

	/**
	 * Register hierarchical topics and flat labels for pages, with addresses
	 * of their own, and choose both. Topics carry their parents in their
	 * addresses.
	 */
	protected function add_page_taxonomies(): void {
		register_taxonomy(
			'topic',
			array( 'page' ),
			array(
				'public'       => true,
				'hierarchical' => true,
				'labels'       => array(
					'name'          => 'Topics',
					'singular_name' => 'Topic',
				),
				'rewrite'      => array(
					'slug'         => 'topic',
					'hierarchical' => true,
				),
			)
		);
		register_taxonomy(
			'label',
			array( 'page' ),
			array(
				'public'  => true,
				'labels'  => array(
					'name'          => 'Labels',
					'singular_name' => 'Label',
				),
				'rewrite' => array( 'slug' => 'label' ),
			)
		);
		$this->set_permalink_structure( (string) get_option( 'permalink_structure' ) );
		$this->choose_taxonomies( array( 'topic', 'label' ) );
	}

	/**
	 * Create topics with pages in them, `add_page_taxonomies()` included:
	 * `grinders` and `muehlen` in English and German, which German (Austria)
	 * has no version of, and `filter` in German with its version in German
	 * (Austria), `kaffeefilter`, which holds no page of its own. The pages
	 * are `hand-grinder`, `handmuehle` and `filterpapier`.
	 *
	 * @return array<string,int> Term and page IDs by slug.
	 */
	protected function add_topics(): array {
		$this->add_page_taxonomies();

		$ids = array(
			'grinders'     => $this->named_term( 'en', 'grinders' ),
			'muehlen'      => $this->named_term( 'de', 'muehlen' ),
			'filter'       => $this->named_term( 'de', 'filter' ),
			'kaffeefilter' => $this->named_term( 'de-at', 'kaffeefilter' ),
		);
		$this->link( ObjectRef::TERM, $ids['grinders'], $ids['muehlen'] );
		$this->link( ObjectRef::TERM, $ids['filter'], $ids['kaffeefilter'] );

		foreach ( array(
			'hand-grinder' => array( 'en', 'grinders' ),
			'handmuehle'   => array( 'de', 'muehlen' ),
			'filterpapier' => array( 'de', 'filter' ),
		) as $slug => list( $edition, $topic ) ) {
			$ids[ $slug ] = $this->page_with(
				$edition,
				'topic',
				array( $ids[ $topic ] ),
				array(
					'post_name'  => $slug,
					'post_title' => ucfirst( $slug ),
				)
			);
		}

		return $ids;
	}

	/**
	 * Create a post in terms.
	 *
	 * @param string              $edition  Language.
	 * @param string              $taxonomy Taxonomy.
	 * @param list<int>           $terms    Term IDs.
	 * @param array<string,mixed> $args     More fields; a page by default.
	 * @return int
	 */
	protected function page_with( string $edition, string $taxonomy, array $terms, array $args = array() ): int {
		$page = $this->post_in( $edition, $args + array( 'post_type' => 'page' ) );
		wp_set_object_terms( $page, $terms, $taxonomy );

		return $page;
	}

	/**
	 * Create a term with a slug, which another language may have as well.
	 *
	 * @param string              $edition  Language.
	 * @param string              $slug     Slug.
	 * @param string              $taxonomy Taxonomy.
	 * @param array<string,mixed> $args     More fields.
	 * @return int
	 */
	protected function named_term( string $edition, string $slug, string $taxonomy = 'topic', array $args = array() ): int {
		$term = $this->term_in(
			$edition,
			$taxonomy,
			$args + array(
				'name' => ucfirst( $slug ) . ' ' . $edition,
				'slug' => $slug,
			)
		);
		// The factory makes the term in the main language first, where the slug may be taken.
		wp_update_term( $term, $taxonomy, array( 'slug' => $slug ) );

		$this->assertSame( $slug, get_term( $term )->slug );

		return $term;
	}

	/**
	 * Unregister what `add_page_taxonomies()` registered.
	 */
	protected function remove_page_taxonomies(): void {
		foreach ( array( 'topic', 'label' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}
	}

	/**
	 * Change a language.
	 *
	 * @param string              $id      Language ID.
	 * @param array<string,mixed> $changes Changes.
	 */
	protected function change_edition( string $id, array $changes ): void {
		( new EditionService() )->update( Actor::system(), $id, $changes );
		MarketPages::forget();
		MarketTerms::forget();
	}
}
