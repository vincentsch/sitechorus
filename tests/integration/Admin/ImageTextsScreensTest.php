<?php
/**
 * The texts of images in the admin: the Translate page with images, the
 * Media Library's bulk action "Translate texts", the Overview's line about
 * images that need texts, and image items on the Jobs screen.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslatePage;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Editor\MediaLibrary;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\JobsTestCase;
use WPDieException;

final class ImageTextsScreensTest extends JobsTestCase {

	/**
	 * The person at the screen.
	 *
	 * @var int
	 */
	private int $person;

	public function set_up(): void {
		parent::set_up();

		$this->person = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->person );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		TranslatePage::handle();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * An image with its own alt text and title in the main language.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function image( string $title ): int {
		$id = self::factory()->attachment->create_object(
			sanitize_title( $title ) . '.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $title,
			)
		);
		update_post_meta( $id, '_wp_attachment_image_alt', 'A photo of a ' . strtolower( $title ) );

		return $id;
	}

	/**
	 * A published post with a featured image, its list of images counted.
	 *
	 * @param int $image Featured image.
	 * @return int
	 */
	private function post_with( int $image ): int {
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Packing a lunch',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Bread, apples and water.</p><!-- /wp:paragraph -->',
			)
		);
		set_post_thumbnail( $post, $image );
		( new WordCounts() )->count( get_post( $post ) );

		return $post;
	}

	/**
	 * A screen's HTML.
	 *
	 * @param callable():void      $render Renders the screen.
	 * @param array<string,string> $query  Query.
	 * @return string
	 */
	private function screen( callable $render, array $query ): string {
		$_GET = $query;
		ob_start();

		try {
			$render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	/**
	 * The Translate dialog's page.
	 *
	 * @param array<string,string> $query Query.
	 * @return string
	 */
	private function translate_page( array $query ): string {
		return $this->screen(
			array( TranslationsScreen::class, 'render' ),
			$query + array(
				'page' => Screens::TRANSLATIONS,
				'view' => 'translate',
			)
		);
	}

	public function test_the_translate_page_with_images_translates_those_images_and_never_a_filter(): void {
		$bread  = $this->image( 'Bread box' );
		$apples = $this->image( 'Apple tree' );

		// A post that misses German: a filter would take it, the images never do.
		self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$html = $this->translate_page(
			array(
				'objects'  => 'media:' . $bread . ',media:' . $apples,
				'editions' => 'de',
				'from'     => 'media',
				'source'   => 'wordpress-ai',
			)
		);
		$text = $this->text( $html );

		$this->assertStringContainsString( '2 images into German.', $text );
		$this->assertStringNotContainsString( 'Everything missing', $text );
		$this->assertStringContainsString( 'value="media:' . $bread . ',media:' . $apples . '"', $html, 'The form carries the images, not a filter.' );
		$this->assertStringNotContainsString( 'name="request_status"', $html );
		$this->assertStringContainsString( '2 images, about', $text );
		$this->assertStringNotContainsString( 'By hand', $text, 'By hand does not translate image texts.' );
		$this->assertMatchesRegularExpression( '/name="source" value="wordpress-ai" checked/', $html );
		$this->assertStringContainsString( 'Texts the images already have in these languages are kept.', $text );
		$this->assertStringNotContainsString( 'Translations are published right away', $text, 'A run of images makes no page, so it has no publish choice.' );
		$this->assertStringContainsString( 'wp sitechorus translate ' . $bread . ' ' . $apples . ' --kind=media --edition=de --source=wordpress-ai --dry-run', $text );
		$this->assertStringContainsString( 'Media Library', $text, 'Back to the Media Library.' );

		preg_match_all( '/<input type="hidden"[^>]* name="([^"]+)" value="([^"]*)"/', $html, $hidden, PREG_SET_ORDER );
		$fields = array();
		foreach ( $hidden as $field ) {
			$fields[ $field[1] ] = html_entity_decode( $field[2], ENT_QUOTES );
		}

		$_POST    = array(
			'source' => 'wordpress-ai',
			'start'  => '1',
		) + $fields + array( TranslatePage::NONCE_FIELD => wp_create_nonce( TranslatePage::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		$redirect = (string) TranslatePage::handle();
		$this->assertStringContainsString( 'page=sitechorus-jobs', $redirect );
		$this->assertMatchesRegularExpression( '/job=([0-9A-Z]{26})/', $redirect );
		preg_match( '/job=([0-9A-Z]{26})/', $redirect, $job );

		$run = $this->work( $job[1] );
		$this->assertSame( 'done', $run['status'] );
		$this->assertSame( array( 'media' ), array_values( array_unique( array_column( array_column( $run['items'], 'object' ), 'kind' ) ) ) );
		$this->assertSame( 'DE A photo of a bread box', MediaTextsService::stored( $bread )->text( 'de', 'alt' ) );
		$this->assertSame( 'DE Apple tree', MediaTextsService::stored( $apples )->text( 'de', 'title' ) );
	}

	public function test_one_image_is_named_by_its_title(): void {
		$bread = $this->image( 'Bread box' );

		$text = $this->text(
			$this->translate_page(
				array(
					'objects'  => 'media:' . $bread,
					'editions' => 'de',
					'from'     => 'media',
				)
			)
		);

		$this->assertStringContainsString( '"Bread box" into German.', $text );
	}

	public function test_bulk_translate_texts_in_the_media_library_goes_to_the_dialog_with_the_images(): void {
		$bread  = $this->image( 'Bread box' );
		$apples = $this->image( 'Apple tree' );
		$post   = self::factory()->post->create();

		$this->assertSame( array( 'trash' => 'Move to Trash' ) + array( MediaLibrary::BULK_TRANSLATE => 'Translate texts' ), MediaLibrary::bulk_actions( array( 'trash' => 'Move to Trash' ) ), 'Next to WordPress\'s own bulk actions.' );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-media' );

		$url = MediaLibrary::handle_bulk( admin_url( 'upload.php' ), MediaLibrary::BULK_TRANSLATE, array( $bread, (string) $apples, $post ) );

		$this->assertStringContainsString( 'page=sitechorus-translations', $url );
		$this->assertStringContainsString( 'view=translate', $url );
		$this->assertStringContainsString( 'objects=media%3A' . $bread . '%2Cmedia%3A' . $apples . '&', $url, 'Only the images, never the post.' );
		$this->assertStringContainsString( 'editions=de', $url, 'Into the language where the images miss texts.' );
		$this->assertStringContainsString( 'from=media', $url );

		$this->assertSame( admin_url( 'upload.php' ), MediaLibrary::handle_bulk( admin_url( 'upload.php' ), 'trash', array( $bread ) ), 'Other actions are left alone.' );
		$this->assertSame( admin_url( 'upload.php' ), MediaLibrary::handle_bulk( admin_url( 'upload.php' ), MediaLibrary::BULK_TRANSLATE, array( $post ) ), 'Nothing to translate without an image.' );
	}

	public function test_the_bulk_action_needs_the_right_to_translate(): void {
		$bread = $this->image( 'Bread box' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-media' );

		$this->expectException( WPDieException::class );
		MediaLibrary::handle_bulk( admin_url( 'upload.php' ), MediaLibrary::BULK_TRANSLATE, array( $bread ) );
	}

	public function test_the_bulk_action_needs_the_lists_nonce(): void {
		$bread = $this->image( 'Bread box' );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );

		$this->expectException( WPDieException::class );
		MediaLibrary::handle_bulk( admin_url( 'upload.php' ), MediaLibrary::BULK_TRANSLATE, array( $bread ) );
	}

	public function test_the_bulk_action_is_offered_to_translators_on_a_site_with_two_languages(): void {
		remove_all_filters( 'bulk_actions-upload' );
		remove_all_filters( 'handle_bulk_actions-upload' );

		MediaLibrary::on_load();
		$this->assertNotFalse( has_filter( 'bulk_actions-upload', array( MediaLibrary::class, 'bulk_actions' ) ) );
		$this->assertNotFalse( has_filter( 'handle_bulk_actions-upload', array( MediaLibrary::class, 'handle_bulk' ) ) );

		remove_all_filters( 'bulk_actions-upload' );
		remove_all_filters( 'handle_bulk_actions-upload' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		MediaLibrary::on_load();
		$this->assertFalse( has_filter( 'bulk_actions-upload', array( MediaLibrary::class, 'bulk_actions' ) ), 'Not for people who may not start runs.' );
	}

	public function test_the_overview_says_how_many_images_need_texts_and_opens_the_dialog_with_them(): void {
		$bread = $this->image( 'Bread box' );
		$this->post_with( $bread );

		$html = $this->screen( array( OverviewScreen::class, 'render' ), array( 'page' => Screens::OVERVIEW ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( '1 image needs texts in German.', $text );
		$this->assertMatchesRegularExpression( '/class="button" href="[^"]*view=translate&amp;media=missing&amp;editions=de&amp;from=overview" data-sitechorus-translate="\{&quot;selection&quot;:\{&quot;media&quot;:\{&quot;filter&quot;:\{&quot;status&quot;:&quot;missing&quot;,&quot;edition&quot;:&quot;de&quot;\}\}\},&quot;editions&quot;:\[&quot;de&quot;\],&quot;from&quot;:&quot;overview&quot;\}"[^>]*>Translate<span class="screen-reader-text"> the texts of images in German</', self::ampersands( $html ) );

		// Without JavaScript the link is the Translate page with those images.
		$page = $this->text(
			$this->translate_page(
				array(
					'media'    => 'missing',
					'editions' => 'de',
					'from'     => 'overview',
				)
			)
		);
		$this->assertStringContainsString( 'Image texts missing in German: 1 image.', $page );
		$this->assertStringContainsString( 'wp sitechorus translate --kind=media --status=missing --edition=de', $page );

		// Once the image has its German texts, the line goes.
		( new MediaTextsService() )->update(
			\SiteChorus\Security\Actor::user( $this->person ),
			$bread,
			'de',
			array(
				'alt'   => 'Eine Brotdose',
				'title' => 'Brotdose',
			)
		);

		$this->assertStringNotContainsString( 'need texts in German', $this->text( $this->screen( array( OverviewScreen::class, 'render' ), array( 'page' => Screens::OVERVIEW ) ) ) );
	}

	public function test_the_jobs_screen_names_image_items_and_retries_a_failed_one(): void {
		$bread = $this->image( 'Bread box' );
		$post  = $this->post_with( $bread );

		$job = $this->start_ai( array( $post ) );
		$run = $this->work( $job );

		$this->assertSame( 'done', $run['status'] );
		$this->assertSame( array( 'post', 'media' ), array_column( array_column( $run['items'], 'object' ), 'kind' ), 'The post brings its image along.' );

		$html = $this->screen(
			array( JobsScreen::class, 'render' ),
			array(
				'page' => Screens::JOBS,
				'job'  => $job,
			)
		);
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Bread box Image texts', $text, 'The image is named by its title and typed as image texts, not a post.' );
		$this->assertStringContainsString( 'Translated the alt text and title.', $text );
		$this->assertStringContainsString( 'post.php?post=' . $bread . '&#038;action=edit', $html, 'Open the image, whose Languages box shows its texts.' );
		$this->assertStringContainsString( 'Open the image', $text );

		// A run of the image alone that fails: Retry opens the dialog with that image.
		delete_post_meta( $bread, '_sitechorus_media_texts' );
		$this->ai->queue = array( 'http_error' );
		$alone           = (string) $this->start_confirmed(
			array(
				'selection' => array( 'media' => array( 'ids' => array( $bread ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['job']['id'];
		$failed          = $this->work( $alone );

		$this->assertSame( 'failed', $failed['items'][0]['status'] );

		$html = $this->screen(
			array( JobsScreen::class, 'render' ),
			array(
				'page' => Screens::JOBS,
				'job'  => $alone,
			)
		);
		$this->assertMatchesRegularExpression( '/data-sitechorus-translate="[^"]*&quot;objects&quot;:\[\{&quot;kind&quot;:&quot;media&quot;,&quot;id&quot;:' . $bread . '\}\][^"]*"[^>]*>Retry</', $html, 'The failed image is retried as an image.' );
		$this->assertStringContainsString( 'objects=media%3A' . $bread, $html );

		// Someone writes the texts by hand: the failed image is in order now, with nothing more to do.
		( new MediaTextsService() )->update(
			\SiteChorus\Security\Actor::user( $this->person ),
			$bread,
			'de',
			array(
				'alt'   => 'Eine Brotdose',
				'title' => 'Brotdose',
			)
		);

		$html = $this->screen(
			array( JobsScreen::class, 'render' ),
			array(
				'page' => Screens::JOBS,
				'job'  => $alone,
			)
		);
		$text = $this->text( $html );

		$this->assertStringContainsString( 'It is up to date now.', $text );
		$this->assertStringContainsString( (string) $failed['items'][0]['error']['message'], $text, 'The run\'s own sentence stays.' );
		$this->assertStringNotContainsString( (string) $failed['items'][0]['error']['next_step']['text'], $text, 'A settled item needs no next step.' );
		$this->assertDoesNotMatchRegularExpression( '/>Retry</', $html );
	}
}
