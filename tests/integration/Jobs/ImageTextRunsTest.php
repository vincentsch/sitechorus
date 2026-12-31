<?php
/**
 * Runs translate the texts of images: one item per image and language,
 * taken along by every run that translates whole posts with a source that
 * translates image texts, or selected on their own; a run fills only texts
 * that are empty when it writes and never changes a stored one.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Cli\TranslateCommand;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Jobs\FailedItems;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\JobView;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Jobs\Selection;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\JobsTestCase;

final class ImageTextRunsTest extends JobsTestCase {

	/**
	 * An image with its own texts in the main language.
	 *
	 * @param string               $title Title.
	 * @param array<string,string> $more  `alt`, `caption`, `description`.
	 * @return int
	 */
	private function image( string $title = 'Tomato seedlings', array $more = array( 'alt' => 'Young tomato plants on a windowsill' ) ): int {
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

		if ( isset( $more['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $more['alt'] );
		}

		return $id;
	}

	/**
	 * A published post with a featured image.
	 *
	 * @param string $title Title.
	 * @param int    $image Featured image.
	 * @param string $more  More content.
	 * @return int
	 */
	private function post_with( string $title, int $image, string $more = '' ): int {
		$post = self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Water them every morning.</p>\n<!-- /wp:paragraph -->" . $more,
			)
		);

		set_post_thumbnail( $post, $image );

		return $post;
	}

	/**
	 * The items of a run of one kind.
	 *
	 * @param array<string,mixed> $run  Run.
	 * @param string              $kind Kind.
	 * @return list<array<string,mixed>>
	 */
	private static function items_of( array $run, string $kind ): array {
		return array_values( array_filter( $run['items'], static fn ( array $item ): bool => $kind === $item['object']['kind'] ) );
	}

	/**
	 * The German texts of an image.
	 *
	 * @param int $image Image.
	 * @return array<string,string>
	 */
	private static function german( int $image ): array {
		wp_cache_delete( $image, 'post_meta' );

		return MediaTextsService::stored( $image )->of( 'de' );
	}

	public function test_a_run_of_posts_fills_the_empty_texts_of_their_images(): void {
		$image = $this->image();
		$post  = $this->post_with( 'Raising tomatoes', $image );

		$dry      = $this->estimate(
			array(
				'selection' => array( 'filter' => array( 'status' => 'missing' ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$estimate = $dry['estimate'];

		$this->assertContains( 'Fill the missing texts of 1 image; texts that are already there stay as they are.', $dry['summary'] );
		$this->assertNotContains( 'Create and publish 3 translations.', $dry['summary'], 'An image item makes no translation.' );
		$this->assertSame( 1, $estimate['posts'] );
		$this->assertSame( 1, $estimate['media'] );
		$this->assertSame( 1, $estimate['outside_coverage']['images'] );
		$this->assertGreaterThan( 0, $estimate['outside_coverage']['words'] );
		$this->assertStringContainsString( 'the texts of 1 image', (string) $estimate['outside_coverage']['sentence'] );
		$this->assertStringStartsWith( '1 post and 1 category, about ', $estimate['sentence'], 'The estimate counts what was selected.' );
		$this->assertStringNotContainsString( 'image', $estimate['sentence'] );
		$this->assertSame( 'Also the texts of 1 image they use.', JobView::estimate_images_sentence( $estimate ), 'The image that comes along is named in its own sentence.' );

		$run = $this->work( $this->start_ai( array( $post ) ) );

		$this->assertSame( 'done', $run['status'] );
		$this->assertCount( 1, self::items_of( $run, 'post' ) );
		$images = self::items_of( $run, 'media' );
		$this->assertCount( 1, $images );
		$this->assertSame( $image, $images[0]['object']['id'] );
		$this->assertNull( $images[0]['post'], 'An image is never taken for a post.' );
		$this->assertSame( 'Tomato seedlings', $images[0]['title'] );
		$this->assertSame( 'done', $images[0]['status'] );
		$this->assertSame( 'Translated the alt text and title.', $images[0]['note'] );

		$this->assertSame(
			array(
				MediaTexts::ALT   => 'DE Young tomato plants on a windowsill',
				MediaTexts::TITLE => 'DE Tomato seedlings',
			),
			self::german( $image )
		);
		$this->assertSame( 'Young tomato plants on a windowsill', get_post_meta( $image, '_wp_attachment_image_alt', true ), 'The main texts stay as they are.' );
		$this->assertSame( 'Tomato seedlings', get_post_field( 'post_title', $image ) );
	}

	public function test_a_persons_text_stays_and_a_filled_image_gets_no_item(): void {
		$image = $this->image(
			'Tomato seedlings',
			array(
				'alt'     => 'Young tomato plants',
				'caption' => 'Sown in March.',
			)
		);
		( new MediaTextsService() )->update( Actor::system(), $image, 'de', array( 'alt' => 'Junge Tomaten von Hand' ) );
		$post = $this->post_with( 'Raising tomatoes', $image );

		$run   = $this->work( $this->start_ai( array( $post ) ) );
		$items = self::items_of( $run, 'media' );

		$this->assertCount( 1, $items );
		$this->assertSame( 'Translated the caption and title.', $items[0]['note'] );
		$this->assertSame(
			array(
				MediaTexts::ALT     => 'Junge Tomaten von Hand',
				MediaTexts::CAPTION => 'DE Sown in March.',
				MediaTexts::TITLE   => 'DE Tomato seedlings',
			),
			self::german( $image )
		);

		// Every text is filled now: the next run of the post takes no image.
		$filled = $this->image( 'Bean poles' );
		( new MediaTextsService() )->update(
			Actor::system(),
			$filled,
			'de',
			array(
				'alt'   => 'Bohnenstangen',
				'title' => 'Bohnenstangen',
			)
		);
		$other = $this->post_with( 'Beans', $filled );

		$this->assertSame( array(), self::items_of( $this->work( $this->start_ai( array( $other ) ) ), 'media' ) );
	}

	public function test_a_text_written_between_the_estimate_and_the_write_is_kept_and_named(): void {
		$image = $this->image();
		$post  = $this->post_with( 'Raising tomatoes', $image );
		$job   = $this->start_ai( array( $post ) );

		// Someone writes the alt text while the run waits.
		( new MediaTextsService() )->update( Actor::system(), $image, 'de', array( 'alt' => 'Tomaten am Fenster' ) );

		$item = self::items_of( $this->work( $job ), 'media' )[0];

		$this->assertSame( 'done', $item['status'] );
		$this->assertSame( 'Translated the title. Kept the alt text, which someone wrote in the meantime.', $item['note'] );
		$this->assertSame( 'Tomaten am Fenster', self::german( $image )[ MediaTexts::ALT ] );
		$this->assertSame( 'DE Tomato seedlings', self::german( $image )[ MediaTexts::TITLE ] );
	}

	public function test_an_image_shown_by_three_posts_is_one_item_per_language(): void {
		$this->add_edition( 'fr', 'French' );
		$image = $this->image();
		$posts = array(
			$this->post_with( 'Raising tomatoes', $image ),
			$this->post_with( 'Watering tomatoes', $image ),
			$this->post_with( 'Feeding tomatoes', $image ),
		);

		$run = $this->work( $this->start_ai( $posts, array( 'de', 'fr' ) ) );

		$this->assertCount( 6, self::items_of( $run, 'post' ) );
		$images = self::items_of( $run, 'media' );
		$this->assertCount( 2, $images );
		$this->assertEqualsCanonicalizing( array( 'de', 'fr' ), array_column( $images, 'edition' ) );

		// The run's line counts images among its items.
		$this->assertSame( 8, array_sum( $run['counts'] ) );
	}

	public function test_an_up_to_date_post_is_skipped_and_its_image_is_still_filled(): void {
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Raising tomatoes',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water them every morning.</p><!-- /wp:paragraph -->',
			)
		);
		$this->work( $this->start_ai( array( $post ) ) );

		// The image comes later; the translation shows it too.
		$image       = $this->image();
		$translation = (int) ( new \SiteChorus\Sync\Sync() )->member_for( $post, 'de' )?->ref->id;
		set_post_thumbnail( $post, $image );
		set_post_thumbnail( $translation, $image );
		( new \SiteChorus\Sync\Sync() )->mark_up_to_date( Actor::system(), $translation );

		$run = $this->work( $this->start_ai( array( $post ) ) );

		$this->assertSame( 'skipped', self::items_of( $run, 'post' )[0]['status'] );
		$this->assertSame( 'done', self::items_of( $run, 'media' )[0]['status'] );
		$this->assertSame( 'DE Tomato seedlings', self::german( $image )[ MediaTexts::TITLE ] );
	}

	public function test_updating_one_up_to_date_translation_still_fills_its_image(): void {
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Raising beans',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water them every evening.</p><!-- /wp:paragraph -->',
			)
		);
		$this->work( $this->start_ai( array( $post ) ) );

		$image       = $this->image();
		$translation = (int) ( new \SiteChorus\Sync\Sync() )->member_for( $post, 'de' )?->ref->id;
		set_post_thumbnail( $post, $image );
		set_post_thumbnail( $translation, $image );
		( new \SiteChorus\Sync\Sync() )->mark_up_to_date( Actor::system(), $translation );

		// The route that updates one translation: the post is up to date, its image still misses its German texts.
		$body = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
		);
		$dry  = $this->data( $this->api( 'POST', '/content/post/' . $post . '/sync', array(), $body + array( 'dry_run' => true ) ) );

		$this->assertSame( 1, $dry['estimate']['media'] );

		$started = $this->api( 'POST', '/content/post/' . $post . '/sync', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );

		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );

		$run = $this->work( (string) $this->data( $started )['job']['id'] );

		$this->assertSame( 'skipped', self::items_of( $run, 'post' )[0]['status'] );
		$this->assertSame( 'done', self::items_of( $run, 'media' )[0]['status'] );
		$this->assertSame( 'DE Tomato seedlings', self::german( $image )[ MediaTexts::TITLE ] );
	}

	public function test_no_image_is_filled_in_the_main_language_or_for_a_post_already_in_the_target_language(): void {
		$image = $this->image( 'Lunch box' );
		$post  = $this->post_with( 'Brotdose packen', $image );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $post ), 'de' );

		// Into the main language: the image's texts there are its own, which runs never write.
		$into_main = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'en' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 1, $into_main['estimate']['posts'] );
		$this->assertSame( 0, $into_main['estimate']['media'] );

		// Into its own language: the post is left out, and so are its images.
		$own = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 0, $own['estimate']['media'] );

		$run = $this->work( $this->start_ai( array( $post ), array( 'en' ) ) );

		$this->assertSame( array(), self::items_of( $run, 'media' ) );
		$this->assertSame( 'done', self::items_of( $run, 'post' )[0]['status'] );
		wp_cache_delete( $image, 'post_meta' );
		$this->assertSame( array(), MediaTextsService::stored( $image )->of( 'en' ) );
	}

	public function test_an_image_another_run_translates_is_not_selected_again(): void {
		$busy  = $this->image();
		$free  = $this->image( 'Bean poles' );
		$first = $this->start_ai( array( $this->post_with( 'Raising tomatoes', $busy ) ) );
		$this->post_with( 'Growing beans', $free );

		// While that run waits, the Overview's "Translate" (the images that miss a text) and the Media Library's action (IDs) leave its image to it.
		foreach ( array(
			array(
				'filter' => array(
					'edition' => 'de',
					'status'  => 'missing',
				),
			),
			array( 'ids' => array( $busy, $free ) ),
		) as $media ) {
			$estimate = $this->estimate(
				array(
					'selection' => array( 'media' => $media ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			);

			$this->assertSame( 1, $estimate['estimate']['media'], (string) wp_json_encode( $media ) );
		}

		$this->work( $first );
		$calls = count( $this->ai->calls );
		$run   = $this->work(
			(string) $this->start_confirmed(
				array(
					'selection' => array( 'media' => array( 'ids' => array( $busy, $free ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['job']['id']
		);

		// Only the other image is sent: the first run filled the texts of the image it translated.
		$this->assertSame( $calls + 1, count( $this->ai->calls ) );
		$this->assertSame( 'DE Bean poles', self::german( $free )[ MediaTexts::TITLE ] );
	}

	public function test_which_images_a_post_shows(): void {
		$featured = $this->image( 'Featured' );
		$gallery  = $this->image( 'Gallery one' );
		$inline   = $this->image( 'Inline without alt' );
		$with_alt = $this->image( 'Inline with alt' );
		$content  = "\n[gallery ids=\"{$gallery}\"]\n"
			. "<!-- wp:image {\"id\":{$inline}} -->\n<figure class=\"wp-block-image\"><img src=\"/a.jpg\" alt=\"\" class=\"wp-image-{$inline}\"/></figure>\n<!-- /wp:image -->\n"
			. "<!-- wp:image {\"id\":{$with_alt}} -->\n<figure class=\"wp-block-image\"><img src=\"/b.jpg\" alt=\"Written in the post\" class=\"wp-image-{$with_alt}\"/></figure>\n<!-- /wp:image -->";
		$post     = $this->post_with( 'Garden photos', $featured, $content );

		$this->assertSame( array( $featured, $gallery, $inline ), MediaReferences::of_post( get_post( $post ) ) );

		// The list is cached with the word count.
		( new WordCounts() )->count( get_post( $post ) );
		$this->assertSame( array( $featured, $gallery, $inline ), get_post_meta( $post, MediaReferences::META, true ) );

		$run = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertEqualsCanonicalizing( array( $featured, $gallery, $inline ), array_column( array_column( self::items_of( $run, 'media' ), 'object' ), 'id' ), 'An image with its own alt text in the content is a part of the post.' );
	}

	public function test_by_hand_takes_no_images_and_refuses_a_media_selection(): void {
		$image = $this->image();
		$post  = $this->post_with( 'Raising tomatoes', $image );

		$run = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $run->get_status(), (string) wp_json_encode( $run->get_data() ) );
		$this->assertSame( array(), self::items_of( $this->work( (string) $this->data( $run )['job']['id'] ), 'media' ) );

		$refused = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'media' => array( 'ids' => array( $image ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
				'dry_run'   => true,
			)
		);
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'sitechorus_media_unsupported', $this->code( $refused ) );
		$this->assertContains( 'wordpress-ai', $this->data( $refused )['data']['details']['sources'] );

		$sources = array_column( $this->data( $this->api( 'GET', '/sources' ) )['items'], 'capabilities', 'id' );
		$this->assertTrue( $sources['wordpress-ai']['media'] );
		$this->assertFalse( $sources['manual']['media'] );
		$this->assertFalse( $sources['agent']['media'] );
	}

	public function test_images_selected_on_their_own_count_toward_the_run(): void {
		$first  = $this->image( 'Tomato seedlings' );
		$second = $this->image( 'Bean poles' );
		$this->post_with( 'Raising tomatoes', $first );

		// By ID.
		$run = $this->work(
			(string) $this->start_confirmed(
				array(
					'selection' => array( 'media' => array( 'ids' => array( $second ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['job']['id']
		);
		$this->assertSame( '1 of 1 done.', $run['summary'] );
		$this->assertSame( 'DE Bean poles', self::german( $second )[ MediaTexts::TITLE ] );

		// The images coverage counts that miss a text: only those its content shows.
		foreach ( get_posts(
			array(
				'post_type'   => 'post',
				'numberposts' => -1,
			)
		) as $post ) {
			( new WordCounts() )->count( $post );
		}

		$estimate = $this->estimate(
			array(
				'selection' => array( 'media' => array( 'filter' => array( 'edition' => 'de' ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
		$this->assertSame( 1, $estimate['media'] );
		$this->assertSame( 0, $estimate['posts'] );
		$this->assertSame( 1, $estimate['items']['create'] );

		// The command line asks for the same.
		$request = TranslateCommand::requests( array(), JobItem::KIND_MEDIA, array( 'de' ), 'wordpress-ai', 'missing', null )[0]( null );
		$this->assertSame( '{"media":{"filter":{"status":"missing"}}}', wp_json_encode( $request->selection->to_array() ) );
	}

	public function test_take_of_one_part_adds_no_images(): void {
		$image = $this->image();
		$post  = $this->post_with( 'Raising tomatoes', $image );
		$key   = $this->key_of( $post, 'every morning' );
		$run   = static fn ( string $operation ): RunRequest => new RunRequest( Selection::ids( array( $post ) ), array( 'de' ), 'wordpress-ai', null, null, $operation, Job::OPERATION_TAKE === $operation ? $key : '' );
		$admin = Actor::user( get_current_user_id() );

		$this->assertSame( 1, ( new JobService() )->preview( $admin, $run( Job::OPERATION_RUN ) )['media'] );
		$this->assertSame( 0, ( new JobService() )->preview( $admin, $run( Job::OPERATION_TAKE ) )['media'], '"Translate this part" stays about the part.' );
	}

	public function test_an_image_the_person_may_not_edit_is_skipped_without_a_warning(): void {
		$image = $this->image();
		$post  = $this->post_with( 'Raising tomatoes', $image );

		add_filter(
			'map_meta_cap',
			static fn ( array $caps, string $cap, int $user_id, array $args ): array => 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $image ? array( 'do_not_allow' ) : $caps,
			10,
			4
		);

		$run  = $this->work( $this->start_ai( array( $post ) ) );
		$item = self::items_of( $run, 'media' )[0];

		$this->assertSame( 'skipped', $item['status'] );
		$this->assertSame( 'You may not change the texts of this image.', $item['note'] );
		$this->assertSame( 0, $item['parts_kept'] );
		$this->assertSame( array(), self::german( $image ) );
		$this->assertSame( array(), array_values( array_filter( $this->data( $this->api( 'GET', '/status' ) )['attention'], static fn ( array $row ): bool => str_starts_with( $row['kind'], 'run' ) ) ) );
	}

	public function test_a_text_longer_than_its_translation_can_be_is_never_sent(): void {
		// 1,079 characters in the main language: no translation of it could be kept.
		$long  = trim( str_repeat( 'Sown in March under glass. ', 40 ) );
		$image = $this->image(
			'Tomato seedlings',
			array(
				'alt'         => 'Young tomato plants',
				'description' => $long,
			)
		);
		$post  = $this->post_with( 'Raising tomatoes', $image );

		$run  = $this->work( $this->start_ai( array( $post ) ) );
		$item = self::items_of( $run, 'media' )[0];

		$this->assertSame( 'done', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'Translated the alt text and title. The description of this image is longer than the 1,000 characters its translation can have. Shorten it to have it translated.', $item['note'] );
		$this->assertArrayNotHasKey( MediaTexts::DESCRIPTION, self::german( $image ) );
		$this->assertSame( array(), array_values( array_filter( $this->ai->calls, static fn ( array $call ): bool => str_contains( $call['prompt'], 'Sown in March' ) ) ), 'The description is never sent.' );

		// Nothing is left that a run could fill: coverage counts no image as missing, and a run of the post takes none.
		( new WordCounts() )->count( get_post( $post ) );
		$this->assertSame( array(), self::items_of( $this->work( $this->start_ai( array( $post ) ) ), 'media' ) );
		$missing = $this->estimate(
			array(
				'selection' => array( 'media' => array( 'filter' => array( 'edition' => 'de' ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
		$this->assertSame( 0, $missing['media'] );

		// Chosen on its own, the image says why nothing was sent.
		$alone = $this->work(
			(string) $this->start_confirmed(
				array(
					'selection' => array( 'media' => array( 'ids' => array( $image ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['job']['id']
		);
		$this->assertSame( 'skipped', $alone['items'][0]['status'] );
		$this->assertSame( 'This image has its alt text and title in German already. The description of this image is longer than the 1,000 characters its translation can have, so nothing was sent. Shorten it to have it translated.', $alone['items'][0]['note'] );
	}

	public function test_a_failed_image_whose_texts_someone_wrote_is_settled(): void {
		$image = $this->image( 'Tomato seedlings', array( 'alt' => trim( str_repeat( 'Tomato ', 143 ) ) ) );
		$run   = $this->work( $this->start_ai( array( $this->post_with( 'Raising tomatoes', $image ) ) ) );
		$item  = self::items_of( $run, 'media' )[0];

		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( array(), ( new FailedItems() )->settled( (string) $run['id'] ) );

		( new MediaTextsService() )->update( Actor::system(), $image, 'de', array( 'alt' => 'Tomatenpflanzen' ) );

		$this->assertSame( array( (string) $item['id'] => FailedItems::IN_ORDER ), ( new FailedItems() )->settled( (string) $run['id'] ) );
	}

	public function test_a_failed_image_is_retried_as_an_image(): void {
		// A main alt text of 1,000 characters, the most a media text has: its translation is longer.
		$alt   = trim( str_repeat( 'Tomato ', 143 ) );
		$image = $this->image( 'Tomato seedlings', array( 'alt' => $alt ) );
		$post  = $this->post_with( 'Raising tomatoes', $image );

		$run  = $this->work( $this->start_ai( array( $post ) ) );
		$item = self::items_of( $run, 'media' )[0];

		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertNull( $item['post'] );
		$this->assertSame( array( 'alt' ), $item['error']['details']['fields'] );
		$this->assertSame( 'done', self::items_of( $run, 'post' )[0]['status'], 'A failed image never holds its post back.' );
		$this->assertSame( 'DE Tomato seedlings', self::german( $image )[ MediaTexts::TITLE ], 'The texts that fit are written.' );

		$job = (string) $run['id'];
		update_post_meta( $image, '_wp_attachment_image_alt', 'Young tomato plants' );

		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$done  = $this->work( (string) $retry['job']['id'] );

		$this->assertSame( array( 'media' ), array_column( array_column( $done['items'], 'object' ), 'kind' ), 'The retry takes the image as an image.' );
		$this->assertSame( 'done', $done['items'][0]['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertSame( 'DE Young tomato plants', self::german( $image )[ MediaTexts::ALT ] );
		$this->assertSame( array( (string) $item['id'] ), ( new JobItemsTable() )->failed_and_settled_later( $job ) );
	}
}
