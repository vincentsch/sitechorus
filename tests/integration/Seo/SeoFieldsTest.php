<?php
/**
 * An SEO plugin's title and description fields as parts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\SyncHooks;
use SiteChorus\Sync\TermParts;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\JobsTestCase;

/**
 * The whole path of SEO fields with a test plugin that stores them as
 * plain meta: segmenting, creating and updating translations through the
 * plugin (never into the content), tracking edits that save only the
 * fields, the copy rules and terms. Each real adapter has its own group.
 */
final class SeoFieldsTest extends JobsTestCase {

	private FieldsSeoPlugin $seo;

	private int $source;

	public function set_up(): void {
		parent::set_up();

		$this->seo = new FieldsSeoPlugin();
		SeoPlugins::use( $this->seo );

		$this->source = self::factory()->post->create(
			array(
				'post_title'   => 'Watering tomatoes',
				'post_content' => "<!-- wp:paragraph -->\n<p>Water them in the morning.</p>\n<!-- /wp:paragraph -->",
				'post_status'  => 'publish',
			)
		);
		update_post_meta( $this->source, FieldsSeoPlugin::FIELDS['title'], '{{title}} for beginners {{sep}} {{site}}' );
		update_post_meta( $this->source, FieldsSeoPlugin::FIELDS['description'], 'When and how often to water tomatoes.' );
	}

	public function tear_down(): void {
		SeoPlugins::use( null );

		parent::tear_down();
	}

	public function test_seo_fields_are_field_parts_after_the_other_fields(): void {
		$segments = $this->fetch_all( $this->source )['segments'];
		$keys     = array_column( $segments, 'key' );
		$title    = $segments[ array_search( 'seo/title', $keys, true ) ];

		$this->assertSame( array( 'seo/title', 'seo/description' ), array_slice( $keys, -2 ) );
		$this->assertSame( 'field', $title['kind'] );
		$this->assertSame( 'seo/title', $title['context']['field'] );
		$this->assertNull( $title['context']['max_length'] );
		$this->assertSame( '<1/> for beginners <2/> <3/>', $title['text'], 'Template variables are protected placeholders.' );
		$this->assertSame(
			array(
				'integration' => 'tsf',
				'fields'      => array( 'title', 'description' ),
			),
			$this->data( $this->api( 'GET', '/' ) )['features']['seo']
		);
	}

	public function test_a_field_of_variables_only_is_no_part(): void {
		$value = '{{title}} {{sep}} {{site}}';
		$field = PostSegmenter::template_field( $value, 'seo/title', $this->seo->variables() );

		$this->assertSame( array(), $field->segments() );
		$this->assertSame( $value, $field->content );
	}

	public function test_an_agent_translation_writes_the_fields_through_the_plugin(): void {
		$created = $this->translate_over_api( $this->source );
		$target  = (int) $created['translation']['id'];

		$this->assertSame( 'up_to_date', $created['status'] );
		$this->assertSame( 'DE {{title}} for beginners {{sep}} {{site}}', get_post_meta( $target, FieldsSeoPlugin::FIELDS['title'], true ) );
		$this->assertSame( 'DE When and how often to water tomatoes.', get_post_meta( $target, FieldsSeoPlugin::FIELDS['description'], true ) );
		$this->assertStringNotContainsString( 'tomatoes.', (string) get_post_field( 'post_content', $target ), 'SEO fields never go into the content.' );
	}

