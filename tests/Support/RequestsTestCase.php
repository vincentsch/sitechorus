<?php
/**
 * Base class for tests of edition-aware requests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionService;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Security\Actor;

/**
 * A site with English (main, at the root) and pretty permalinks. Tests add
 * more editions, then make requests that run through request detection,
 * WordPress's request parsing and the main query like a real page load, and
 * optionally `template_redirect` with redirects captured instead of sent.
 */
abstract class RequestsTestCase extends EditionsTestCase {

	/**
	 * Redirects WordPress tried to send, oldest first.
	 *
	 * @var list<array{location:string,status:int}>
	 */
	protected array $redirects = array();

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
		$this->redirects      = array();

		add_filter( 'wp_redirect', array( $this, 'capture_redirect' ), PHP_INT_MAX, 2 );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );
	}

	public function tear_down(): void {
		$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
		$this->set_permalink_structure( '' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );
		FrontPages::forget();

		parent::tear_down();
	}

	/**
	 * Switch the permalink structure, including the term addresses.
	 *
	 * @param string $structure Structure, empty for plain permalinks.
	 */
	protected function use_permalinks( string $structure ): void {
		$this->set_permalink_structure( $structure );
		create_initial_taxonomies();
		$this->set_permalink_structure( $structure );
	}

	/**
	 * Record a redirect and end the request there, as the `exit` after a
	 * sent redirect would.
	 *
	 * @param mixed $location Target.
	 * @param mixed $status   Status.
	 * @return never
	 * @throws RedirectSent Always.
	 */
	public function capture_redirect( $location, $status ) {
		$this->redirects[] = array(
			'location' => (string) $location,
			'status'   => (int) $status,
		);

		throw new RedirectSent( (string) $location );
	}

	/**
	 * Add German at /de/.
	 *
	 * @param bool                $live   Whether it is live.
	 * @param array<string,mixed> $fields More fields.
	 */
	protected function add_german( bool $live = true, array $fields = array() ): void {
		$this->add_edition( 'de', 'German', $live, $fields + array( 'locale' => 'de_DE' ) );
	}

	/**
	 * Add French at /fr/, hidden.
	 */
	protected function add_hidden_french(): void {
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
	}

	/**
	 * Change where an edition lives.
	 *
	 * @param string              $id      Edition ID.
	 * @param array<string,mixed> $address Address, as stored.
	 */
	protected function set_address( string $id, array $address ): void {
		( new EditionService() )->update( Actor::system(), $id, array( 'address' => $address ) );
	}

	/**
	 * Create a post in an edition.
	 *
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $args    Post fields.
	 * @return int
	 */
	protected function post_in( string $edition, array $args = array() ): int {
		$post_id = self::factory()->post->create( $args + array( 'post_status' => 'publish' ) );

		if ( 'en' !== $edition ) {
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $post_id ), $edition );
		}

		return $post_id;
	}

	/**
	 * Create a term in an edition.
	 *
	 * @param string              $edition  Edition ID.
	 * @param string              $taxonomy Taxonomy.
	 * @param array<string,mixed> $args     Term fields.
	 * @return int
	 */
	protected function term_in( string $edition, string $taxonomy = 'category', array $args = array() ): int {
		$term_id = self::factory()->term->create( $args + array( 'taxonomy' => $taxonomy ) );

		if ( 'en' !== $edition ) {
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $term_id ), $edition );
		}

		return $term_id;
	}

	/**
	 * Link objects as translations.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    ...$ids Object IDs.
	 */
	protected function link( string $kind, int ...$ids ): void {
		( new TranslationGroups() )->link(
			Actor::system(),
			$kind,
			array_map(
				static fn ( int $id ): array => array( 'id' => $id ),
				$ids
			)
		);
	}

	/**
	 * Make a front-end request: detection, parsing and the main query.
	 *
	 * @param string $url         Address.
	 * @param bool   $flush_cache Whether to start with an empty object cache.
	 */
	protected function visit( string $url, bool $flush_cache = true ): void {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$args = wp_parse_url( $url, PHP_URL_QUERY );
		$uri  = ( '' === $path ? '/' : $path ) . ( is_string( $args ) ? '?' . $args : '' );

		$host_header          = $host . ( is_int( $port ) ? ':' . $port : '' );
		$_SERVER['HTTP_HOST'] = $host_header;
		$this->redirects      = array();

		CurrentRequest::detect( $host_header, $uri );

		if ( $flush_cache ) {
			$this->go_to( $url );
			return;
		}

		// The test suite's go_to() without emptying the object cache, for
		// measuring a request on a warm cache.
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.NonceVerification.Recommended -- Sets up a simulated request like go_to().
		$_GET  = array();
		$_POST = array();
		if ( is_string( $args ) ) {
			parse_str( $args, $_GET );
		}
		$_SERVER['REQUEST_URI'] = $uri;
		unset( $_SERVER['PATH_INFO'], $GLOBALS['wp_query'], $GLOBALS['wp_the_query'] );

		$GLOBALS['wp_the_query'] = new \WP_Query();
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];
		$public_query_vars       = $GLOBALS['wp']->public_query_vars;
		$private_query_vars      = $GLOBALS['wp']->private_query_vars;

		$GLOBALS['wp']                     = new \WP();
		$GLOBALS['wp']->public_query_vars  = $public_query_vars;
		$GLOBALS['wp']->private_query_vars = $private_query_vars;

		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.NonceVerification.Recommended

		_cleanup_query_vars();
		$GLOBALS['wp']->main( is_string( $args ) ? $args : '' );
	}

	/**
	 * Make a front-end request including `template_redirect`, and return the
	 * first redirect WordPress tried to send, or null.
	 *
	 * @param string $url         Address.
	 * @param bool   $flush_cache Whether to start with an empty object cache.
	 * @return array{location:string,status:int}|null
	 */
	protected function request( string $url, bool $flush_cache = true ): ?array {
		$this->visit( $url, $flush_cache );

		try {
			do_action( 'template_redirect' );
		} catch ( RedirectSent $sent ) {
			return $this->redirects[0];
		}

		return null;
	}

	/**
	 * Run a callback as a user with a role, then switch back to no user.
	 *
	 * @template T
	 * @param string        $role     Role, or empty for a logged-out visitor.
	 * @param callable(): T $callback Callback.
	 * @return T
	 */
	protected function as_role( string $role, callable $callback ) {
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );

		try {
			return $callback();
		} finally {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Titles of the main query's posts.
	 *
	 * @return list<string>
	 */
	protected function main_query_titles(): array {
		global $wp_query;

		$titles = array_map( static fn ( $post ): string => $post->post_title, $wp_query->posts );
		sort( $titles );

		return $titles;
	}
}
