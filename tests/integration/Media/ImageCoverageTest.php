<?php
/**
 * Coverage counts per language the images that need texts, by the rule
 * runs follow, in a list of its own; and the parts, references and writes
 * of image texts that runs use.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Media;

use SiteChorus\Cli\StatusCommand;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Media\MediaParts;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\ApiTestCase;

final class ImageCoverageTest extends ApiTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->admin = $this->admin();
		wp_set_current_user( $this->admin );
	}

	/**
	 * An image with an alt text and a title.
	 *
	 * @param string               $title Title.
	 * @param array<string,string> $more  `caption`, `description`.
	 * @return int
	 */
	private function image( string $title, array $more = array() ): int {
		$id = self::factory()->attachment->create_object(
			sanitize_title( $title ) . '.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => $title,
				'post_excerpt'   => $more['caption'] ?? '',
				'post_content'   => $more['description'] ?? '',
			)
		);
		update_post_meta( $id, '_wp_attachment_image_alt', $title . ' in the garden' );

		return $id;
	}

	/**
	 * A published post with a featured image and content.
	 *
	 * @param int    $image   Featured image, 0 for none.
	 * @param string $content Content.
	 * @param string $status  Status.
	 * @return int
	 */
	private function post( int $image, string $content = '<p>Water every morning.</p>', string $status = 'publish' ): int {
		$post = self::factory()->post->create(
			array(
				'post_status'  => $status,
				'post_content' => $content,
			)
		);

		if ( $image > 0 ) {
			set_post_thumbnail( $post, $image );
		}

		return $post;
	}

	/**
	 * Count every post's words and images, as the background count does.
	 */
	private static function backfill(): void {
		while ( ( new WordCounts() )->remaining() > 0 ) {
			( new WordCounts() )->run_batch();
		}
	}

	public function test_coverage_counts_images_and_missing_texts_by_the_runs_rule(): void {
		$shared   = $this->image( 'Raised bed' );
		$own      = $this->image( 'Lettuce' );
		$filled   = $this->image( 'Beans' );
		$draft    = $this->image( 'Draft only' );
		$original = $this->post( $shared );
		$other    = $this->post( $filled );
		$this->post( $draft, '<p>Not published.</p>', 'draft' );

		// The German translation shows the shared image and one of its own.
		$german = EditionContext::creating_in( 'de', fn (): int => $this->post( $shared, '<p>Gießen.</p><img src="/l.jpg" alt="" class="wp-image-' . $own . '"/>' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $original ),
				array( 'id' => $german ),
			)
		);
		( new MediaTextsService() )->update(
			Actor::system(),
			$filled,
			'de',
			array(
				'alt'   => 'Bohnen im Garten',
				'title' => 'Bohnen',
			)
		);

		// Posts saved before images were listed have no list yet.
		delete_post_meta_by_key( MediaReferences::META );

		$before = $this->data( $this->api( 'GET', '/coverage' ) );
		$this->assertSame(
			array(
				array(
					'edition' => 'de',
					'images'  => 0,
					'missing' => 0,
				),
			),
			$before['media'],
			'Nothing is counted before the background count lists the images.'
		);

		self::backfill();
		$after = $this->data( $this->api( 'GET', '/coverage' ) );

		// The shared image (both versions show it) and the other post's image; never the translation's own or a draft's.
		$this->assertSame(
			array(
				array(
					'edition' => 'de',
					'images'  => 2,
					'missing' => 1,
				),
			),
			$after['media']
		);
		$this->assertSame( $before['items'], $after['items'], 'The rows stay as they are.' );

		wp_set_current_user( 0 );
		$cli = StatusCommand::report( Actor::command_line() );
		wp_set_current_user( $this->admin );
		$editions = array_column( $cli['editions'], null, 'edition' );
		$this->assertSame( 1, $editions['de']['images_missing'] );
		$this->assertSame( 0, $editions['en']['images_missing'] );

		// The run's filter selects the same image.
		$this->assertSame( 1, ( new Coverage() )->media( Actor::user( $this->admin ) )[0]['missing'] );
	}

	public function test_the_parts_of_an_image_and_the_texts_they_make(): void {
		$image      = $this->image(
			'Raised bed',
			array(
				'caption'     => 'Built from <strong>larch</strong> wood.',
				'description' => '<p>Two metres long.</p>',
			)
		);
		$attachment = get_post( $image );
		$parts      = new MediaParts();

		$this->assertSame( array( MediaTexts::ALT, MediaTexts::CAPTION, MediaTexts::TITLE, MediaTexts::DESCRIPTION ), MediaParts::to_fill( $attachment, 'de' ) );

		$segments = $parts->segments( $attachment, array( MediaTexts::ALT, MediaTexts::CAPTION ) );
		$this->assertSame( array( 'alt', 'caption' ), array_map( static fn ( $segment ): string => $segment->key, $segments ) );
		$this->assertSame( 'Built from <1>larch</1> wood.', $segments[1]->text );
		$this->assertSame( 1000, $segments[0]->max_length );

		$batch = $parts->batch( $attachment, 'de', $segments )->document;
		$this->assertSame(
			array(
				'kind'  => 'media',
				'id'    => $image,
				'type'  => 'attachment',
				'url'   => (string) wp_get_attachment_url( $image ),
				'title' => 'Raised bed',
			),
			$batch['object']
		);

		$texts = $parts->texts(
			$attachment,
			array( MediaTexts::ALT, MediaTexts::CAPTION, MediaTexts::DESCRIPTION ),
			array(
				'alt'     => 'Hochbeet im Garten',
				'caption' => 'Aus <1>Lärchenholz</1>.',
			)
		);
		$this->assertSame(
			array(
				'alt'     => 'Hochbeet im Garten',
				'caption' => 'Aus <strong>Lärchenholz</strong>.',
			),
			$texts['texts']
		);
		$this->assertSame( array( 'description' ), $texts['missing'] );

		$broken = $parts->texts( $attachment, array( MediaTexts::CAPTION ), array( 'caption' => 'Aus Lärchenholz.' ) );
		$this->assertSame( 'sitechorus_placeholder_mismatch', $broken['failed'][0]['code'] );

		// A field filled in the language is not taken.
		( new MediaTextsService() )->update( Actor::system(), $image, 'de', array( 'title' => 'Hochbeet' ) );
		$this->assertNotContains( MediaTexts::TITLE, MediaParts::to_fill( get_post( $image ), 'de' ) );
	}

	public function test_a_run_writes_only_empty_fields_cleaned_by_the_persons_rights(): void {
		$image = $this->image( 'Raised bed', array( 'caption' => 'A caption.' ) );
		( new MediaTextsService() )->update( Actor::system(), $image, 'de', array( 'alt' => 'Von Hand' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		add_filter(
			'map_meta_cap',
			static fn ( array $caps, string $cap, int $user_id ): array => 'unfiltered_html' === $cap && $user_id === $editor ? array( 'do_not_allow' ) : $caps,
			10,
			3
		);

		$result = ( new MediaTextsService() )->apply_run(
			Actor::user( $editor ),
			$image,
			'de',
			array(
				'alt'         => 'Hochbeet',
				'caption'     => 'Eine <script>alert(1)</script>Bildunterschrift.',
				'title'       => '<b>Hochbeet</b>',
				'description' => str_repeat( 'Lang ', 250 ),
			)
		);

		$this->assertSame( array( 'caption', 'title' ), $result['written'] );
		$this->assertSame( array( 'alt' ), $result['kept'] );
		$this->assertSame( 'description', $result['failed'][0]['field'] );
		$this->assertSame( 'sitechorus_text_too_long', $result['failed'][0]['code'] );

		wp_cache_delete( $image, 'post_meta' );
		$this->assertSame(
			array(
				MediaTexts::ALT     => 'Von Hand',
				MediaTexts::CAPTION => 'Eine alert(1)Bildunterschrift.',
				MediaTexts::TITLE   => 'Hochbeet',
			),
			MediaTextsService::stored( $image )->of( 'de' )
		);
	}

	public function test_a_posts_images_are_listed_when_it_is_saved(): void {
		$image = $this->image( 'Raised bed' );
		$post  = $this->post( 0 );

		$this->assertSame( array(), MediaReferences::from_meta( get_post_meta( $post, MediaReferences::META, true ) ), 'An empty list for a post without images.' );

		set_post_thumbnail( $post, $image );
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => '<p>Water every evening.</p>',
			)
		);

		$this->assertSame( array( $image ), MediaReferences::from_meta( get_post_meta( $post, MediaReferences::META, true ) ) );
	}
}