	public function test_a_run_translates_the_fields_with_their_variables(): void {
		$job = $this->work( $this->start_ai( array( $this->source ) ) );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job ) );

		$target = (int) $job['items'][0]['translation'];

		$this->assertSame( 'DE {{title}} for beginners {{sep}} {{site}}', get_post_meta( $target, FieldsSeoPlugin::FIELDS['title'], true ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $this->source )['status'] );
	}

	public function test_editing_only_a_field_makes_the_translation_outdated_and_an_update_writes_only_it(): void {
		$target  = (int) $this->translate_over_api( $this->source )['translation']['id'];
		$content = (string) get_post_field( 'post_content', $target );
		$writes  = $this->seo->writes[ $target ] ?? 0;

		// The plugin saves the field without saving the post; the recompute waits until the request is done.
		update_post_meta( $this->source, FieldsSeoPlugin::FIELDS['description'], 'When and how often to water young tomatoes.' );
		$this->assertSame( 'up_to_date', ( new RecordsTable() )->for_target( $target )?->status );
		SyncHooks::follow_seo_edits();

		$report = $this->sync_report( $this->source );
		$this->assertSame( 'outdated', $report['status'] );
		$this->assertSame( array( 'seo/description' ), array_column( $report['change_set']['changed'], 'key' ) );
		$this->assertSame( array(), $report['change_set']['added'] );

		$batch = $this->fetch_all( $this->source, 'de', array( 'only' => 'changed' ) );
		$this->assertSame( array( 'seo/description' ), array_column( $batch['segments'], 'key' ) );

		$response = $this->put_parts(
			$this->source,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => $this->translated( $batch['segments'] ),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		clean_post_cache( $target );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $target ), 'An update of SEO fields only leaves the content byte for byte.' );
		$this->assertSame( 'DE When and how often to water young tomatoes.', get_post_meta( $target, FieldsSeoPlugin::FIELDS['description'], true ) );
		$this->assertSame( $writes + 1, $this->seo->writes[ $target ] ?? 0, 'The field went through the plugin.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $this->source )['status'] );
	}

	public function test_a_field_edited_by_hand_is_locked_and_kept_by_an_update_run(): void {
		$target = (int) $this->translate_over_api( $this->source )['translation']['id'];

		update_post_meta( $target, FieldsSeoPlugin::FIELDS['title'], 'Tomaten richtig gießen {{sep}} {{site}}' );
		SyncHooks::follow_seo_edits();
		update_post_meta( $this->source, FieldsSeoPlugin::FIELDS['title'], '{{title}} for everyone {{sep}} {{site}}' );
		update_post_meta( $this->source, FieldsSeoPlugin::FIELDS['description'], 'How often to water tomatoes.' );
		SyncHooks::follow_seo_edits();

		$report = $this->sync_report( $this->source );
		$this->assertSame( 'outdated', $report['status'] );
		$this->assertSame( array( 'seo/title' ), array_column( $report['conflicts'], 'key' ), 'The title edited by hand is a decision, not an update.' );

		$body    = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
		);
		$dry     = $this->data( $this->api( 'POST', '/content/post/' . $this->source . '/sync', array(), $body + array( 'dry_run' => true ) ) );
		$content = (string) get_post_field( 'post_content', $target );
		$started = $this->api( 'POST', '/content/post/' . $this->source . '/sync', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->work( (string) $this->data( $started )['job']['id'] );

		clean_post_cache( $target );
		$this->assertSame( array( 'seo/description' ), $this->ai->keys_sent() );
		$this->assertSame( 'Tomaten richtig gießen {{sep}} {{site}}', get_post_meta( $target, FieldsSeoPlugin::FIELDS['title'], true ) );
		$this->assertSame( 'DE How often to water tomatoes.', get_post_meta( $target, FieldsSeoPlugin::FIELDS['description'], true ) );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $target ) );
	}

	public function test_a_copy_follows_the_plugins_copy_rules(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		$this->link_terms( $garden, $garten );
		wp_set_post_categories( $this->source, array( $garden ) );

		$tags = self::factory()->category->create( array( 'name' => 'Lonely' ) );
		update_post_meta( $this->source, '_test_seo_noindex', '1' );
		update_post_meta( $this->source, '_test_seo_image', 'https://example.org/tomato.png' );
		update_post_meta( $this->source, '_test_seo_canonical', 'https://example.org/elsewhere/' );
		update_post_meta( $this->source, '_test_seo_primary_category', (string) $garden );
		update_post_meta( $this->source, '_test_seo_primary_post_tag', (string) $tags );

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $this->source, 'de' )['post_id'];

		$this->assertSame( '1', get_post_meta( $copy, '_test_seo_noindex', true ) );
		$this->assertSame( 'https://example.org/tomato.png', get_post_meta( $copy, '_test_seo_image', true ) );
		$this->assertSame( '', get_post_meta( $copy, '_test_seo_canonical', true ), 'A canonical address is never copied.' );
		$this->assertSame( (string) $garten, (string) get_post_meta( $copy, '_test_seo_primary_category', true ), 'The primary category maps to its translation.' );
		$this->assertSame( 'When and how often to water tomatoes.', get_post_meta( $copy, FieldsSeoPlugin::FIELDS['description'], true ), 'Text fields are copied, as parts.' );
		$this->assertFalse( $this->sync_report( $this->source )['needs_update'], 'The copied fields count as delivered.' );
	}

	public function test_a_primary_term_without_translation_is_left_off(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		wp_set_post_categories( $this->source, array( $garden ) );
		update_post_meta( $this->source, '_test_seo_primary_category', (string) $garden );

		$report = ( new PostCopier() )->copy( Actor::system(), $this->source, 'de' );

		$this->assertSame( '', get_post_meta( (int) $report['post_id'], '_test_seo_primary_category', true ) );
		$this->assertSame( array( $garden ), array_column( $report['terms']['left_off'], 'term' ), 'The copy reports the term left off.' );
	}

	public function test_a_term_translation_gets_its_seo_fields_as_parts(): void {
		$term_id = self::factory()->category->create(
			array(
				'name'        => 'Tomatoes',
				'description' => '',
			)
		);
		update_term_meta( $term_id, FieldsSeoPlugin::FIELDS['title'], 'All about {{term}}' );
		update_term_meta( $term_id, FieldsSeoPlugin::FIELDS['description'], 'Growing tomatoes.' );
		update_term_meta( $term_id, '_test_seo_noindex', '1' );

		$parts     = new TermParts();
		$segmented = $parts->segment( get_term( $term_id ) );
		$keys      = array_map( static fn ( $segment ): string => $segment->key, $segmented->segments() );
		$this->assertSame( array( 'name', 'slug', 'seo/title', 'seo/description' ), $keys );

		$sent = array();
		foreach ( $segmented->segments() as $segment ) {
			$sent[] = array(
				'key'  => $segment->key,
				'hash' => $segment->hash,
				'text' => 'slug' === $segment->key ? 'tomaten' : 'DE ' . $segment->text,
			);
		}

		$result = $parts->apply_parts( Actor::system(), $term_id, 'de', $sent );
		$german = (int) $result['term_id'];

		$this->assertSame( 'DE All about {{term}}', get_term_meta( $german, FieldsSeoPlugin::FIELDS['title'], true ) );
		$this->assertSame( 'DE Growing tomatoes.', get_term_meta( $german, FieldsSeoPlugin::FIELDS['description'], true ) );
		$this->assertSame( '1', get_term_meta( $german, '_test_seo_noindex', true ), 'Robots settings are copied.' );

		// Applied again by key later, as for any term part.
		$again = $parts->apply_parts(
			Actor::system(),
			$term_id,
			'de',
			array(
				array(
					'key'  => 'seo/description',
					'hash' => $segmented->segment( 'seo/description' )?->hash,
					'text' => 'Tomaten anbauen.',
				),
			)
		);
		$this->assertSame( array( 'seo/description' ), $again['applied'] );
		$this->assertSame( 'Tomaten anbauen.', get_term_meta( $german, FieldsSeoPlugin::FIELDS['description'], true ) );
	}

	/**
	 * Link two categories as translations: English original, German translation.
	 *
	 * @param int $english English term.
	 * @param int $german  German term.
	 */
	private function link_terms( int $english, int $german ): void {
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array(
					'id'      => $english,
					'edition' => 'en',
				),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);
	}
}
