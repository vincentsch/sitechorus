<?php
/**
 * The default category of a post that is in another language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\PostTermsFixture;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_REST_Request;

/**
 * WordPress's default category gives way to one of the post's language,
 * and nothing a person chose does.
 */
final class DefaultCategoryTest extends RequestsTestCase {

	use PostTermsFixture;

	private int $post;

	private int $default;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->post    = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->default = (int) get_option( 'default_category' );
		$this->assertSame( array( 'Uncategorized (en)' ), $this->categories(), 'WordPress gave the post its default category.' );
	}

	/**
	 * The categories of the post.
	 *
	 * @return list<string>
	 */
	private function categories(): array {
		return $this->terms_of( $this->post, 'category' );
	}

	/**
	 * Change the post's language.
	 *
	 * @param string $edition Language.
	 */
	private function move_to( string $edition ): void {
		( new EditionAssignments() )->change_unlinked( Actor::current(), ObjectRef::post( $this->post ), $edition );
	}

	public function test_it_goes_once_the_post_gets_a_category_of_its_language(): void {
		$baking = $this->term( 'de', 'Backen', 'category' );
		$this->move_to( 'de' );
		$this->assertSame( array( 'Uncategorized (en)' ), $this->categories(), 'It has no German version, and a post needs a category.' );

		// The editor sends the ticked ones, with the one that was there.
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $this->post );
		$request->set_param( 'categories', array( $this->default, $baking ) );
		$answer = rest_do_request( $request );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( $baking ), $answer->get_data()['categories'], 'The editor hears of it.' );
		$this->assertSame( array( 'Backen (de)' ), $this->categories() );
	}

	public function test_a_new_language_brings_its_version_of_the_default_category(): void {
		$german = $this->term( 'de', 'Allgemein', 'category' );
		( new TranslationGroups() )->link(
			Actor::current(),
			'term',
			array(
				array( 'id' => $this->default ),
				array( 'id' => $german ),
			)
		);

		$this->move_to( 'de' );
		$this->assertSame( array( 'Allgemein (de)' ), $this->categories() );

		// A wrong choice taken back leaves no trace.
		$this->move_to( 'en' );
		$this->assertSame( array( 'Uncategorized (en)' ), $this->categories() );
	}

	public function test_a_category_of_the_new_language_is_enough(): void {
		$baking = $this->term( 'de', 'Backen', 'category' );
		wp_set_post_categories( $this->post, array( $this->default, $baking ) );
		$this->assertSame( array( 'Backen (de)', 'Uncategorized (en)' ), $this->categories(), 'The post is in English.' );

		$this->move_to( 'de' );
		$this->assertSame( array( 'Backen (de)' ), $this->categories() );
	}

	public function test_what_a_person_chose_stays(): void {
		$news   = $this->term( 'en', 'News', 'category' );
		$baking = $this->term( 'de', 'Backen', 'category' );
		wp_set_post_categories( $this->post, array( $news ) );
		$this->move_to( 'de' );
		wp_set_post_categories( $this->post, array( $news, $baking ) );
		$this->assertSame( array( 'Backen (de)', 'News (en)' ), $this->categories() );

		// Also the default one, when it is what a person adds.
		wp_set_post_categories( $this->post, array( $this->default ), true );
		$this->assertSame( array( 'Backen (de)', 'News (en)', 'Uncategorized (en)' ), $this->categories() );
	}
}
