<?php
/**
 * Theme and plugin texts and the texts of images, translated with DeepL
 * through the same runs as every source.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Sources\DeepL\Request;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\FoundText;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\StringsFixtures;
use WP_Translation_File;

final class DeepLTextsTest extends DeepLTestCase {

	use StringsFixtures;

	public function set_up(): void {
		parent::set_up();

		$this->save_key();
	}

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	public function test_theme_texts_are_translated_with_their_placeholders_and_plurals(): void {
		$texts = array(
			new FoundText( 'birkenhof', 'Read more' ),
			new FoundText( 'birkenhof', 'Designed with %s' ),
			new FoundText( 'birkenhof', '%d comment', '', '%d comments' ),
		);
		$ids   = array_values( ( new Catalogue() )->record( $texts, CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) ) );

		$started = $this->start_confirmed(
			array(
				'selection' => array( 'strings' => array( 'ids' => $ids ) ),
				'editions'  => array( 'de' ),
				'source'    => 'deepl',
			)
		);
		$this->assertSame( 3, $started['estimate']['strings'] );
		$this->assertStringStartsWith( '3 texts, ', $started['estimate']['sentence'] );
		$this->assertStringContainsString( 'DeepL counts characters against your plan.', $started['estimate']['sentence'] );
		$this->assertSame( '3 theme or plugin texts into German with DeepL', $started['job']['title'] );
		$this->deepl->requests = array();

		$run = $this->work( (string) $started['job']['id'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertCount( 3, $this->translations(), 'One request per text.' );
		$this->assertSame( array( 'DE' ), array_values( array_unique( array_column( array_column( $this->translations(), 'body' ), 'target_lang' ) ) ) );

		$sent = array_merge( ...array_map( static fn ( array $request ): array => $request['body']['text'], $this->translations() ) );
		$this->assertContains( 'Designed with <x1/>', $sent, 'The placeholder travels as an XML element.' );
		$this->assertSame( $started['estimate']['characters'], array_sum( array_map( static fn ( string $text ): int => mb_strlen( Request::from_xml( $text ) ), $sent ) ) );
		$this->assertSame( $started['estimate']['characters'], $run['spent'] );

		$file = WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) );
		$this->assertSame( '[DE] Read more', $file->translate( 'Read more' ) );
		$this->assertSame( '[DE] Designed with %s', $file->translate( 'Designed with %s' ) );
		$this->assertSame( "[DE] %d comment\0[DE] %d comments", $file->translate( '%d comment' ) );
	}

	public function test_a_run_of_a_post_fills_the_empty_texts_of_its_image(): void {
		$image = self::factory()->attachment->create_object(
			'lunch-box.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Lunch box',
				'post_content'   => '',
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'Hands packing bread and fruit into a lunch box' );
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Packing a lunch box',
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Pack wholegrain bread and fruit.</p><!-- /wp:paragraph -->',
			)
		);
		set_post_thumbnail( $post, $image );

		$started = $this->start_confirmed( self::deepl_body( array( $post ) ) );
		$this->assertSame( 1, $started['estimate']['media'] );
		$this->deepl->requests = array();

		$run = $this->work_unattended( (string) $started['job']['id'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertContains( 'media', array_column( array_column( $run['items'], 'object' ), 'kind' ) );
		$this->assertIsInt( ( new Sync() )->member_for( $post, 'de' )?->ref->id );

		$texts = array_merge( ...array_map( static fn ( array $request ): array => $request['body']['text'], $this->translations() ) );
		$this->assertContains( 'Hands packing bread and fruit into a lunch box', $texts, 'The image\'s alt text went to DeepL.' );
		$this->assertSame( $started['estimate']['characters'], $run['spent'] );

		wp_cache_delete( $image, 'post_meta' );
		$german = MediaTextsService::stored( $image )->of( 'de' );
		$this->assertSame( '[DE] Hands packing bread and fruit into a lunch box', $german[ MediaTexts::ALT ] );
		$this->assertSame( '[DE] Lunch box', $german[ MediaTexts::TITLE ] );
		$this->assertSame( 'Hands packing bread and fruit into a lunch box', get_post_meta( $image, '_wp_attachment_image_alt', true ), 'The main language\'s texts stay.' );
	}
}
