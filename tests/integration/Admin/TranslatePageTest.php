<?php
/**
 * The Translate dialog's page: the estimate first, its confirmation, the
 * redirect to the run, and By hand's copies in the request.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\TranslatePage;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;

final class TranslatePageTest extends JobsTestCase {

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
	 * English posts.
	 *
	 * @param int $count How many.
	 * @return list<int>
	 */
	private function posts( int $count ): array {
		$ids = array();

		for ( $index = 1; $index <= $count; $index++ ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_title'   => 'Garden note ' . $index,
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:paragraph --><p>Water the beds in the morning, number ' . $index . '.</p><!-- /wp:paragraph -->',
				)
			);
		}

		return $ids;
	}

	/**
	 * The dialog's page.
	 *
	 * @param array<string,string> $query Query.
	 * @return string HTML.
	 */
	private function render( array $query ): string {
		// Posts only: the site's default category would be an item too.
		$_GET = $query + array(
			'page' => Screens::TRANSLATIONS,
			'view' => 'translate',
			'type' => 'post:post',
		);
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Submit the dialog's form as the page printed it, with changes.
	 *
	 * @param string               $html    The page.
	 * @param array<string,string> $changes Fields to change or add.
	 * @return string|null Redirect.
	 */
	private function submit( string $html, array $changes ): ?string {
		preg_match_all( '/<input type="hidden"[^>]* name="([^"]+)" value="([^"]*)"/', $html, $hidden, PREG_SET_ORDER );
		$fields = array();

		foreach ( $hidden as $field ) {
			$fields[ $field[1] ] = html_entity_decode( $field[2], ENT_QUOTES );
		}

		$_POST    = $changes + $fields + array( TranslatePage::NONCE_FIELD => wp_create_nonce( TranslatePage::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return TranslatePage::handle();
	}

	/**
	 * Rows of the jobs table by status.
	 *
	 * @return array<string,int>
	 */
	private function job_rows(): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $wpdb->prefix . 'sitechorus_jobs' ), ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'n', 'status' ) );
	}

	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	public function test_two_languages_count_the_selected_posts_whatever_the_source_and_name_the_images_apart(): void {
		$this->add_edition( 'fr', 'French' );
		$ids   = $this->posts( 2 );
		$image = self::factory()->attachment->create_object(
			'herb-spiral.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Herb spiral',
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'A spiral of stones planted with herbs' );
		set_post_thumbnail( $ids[0], $image );
		$query = array(
			'objects'  => 'post:' . $ids[0] . ',post:' . $ids[1],
			'editions' => 'de,fr',
		);

		// WordPress AI takes the image along: the heading and the button still count the two posts, and the image has a sentence of its own.
		$html = $this->render( $query + array( 'source' => 'wordpress-ai' ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( '2 posts into German and French.', $text );
		$this->assertStringContainsString( '<p class="sc-translate-images sc-muted" data-sitechorus-images>Also the texts of 1 image these posts use.</p>', $html );
		$this->assertMatchesRegularExpression( '/class="button button-primary">Translate 2 posts into 2 languages</', $html );
		$this->assertStringContainsString( '2 posts, about ', $text, 'The estimate uses the heading\'s words.' );
		$this->assertStringNotContainsString( 'image,', $text );

		// By hand takes no image: the same count, and nothing about images.
		$html = $this->render( $query + array( 'source' => 'manual' ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( '2 posts into German and French.', $text );
		$this->assertStringNotContainsString( 'data-sitechorus-images', $html );
		$this->assertMatchesRegularExpression( '/class="button button-primary">Copy 2 posts into 2 languages</', $html );

		// The button names the same as the dialog's (`primaryLabel()` in logic.js).
		$estimate = array(
			'posts'         => 22,
			'post_types'    => array(
				'post' => 20,
				'page' => 2,
			),
			'media'         => 2,
			'media_items'   => 2,
			'items'         => array(
				'create' => 24,
				'update' => 0,
			),
			'work_objects'  => 22,
			'work_editions' => 1,
		);
		$this->assertSame( 'Translate 22 items', TranslatePage::primary_label( 'wordpress-ai', $estimate ), 'Two types are items on the button.' );
		$this->assertSame( 'Translate 22 posts', TranslatePage::primary_label( 'wordpress-ai', array( 'post_types' => array( 'post' => 22 ) ) + $estimate ) );
		$again = array(
			'post_types' => array( 'post' => 22 ),
			'items'      => array( 'update' => 22 ),
		);
		$this->assertSame( 'Translate 22 posts again', TranslatePage::primary_label( 'wordpress-ai', $again + $estimate, false, true ) );
	}

	public function test_when_only_the_images_of_translated_posts_have_work_the_button_names_the_images(): void {
		$ids    = $this->posts( 2 );
		$images = array();

		foreach ( $ids as $index => $id ) {
			// No text yet, so the posts' run takes no image along.
			$images[] = self::factory()->attachment->create_object(
				'bed-' . $index . '.jpg',
				0,
				array(
					'post_mime_type' => 'image/jpeg',
					'post_type'      => 'attachment',
					'post_title'     => '',
				)
			);
			set_post_thumbnail( $id, $images[ $index ] );
		}

		$job = $this->work( $this->start_ai( $ids ) );
		$this->assertSame( 'done', $job['status'] );

		// The images get their alt texts after the posts were translated.
		update_post_meta( $images[0], '_wp_attachment_image_alt', 'A raised bed of lettuce' );
		update_post_meta( $images[1], '_wp_attachment_image_alt', 'A watering can by the beds' );

		$html = $this->render(
			array(
				'objects'  => 'post:' . $ids[0] . ',post:' . $ids[1],
				'editions' => 'de',
				'source'   => 'wordpress-ai',
			)
		);
		$text = $this->text( $html );
		$this->assertStringContainsString( '2 images into German.', $text );
		$this->assertStringContainsString( '2 other items are left as they are.', $text );
		$this->assertStringContainsString( '2 images, about ', $text );
		$this->assertStringNotContainsString( 'Also the texts of', $text, 'The images are named already.' );
		$this->assertMatchesRegularExpression( '/class="button button-primary">Translate 2 images</', $html, 'The posts are up to date, so the images are what the run translates.' );
		$this->assertStringNotContainsString( 'Translate 0', $text );

		// The same with several languages, as the dialog says it (`primaryLabel()` in logic.js).
		$estimate = array(
			'posts'         => 3,
			'post_types'    => array( 'post' => 3 ),
			'media'         => 2,
			'media_items'   => 6,
			'items'         => array(
				'create' => 6,
				'update' => 0,
			),
			'work_objects'  => 0,
			'work_editions' => 3,
		);
		$this->assertSame( 'Translate 2 images into 3 languages', TranslatePage::primary_label( 'wordpress-ai', $estimate ) );
		$this->assertNull( TranslatePage::primary_label( 'wordpress-ai', array( 'items' => array( 'create' => 0 ) ) + $estimate ), 'Nothing to do has no button.' );
	}

	public function test_the_page_counts_only_the_selected_posts_that_have_something_to_translate(): void {
		[ $done, $missing ] = $this->posts( 2 );
		$this->work( $this->start_ai( array( $done ) ) );
		$query = array(
			'editions' => 'de',
			'source'   => 'wordpress-ai',
		);

		$html = $this->render( $query + array( 'objects' => 'post:' . $done . ',post:' . $missing ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( '1 post into German.', $text );
		$this->assertStringContainsString( '1 other item is left as it is.', $text );
		$this->assertStringContainsString( '1 post, about ', $text );
		$this->assertStringNotContainsString( '2 posts', $text );
		$this->assertMatchesRegularExpression( '/class="button button-primary">Translate 1 post</', $html );

		// One post that is up to date is named, not counted.
		$text = $this->text( $this->render( $query + array( 'objects' => 'post:' . $done ) ) );
		$this->assertStringContainsString( '"Garden note 1" in German.', $text, 'It has a German version, so this would be an update.' );
		$this->assertStringNotContainsString( 'left as it is', $text );
	}

	public function test_an_update_says_once_what_happens_and_offers_no_choice_for_new_translations(): void {
		$ids = $this->posts( 2 );
		$this->work( $this->start_ai( $ids ) );

		foreach ( $ids as $id ) {
			wp_update_post(
				array(
					'ID'           => $id,
					'post_content' => '<!-- wp:paragraph --><p>Water the beds in the evening, number ' . $id . '.</p><!-- /wp:paragraph -->',
				)
			);
		}

		$html = $this->render(
			array(
				'objects'  => 'post:' . $ids[0] . ',post:' . $ids[1],
				'editions' => 'de',
				'source'   => 'wordpress-ai',
			)
		);
		$text = $this->text( $html );
		$this->assertMatchesRegularExpression( '/class="button button-primary">Update 2 posts</', $html );
		$this->assertStringContainsString( 'Updates in German are published right away.', $text );
		$this->assertStringNotContainsString( 'Translations are published right away.', $text, 'An update makes no new translation.' );
		$this->assertStringNotContainsString( 'New translations', $text );
		$this->assertStringContainsString( '2 posts in German.', $text );
		$this->assertStringContainsString( 'You change the texts in German yourself, in the editor or side by side.', $text );
		$this->assertStringContainsString( 'No text is sent until you click Update.', $text );
		$this->assertMatchesRegularExpression( '~<h2 id="sitechorus-translate-title">Update</h2>~', $html );
		$this->assertStringNotContainsString( 'into German', $text );
		$this->assertStringNotContainsString( 'until you click Translate', $text );
		$this->assertStringNotContainsString( 'automatically', $text, 'New posts have nothing to do with it.' );

		// The page still starts the run at once: the choice it does not show counts as unchanged.
		$redirect = (string) $this->submit(
			$html,
			array(
				'source' => 'wordpress-ai',
				'start'  => '1',
			)
		);
		$this->assertStringContainsString( 'notice=started', $redirect );
	}

	public function test_the_buttons_take_their_counted_nouns_from_entries_of_their_own_as_the_dialog_does(): void {
		$pages     = array(
			'posts'         => 3,
			'post_types'    => array( 'page' => 3 ),
			'items'         => array(
				'create' => 3,
				'update' => 0,
			),
			'work_objects'  => 3,
			'work_editions' => 1,
		);
		$languages = array( 'work_editions' => 2 ) + $pages;
		$updates   = array(
			'items' => array(
				'create' => 0,
				'update' => 3,
			),
		) + $pages;
		$free      = array(
			'items'    => 1,
			'total'    => 3,
			'estimate' => array(
				'id'         => 'free',
				'post_types' => array( 'post' => 1 ),
			),
		);

		// The same labels as the dialog's for the same counts (`primaryLabel()` and `freeRunLabels()` in logic.js), for one language and for several.
		$this->assertSame( 'Translate 3 pages', TranslatePage::primary_label( 'wordpress-ai', $pages ) );
		$this->assertSame( 'Translate 3 pages into 2 languages', TranslatePage::primary_label( 'wordpress-ai', $languages ) );
		$this->assertSame( 'Copy 3 pages into 2 languages', TranslatePage::primary_label( 'manual', $languages ) );
		$this->assertSame( 'Update 3 pages', TranslatePage::primary_label( 'manual', $updates ), 'By hand updates what needs no new text.' );
		$this->assertNull( TranslatePage::primary_label( 'manual', array( 'items' => array( 'create' => 0 ) ) + $pages ) );
		$this->assertSame( 'Translate 1 post for free', TranslatePage::free_run_labels( $free, 0 )['primary'] );

		// A language with cases declines the noun after a verb ("Перевести 1 страницу") but not in a heading ("1 страница"): here the object forms read in capitals.
		$declined = static fn ( string $translation, string $single, string $plural, int $number, string $context, string $domain ): string => 'object of a verb' === $context && 'sitechorus' === $domain ? '%s ' . strtoupper( substr( $translation, 3 ) ) : $translation;
		add_filter( 'ngettext_with_context', $declined, 10, 6 );

		try {
			$this->assertSame( 'Translate 3 PAGES', TranslatePage::primary_label( 'wordpress-ai', $pages ) );
			$this->assertSame( 'Translate 3 PAGES into 2 languages', TranslatePage::primary_label( 'wordpress-ai', $languages ) );
			$this->assertSame( 'Copy 3 PAGES', TranslatePage::primary_label( 'manual', $pages ) );
			$this->assertSame( 'Update 3 PAGES', TranslatePage::primary_label( 'wordpress-ai', $updates ) );
			$this->assertSame( 'Translate 3 PAGES again in 2 languages', TranslatePage::primary_label( 'wordpress-ai', array( 'work_editions' => 2 ) + $updates, false, true ) );
			$this->assertSame(
				'Translate 2 ITEMS',
				TranslatePage::primary_label(
					'wordpress-ai',
					array(
						'posts'        => 1,
						'terms'        => 1,
						'post_types'   => array( 'post' => 1 ),
						'taxonomies'   => array( 'category' => 1 ),
						'items'        => array(
							'create' => 2,
							'update' => 0,
						),
						'work_objects' => 2,
					)
				)
			);
			$this->assertSame( 'Translate 1 POST for free', TranslatePage::free_run_labels( $free, 0 )['primary'] );
			// The heading keeps the entries of the counts.
			$this->assertSame( '3 pages into German.', TranslatePage::what( TranslateRequest::from_args( array( 'edition' => 'de' ), new EditionRegistry() ), array( ( new EditionRegistry() )->get( 'de' ) ), $pages ) );
		} finally {
			remove_filter( 'ngettext_with_context', $declined, 10 );
		}
	}

	public function test_a_selection_by_filter_without_an_estimate_says_what_it_is_without_a_number(): void {
		$this->posts( 2 );
		$registry = new EditionRegistry();
		$german   = array( $registry->get( 'de' ) );
		$filtered = static fn ( string $status ): TranslateRequest => TranslateRequest::from_args( array( 'edition' => 'de' ) + ( '' === $status ? array() : array( 'status' => $status ) ), $registry );

		// The same sentences as the dialog's before its estimate answers (`whatSentence()` in logic.js).
		$this->assertSame( 'Everything missing in German.', TranslatePage::what( $filtered( 'missing' ), $german, null ) );
		$this->assertSame( 'Everything outdated in German.', TranslatePage::what( $filtered( 'outdated' ), $german, null ) );

		foreach ( array( 'unknown_baseline', 'draft', 'all', 'decision' ) as $chip ) {
			$this->assertSame( 'Everything selected, into German.', TranslatePage::what( $filtered( $chip ), $german, null ), $chip );
		}

		// Several languages, as "Everything missing in English and French" opens it.
		$this->add_edition( 'fr', 'French' );
		$both = TranslateRequest::from_args(
			array(
				'editions' => 'de,fr',
				'status'   => 'missing',
			),
			$registry
		);
		$this->assertSame( 'Everything missing in German and French.', TranslatePage::what( $both, array( $registry->get( 'de' ), $registry->get( 'fr' ) ), null ) );

		// With its estimate, the count is back.
		$this->assertSame(
			'Everything missing in German: 2 posts.',
			TranslatePage::what(
				$filtered( 'missing' ),
				$german,
				array(
					'posts'      => 2,
					'post_types' => array( 'post' => 2 ),
				)
			)
		);
	}

	public function test_a_retry_and_missing_image_texts_without_an_estimate_say_what_they_are_without_a_number(): void {
		$registry = new EditionRegistry();
		$german   = array( $registry->get( 'de' ) );
		$retry    = TranslateRequest::from_args( array( 'failed_of' => '01JRUNWITHFAILEDITEMS0000' ), $registry );
		$images   = TranslateRequest::from_args(
			array(
				'media'    => 'missing',
				'editions' => 'de',
			),
			$registry
		);

		// The same sentences as the dialog's before its estimate answers (`whatSentence()` in logic.js), never "0".
		$this->assertSame( 'The failed items of this run, in the languages they were translated into.', TranslatePage::what( $retry, array(), null ) );
		$this->assertSame( 'Image texts missing in German.', TranslatePage::what( $images, $german, null ) );

		// With their estimates, the counts are back.
		$this->assertSame( '3 failed items, in the languages they were translated into.', TranslatePage::what( $retry, array(), array( 'items' => array( 'total' => 3 ) ) ) );
		$this->assertSame( 'Image texts missing in German: 2 images.', TranslatePage::what( $images, $german, array( 'media' => 2 ) ) );
	}

	public function test_the_page_shows_the_estimate_of_a_paid_source_before_anything_runs(): void {
		$this->posts( 2 );

		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
				'source'  => 'wordpress-ai',
			)
		);
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Everything missing in German: 2 posts.', $text );
		$this->assertMatchesRegularExpression( '/By hand.*Copies the originals into German as drafts.*WordPress AI.*Uses the key you saved/s', $text, 'By hand first, then WordPress AI.' );
		$this->assertStringNotContainsString( 'Coding agent', $text, 'The coding agent cannot run.' );
		$this->assertMatchesRegularExpression( '/name="source" value="wordpress-ai" checked/', $html );
		$this->assertStringContainsString( '2 posts, about', $text );
		$this->assertStringContainsString( 'Runs with your key', $text );
		$this->assertStringContainsString( 'Translations are published right away. German is live.', $text );
		$this->assertStringContainsString( 'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Translate.', $text );
		$this->assertMatchesRegularExpression( '/name="start" value="1" class="button button-primary">Translate 2 posts</', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertMatchesRegularExpression( '/name="estimate" value="[0-9A-Z]{26}"/', $html, 'The estimate of a paid source is stored, so the start confirms it.' );
		$this->assertSame( array( 'estimated' => 1 ), $this->job_rows() );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
	}

	public function test_wordpress_ai_says_why_it_cannot_run_without_its_ai_client(): void {
		$this->posts( 1 );
		$this->ai->available = false;

		foreach ( array(
			'6.9.11' => 'Needs WordPress 7.0.',
			'7.1.4'  => 'Not available on this site.',
		) as $version => $sentence ) {
			$this->ai->version = $version;
			$text              = $this->text(
				$this->render(
					array(
						'edition' => 'de',
						'status'  => 'missing',
					)
				)
			);

			$this->assertMatchesRegularExpression( '/WordPress AI\s*' . preg_quote( $sentence, '/' ) . '/', $text, $version );
			$this->assertStringNotContainsString( 'Open WordPress AI settings', $text, 'No setting changes it.' );
		}
	}

	public function test_translate_confirms_the_estimate_on_screen_and_redirects_to_the_run(): void {
		$this->posts( 2 );

		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
				'source'  => 'wordpress-ai',
			)
		);
		preg_match( '/name="estimate" value="([0-9A-Z]{26})"/', $html, $estimate );

		$redirect = (string) $this->submit(
			$html,
			array(
				'source'  => 'wordpress-ai',
				'publish' => 'publish',
				'start'   => '1',
			)
		);

		$this->assertStringContainsString( 'page=sitechorus-jobs', $redirect );
		$this->assertStringContainsString( 'job=' . $estimate[1], $redirect, 'The confirmed estimate became the run.' );
		$this->assertStringContainsString( 'notice=started', $redirect );
		$this->assertSame( array( 'queued' => 1 ), $this->job_rows() );
		$this->assertSame( array(), $this->ai->calls, 'The run works in the background.' );

		$job = $this->work( $estimate[1] );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( 'wordpress-ai', RunChoices::of( $this->person )['source'], 'The dialog preselects this source next time.' );
		$this->assertSame( array( 'de' => 'publish' ), RunChoices::of( $this->person )['status'] );
	}

	public function test_a_changed_choice_shows_its_estimate_before_anything_starts(): void {
		$this->posts( 1 );

		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
				'source'  => 'manual',
			)
		);

		// The person picked WordPress AI and clicked Translate without asking for its estimate.
		$this->assertNull(
			$this->submit(
				$html,
				array(
					'source'  => 'wordpress-ai',
					'publish' => 'publish',
					'start'   => '1',
				)
			)
		);
		$this->assertSame( array(), $this->job_rows() );

		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
			)
		);
		$this->assertStringContainsString( 'The choice changed since the estimate on screen.', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/name="source" value="wordpress-ai" checked/', $html );
		$this->assertMatchesRegularExpression( '/name="estimate_source" value="wordpress-ai"/', $html, 'Its estimate is on screen now.' );
		$this->assertSame( array( 'estimated' => 1 ), $this->job_rows() );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_translate_again_without_javascript_has_its_checkboxes_estimate_and_guard(): void {
		$posts = $this->posts( 1 );
		$this->work( $this->start_ai( $posts ) );
		$this->ai->calls = array();

		// Opened to translate again, as the Translations row action and the Overview's offer link it.
		$html = $this->render(
			array(
				'objects'  => 'post:' . $posts[0],
				'editions' => 'de',
				'again'    => '1',
				'source'   => 'wordpress-ai',
			)
		);
		$text = $this->text( $html );

		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="sitechorus-translate-again" name="again" value="1" checked/', $html );
		$this->assertStringContainsString( "Translate the versions that already exist again, every part, with today's notes and glossary.", $text );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="sitechorus-translate-include-edited" name="include_edited" value="1" aria-describedby/', $html, 'Shown once Translate again is ticked, and unticked.' );
		$this->assertStringContainsString( 'name="again_shown" value="1"', $html );
		$this->assertStringContainsString( 'name="estimate_again" value="1"', $html );
		$this->assertStringContainsString( 'name="request_again" value="1"', $html );
		$this->assertMatchesRegularExpression( '/Translating again needs WordPress AI(, [A-Za-z ]+)*( or [A-Za-z ]+)?\./', $text, 'By hand names the sources that can.' );
		$this->assertStringNotContainsString( 'needs By hand', $text );
		$this->assertStringNotContainsString( 'again. Set up', $text, 'Nothing to set up.' );
		$this->assertMatchesRegularExpression( '/id="sitechorus-source-manual" name="source" value="manual"[^>]* disabled/', $html );
		$this->assertStringContainsString( 'The pages keep their addresses.', $text );
		$this->assertStringContainsString( 'Updates in German are published right away.', $text );
		$this->assertStringNotContainsString( 'Publish right away', $text, 'Translating again creates no translation to publish.' );
		$this->assertStringContainsString( '>Translate 1 post again</button>', $html );
		$this->assertStringContainsString( 'wp sitechorus translate ' . $posts[0] . ' --edition=de --source=wordpress-ai --again --dry-run', $html );
		$this->assertSame( array(), $this->ai->calls );

		// Ticking the parts edited by hand after the estimate needs a new estimate first.
		$this->assertNull(
			$this->submit(
				$html,
				array(
					'source'         => 'wordpress-ai',
					'again'          => '1',
					'include_edited' => '1',
					'start'          => '1',
				)
			)
		);
		$after = $this->render(
			array(
				'objects'  => 'post:' . $posts[0],
				'editions' => 'de',
				'again'    => '1',
			)
		);
		$this->assertStringContainsString( 'The choice changed since the estimate on screen.', $this->text( $after ) );
		$this->assertMatchesRegularExpression( '/id="sitechorus-translate-include-edited" name="include_edited" value="1" checked/', $after, 'What the person ticked is kept.' );
		$this->assertStringContainsString( 'name="estimate_include_edited" value="1"', $after, 'The estimate on screen is for it now.' );
		$this->assertStringContainsString( '--again --include-edited --dry-run', $after );

		// Started as the estimate on screen showed it.
		preg_match( '/name="estimate" value="([0-9A-Z]{26})"/', $after, $estimate );
		$redirect = (string) $this->submit(
			$after,
			array(
				'source'         => 'wordpress-ai',
				'again'          => '1',
				'include_edited' => '1',
				'start'          => '1',
			)
		);
		$this->assertStringContainsString( 'job=' . $estimate[1], $redirect );

		$job = $this->work( $estimate[1] );
		$this->assertSame( 'again', $job['operation'] );
		$this->assertTrue( $job['include_edited'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );

		// A new request without "Translate again" is a normal run again; it still offers it.
		$_POST    = array();
		$_REQUEST = array();
		TranslatePage::handle();
		$plain = $this->render(
			array(
				'objects'  => 'post:' . $posts[0],
				'editions' => 'de',
				'source'   => 'wordpress-ai',
			)
		);
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="sitechorus-translate-again" name="again" value="1" aria-describedby/', $plain, 'Offered, because the post has a German version.' );
		$this->assertStringNotContainsString( 'sitechorus-translate-include-edited', $plain );
	}

	public function test_opened_from_a_languages_page_it_leads_back_there_and_its_command_never_runs_wider(): void {
		$posts = $this->posts( 1 );
		$this->work( $this->start_ai( $posts ) );
		$this->ai->calls = array();

		// The offer in the language's "Translation notes" card opens the page with every version of the language.
		$html = $this->render(
			array(
				'edition' => 'de',
				'from'    => 'languages',
				'again'   => '1',
				'source'  => 'wordpress-ai',
			)
		);
		$back = esc_url(
			Screens::url(
				Screens::LANGUAGES,
				array(
					'view'    => 'edit',
					'edition' => 'de',
				)
			)
		);
		$this->assertStringContainsString( '<a class="sc-back" href="' . $back . '"><span aria-hidden="true">&larr; </span>Languages</a>', $html, 'Back leads to the language\'s page.' );
		$this->assertStringContainsString( 'href="' . $back . '"', substr( $html, (int) strpos( $html, 'sc-back' ) + 10 ), 'So does Cancel.' );

		// A status the command does not take stays in its line, which the command then refuses instead of translating every version again.
		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'unknown_baseline',
				'again'   => '1',
				'source'  => 'wordpress-ai',
			)
		);
		$this->assertStringContainsString( 'wp sitechorus translate --edition=de --source=wordpress-ai --again --dry-run --status=unknown_baseline', $html );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_the_way_back_keeps_the_lists_filter_and_nothing_else_of_the_address(): void {
		$filter = array(
			'edition' => 'de',
			'status'  => 'missing',
			'type'    => 'post:post',
			'search'  => 'Müller',
		);
		$html   = $this->render(
			array(
				'objects'  => 'post:' . $this->posts( 1 )[0],
				'editions' => 'de',
				'from'     => 'translations',
				'back'     => http_build_query( $filter + array( 'other' => 'planted' ) ),
				'other'    => 'planted',
			)
		);

		$this->assertStringContainsString( '<a class="sc-back" href="' . esc_url( Screens::url( Screens::TRANSLATIONS, $filter ) ) . '">', $html );
		$this->assertStringNotContainsString( 'planted', $html );
	}

	public function test_a_retry_has_no_translate_again_checkbox(): void {
		$posts           = $this->posts( 1 );
		$this->ai->queue = array( 'http_error', 'http_error', 'http_error', 'http_error', 'http_error' );
		$run             = $this->work( $this->start_ai( $posts ) );
		$this->ai->queue = array();

		$html = $this->render(
			array(
				'failed_of' => (string) $run['id'],
				'again'     => '1',
			)
		);
		$this->assertStringNotContainsString( 'sitechorus-translate-again', $html, 'A retry keeps the operation of its run.' );
	}

	public function test_a_paid_run_never_starts_without_its_estimate(): void {
		$this->posts( 1 );

		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
				'source'  => 'wordpress-ai',
			)
		);

		$this->assertNull(
			$this->submit(
				$html,
				array(
					'source'   => 'wordpress-ai',
					'publish'  => 'publish',
					'estimate' => '',
					'start'    => '1',
				)
			)
		);
		$this->assertSame( array( 'estimated' => 1 ), $this->job_rows(), 'Only the estimate on screen exists; no run.' );
		$this->assertStringContainsString( 'a run needs a confirmed estimate', $this->text( $this->render( array( 'edition' => 'de' ) ) ) );
	}

	public function test_by_hand_copies_twenty_items_in_the_request(): void {
		$ids = $this->posts( 20 );

		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
				'source'  => 'manual',
			)
		);
		$this->assertMatchesRegularExpression( '/class="button button-primary">Copy 20 posts</', $html );
		$this->assertStringContainsString( 'Copies are saved as drafts.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'Only the texts of these items are sent', $this->text( $html ) );

		$redirect = (string) $this->submit(
			$html,
			array(
				'source' => 'manual',
				'start'  => '1',
			)
		);

		$this->assertStringContainsString( 'page=sitechorus-translations', $redirect );
		$this->assertStringContainsString( 'notice=copied', $redirect );
		$this->assertStringContainsString( 'copied=20', $redirect );
		$this->assertSame( array(), $this->job_rows(), 'No run: the copies were made in the request.' );

		global $wpdb;
		$drafts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i AS p INNER JOIN %i AS i ON i.object_type = 'post' AND i.object_id = p.ID WHERE i.edition = 'de' AND p.post_status = 'draft'", $wpdb->posts, $wpdb->prefix . 'sitechorus_index' ) );
		$this->assertSame( 20, $drafts, 'Twenty German drafts.' );
		$this->assertSame( 'manual', RunChoices::of( $this->person )['source'] );

		$_GET = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
			'notice'  => 'copied',
			'copied'  => '20',
		);
		ob_start();
		TranslationsScreen::render();
		$this->assertStringContainsString( 'Copied 20 items into German as drafts.', $this->text( (string) ob_get_clean() ) );
		$this->assertCount( 20, $ids );
	}

	public function test_the_notice_says_from_how_many_copies_wordpress_removed_html(): void {
		$ids = $this->posts( 2 );
		HtmlFiltering::write(
			Actor::system(),
			static fn (): int => wp_update_post(
				array(
					'ID'           => $ids[0],
					'post_content' => "Find your way.\n\n<iframe src=\"https://maps.example/garden\"></iframe>",
				)
			)
		);
		wp_set_current_user( $this->restricted_admin() );

		$redirect = (string) $this->submit(
			$this->render(
				array(
					'edition' => 'de',
					'status'  => 'missing',
					'source'  => 'manual',
				)
			),
			array(
				'source' => 'manual',
				'start'  => '1',
			)
		);

		$this->assertStringContainsString( 'notice=copied', $redirect );
		$this->assertStringContainsString( 'copied=2', $redirect );
		$this->assertStringContainsString( 'stripped=1', $redirect );

		$_GET = array(
			'page'     => Screens::TRANSLATIONS,
			'edition'  => 'de',
			'notice'   => 'copied',
			'copied'   => '2',
			'stripped' => '1',
		);
		ob_start();
		TranslationsScreen::render();
		$this->assertStringContainsString( 'Copied 2 items into German as drafts. WordPress removed HTML from 1 copy, because you may not publish that HTML. An update by someone who may publish any HTML puts it back.', $this->text( (string) ob_get_clean() ) );
	}

	public function test_by_hand_updates_what_needs_no_new_text_in_a_run(): void {
		$post = $this->posts( 1 )[0];
		$this->work( $this->start_ai( array( $post ) ) );
		$target          = (int) ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->ai->calls = array();
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => wp_slash( get_post_field( 'post_content', $post ) . "\n\n<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->" ),
			)
		);

		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'outdated',
				'source'  => 'manual',
			)
		);
		$this->assertMatchesRegularExpression( '/class="button button-primary">Update 1 post</', $html );
		$this->assertStringContainsString( 'Updates in German are published right away.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'Copies are saved as drafts.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'type="radio"', $html, 'No text changed, so no source is asked for.' );
		$this->assertStringNotContainsString( 'How do you want to translate?', $html );

		$redirect = (string) $this->submit(
			$html,
			array(
				'source' => 'manual',
				'start'  => '1',
			)
		);
		$this->assertSame( 1, preg_match( '/job=([0-9A-Z]{26})/', $redirect, $job ), $redirect );
		$this->assertSame( 'done', $this->work( $job[1] )['items'][0]['status'] );
		$this->assertStringContainsString( '<!-- wp:separator -->', get_post_field( 'post_content', $target ) );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_by_hand_with_twenty_one_items_starts_a_run(): void {
		$this->posts( 21 );

		$html     = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
				'source'  => 'manual',
			)
		);
		$redirect = (string) $this->submit(
			$html,
			array(
				'source' => 'manual',
				'start'  => '1',
			)
		);

		$this->assertStringContainsString( 'page=sitechorus-jobs', $redirect );
		$this->assertSame( array( 'queued' => 1 ), $this->job_rows() );

		preg_match( '/job=([0-9A-Z]{26})/', $redirect, $job );
		$run = $this->work( $job[1] );
		$this->assertSame( 'manual', $run['source'] );
		$this->assertSame( 21, $run['progress']['total'] );
		$this->assertSame( 'done', $run['status'] );
	}
}
