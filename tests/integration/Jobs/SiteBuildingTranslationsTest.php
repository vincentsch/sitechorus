<?php
/**
 * Templates and template parts translated by an agent and by a run.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Tests\Support\JobsTestCase;

final class SiteBuildingTranslationsTest extends JobsTestCase {

	public function test_an_agent_translates_a_template_part_without_a_slug_part_and_it_keeps_slug_theme_and_area(): void {
		$part  = $this->template_part();
		$batch = $this->fetch_all( $part );

		$this->assertNotContains( 'slug', array_column( $batch['segments'], 'key' ), 'A template part offers no slug part.' );
		$this->assertContains( 'title', array_column( $batch['segments'], 'key' ) );

		// A slug sent anyway is not a part of this post.
		$parts    = $this->translated( $batch['segments'] );
		$parts[]  = array(
			'key'  => 'slug',
			'hash' => 'sha256:' . str_repeat( '0', 64 ),
			'text' => 'kopfbereich',
		);
		$response = $this->put_parts(
			$part,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => $parts,
				'status'             => 'publish',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$result = $this->data( $response );
		$copy   = (int) $result['translation']['id'];

		$this->assertNotContains( 'slug', $result['applied'] );
		$this->assertSame( array( array( 'slug', 'sitechorus_unknown_segment' ) ), array_map( static fn ( array $entry ): array => array( $entry['key'], $entry['code'] ), $result['rejected'] ) );
		$this->assertSame( 'draft', get_post_status( $copy ), 'A new translation with a rejected part stays a draft.' );

		// The parts sent again without the slug publish it.
		$again = $this->fetch_all( $part );
		$this->assertSame(
			200,
			$this->put_parts(
				$part,
				array(
					'batch_id'           => $again['pages'][0]['batch_id'],
					'source_fingerprint' => $again['pages'][0]['source_fingerprint'],
					'segments'           => $this->translated( $again['segments'] ),
					'status'             => 'publish',
				)
			)->get_status()
		);
		$this->assertSame( 'publish', get_post_status( $copy ) );
		$this->assertSame( 'DE Header', get_the_title( $copy ) );
		$this->assertStringContainsString( 'DE Welcome to the harbour.', (string) get_post_field( 'post_content', $copy ) );
		$this->assert_identifiers_kept( $copy );
	}

	public function test_a_run_translates_a_template_part_and_a_template_keeping_their_slugs_and_theme(): void {
		$part     = $this->template_part();
		$template = $this->template();

		$job = $this->work( $this->start_ai( array( $part, $template ) ) );

		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( array( 'done', 'done' ), array_column( $job['items'], 'status' ) );
		$this->assertNotContains( 'slug', $this->ai->keys_sent() );

		$copies = array_column( $job['items'], 'translation', 'post' );
		$this->assert_identifiers_kept( (int) $copies[ $part ] );
		$this->assertSame( 'single', get_post_field( 'post_name', (int) $copies[ $template ] ) );
		$this->assertSame( array( get_stylesheet() ), wp_get_object_terms( (int) $copies[ $template ], 'wp_theme', array( 'fields' => 'names' ) ) );
		$this->assertSame( 'header', get_post_field( 'post_name', $part ), 'The original keeps its slug.' );
	}

	public function test_a_filter_without_a_post_type_leaves_site_parts_out_and_naming_one_selects_them(): void {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$part       = $this->template_part();
		$navigation = wp_insert_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Main menu',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->',
			),
			true
		);
		$this->assertIsInt( $navigation );

		// What the counts call missing in German.
		$missing = 0;
		foreach ( $this->data( $this->api( 'GET', '/coverage' ) )['items'] as $row ) {
			$missing += 'de' === $row['edition'] && 'post' === $row['kind'] ? (int) $row['missing'] : 0;
		}
		$this->assertGreaterThan( 0, $missing );

		// "Everything missing", as the Translate dialog asks for it, is exactly that.
		$everything = $this->estimate(
			array(
				'selection' => array(
					'filter' => array(
						'edition' => 'de',
						'status'  => 'missing',
					),
				),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
		$this->assertSame( $missing, $everything['posts'], 'The header and the menu are not part of everything missing.' );

		// Naming a site part's type selects it.
		foreach ( array(
			'wp_navigation'    => $navigation,
			'wp_template_part' => $part,
		) as $type => $id ) {
			$named = $this->estimate(
				array(
					'selection' => array(
						'filter' => array(
							'edition'   => 'de',
							'status'    => 'missing',
							'post_type' => $type,
						),
					),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['estimate'];
			$this->assertSame( 1, $named['posts'], $type . ' ' . $id );
		}

		// The content list keeps them.
		$listed = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition'   => 'de',
					'status'    => 'missing',
					'post_type' => 'wp_navigation',
				)
			)
		);
		$this->assertSame( array( $navigation ), array_column( $listed['items'], 'id' ) );
	}

	/**
	 * Check that a German header part has the original's slug, theme and area.
	 *
	 * @param int $copy The translation.
	 */
	private function assert_identifiers_kept( int $copy ): void {
		$this->assertSame( 'header', get_post_field( 'post_name', $copy ) );
		$this->assertSame( array( get_stylesheet() ), wp_get_object_terms( $copy, 'wp_theme', array( 'fields' => 'names' ) ) );
		$this->assertSame( array( 'header' ), wp_get_object_terms( $copy, 'wp_template_part_area', array( 'fields' => 'names' ) ) );
	}

	/**
	 * The active theme's header part.
	 *
	 * @return int
	 */
	private function template_part(): int {
		$id = $this->site_post( 'wp_template_part', 'header', 'Header', "<!-- wp:paragraph -->\n<p>Welcome to the harbour.</p>\n<!-- /wp:paragraph -->" );
		wp_set_object_terms( $id, array( 'header' ), 'wp_template_part_area' );

		return $id;
	}

	/**
	 * The active theme's single post template.
	 *
	 * @return int
	 */
	private function template(): int {
		return $this->site_post( 'wp_template', 'single', 'Single Posts', "<!-- wp:template-part {\"slug\":\"header\"} /-->\n<!-- wp:paragraph -->\n<p>Thanks for reading.</p>\n<!-- /wp:paragraph -->" );
	}

	/**
	 * A published template or template part of the active theme.
	 *
	 * @param string $type    Post type.
	 * @param string $slug    Slug.
	 * @param string $title   Title.
	 * @param string $content Block content.
	 * @return int
	 */
	private function site_post( string $type, string $slug, string $title, string $content ): int {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $type,
					'post_name'    => $slug,
					'post_title'   => $title,
					'post_status'  => 'publish',
					'post_content' => $content,
				)
			),
			true
		);
		$this->assertIsInt( $id );
		wp_set_object_terms( $id, array( get_stylesheet() ), 'wp_theme' );

		return $id;
	}
}
