<?php
/**
 * An SEO plugin's fields, translated and tracked.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use SiteChorus\Compat\Wpml\ConfigReader;
use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugin;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Sync\SyncHooks;
use SiteChorus\Sync\TermParts;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Tests\Support\JobsTestCase;
use SiteChorus\Tests\Support\SeoPluginSite;
use WP_Term;

/**
 * What each SEO plugin's adapter must do with its title and description
 * fields, with the pinned plugin active: a run translates them with their
 * template variables; an English description edited through the plugin's
 * own save path makes the German translation outdated with that one part;
 * an update run and an agent's parts translate only that part, leave
 * `post_content` as it was and keep a German title edited by hand; a copy
 * keeps the robots setting and the social image, maps the primary
 * category and leaves out the canonical address; terms get theirs when
 * their translation is created.
 */
abstract class PluginFieldsTestCase extends JobsTestCase {

	/**
	 * English post.
	 *
	 * @var int
	 */
	protected int $source;

	/**
	 * The plugin's adapter ID.
	 *
	 * @return string
	 */
	abstract protected function plugin_id(): string;

	/**
	 * The English title, with the plugin's template variables where it has them.
	 *
	 * @return string
	 */
	abstract protected function title(): string;

	/**
	 * Save fields as a person does in the plugin's editor fields, through
	 * the plugin's own save path.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string,string> $fields  Texts by field name (`title`, `description`).
	 */
	abstract protected function save_in_editor( int $post_id, array $fields ): void;

	/**
	 * Set the settings a copy carries or leaves out, in the plugin's storage:
	 * `noindex`, a social image, the primary category, a custom canonical
	 * address and a focus keyphrase where the plugin has one.
	 *
	 * @param int $post_id  Post.
	 * @param int $category Primary category.
	 */
	abstract protected function set_copy_settings( int $post_id, int $category ): void;

	/**
	 * Check what a copy got.
	 *
	 * @param int $copy     The copy.
	 * @param int $category Its primary category, the translation of the source's.
	 */
	abstract protected function assert_copy_settings( int $copy, int $category ): void;

	/**
	 * Set a term's `noindex` and canonical address in the plugin's storage.
	 *
	 * @param WP_Term $term Term.
	 */
	abstract protected function set_term_settings( WP_Term $term ): void;

	/**
	 * Check that a new term translation got the `noindex` and not the canonical address.
	 *
	 * @param WP_Term $term The new term.
	 */
	abstract protected function assert_term_settings( WP_Term $term ): void;

	public function set_up(): void {
		parent::set_up();

		$this->source = self::factory()->post->create(
			array(
				'post_title'   => 'Watering tomatoes',
				'post_content' => "<!-- wp:paragraph -->\n<p>Water them in the morning.</p>\n<!-- /wp:paragraph -->",
				'post_status'  => 'publish',
			)
		);
		$this->plugin()->write_post(
			$this->source,
			array(
				'title'       => $this->title(),
				'description' => 'When and how often to water tomatoes.',
			)
		);
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * The adapter.
	 *
	 * @return SeoPlugin
	 */
	protected function plugin(): SeoPlugin {
		$plugin = SeoPlugins::active();
		$this->assertInstanceOf( SeoPlugin::class, $plugin );

		return $plugin;
	}

	public function test_the_plugin_is_used(): void {
		$this->assertSame( $this->plugin_id(), $this->plugin()->id() );
		$this->assertSame(
			array(
				'integration' => $this->plugin_id(),
				'fields'      => array( 'title', 'description', 'og_title', 'og_description', 'twitter_title', 'twitter_description' ),
			),
			$this->data( $this->api( 'GET', '/' ) )['features']['seo']
		);
		$this->assertSame( 'good', SeoPlugins::health()['status'] );
	}

	public function test_the_plugins_own_wpml_config_is_left_to_the_integration(): void {
		$file = (string) SeoPluginSite::main_file( $this->plugin_id() );
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . dirname( $file ) . '/' . ConfigReader::FILE_NAME, 'The pinned plugin ships a wpml-config.xml.' );

		try {
			update_option( 'active_plugins', array( $file ) );

			$files = FileRules::stored()['files'];
			$this->assertSame( array( 'skipped' ), array_column( $files, 'status' ), 'SiteChorus works with the plugin directly.' );
			$this->assertSame( array(), FileRules::meta_keys() );

			// Another file's rules for the plugin's own fields are left to the integration too.
			$rules   = $this->plugin()->post_copy_rules();
			$tracked = $this->plugin()->tracked_meta_keys()[0];
			$xml     = '<wpml-config><custom-fields><custom-field action="translate">' . $tracked . '</custom-field><custom-field action="translate">' . $rules['never'][0] . '</custom-field><custom-field action="translate">theme_tagline</custom-field></custom-fields></wpml-config>';
			FileRules::save(
				ConfigReader::merge(
					array(
						array(
							'file'   => 'wp-content/themes/potting-shed/wpml-config.xml',
							'plugin' => 'Potting Shed Child',
						) + ConfigReader::parse( $xml ),
					),
					static fn (): ?string => null
				)
			);

			$this->assertSame( array( 'theme_tagline' ), array_keys( FileRules::meta_keys() ) );
			$keys = array_map( static fn ( $segment ): string => $segment->key, ( new PostSegmenter() )->segment( get_post( $this->source ) )->segments() );
			$this->assertNotContains( 'meta/' . $tracked, $keys );
			$this->assertContains( 'seo/title', $keys );
		} finally {
			delete_option( FileRules::OPTION );
			delete_option( FileRules::DEFAULTS_OPTION );
			FileRules::forget();
		}
	}

