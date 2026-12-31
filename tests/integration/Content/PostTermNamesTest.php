<?php
/**
 * Tags given to a post by name when it is saved.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\PostTermsFixture;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Error;

/**
 * `wp_update_post()` and `wp_insert_post()` find and make the named terms
 * in the post's language, and never swap a term the post has.
 */
final class PostTermNamesTest extends RequestsTestCase {

	use PostTermsFixture;

	private int $german;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->german = $this->post_in( 'de' );
	}

	public function test_names_mean_terms_of_the_posts_language(): void {
		$this->term( 'en', 'News' );
		$this->term( 'en', 'Basil' );
		$this->term( 'de', 'Basil' );

		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => 'News, Basil, Kräuter & Gemüse',
			)
		);
		$this->assertSame( array( 'Basil (de)', 'Kräuter &amp; Gemüse (de)', 'News (de)' ), $this->terms_of( $this->german ) );

		// Typed again, the same terms are found.
		$other = $this->post_in( 'de' );
		wp_update_post(
			array(
				'ID'        => $other,
				'tax_input' => array( 'post_tag' => array( 'news', 'Kräuter & Gemüse' ) ),
			)
		);
		$this->assertSame( array( 'Kräuter &amp; Gemüse (de)', 'News (de)' ), $this->terms_of( $other ) );

		$english = $this->post_in( 'en' );
		wp_update_post(
			array(
				'ID'         => $english,
				'tags_input' => array( 'News', 'Kräuter & Gemüse' ),
			)
		);
		$this->assertSame( array( 'Kräuter &amp; Gemüse (en)', 'News (en)' ), $this->terms_of( $english ) );
		$this->assertCount( 6, $this->all_terms(), 'No term was made twice.' );
		$this->assert_nothing_entered();
	}

	public function test_a_term_the_post_has_is_never_swapped(): void {
		$english = $this->term( 'en', 'News' );
		$this->term( 'de', 'News' );
		$this->term( 'en', 'Weather' );
		wp_set_object_terms( $this->german, array( $english ), 'post_tag' );

		wp_update_post(
			array(
				'ID'         => $this->german,
				'post_title' => 'Tomaten',
			)
		);
		$this->assertSame( array( 'News (en)' ), $this->terms_of( $this->german ) );

		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'News', 'Weather' ),
			)
		);
		$this->assertSame( array( 'News (en)', 'Weather (de)' ), $this->terms_of( $this->german ) );

		// Taken off, the name means the German one again.
		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'Weather' ),
			)
		);
		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'News', 'Weather' ),
			)
		);
		$this->assertSame( array( 'News (de)', 'Weather (de)' ), $this->terms_of( $this->german ) );
	}

	public function test_a_new_post_uses_its_language_once_something_names_it(): void {
		$this->term( 'en', 'News' );
		$german = $this->term( 'de', 'Tomaten' );
		$post   = array(
			'post_title' => 'Tomaten',
			'tags_input' => array( 'News', 'Tomaten' ),
		);

		$named = EditionContext::creating_in( 'de', static fn () => wp_insert_post( $post ) );
		$this->assertSame( array( 'News (de)', 'Tomaten (de)' ), $this->terms_of( $named ) );
		$this->assert_nothing_entered();

		// An importer or code for Polylang sets the language afterwards: WordPress's lookup stays.
		$plain = wp_insert_post( array( 'tags_input' => array( 'Tomaten' ) ) + $post );
		$this->assertSame( array( $german ), wp_get_object_terms( $plain, 'post_tag', array( 'fields' => 'ids' ) ) );
	}

	public function test_only_the_save_itself_is_in_the_posts_language(): void {
		$this->term( 'en', 'News' );
		$this->term( 'de', 'Nachrichten' );
		$seen = null;
		add_action(
			'save_post',
			function ( int $id ) use ( &$seen ): void {
				if ( $id === $this->german ) {
					$seen = term_exists( 'News', 'post_tag' );
					$this->assert_nothing_entered();
				}
			}
		);

		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'Nachrichten' ),
			)
		);
		$this->assertIsArray( $seen, 'Code that runs after a save finds every term.' );
	}

	public function test_the_stored_hierarchy_keeps_every_language(): void {
		$garden = $this->term( 'en', 'Garden', 'category' );
		$beds   = $this->term( 'en', 'Beds', 'category', $garden );
		$listed = null;
		add_action(
			'set_object_terms',
			static function () use ( &$listed ): void {
				delete_option( 'category_children' );
				$listed = _get_term_hierarchy( 'category' );
			}
		);

		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'Beete' ),
			)
		);
		$this->assertSame( array( $garden => array( $beds ) ), $listed );
	}

	public function test_nothing_changes_where_nothing_is_translated(): void {
		register_taxonomy( 'color', 'post', array( 'public' => false ) );
		register_post_type( 'note', array( 'public' => false ) );
		register_taxonomy_for_object_type( 'post_tag', 'note' );
		$red  = wp_insert_term( 'Red', 'color' )['term_id'];
		$news = $this->term( 'de', 'News' );
		$note = self::factory()->post->create( array( 'post_type' => 'note' ) );

		wp_update_post(
			array(
				'ID'        => $this->german,
				'tax_input' => array( 'color' => array( 'Red' ) ),
			)
		);
		$this->assertSame( array( $red ), wp_get_object_terms( $this->german, 'color', array( 'fields' => 'ids' ) ) );

		wp_update_post(
			array(
				'ID'         => $note,
				'tags_input' => array( 'News' ),
			)
		);
		$this->assertSame( array( $news ), wp_get_object_terms( $note, 'post_tag', array( 'fields' => 'ids' ) ) );
	}

	public function test_a_site_with_one_language_asks_nothing_more(): void {
		( new EditionService() )->delete( Actor::system(), 'de', null, true );
		$post = $this->post_in( 'en' );
		$news = self::factory()->tag->create( array( 'name' => 'News' ) );
		$save = static fn () => wp_update_post(
			array(
				'ID'         => $post,
				'tags_input' => array( 'News', 'Weather' ),
			)
		);

		$save();
		$tags = wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) );
		$this->assertCount( 2, $tags );
		$this->assertContains( $news, $tags );
	}

	public function test_bulk_edit_gives_each_post_a_tag_of_its_own_language(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$english = $this->post_in( 'en' );
		$this->term( 'en', 'Summer' );
		$wrong = $this->term( 'en', 'News' );
		$this->term( 'de', 'News' );
		wp_set_object_terms( $this->german, array( $wrong ), 'post_tag' );

		$done = bulk_edit_posts(
			array(
				'post'      => array( $english, $this->german ),
				'post_type' => 'post',
				'_status'   => '-1',
				'tax_input' => array( 'post_tag' => 'Summer, Sale' ),
			)
		);

		$this->assertCount( 2, $done['updated'] );
		$this->assertSame( array( 'Sale (en)', 'Summer (en)' ), $this->terms_of( $english ) );
		$this->assertSame( array( 'News (en)', 'Sale (de)', 'Summer (de)' ), $this->terms_of( $this->german ), 'The tag it had is still the same one.' );
	}

	/**
	 * Save a post with the tags it has, by name, as bulk edit does.
	 *
	 * @param int $post Post ID.
	 * @return int|WP_Error What WordPress answers.
	 */
	private function save_again( int $post ) {
		return wp_update_post(
			array(
				'ID'        => $post,
				'tax_input' => array( 'post_tag' => wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'names' ) ) ),
			),
			true
		);
	}

	public function test_a_term_that_could_not_be_made_earlier_changes_nothing(): void {
		$english = $this->term( 'en', 'News' );
		$german  = $this->term( 'de', 'News' );
		$this->term( 'en', 'Garden', 'category' );
		$other = $this->post_in( 'de' );
		wp_set_object_terms( $this->german, array( $english ), 'post_tag' );
		wp_set_object_terms( $other, array( $german ), 'post_tag' );

		// The same name, refused in the post's language.
		$this->assertWPError( EditionContext::creating_in( 'de', static fn () => wp_insert_term( 'News', 'post_tag' ) ) );
		$this->save_again( $this->german );
		$this->assertSame( array( 'News (en)' ), $this->terms_of( $this->german ) );

		// Another taxonomy, in another language.
		$this->assertWPError( wp_insert_term( 'Garden', 'category' ) );
		$this->save_again( $other );
		$this->assertSame( array( 'News (de)' ), $this->terms_of( $other ) );
		$this->assertCount( 2, $this->all_terms() );
	}

	public function test_a_save_wordpress_leaves_halfway_ends_there(): void {
		$this->term( 'en', 'News' );
		$this->term( 'en', 'Garden', 'category' );
		$tags    = array( 'tags_input' => array( 'News', 'Beete' ) );
		$refuses = static fn ( mixed $term ) => 'Unkraut' === $term ? new WP_Error( 'refused', 'No weeds.' ) : $term;
		$fails   = static fn ( string $query ): string => str_starts_with( $query, 'UPDATE' ) && str_contains( $query, 'Kaputt' ) ? 'UPDATE no_such_table SET a = 1' : $query;
		add_filter( 'pre_insert_term', $refuses );
		add_filter( 'query', $fails );

		// The template of the post is gone from the theme. WordPress sets the tags first.
		update_post_meta( $this->german, '_wp_page_template', 'gone.php' );
		$this->assertSame( 'invalid_page_template', wp_update_post( array( 'ID' => $this->german ) + $tags, true )->get_error_code() );
		$this->assertSame( array( 'Beete (de)', 'News (de)' ), $this->terms_of( $this->german ) );
		$this->assert_nothing_entered();
		$this->assertNotNull( term_exists( 'Garden', 'category' ) );

		// The database refuses the post.
		$suppressed = $GLOBALS['wpdb']->suppress_errors( true );
		$broken     = array(
			'ID'         => $this->german,
			'post_title' => 'Kaputt',
		);
		$this->assertSame( 0, wp_update_post( $broken + $tags ) );
		$this->assert_nothing_entered();

		// A service's own language ends with it, and the next save is right, after a tag that failed too.
		$english = $this->post_in( 'en' );
		EditionContext::creating_in(
			'de',
			function () use ( $broken, $tags, $english ): void {
				wp_update_post( $broken + $tags );
				wp_update_post(
					array(
						'ID'         => $this->german,
						'tags_input' => array( 'Unkraut' ),
					),
					true
				);
				wp_update_post( array( 'ID' => $english ) + $tags );
				$this->assertSame( 'de', EditionContext::named( new EditionRegistry() ) );
			}
		);
		$GLOBALS['wpdb']->suppress_errors( $suppressed );
		$this->assertSame( array( 'Beete (en)', 'News (en)' ), $this->terms_of( $english ) );
		$this->assert_nothing_entered();
		$this->assertSame( array( 'Weather (en)' ), $this->named( array( wp_insert_term( 'Weather', 'post_tag' )['term_id'] ) ) );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( wp_insert_post( array( 'post_title' => 'Later' ) ) ) ) );
	}

	/**
	 * Save the German post with a tag that is refused and a template that is gone.
	 */
	private function save_cut_off(): void {
		$refuse = static fn (): WP_Error => new WP_Error( 'refused', 'No tags today.' );
		update_post_meta( $this->german, '_wp_page_template', 'gone.php' );
		add_filter( 'pre_insert_term', $refuse );
		$answer = wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'Unkraut' ),
			),
			true
		);
		remove_filter( 'pre_insert_term', $refuse );
		$this->assertSame( 'invalid_page_template', $answer->get_error_code() );
	}

	/**
	 * The language of a post a service makes in French, as copying does.
	 *
	 * @return string
	 */
	private function made_in_french(): string {
		return $this->edition_of( ObjectRef::post( EditionContext::creating_in( 'fr', static fn () => wp_insert_post( array( 'post_title' => 'Jardin' ) ) ) ) );
	}

	public function test_a_refused_tag_in_a_save_that_is_cut_off_leaves_nothing(): void {
		$this->add_hidden_french();

		$this->save_cut_off();
		$this->assert_nothing_entered();
		$this->assertSame( 'fr', $this->made_in_french() );
	}

	public function test_a_save_that_ends_late_ends_nobody_elses_language(): void {
		$this->add_hidden_french();

		// While caches are kept, as importers ask for, WordPress says nothing at all after the refused tag.
		$kept = wp_suspend_cache_invalidation( true );
		$this->save_cut_off();
		wp_suspend_cache_invalidation( $kept );
		$this->assertSame( 'de', EditionContext::named( new EditionRegistry() ), 'Nothing told that the save is over.' );

		$this->assertSame( 'fr', $this->made_in_french() );
		$this->assert_nothing_entered();
	}

	public function test_other_code_may_clean_the_posts_cache_during_the_save(): void {
		$clean = function (): void {
			clean_post_cache( $this->german );
		};
		add_action( 'created_post_tag', $clean );
		add_action( 'added_term_relationship', $clean );

		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'Beete', 'Erde', 'Kompost' ),
			)
		);
		$this->assertSame( array( 'Beete (de)', 'Erde (de)', 'Kompost (de)' ), $this->terms_of( $this->german ) );
		$this->assert_nothing_entered();
	}

	public function test_a_post_made_during_the_save_changes_nothing(): void {
		$this->term( 'en', 'Alpha' );
		$logged = null;
		add_action(
			'set_object_terms',
			static function () use ( &$logged ): void {
				if ( null === $logged ) {
					$logged = 0;
					$logged = wp_insert_post(
						array(
							'post_title' => 'Log entry',
							'tags_input' => array( 'Alpha', 'Log' ),
						)
					);
				}
			}
		);

		// WordPress sets the categories first, so the other post comes before the tags.
		$post = EditionContext::creating_in(
			'de',
			static fn () => wp_insert_post(
				array(
					'post_title'  => 'Neu',
					'post_status' => 'publish',
					'tags_input'  => array( 'Alpha', 'Beta' ),
				)
			)
		);
		$this->assertSame( array( 'Alpha (de)', 'Beta (de)' ), $this->terms_of( $post ) );
		$this->assertSame( array( 'Alpha (de)', 'Log (de)' ), $this->terms_of( $logged ) );
		$this->assert_nothing_entered();
	}

	public function test_what_other_code_asks_during_a_save_is_not_about_the_post(): void {
		$this->term( 'en', 'Garden', 'category' );
		$this->term( 'de', 'Garten', 'category' );
		$seen = array();
		$when = array();
		$ask  = function () use ( &$seen, &$when ): void {
			$when[] = (string) current_action();
			$seen[] = $this->named(
				get_terms(
					array(
						'taxonomy'   => 'category',
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				)
			);
			$this->assertNotFalse( get_term_by( 'name', 'Garden', 'category' ) );
		};
		$ask();
		add_action( 'created_post_tag', $ask );
		add_action( 'set_object_terms', $ask );

		wp_update_post(
			array(
				'ID'         => $this->german,
				'tags_input' => array( 'Beete' ),
			)
		);
		$this->assertSame( array( '', 'set_object_terms', 'created_post_tag' ), array_values( array_unique( $when ) ) );
		$this->assertCount( 1, array_unique( $seen, SORT_REGULAR ), 'The answer is the same as before the save.' );
	}
}
