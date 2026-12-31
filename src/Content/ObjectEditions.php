<?php
/**
 * Edition of posts and terms for links, redirects and visibility.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;
use WP_Post;
use WP_Term;

/**
 * Reads the edition of a post or term from its edition relationship, through
 * WordPress's object term cache: post queries fill it for their posts, and
 * term lists are filled in one query (`prime_terms()`). Objects of types that
 * are not translatable have no edition (null); translatable objects without
 * an edition yet count as the main edition.
 */
final class ObjectEditions {

	/**
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Create the reader.
	 *
	 * @param EditionTerms|null      $terms    Edition taxonomies.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @param EditionRegistry|null   $registry Editions.
	 */
	public function __construct( ?EditionTerms $terms = null, ?TranslatableTypes $types = null, ?EditionRegistry $registry = null ) {
		$this->terms    = $terms ?? new EditionTerms();
		$this->types    = $types ?? new TranslatableTypes();
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * Edition of a post, or null when its type is not translatable.
	 *
	 * @param WP_Post $post Post.
	 * @return string|null
	 */
	public function of_post( WP_Post $post ): ?string {
		if ( ! $this->types->is_post_type( $post->post_type ) ) {
			return null;
		}

		return $this->terms->edition_of( ContentObjects::from_post( $post ) ) ?? $this->registry->main()->id;
	}

	/**
	 * Edition of a term, or null when its taxonomy is not translatable.
	 *
	 * @param WP_Term $term Term.
	 * @return string|null
	 */
	public function of_term( WP_Term $term ): ?string {
		if ( ! $this->types->is_taxonomy( $term->taxonomy ) ) {
			return null;
		}

		return $this->terms->edition_of( ContentObjects::from_term( $term ) ) ?? $this->registry->main()->id;
	}

	/**
	 * Load the editions of many terms with one query once the first of them
	 * is needed, so linking a list of terms does not ask the database once
	 * per term, and a list whose links are never made costs nothing.
	 *
	 * @param WP_Term[] $terms Terms.
	 * @phpstan-param list<WP_Term> $terms
	 */
	public function prime_terms( array $terms ): void {
		$ids = array();

		foreach ( $terms as $term ) {
			if ( $this->types->is_taxonomy( $term->taxonomy ) ) {
				$ids[] = (int) $term->term_taxonomy_id;
			}
		}

		$this->terms->defer_relationships( EditionTerms::TERM_TAXONOMY, $ids );
	}
}
