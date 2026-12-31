<?php
/**
 * A source's answer never brings markup into the parts that are written as
 * they come (custom fields, SEO fields, theme and plugin texts, block
 * settings, image texts) that their original does not have: not in a run
 * an administrator starts, not in an automatic update. Harmless text comes
 * back as written, and an answer that could run as a link or end an
 * attribute fails its part.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\FoundText;
use SiteChorus\Sync\SourceMarkup;
use SiteChorus\Sync\Sync;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\Runner;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\JobsTestCase;
use SiteChorus\Tests\Support\StringsFixtures;

final class SourceMarkupTest extends JobsTestCase {

	use StringsFixtures;

	private const HOSTILE = '<script>alert(1)</script><img src=x onerror=alert(1)>';

	private const VIDEO = '<iframe src="https://www.youtube.com/embed/abc123" width="560" height="315"></iframe>';

	/**
	 * Markup WordPress allows in posts that a tampered answer adds: a
	 * tracking image, a link over the whole page and a form to another host.
	 */
	private const ADDED = '<img src="https://tracker.example/p.gif"><a href="https://evil.example" style="position:fixed;top:0;left:0;width:100%;height:100%">.</a><form action="https://evil.example"><textarea name="p"></textarea><button>Go</button></form>';

	private FieldsSeoPlugin $seo;

	public function set_up(): void {
		parent::set_up();

		$this->seo = new FieldsSeoPlugin();
		SeoPlugins::use( $this->seo );
		( new SettingsService() )->update( Actor::system(), array( 'translatable_meta_keys' => array( 'tagline', 'math', 'cartoon', 'video', 'brand', 'shop', 'motto' ) ) );
		add_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		delete_option( AutoUpdateQueue::OPTION );

		// The fake source puts a script and an image with an onerror before every text, but answers sums and names as they are.
		$this->ai->answer_part = static fn ( string $text ): string => in_array( $text, array( '5 < 10', 'Tom & Jerry' ), true ) ? 'DE ' . $text : self::HOSTILE . 'DE ' . $text;
	}

	public function tear_down(): void {
		SeoPlugins::use( null );
		remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		as_unschedule_all_actions( AutoUpdates::HOOK );
		$this->clean_up_strings();

		parent::tear_down();
	}

	/**
	 * A published page with custom fields, SEO fields and a search block
	 * whose settings are texts.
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
		update_post_meta( $page, 'math', '5 < 10' );
		update_post_meta( $page, 'cartoon', 'Tom & Jerry' );
		update_post_meta( $page, 'video', self::VIDEO . ' Watch how to water' );
		update_post_meta( $page, FieldsSeoPlugin::FIELDS['title'], '{{title}} for beginners {{sep}} {{site}}' );
		update_post_meta( $page, FieldsSeoPlugin::FIELDS['description'], 'When and how often to water herbs.' );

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

	/**
	 * Check that a text holds none of the hostile markup.
	 *
	 * @param string $text  Text as written.
	 * @param string $where What it is.
	 */
	private function assert_harmless( string $text, string $where ): void {
		$this->assertStringNotContainsStringIgnoringCase( '<script', $text, $where );
		$this->assertStringNotContainsStringIgnoringCase( 'onerror', $text, $where );
	}

	/**
	 * Check the translation's parts that are written as they come.
	 *
	 * @param int    $target   Translation.
	 * @param string $tagline  The tagline's text in the original, as the source got it.
	 * @param string $find     The search block's placeholder in the original.
	 */
	private function assert_translation_harmless( int $target, string $tagline, string $find ): void {
		$this->assert_harmless( (string) get_post_meta( $target, 'tagline', true ), 'custom field' );
		$this->assertStringEndsWith( 'DE ' . $tagline, (string) get_post_meta( $target, 'tagline', true ), 'The text itself is kept.' );

		$settings = self::search_settings( $target );
		$this->assertArrayHasKey( 'placeholder', $settings );
		$this->assert_harmless( (string) $settings['placeholder'], 'block setting' );
		$this->assertStringEndsWith( 'DE ' . $find, (string) $settings['placeholder'] );

		$title = (string) get_post_meta( $target, FieldsSeoPlugin::FIELDS['title'], true );
		$this->assert_harmless( $title, 'SEO field' );
		$this->assertStringEndsWith( 'DE {{title}} for beginners {{sep}} {{site}}', $title, 'The SEO field keeps its template variables.' );

		$this->assertSame( 'DE 5 < 10', get_post_meta( $target, 'math', true ), 'A text that starts no tag is written as it came.' );
		$this->assertSame( 'DE Tom & Jerry', get_post_meta( $target, 'cartoon', true ) );

		$video = (string) get_post_meta( $target, 'video', true );
		$this->assert_harmless( $video, 'custom field with a video' );
		$this->assertStringContainsString( self::VIDEO, $video, 'The original\'s own iframe is kept.' );
	}

	public function test_a_run_an_administrator_starts_writes_no_script_into_fields_settings_or_theme_texts(): void {
		$page = $this->page();
		$job  = $this->work( $this->start_ai( array( $page ) ) );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertTrue( user_can( get_current_user_id(), 'manage_options' ) );
		$this->assert_translation_harmless( (int) $job['items'][0]['translation'], 'Fresh herbs', 'Find herbs' );

		// A theme text with a placeholder.
		$text = new FoundText( 'birkenhof', 'Designed with %s' );
		$id   = ( new Catalogue() )->record( array( $text ), CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) )[ $text->hash() ];
		$run  = $this->start_confirmed(
			array(
				'selection' => array( 'strings' => array( 'ids' => array( $id ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 'done', $this->work( (string) $run['job']['id'] )['status'] );

		$translated = $this->in_german( $id );
		$this->assert_harmless( $translated, 'theme text' );
		$this->assertStringEndsWith( 'DE Designed with %s', $translated, 'The theme text keeps its placeholder.' );
	}

	public function test_a_less_than_sign_before_a_placeholder_starts_no_element(): void {
		// The fake source writes `<` right before the first placeholder of a text, so the title or name it stands for would name an element with an event handler.
		$this->ai->answer_part = static fn ( string $text ): string => 'DE ' . str_replace( '<1/>', '<<1/> autofocus tabindex=1 onfocus=alert(1)>', $text );

		$job = $this->work( $this->start_ai( array( $this->page() ) ) );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame(
			'DE &lt;{{title}} autofocus tabindex=1 onfocus=alert(1)> for beginners {{sep}} {{site}}',
			get_post_meta( (int) $job['items'][0]['translation'], FieldsSeoPlugin::FIELDS['title'], true ),
			'The SEO title shows the `<` as text and keeps its template variable.'
		);

		$texts = array(
			'plain'  => new FoundText( 'birkenhof', 'Designed with %s' ),
			'own'    => new FoundText( 'birkenhof', 'Written by %1$s <%2$s>' ),
			'markup' => new FoundText( 'birkenhof', 'Designed by <strong>%s</strong>' ),
		);
		$ids   = ( new Catalogue() )->record( array_values( $texts ), CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) );
		$run   = $this->start_confirmed(
			array(
				'selection' => array( 'strings' => array( 'ids' => array_values( $ids ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 'done', $this->work( (string) $run['job']['id'] )['status'] );

		$this->assertSame( 'DE Designed with &lt;%s autofocus tabindex=1 onfocus=alert(1)>', $this->in_german( $ids[ $texts['plain']->hash() ] ) );
		$this->assertSame( 'DE Written by &lt;%1$s autofocus tabindex=1 onfocus=alert(1)> <%2$s>', $this->in_german( $ids[ $texts['own']->hash() ] ), 'The original\'s own `<` before a placeholder stays.' );
		$this->assertSame( 'DE Designed by <strong>&lt;%s autofocus tabindex=1 onfocus=alert(1)></strong>', $this->in_german( $ids[ $texts['markup']->hash() ] ), 'Next to markup that goes through wp_kses(), the placeholder stays too, and a > that ends nothing stays as written.' );
	}

	public function test_an_answer_adds_no_link_image_or_form_to_parts_whose_original_has_none(): void {
		$this->ai->answer_part = static fn ( string $text ): string => in_array( $text, array( '5 < 10', 'Tom & Jerry' ), true ) ? 'DE ' . $text : self::ADDED . 'DE ' . $text;

		$job = $this->work( $this->start_ai( array( $this->page() ) ) );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$target = (int) $job['items'][0]['translation'];

		$texts = array(
			'custom field'  => (string) get_post_meta( $target, 'tagline', true ),
			'block setting' => (string) ( self::search_settings( $target )['placeholder'] ?? '' ),
			'SEO field'     => (string) get_post_meta( $target, FieldsSeoPlugin::FIELDS['title'], true ),
		);

		foreach ( $texts as $where => $text ) {
			$this->assertStringNotContainsString( '<', $text, $where );
			$this->assertStringNotContainsString( 'example', $text, $where . ': no address of the added markup is left.' );
		}

		$this->assertStringEndsWith( 'DE Fresh herbs', $texts['custom field'] );
		$this->assertStringEndsWith( 'DE Find herbs', $texts['block setting'] );
		$this->assertStringEndsWith( 'DE {{title}} for beginners {{sep}} {{site}}', $texts['SEO field'] );

		$video = (string) get_post_meta( $target, 'video', true );
		$this->assertStringContainsString( self::VIDEO . ' Watch how to water', $video, 'The original\'s own iframe is all the markup the field keeps.' );
		$this->assertStringNotContainsString( 'example', $video );
		$this->assertSame( 1, substr_count( $video, '<iframe' ) );
	}

	public function test_harmless_text_and_the_originals_own_markup_come_back_as_written(): void {
		$page = $this->page();
		update_post_meta( $page, 'brand', 'AT&T <strong>now</strong> at 5 > 3 shops' );
		update_post_meta( $page, 'shop', 'AT&T now' );
		$this->ai->answer_part = static fn ( string $text ): string => 'DE ' . str_replace( 'now', '<strong>jetzt</strong>', $text );

		$job = $this->work( $this->start_ai( array( $page ) ) );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$target = (int) $job['items'][0]['translation'];

		$this->assertSame( 'DE AT&T <strong><strong>jetzt</strong></strong> at 5 > 3 shops', get_post_meta( $target, 'brand', true ), 'The original\'s own tags, a bare & and a > stay as written.' );
		$this->assertSame( 'DE AT&T jetzt', get_post_meta( $target, 'shop', true ), 'Without markup in the original, the tags go and AT&T stays.' );
		$this->assertSame( 'DE 5 < 10', get_post_meta( $target, 'math', true ) );
		$this->assertSame( 'DE Tom & Jerry', get_post_meta( $target, 'cartoon', true ) );

		$this->ai->answer_part = static fn ( string $text ): string => 'DE ' . $text;
		$texts                 = array(
			'address' => new FoundText( 'birkenhof', 'From: %1$s <support@example.com>' ),
			'company' => new FoundText( 'birkenhof', 'Sold by AT&T' ),
		);
		$ids                   = ( new Catalogue() )->record( array_values( $texts ), CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) );
		$run                   = $this->start_confirmed(
			array(
				'selection' => array( 'strings' => array( 'ids' => array_values( $ids ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 'done', $this->work( (string) $run['job']['id'] )['status'] );

		$this->assertSame( 'DE From: %1$s <support@example.com>', $this->in_german( $ids[ $texts['address']->hash() ] ), 'The address in angle brackets stays.' );
		$this->assertSame( 'DE Sold by AT&T', $this->in_german( $ids[ $texts['company']->hash() ] ) );
	}

	public function test_an_answer_that_could_run_as_a_link_or_end_an_attribute_fails_its_part_and_keeps_its_old_text(): void {
		$page = $this->page();
		update_post_meta( $page, 'shop', 'Our shop' );
		update_post_meta( $page, 'motto', 'Grow your own' );
		update_post_meta( $page, 'brand', 'Quit smoking: here is how' );
		$this->ai->answer_part = static fn ( string $text ): string => 'DE ' . $text;
		$first                 = $this->work( $this->start_ai( array( $page ) ) );
		$this->assertSame( 'done', $first['status'], (string) wp_json_encode( $first['items'] ) );
		$target = (int) $first['items'][0]['translation'];
		$before = array(
			'tagline' => get_post_meta( $target, 'tagline', true ),
			'shop'    => get_post_meta( $target, 'shop', true ),
			'search'  => self::search_settings( $target ),
		);

		// The original changes, and the source answers with addresses that run code and texts that end an attribute.
		update_post_meta( $page, 'tagline', 'Fresh herbs daily' );
		update_post_meta( $page, 'shop', 'Our new shop' );
		update_post_meta( $page, 'motto', 'Grow your own herbs' );
		update_post_meta( $page, 'brand', 'Quit smoking: here is how it works' );
		$this->edit(
			$page,
			array(
				'Find herbs'        => 'Find fresh herbs',
				'Search the garden' => 'Search our garden',
			)
		);
		$this->ai->answer_part = static fn ( string $text ): string => match ( $text ) {
			'Fresh herbs daily' => 'Frische Kräuter" onmouseover="alert(1)',
			'Our new shop' => '&#106;avascript:alert(document.cookie)',
			'Find fresh herbs' => "\tjavascript:alert(1)",
			'Search our garden' => 'Unser Garten"autofocus onfocus="alert(1)',
			'Grow your own herbs' => 'Zieh deine "eigenen" Kräuter',
			'Quit smoking: here is how it works' => 'Rauchstopp: So gelingt es',
			default => 'DE ' . $text,
		};

		$job = $this->work( $this->start_ai( array( $page ) ) );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( SourceMarkup::REFUSED, $job['items'][0]['error']['code'], (string) wp_json_encode( $job['items'][0] ) );
		$this->assertStringContainsString( 'could run code where a theme shows them', $job['items'][0]['note'] );
		$refused = $job['items'][0]['error']['details']['parts'];
		sort( $refused );
		$this->assertSame( array( 'blocks/1/@label', 'blocks/1/@placeholder', 'meta/shop', 'meta/tagline' ), $refused, 'Both shapes are refused in custom fields and block settings.' );

		clean_post_cache( $target );
		$this->assertSame( $before['tagline'], get_post_meta( $target, 'tagline', true ), 'A refused part keeps its old text.' );
		$this->assertSame( $before['shop'], get_post_meta( $target, 'shop', true ) );
		$this->assertSame( $before['search']['placeholder'], self::search_settings( $target )['placeholder'] );
		$this->assertSame( $before['search']['label'], self::search_settings( $target )['label'] );
		$this->assertSame( 'Zieh deine "eigenen" Kräuter', get_post_meta( $target, 'motto', true ), 'Quotation marks in a translation are fine.' );
		$this->assertSame( 'Rauchstopp: So gelingt es', get_post_meta( $target, 'brand', true ), 'A word before a colon is text.' );

		// Retry is offered for the item, and it asks the source again.
		$retry = $this->estimate(
			array(
				'selection' => array( 'job_items_failed_of' => $job['id'] ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 1, $retry['estimate']['items']['total'] );
		$this->assertNull( $retry['estimate']['reused'] ?? null, 'A refused text is never reused.' );
	}

	public function test_an_answer_far_longer_than_its_original_fails_for_a_retry_and_an_address_over_its_limit_for_shortening(): void {
		$page                  = $this->page();
		$this->ai->answer_part = static fn ( string $text ): string => 'Fresh herbs' === $text ? str_repeat( 'Frische Kräuter. ', 1000 ) : 'DE ' . $text;

		$job  = $this->work( $this->start_ai( array( $page ) ) );
		$item = $job['items'][0];

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( SourceMarkup::TOO_LONG, $item['error']['code'], (string) wp_json_encode( $item ) );
		$this->assertSame( array( 'meta/tagline' ), $item['error']['details']['parts'] );
		$this->assertSame( SourceMarkup::ANSWER_SIZE, $item['error']['details']['reason'], 'The item says why, so its next step can offer a retry.' );
		$this->assertSame( 'Retry the failed items to ask for that part again, or translate it by hand.', $item['error']['next_step']['text'] );
		$this->assertStringNotContainsString( 'Frische', (string) get_post_meta( (int) $item['translation'], 'tagline', true ), 'The far too long text is not written.' );
		$this->assertSame( 'DE When and how often to water herbs.', get_post_meta( (int) $item['translation'], FieldsSeoPlugin::FIELDS['description'], true ), 'The other parts are.' );

		// An address longer than the 200 characters its part allows comes back as long from a retry, so a person shortens it. The fake source answers "de-" and the address.
		$address = substr( str_repeat( 'basilikum-', 20 ), 0, 198 );
		$basil   = self::factory()->post->create(
			array(
				'post_title'  => 'Basil',
				'post_name'   => $address,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( $address, get_post_field( 'post_name', $basil ) );

		$job  = $this->work( $this->start_ai( array( $basil ) ) );
		$item = $job['items'][0];

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( SourceMarkup::TOO_LONG, $item['error']['code'], (string) wp_json_encode( $item ) );
		$this->assertSame( array( 'slug' ), $item['error']['details']['parts'] );
		$this->assertArrayNotHasKey( 'reason', $item['error']['details'] );
		$this->assertSame( 'Shorten the text to the part\'s max_length, a media or site text to 1,000 characters, or a theme or plugin text to 5,000.', $item['error']['next_step']['text'] );
	}

	public function test_an_images_alt_text_keeps_no_markup_and_a_script_address_fails_it(): void {
		$image = self::factory()->attachment->create_object(
			'basil.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Basil',
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'Basil in a clay pot' );
		$this->ai->answer_part = static fn ( string $text ): string => 'Basil' === $text ? 'javascript:alert(1)' : self::HOSTILE . self::ADDED . 'DE ' . $text;

		$run = $this->start_confirmed(
			array(
				'selection' => array( 'media' => array( 'ids' => array( $image ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$job = $this->work( (string) $run['job']['id'] );

		wp_cache_delete( $image, 'post_meta' );
		$german = MediaTextsService::stored( $image )->of( 'de' );
		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( SourceMarkup::REFUSED, $job['items'][0]['error']['code'], (string) wp_json_encode( $job['items'][0] ) );
		$this->assertStringContainsString( 'DE Basil in a clay pot', $german[ MediaTexts::ALT ] );
		$this->assertStringNotContainsString( '<', $german[ MediaTexts::ALT ], 'The alt text keeps no markup.' );
		$this->assertStringNotContainsString( 'example', $german[ MediaTexts::ALT ] );
		$this->assertSame( '', $german[ MediaTexts::TITLE ] ?? '', 'The refused title is not written.' );
	}

	/**
	 * A theme text's German translation as stored.
	 *
	 * @param int $id Text ID.
	 * @return string
	 */
	private function in_german( int $id ): string {
		$catalogue = new Catalogue();
		$entry     = $catalogue->find( $id );
		$this->assertInstanceOf( CatalogueString::class, $entry );

		return (string) ( $catalogue->translation( $entry, 'de' )?->forms[0] ?? '' );
	}

	public function test_an_automatic_update_writes_no_script_either(): void {
		$page                  = $this->page();
		$this->ai->answer_part = static fn ( string $text ): string => 'DE ' . $text;
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $page ) ) )['status'] );
		$target                = ( new Sync() )->member_for( $page, 'de' )?->ref->id;
		$this->assertIsInt( $target );

		$response = $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		// The original changes; the source now answers with markup.
		$this->ai->answer_part = static fn ( string $text ): string => in_array( $text, array( '5 < 10', 'Tom & Jerry' ), true ) ? 'DE ' . $text : self::HOSTILE . 'DE ' . $text;
		update_post_meta( $page, 'tagline', 'Fresh herbs daily' );
		update_post_meta( $page, 'video', self::VIDEO . ' Watch how to water herbs' );
		$this->edit( $page, array( 'Find herbs' => 'Find fresh herbs' ) );
		$this->assertSame( 'outdated', $this->sync_report( $page )['status'] );

		$job = ( new AutoUpdates() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $job, 'The automatic update started.' );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$run = $this->work( $job );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $page )['status'] );

		$this->assert_harmless( (string) get_post_meta( $target, 'tagline', true ), 'custom field' );
		$this->assertStringEndsWith( 'DE Fresh herbs daily', (string) get_post_meta( $target, 'tagline', true ) );

		$settings = self::search_settings( $target );
		$this->assert_harmless( (string) $settings['placeholder'], 'block setting' );
		$this->assertStringEndsWith( 'DE Find fresh herbs', (string) $settings['placeholder'] );

		$video = (string) get_post_meta( $target, 'video', true );
		$this->assert_harmless( $video, 'custom field with a video' );
		$this->assertStringContainsString( self::VIDEO, $video );
		$this->assertSame( 'DE 5 < 10', get_post_meta( $target, 'math', true ) );
	}
}
