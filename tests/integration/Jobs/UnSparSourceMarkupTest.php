<?php
/**
 * The rule for what a source's answer may write holds for a run with
 * UnSpar too, whose texts arrive later, and for texts a run reuses from an
 * earlier one: no markup the original's part lacks, and no answer that
 * could run as a link or end an attribute.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Sync\SourceMarkup;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class UnSparSourceMarkupTest extends UnSparRunsTestCase {

	private const HOSTILE = '<script>alert(1)</script><img src="https://tracker.example/p.gif" onerror="alert(1)"><a href="https://evil.example" style="position:fixed;top:0;left:0;width:100%;height:100%">.</a>';

	public function set_up(): void {
		parent::set_up();

		SeoPlugins::use( new FieldsSeoPlugin() );
		( new SettingsService() )->update( Actor::system(), array( 'translatable_meta_keys' => array( 'tagline', 'shop' ) ) );
	}

	public function tear_down(): void {
		SeoPlugins::use( null );

		parent::tear_down();
	}

	/**
	 * A published page with two custom fields, an SEO title and a search
	 * block whose settings are texts.
	 *
	 * @return int
	 */
	private function page(): int {
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Herb garden',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Water them in the morning.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:search {\"label\":\"Search the garden\",\"placeholder\":\"Find herbs\",\"buttonText\":\"Search\"} /-->",
			)
		);

		update_post_meta( $page, 'tagline', 'Fresh herbs' );
		update_post_meta( $page, 'shop', 'Our shop' );
		update_post_meta( $page, FieldsSeoPlugin::FIELDS['title'], '{{title}} for beginners {{sep}} {{site}}' );

		return $page;
	}

	/**
	 * The search block's settings in a post.
	 *
	 * @param int $post Post.
	 * @return array<string,mixed>
	 */
	private static function search_settings( int $post ): array {
		clean_post_cache( $post );

		foreach ( parse_blocks( (string) get_post_field( 'post_content', $post ) ) as $block ) {
			if ( 'core/search' === $block['blockName'] ) {
				return $block['attrs'];
			}
		}

		return array();
	}

	public function test_a_run_with_unspar_writes_no_markup_that_the_originals_part_lacks(): void {
		$this->unspar->model = static fn ( string $source, string $usual ): string => self::HOSTILE . $usual;

		$run = $this->work_unspar( $this->start_unspar( array( $this->page() ) )['job'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$target = (int) $run['items'][0]['translation'];

		$this->assertSame( '.[German] Fresh herbs', get_post_meta( $target, 'tagline', true ), 'The custom field keeps the text and nothing of the markup.' );
		$this->assertSame( '.[German] Find herbs', self::search_settings( $target )['placeholder'] );
		$this->assertSame( '.[German] {{title}} for beginners {{sep}} {{site}}', get_post_meta( $target, FieldsSeoPlugin::FIELDS['title'], true ), 'The SEO field keeps its template variables.' );
	}

	public function test_a_run_with_unspar_refuses_answers_that_could_run_as_a_link_or_end_an_attribute(): void {
		$this->unspar->model = static fn ( string $source, string $usual ): string => match ( $source ) {
			'Fresh herbs' => '&#106;avascript:alert(1)',
			'Our shop' => '[German] Unser Laden" onmouseover="alert(1)',
			'Find herbs' => "\tjavascript:alert(1)",
			'Search the garden' => '[German] Garten" onfocus="alert(1)" autofocus="',
			'Search' => 'Rauchstopp: So gelingt es',
			default => $usual,
		};

		$page = $this->page();
		$run  = $this->work_unspar( $this->start_unspar( array( $page ) )['job'] );

		$this->assertSame( 'failed', $run['status'] );
		$item = $run['items'][0];
		$this->assertSame( SourceMarkup::REFUSED, $item['error']['code'], (string) wp_json_encode( $item ) );
		$refused = $item['error']['details']['parts'];
		sort( $refused );
		$this->assertSame( array( 'blocks/1/@label', 'blocks/1/@placeholder', 'meta/shop', 'meta/tagline' ), $refused );

		// A new translation with a refused part stays a draft. A refused custom field is not written, and a refused block setting keeps the original's text.
		$target = ( new Sync() )->member_for( $page, 'de' )?->ref->id;
		$this->assertIsInt( $target );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( array(), get_post_meta( $target, 'tagline', false ) );
		$this->assertSame( array(), get_post_meta( $target, 'shop', false ) );
		$this->assertSame( 'Find herbs', self::search_settings( $target )['placeholder'] );
		$this->assertSame( 'Search the garden', self::search_settings( $target )['label'] );
		$this->assertSame( 'Rauchstopp: So gelingt es', self::search_settings( $target )['buttonText'], 'A word before a colon is text.' );
	}

	public function test_a_text_reused_from_an_earlier_run_keeps_no_markup_either(): void {
		$page = $this->page();

		// A run fails after its texts arrived: someone made the German version while UnSpar translated, and threw it away again.
		$first = $this->start_unspar( array( $page ) )['job'];
		$this->action( $first, 0.0 );
		$german = (int) EditionContext::creating_in(
			'de',
			fn (): int => self::factory()->post->create(
				array(
					'post_type'  => 'page',
					'post_title' => 'Kräutergarten',
				)
			)
		);
		( new TranslationGroups() )->link( Actor::system(), 'post', array( array( 'id' => $page ), array( 'id' => $german ) ) );
		$this->assertSame( 'failed', $this->work_unspar( $first )['status'] );
		wp_delete_post( $german, true );

		// What it kept for the custom field was tampered with.
		$items = new JobItemsTable();

		foreach ( $items->for_job( $first ) as $item ) {
			$this->assertArrayHasKey( 'meta/tagline', $item->received, 'The failed run kept its texts.' );
			$received                         = $item->received;
			$received['meta/tagline']['text'] = self::HOSTILE . '[German] Fresh herbs';
			$received['meta/shop']['text']    = 'javascript:alert(1)';
			$items->update( $item->id, array( 'received' => $received ) );
		}

		$this->unspar->requests = array();
		$run                    = $this->work_unspar( $this->start_unspar( array( $page ) )['job'] );

		$this->assertSame( array(), $this->submissions(), 'Every text came from the earlier run.' );
		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( SourceMarkup::REFUSED, $run['items'][0]['error']['code'], (string) wp_json_encode( $run['items'][0] ) );
		$this->assertSame( array( 'meta/shop' ), $run['items'][0]['error']['details']['parts'] );

		$target = ( new Sync() )->member_for( $page, 'de' )?->ref->id;
		$this->assertIsInt( $target );
		$this->assertSame( '.[German] Fresh herbs', get_post_meta( $target, 'tagline', true ), 'A reused text is cleaned when it is written.' );
		$this->assertSame( array(), get_post_meta( $target, 'shop', false ), 'A reused text that could run as a link is not written.' );
		$this->assertSame( 'draft', get_post_status( $target ) );
	}
}