	public function test_a_run_translates_the_fields_with_their_variables(): void {
		$parts = array_column( $this->fetch_all( $this->source )['segments'], null, 'key' );
		$this->assertSame( 'field', $parts['seo/title']['kind'] );
		$this->assertNull( $parts['seo/description']['context']['max_length'] );

		$job = $this->work( $this->start_ai( array( $this->source ) ) );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job ) );

		$german = $this->plugin()->read_post( (int) $job['items'][0]['translation'] );

		$this->assertSame( 'DE ' . $this->title(), $german['title'], 'Template variables survive translation.' );
		$this->assertSame( 'DE When and how often to water tomatoes.', $german['description'] );
	}

	public function test_an_edit_of_the_description_in_the_editor_asks_for_that_part_only(): void {
		$target  = (int) $this->translate_over_api( $this->source )['translation']['id'];
		$content = (string) get_post_field( 'post_content', $target );

		// A person rewrites the German title in the plugin's editor fields: it is theirs now.
		$this->save_in_editor( $target, array( 'title' => 'Tomaten richtig gießen' ) );
		$this->save_in_editor( $this->source, array( 'description' => 'When and how often to water young tomatoes.' ) );

		$report = $this->sync_report( $this->source );
		$this->assertSame( 'outdated', $report['status'] );
		$this->assertSame( array( 'seo/description' ), array_column( $report['change_set']['changed'], 'key' ) );
		$this->assertSame( array(), $report['change_set']['added'] );

		// An agent sends that one part.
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
		$german = $this->plugin()->read_post( $target );
		$this->assertSame( 'DE When and how often to water young tomatoes.', $german['description'] );
		$this->assertSame( 'Tomaten richtig gießen', $german['title'], 'The title edited by hand stays.' );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $target ), 'The content is byte for byte the same.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $this->source )['status'] );

		// The description changes again; this time an update run takes it.
		$this->save_in_editor( $this->source, array( 'description' => 'How often to water tomatoes.' ) );
		$this->assertSame( array( 'seo/description' ), array_column( $this->sync_report( $this->source )['change_set']['changed'], 'key' ) );

		$body    = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
		);
		$dry     = $this->data( $this->api( 'POST', '/content/post/' . $this->source . '/sync', array(), $body + array( 'dry_run' => true ) ) );
		$started = $this->api( 'POST', '/content/post/' . $this->source . '/sync', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->work( (string) $this->data( $started )['job']['id'] );

		clean_post_cache( $target );
		$german = $this->plugin()->read_post( $target );
		$this->assertSame( array( 'seo/description' ), $this->ai->keys_sent() );
		$this->assertSame( 'DE How often to water tomatoes.', $german['description'] );
		$this->assertSame( 'Tomaten richtig gießen', $german['title'] );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $this->source )['status'] );
	}

	public function test_a_copy_follows_the_copy_rules(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array(
					'id'      => $garden,
					'edition' => 'en',
				),
				array(
					'id'      => $garten,
					'edition' => 'de',
				),
			)
		);
		wp_set_post_categories( $this->source, array( $garden ) );
		$this->set_copy_settings( $this->source, $garden );

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $this->source, 'de' )['post_id'];

		$this->assert_copy_settings( $copy, $garten );
		$this->assertSame( $this->plugin()->read_post( $this->source ), $this->plugin()->read_post( $copy ), 'The text fields are copied, to be translated as parts.' );
	}

	public function test_a_term_translation_gets_its_fields_and_settings(): void {
		$term_id = self::factory()->category->create(
			array(
				'name'        => 'Tomatoes',
				'description' => '',
			)
		);
		$term    = get_term( $term_id );
		$this->assertInstanceOf( WP_Term::class, $term );
		$this->plugin()->write_term(
			$term,
			array(
				'title'       => 'All about tomatoes',
				'description' => 'Growing tomatoes.',
			)
		);
		$this->set_term_settings( $term );

		$parts     = new TermParts();
		$segmented = $parts->segment( $term );
		$sent      = array();

		foreach ( $segmented->segments() as $segment ) {
			$sent[] = array(
				'key'  => $segment->key,
				'hash' => $segment->hash,
				'text' => 'slug' === $segment->key ? 'tomaten' : 'DE ' . $segment->text,
			);
		}

		$this->assertSame( array( 'name', 'slug', 'seo/title', 'seo/description' ), array_column( $sent, 'key' ) );

		$german = get_term( (int) $parts->apply_parts( Actor::system(), $term_id, 'de', $sent )['term_id'] );
		$this->assertInstanceOf( WP_Term::class, $german );

		$this->assertSame(
			array(
				'title'       => 'DE All about tomatoes',
				'description' => 'DE Growing tomatoes.',
			),
			$this->plugin()->read_term( $german )
		);
		$this->assert_term_settings( $german );
	}

	/**
	 * Become an administrator, as a person saving in the editor is.
	 */
	protected function as_editor(): void {
		wp_set_current_user( $this->admin() );
	}

	/**
	 * Recompute what the request queued, as the end of the request does.
	 */
	protected function finish_request(): void {
		SyncHooks::follow_seo_edits();
	}
}
