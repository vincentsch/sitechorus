<?php
/**
 * Base class for tests of side by side and What changed.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Admin\ChangesScreen;
use SiteChorus\Admin\CompareScreen;
use SiteChorus\Admin\PartForms;
use SiteChorus\Admin\Screens;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;

/**
 * An English post about tomatoes with a German translation made part by
 * part ("DE …"), a person at the screen, and helpers that render a screen
 * and post its forms as a browser would.
 */
abstract class PartScreensTestCase extends JobsTestCase {

	/**
	 * The person at the screen.
	 *
	 * @var int
	 */
	protected int $person;

	public function set_up(): void {
		parent::set_up();

		$this->person = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);

		if ( is_multisite() ) {
			grant_super_admin( $this->person );
		}

		wp_set_current_user( $this->person );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		PartForms::handle( Screens::COMPARE );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * An English post with a heading, three paragraphs (the second with a
	 * link) and a list, translated into German, published.
	 *
	 * @return array{0:int,1:int} The original and the translation.
	 */
	protected function translated_post(): array {
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Watering tomatoes',
				'post_name'    => 'watering-tomatoes',
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_author'  => $this->person,
				'post_content' => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How much water</h2>\n<!-- /wp:heading -->\n\n"
					. "<!-- wp:paragraph -->\n<p>Tomatoes need a lot of water in summer.</p>\n<!-- /wp:paragraph -->\n\n"
					. "<!-- wp:paragraph -->\n<p>Read the <a href=\"https://garden.example/mulch\">mulch guide</a> before you start.</p>\n<!-- /wp:paragraph -->\n\n"
					. "<!-- wp:paragraph -->\n<p>Water the roots, never the leaves.</p>\n<!-- /wp:paragraph -->\n\n"
					. "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Check pots every day.</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->",
			)
		);
		$target = $this->copy( $source );
		$parts  = array();

		foreach ( $this->segmented( $source )->segments() as $segment ) {
			$parts[] = array(
				'key'  => $segment->key,
				'hash' => $segment->hash,
				'text' => 'DE ' . $segment->text,
			);
		}

		( new Sync() )->apply_parts( Actor::system(), $source, 'de', $parts );

		return array( $source, $target );
	}

	/**
	 * Change a paragraph of the original as a person would.
	 *
	 * @param int    $source  The original.
	 * @param string $search  Text to replace.
	 * @param string $replace Replacement.
	 */
	protected function change_original( int $source, string $search, string $replace ): void {
		$this->edit( $source, array( $search => $replace ) );
	}

	/**
	 * The query of a screen for the German translation.
	 *
	 * @param int                  $source The original.
	 * @param array<string,string> $more   More arguments.
	 * @return array<string,string>
	 */
	protected function query( int $source, array $more = array() ): array {
		return $more + array(
			'kind'    => 'post',
			'id'      => (string) $source,
			'edition' => 'de',
		);
	}

	/**
	 * Render a screen.
	 *
	 * @param string               $page  Screen slug.
	 * @param array<string,string> $query Query arguments.
	 * @return string HTML.
	 */
	protected function render( string $page, array $query ): string {
		$_GET = array( 'page' => $page ) + $query;
		ob_start();

		try {
			if ( Screens::CHANGES === $page ) {
				ChangesScreen::render();
			} else {
				CompareScreen::render();
			}
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Post one of the screen's forms.
	 *
	 * @param string               $page   Screen slug.
	 * @param array<string,string> $query  Query arguments of the screen.
	 * @param array<string,string> $fields Fields, `sitechorus_action` included.
	 * @return string|null Redirect, or null when the screen renders the refusal.
	 */
	protected function submit( string $page, array $query, array $fields ): ?string {
		$_GET     = array( 'page' => $page ) + $query;
		$_POST    = $fields + array( PartForms::NONCE_FIELD => wp_create_nonce( PartForms::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return PartForms::handle( $page );
	}

	/**
	 * The form fields a row's editor prints, by name.
	 *
	 * @param string $html The screen.
	 * @param string $key  Part key.
	 * @return array<string,string>
	 */
	protected function editor_fields( string $html, string $key ): array {
		$anchor = PartForms::anchor( $key );
		$this->assertMatchesRegularExpression( '/<div class="sc-part[^"]*" id="' . preg_quote( $anchor, '/' ) . '"/', $html, 'The part has a row.' );

		$row = substr( $html, (int) strpos( $html, 'id="' . $anchor . '"' ) );
		$row = substr( $row, 0, (int) strpos( $row, '</form>' ) );

		preg_match_all( '/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $row, $hidden, PREG_SET_ORDER );
		$fields = array();

		foreach ( $hidden as $field ) {
			$fields[ $field[1] ] = html_entity_decode( $field[2], ENT_QUOTES );
		}

		unset( $fields[ PartForms::NONCE_FIELD ], $fields['_wp_http_referer'] );

		return $fields;
	}

	/**
	 * The sync state of a translation.
	 *
	 * @param int $target Translation.
	 * @return SyncState
	 */
	protected function state_of( int $target ): SyncState {
		clean_post_cache( $target );

		return ( new Sync() )->state( Actor::system(), $target );
	}

	/**
	 * The visible text of HTML, on one line.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	protected function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) ) );
	}
}
