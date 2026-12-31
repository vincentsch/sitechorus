<?php
/**
 * Terms in several languages, and which of them a post has.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;

/**
 * For tests of the terms a post is offered and given. Terms read as
 * `News (de)`, so a test says which of two terms of the same name it means.
 */
trait PostTermsFixture {

	/**
	 * Make a term in a language, also when another language has the name.
	 *
	 * @param string $edition  Edition ID.
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $below    Parent term.
	 * @return int
	 */
	protected function term( string $edition, string $name, string $taxonomy = 'post_tag', int $below = 0 ): int {
		$made = EditionContext::creating_in( $edition, static fn () => wp_insert_term( $name, $taxonomy, array( 'parent' => $below ) ) );
		$this->assertIsArray( $made, "$name could not be made." );

		return $made['term_id'];
	}

	/**
	 * Terms as `Name (language)`, in alphabetical order.
	 *
	 * @param int[] $ids Term IDs.
	 * @return list<string>
	 */
	protected function named( array $ids ): array {
		$names = array_map( fn ( int $id ): string => get_term( $id )->name . ' (' . $this->edition_of( ObjectRef::term( $id ) ) . ')', array_values( $ids ) );
		sort( $names );

		return $names;
	}

	/**
	 * The terms a post has, as named() writes them.
	 *
	 * @param int    $post     Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>
	 */
	protected function terms_of( int $post, string $taxonomy = 'post_tag' ): array {
		return $this->named( wp_get_object_terms( $post, $taxonomy, array( 'fields' => 'ids' ) ) );
	}

	/**
	 * Every term of a taxonomy, as named() writes them.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>
	 */
	protected function all_terms( string $taxonomy = 'post_tag' ): array {
		return $this->named(
			get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'edition'    => 'all',
					'fields'     => 'ids',
					'hide_empty' => false,
				)
			)
		);
	}

	/**
	 * New objects get the main language again.
	 */
	protected function assert_nothing_entered(): void {
		$this->assertNull( EditionContext::named( new EditionRegistry() ), 'No post was left entered.' );
	}
}
