<?php
/**
 * Old prefixes, domains and post slugs redirect.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Api\DryRunSummary;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Routing\OldSlugs;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class OldAddressesTest extends RequestsTestCase {

	private int $de_post;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		$this->add_hidden_french();

		$this->de_post = $this->post_in( 'de', array( 'post_name' => 'roggenbrot' ) );
	}

	public function test_a_changed_prefix_redirects_old_addresses(): void {
		$preview = ( new EditionService() )->update(
			Actor::system(),
			'de',
			array(
				'address' => array(
					'mode'   => 'prefix',
					'prefix' => 'deutsch',
				),
			),
			true
		);
		$this->assertContains( 'Old addresses under /de/ redirect to /deutsch/.', DryRunSummary::of( $preview ) );
		$this->assertSame( array(), ( new EditionRegistry() )->get( 'de' )->previous_addresses, 'A dry run changes nothing.' );

		$this->set_address(
			'de',
			array(
				'mode'   => 'prefix',
				'prefix' => 'deutsch',
			)
		);

		$previous = ( new EditionRegistry() )->get( 'de' )->previous_addresses;
		$this->assertCount( 1, $previous );
		$this->assertSame( 'prefix', $previous[0]['mode'] );
		$this->assertSame( 'de', $previous[0]['prefix'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $previous[0]['until'] );

		$this->assertSame(
			array(
				'location' => 'http://example.org/deutsch/roggenbrot/',
				'status'   => 301,
			),
			$this->request( 'http://example.org/de/roggenbrot/' )
		);
		$this->assertSame( 'http://example.org/deutsch/', $this->request( 'http://example.org/de/' )['location'] ?? null );
		$this->assertSame( 'http://example.org/deutsch/?s=brot', $this->request( 'http://example.org/de/?s=brot' )['location'] ?? null );
		$this->assertNull( $this->request( 'http://example.org/deutsch/roggenbrot/' ) );
		$this->assertSame( $this->de_post, get_queried_object_id() );
	}

	public function test_a_previous_prefix_another_edition_uses_is_dropped(): void {
		$this->set_address(
			'de',
			array(
				'mode'   => 'prefix',
				'prefix' => 'deutsch',
			)
		);
		$this->set_address(
			'fr',
			array(
				'mode'   => 'prefix',
				'prefix' => 'de',
			)
		);

		$this->assertSame( array(), ( new EditionRegistry() )->get( 'de' )->previous_addresses );
	}

	public function test_a_hidden_editions_old_prefix_does_not_redirect_visitors(): void {
		$this->set_address(
			'fr',
			array(
				'mode'   => 'prefix',
				'prefix' => 'francais',
			)
		);

		$this->assertNull( $this->request( 'http://example.org/fr/' ) );
		$this->assertTrue( is_404() );

		$this->as_role(
			'administrator',
			function (): void {
				$this->assertSame( 'http://example.org/francais/', $this->request( 'http://example.org/fr/' )['location'] ?? null );
			}
		);
	}

	public function test_a_changed_domain_redirects_old_addresses(): void {
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);
		$this->set_address(
			'de',
			array(
				'mode'   => 'prefix',
				'prefix' => 'de',
			)
		);

		$this->assertSame( 'http://example.org/de/roggenbrot/', $this->request( 'http://example.de/roggenbrot/' )['location'] ?? null );
		$this->assertSame( 'http://example.org/de/', $this->request( 'http://example.de/' )['location'] ?? null );
		$this->assertSame( array(), array_column( ( new EditionRegistry() )->get( 'de' )->previous_addresses, 'prefix' ), 'Its own current prefix is not a previous address.' );
	}

	public function test_old_post_slugs_redirect_only_within_their_edition(): void {
		// WordPress's guess for a 404 is a separate redirect; this checks old slugs alone.
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );

		$english = $this->post_in( 'en', array( 'post_name' => 'rye-bread' ) );
		wp_update_post(
			array(
				'ID'        => $this->de_post,
				'post_name' => 'roggenbrot-mit-sauerteig',
			)
		);
		$french = $this->post_in( 'fr', array( 'post_name' => 'pain' ) );
		wp_update_post(
			array(
				'ID'        => $french,
				'post_name' => 'pain-de-seigle',
			)
		);

		$this->assertSame( 'http://example.org/de/roggenbrot-mit-sauerteig/', $this->request( 'http://example.org/de/roggenbrot/' )['location'] ?? null );

		$this->assertNull( $this->request( 'http://example.org/roggenbrot/' ), 'Not from another edition.' );
		$this->assertTrue( is_404() );

		$this->assertNull( $this->request( 'http://example.org/pain/' ), 'Never to a hidden edition.' );
		$this->assertNull( $this->request( 'http://example.org/de/pain/' ) );

		wp_update_post(
			array(
				'ID'        => $english,
				'post_name' => 'rye-bread-with-starter',
			)
		);
		$this->assertSame( 'http://example.org/rye-bread-with-starter/', $this->request( 'http://example.org/rye-bread/' )['location'] ?? null );
	}

	public function test_a_translation_that_had_its_originals_slug_is_found_at_its_old_address(): void {
		$original = $this->post_in( 'en', array( 'post_name' => 'plum-cake' ) );
		$german   = $this->post_in( 'de', array( 'post_name' => 'plum-cake' ) );

		// First its original's slug, which it can have once it is in German, then its own.
		foreach ( array( 'plum-cake', 'pflaumenkuchen' ) as $slug ) {
			wp_update_post(
				array(
					'ID'        => $german,
					'post_name' => $slug,
				)
			);
			$this->assertSame( $slug, get_post_field( 'post_name', $german ) );
		}

		$redirect = $this->request( 'http://example.org/de/plum-cake/?utm_source=x' );
		$this->assertSame( 301, $redirect['status'] ?? null );
		$this->assertStringStartsWith( 'http://example.org/de/pflaumenkuchen/', $redirect['location'], 'The translation, not its original.' );
		$this->assertNull( $this->request( 'http://example.org/plum-cake/' ), 'The original stays at its address.' );
		$this->assertSame( $original, get_queried_object_id() );

		// Without a public post that had the address, the page in the other language stays the answer.
		wp_update_post(
			array(
				'ID'          => $german,
				'post_status' => 'draft',
			)
		);
		$this->assertStringStartsWith( 'http://example.org/plum-cake/', $this->request( 'http://example.org/de/plum-cake/' )['location'] ?? '' );
	}

	public function test_of_several_posts_that_had_an_address_a_published_one_is_found(): void {
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );

		$original = $this->post_in( 'en', array( 'post_name' => 'plum-cake' ) );
		$ids      = array();

		// The oldest and the newest one are not public any more.
		foreach ( array(
			'pflaumenkuchen'   => 'draft',
			'zwetschgenkuchen' => 'publish',
			'pflaumentarte'    => 'private',
		) as $slug => $status ) {
			$ids[ $slug ] = $this->post_in( 'de' );

			foreach ( array( array( 'post_name' => 'plum-cake' ), array( 'post_name' => $slug ), array( 'post_status' => $status ) ) as $fields ) {
				wp_update_post( array( 'ID' => $ids[ $slug ] ) + $fields );
			}

			$this->assertContains( 'plum-cake', get_post_meta( $ids[ $slug ], '_wp_old_slug', false ) );
		}

		$address = 'http://example.org/de/plum-cake/';
		$public  = 'http://example.org/de/zwetschgenkuchen/';
		$this->assertSame( $public, $this->request( $address )['location'] ?? null, 'The original has the address word today.' );

		wp_update_post(
			array(
				'ID'        => $original,
				'post_name' => 'plum-cake-recipe',
			)
		);
		$this->assertSame( $public, $this->request( $address )['location'] ?? null, 'No post has it.' );
		$this->assertSame( LinkIndex::entry( ObjectRef::post( $ids['zwetschgenkuchen'] ), 'de' ), ( new LinkIndex() )->resolve( $address ) );

		// Whichever of them WordPress finds first.
		$this->visit( $address );
		$this->assertTrue( is_404() );

		foreach ( array( $original, ...array_values( $ids ) ) as $found ) {
			$this->assertSame( $ids['zwetschgenkuchen'], OldSlugs::post_in_request_edition( $found ) );
		}
	}
}
