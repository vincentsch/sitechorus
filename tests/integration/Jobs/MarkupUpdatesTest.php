<?php
/**
 * Updates that carry over what the original changed outside its texts: a
 * code block, an image without an alt text, a heading's level.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Jobs\Runner;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Fingerprint;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\Tracking;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\JobsTestCase;

final class MarkupUpdatesTest extends JobsTestCase {

	private const CODE = array( 'water --litres=2 --time=morning' => 'water --litres=3 --time=evening' );

	private const RULER = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->\n\n";

	private const PLAIN_IMAGE = "<!-- wp:image {\"id\":4200} -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/wp-content/uploads/plan-2.png\" alt=\"\" class=\"wp-image-4200\"/></figure>\n<!-- /wp:image -->\n\n";

	/**
	 * A post with its published German translation.
	 *
	 * @return array{0:int,1:int} The original and its translation.
	 */
	private function translated_post(): array {
		$post   = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );

		return array( $post, $target );
	}

	/**
	 * A post's text.
	 *
	 * @param int $post Post.
	 * @return string
	 */
	private static function content( int $post ): string {
		return (string) get_post_field( 'post_content', $post );
	}

	/**
	 * An update with WordPress AI, from the estimate to the end of the run.
	 *
	 * @param int $post Original.
	 * @return array{0:array<string,mixed>,1:array<string,mixed>} The estimate and the run.
	 */
	private function update( int $post ): array {
		$started = $this->start_confirmed(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);

		return array( $started['estimate'], $this->work( (string) $started['job']['id'] ) );
	}

	public function test_a_changed_code_block_is_carried_over_without_translating_anything(): void {
		list( $post, $target ) = $this->translated_post();
		$before                = self::content( $target );

		$this->edit( $post, self::CODE );

		$report = $this->sync_report( $post );
		$this->assertSame( 'outdated', $report['status'] );
		$this->assertSame(
			array(
				array(
					'change' => 'changed',
					'what'   => 'code',
					'about'  => 'water --litres=3 --time=evening',
				),
			),
			$report['change_set']['markup']
		);
		$this->assertSame( array(), array_merge( $report['change_set']['changed'], $report['change_set']['added'], $report['change_set']['moved'], $report['change_set']['removed'] ) );
		$this->assertSame( 1, $this->data( $this->api( 'GET', '/content/post/' . $post ) )['members']['de']['changed_parts'] );

		list( $estimate, $run ) = $this->update( $post );

		$this->assertSame( 0, $estimate['words'] );
		$this->assertSame( 0, $estimate['segments'] );
		$this->assertSame( '1 post. None of the texts changed, so nothing has to be translated and it costs nothing.', $estimate['sentence'] );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'done', $run['items'][0]['status'] );
		$this->assertSame( array(), $this->ai->calls, 'Nothing is sent for it.' );
		$this->assertSame( strtr( $before, self::CODE ), self::content( $target ), 'Only the code changed.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_links_new_address_keeps_the_translated_text(): void {
		list( $post, $target ) = $this->translated_post();
		$before                = self::content( $target );
		$link                  = array( 'href="https://garden.example/morning"' => 'href="https://garden.example/evening?from=beds&amp;x=1"' );

		$this->edit( $post, $link );

		$report = $this->sync_report( $post );
		$this->assertSame( 'outdated', $report['status'] );
		$this->assertSame(
			array(
				array(
					'change' => 'changed',
					'what'   => 'link',
					'about'  => 'Water in the morning, not at noon, and keep the leaves dry.',
				),
			),
			$report['change_set']['markup']
		);
		$this->assertSame( array(), $report['change_set']['changed'], 'No word changed.' );
		$this->assertSame( array(), $this->fetch_all( $post, 'de', array( 'only' => 'changed' ) )['segments'], 'An agent is asked for no text.' );

		list( $estimate, $run ) = $this->update( $post );

		$this->assertSame( array( 0, 0 ), array( $estimate['words'], $estimate['segments'] ) );
		$this->assertSame( 'done', $run['items'][0]['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( strtr( $before, $link ), self::content( $target ), 'Only the address changed.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_links_new_address_beside_a_changed_text_sends_only_that_text(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit(
			$post,
			array(
				'garden.example/morning'         => 'garden.example/evening',
				'Water the soil, not the plant.' => 'Water the soil, never the plant.',
			)
		);

		list( $estimate ) = $this->update( $post );

		$this->assertSame( 1, $estimate['segments'] );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertStringNotContainsString( 'keep the leaves dry', (string) wp_json_encode( $this->ai->calls[0] ) );
		$this->assertStringContainsString( 'href="https://garden.example/evening"', self::content( $target ) );
		$this->assertStringContainsString( 'DE Water the soil, never the plant.', self::content( $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_link_someone_changed_in_the_translation_waits_for_a_decision(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit( $target, array( 'garden.example/morning' => 'garden.example/de/morgens' ) );
		$this->edit( $post, array( 'garden.example/morning' => 'garden.example/evening' ) );

		$this->update( $post );

		$this->assertStringContainsString( 'garden.example/de/morgens', self::content( $target ), 'A person chose this address.' );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertCount( 1, $this->sync_report( $post )['conflicts'] );
	}

	public function test_added_moved_and_removed_markup_follows_and_the_translations_own_stays(): void {
		list( $post, $target ) = $this->translated_post();

		// The person's own image in the translation.
		$own = "<!-- wp:image {\"id\":4300} -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/wp-content/uploads/gartenplan.png\" alt=\"\" class=\"wp-image-4300\"/></figure>\n<!-- /wp:image -->\n\n";
		$this->edit( $target, array( '<!-- wp:table -->' => $own . '<!-- wp:table -->' ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );

		$this->edit(
			$post,
			array(
				'<!-- wp:list -->' . "\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>A watering" => self::PLAIN_IMAGE . "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>A watering",
				"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Watering" => "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Watering",
				'properly</h2>' => 'properly</h3>',
			)
		);
		$this->assertSame(
			array(
				array( 'image', 'added' ),
				array( 'layout', 'changed' ),
			),
			array_map( static fn ( array $change ): array => array( $change['what'], $change['change'] ), $this->sync_report( $post )['change_set']['markup'] )
		);

		$this->update( $post );

		$after = self::content( $target );
		$this->assertStringContainsString( "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">DE Watering", $after );
		$this->assertSame( 1, substr_count( $after, trim( self::PLAIN_IMAGE ) ) );
		$this->assertStringContainsString( $own, $after );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );

		// The original's image goes again, and the person's stays.
		$this->edit( $post, array( self::PLAIN_IMAGE => '' ) );
		$this->assertSame( array( 'removed' ), array_column( $this->sync_report( $post )['change_set']['markup'], 'change' ) );
		$this->update( $post );
		$this->assertStringNotContainsString( 'plan-2.png', self::content( $target ) );
		$this->assertStringContainsString( $own, self::content( $target ) );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_a_code_block_changed_in_the_translation_is_kept(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit( $target, array( '--time=morning' => '--time=morgens' ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );

		$this->edit( $post, self::CODE );

		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'], 'There is nothing to carry over.' );
		$this->edit( $post, array( 'keep the leaves dry' => 'keep all leaves dry' ) );
		$this->update( $post );
		$this->assertStringContainsString( 'water --litres=2 --time=morgens', self::content( $target ) );
		$this->assertStringContainsString( 'keep all leaves dry', self::content( $target ) );
	}

	public function test_a_waiting_update_holds_the_markup_until_it_is_applied(): void {
		list( $post, $target ) = $this->translated_post();
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'draft' ) );
		$this->edit( $post, self::CODE );

		list( , $run ) = $this->update( $post );
		$this->assertSame( 'pending_update', $run['items'][0]['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertStringContainsString( '--litres=2', self::content( $target ), 'Visitors still see the old code.' );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'] );
		$this->assertNotNull( $this->sync_report( $post )['pending_update'] );

		( new Sync() )->apply_pending( Actor::user( $this->admin() ), $target );
		$this->assertStringContainsString( '--litres=3', self::content( $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );

		// What it stands on is known again.
		$this->edit( $post, array( '--litres=3' => '--litres=4' ) );
		$this->assertCount( 1, $this->sync_report( $post )['change_set']['markup'] );
	}

	public function test_an_agent_carries_it_over_with_the_fingerprint_and_no_parts(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit( $post, self::CODE );

		$page = $this->fetch_all( $post, 'de', array( 'only' => 'changed' ) )['pages'][0];
		$this->assertSame( array(), $page['segments'] );
		$this->assertSame(
			array(
				'removed' => array(),
				'moved'   => array(),
				'markup'  => array(
					array(
						'change' => 'changed',
						'what'   => 'code',
						'about'  => 'water --litres=3 --time=evening',
					),
				),
			),
			$page['structure']
		);

		$body = array(
			'batch_id'           => $page['batch_id'],
			'source_fingerprint' => $page['source_fingerprint'],
			'segments'           => array(),
		);
		$dry  = $this->data( $this->put_parts( $post, $body + array( 'dry_run' => true ) ) );
		$this->assertSame( array( 'Carry over 1 change outside the texts, such as to code, an image or the layout.' ), $dry['summary'] );
		$this->assertStringContainsString( '--litres=2', self::content( $target ) );

		$done = $this->data( $this->put_parts( $post, $body ) );
		$this->assertSame( 'applied', $done['structure'] );
		$this->assertSame(
			array(
				'removed' => 0,
				'moved'   => 0,
				'markup'  => 1,
			),
			$done['structure_changes']
		);
		$this->assertSame( array( 'Carried over 1 change outside the texts, such as to code, an image or the layout.' ), $done['summary'] );
		$this->assertSame( 'up_to_date', $done['status'] );
		$this->assertStringContainsString( '--litres=3', self::content( $target ) );
	}

	public function test_it_waits_until_every_new_text_is_there(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit(
			$post,
			self::CODE + array(
				'<!-- wp:table -->' => self::PLAIN_IMAGE . "<!-- wp:paragraph -->\n<p>Here is the plan.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:table -->",
			)
		);

		$batch = $this->fetch_all( $post, 'de', array( 'only' => 'changed' ) );
		$body  = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
		);
		$this->put_parts( $post, $body + array( 'segments' => array() ) );
		$this->assertStringNotContainsString( 'plan-2.png', self::content( $target ), 'An image never stands there without its text.' );
		$this->assertCount( 2, $this->sync_report( $post )['change_set']['markup'] );

		$done = $this->data( $this->put_parts( $post, $body + array( 'segments' => $this->translated( $batch['segments'] ) ) ) );
		$this->assertSame( 2, $done['structure_changes']['markup'] );
		$this->assertSame( 1, substr_count( self::content( $target ), 'plan-2.png"' ) );
		$this->assertStringContainsString( '--litres=3', self::content( $target ) );
		$this->assertSame( 'up_to_date', $done['status'] );
	}

	public function test_marking_as_up_to_date_accepts_it(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit( $post, self::CODE );

		$this->assertSame( 200, $this->api( 'POST', "/content/post/{$post}/mark-up-to-date", array(), array( 'edition' => 'de' ) )->get_status() );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		$this->assertStringContainsString( '--litres=2', self::content( $target ) );

		// Only what changes from here on counts, and the older code of the translation is its own now.
		$this->edit( $post, array( '<!-- wp:table -->' => self::RULER . '<!-- wp:table -->' ) );
		$this->assertSame( array( 'added' ), array_column( $this->sync_report( $post )['change_set']['markup'], 'change' ) );
		$this->update( $post );
		$this->assertStringContainsString( trim( self::RULER ), self::content( $target ) );
		$this->assertStringContainsString( '--litres=2', self::content( $target ) );
	}

	public function test_a_translation_from_before_follows_after_its_next_update(): void {
		global $wpdb;

		list( $post, $target ) = $this->translated_post();
		$table                 = ( new BaselinesTable() )->name();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, data FROM %i', $table ) ) as $row ) {
			$data = BaselinesTable::unpack( $row->data );
			unset( $data['markup'] );
			$wpdb->update( $table, array( 'data' => BaselinesTable::pack( $data ) ), array( 'id' => $row->id ) );
		}
		wp_cache_flush();

		$this->edit( $post, self::CODE );
		$report = $this->sync_report( $post );
		$this->assertSame( 'up_to_date', $report['status'], 'Nobody recorded what stood there, so nothing is said.' );
		$this->assertSame( array(), $report['change_set']['markup'] );

		$this->edit( $post, array( 'keep the leaves dry' => 'keep all leaves dry' ) );
		$this->update( $post );
		$this->assertStringContainsString( '--litres=2', self::content( $target ) );

		$this->edit( $post, array( '<!-- wp:table -->' => self::RULER . '<!-- wp:table -->' ) );
		$this->assertSame( array( 'added' ), array_column( $this->sync_report( $post )['change_set']['markup'], 'change' ) );
	}

	public function test_an_update_wordpress_would_remove_html_from_changes_nothing_and_says_so(): void {
		$embed                 = "<!-- wp:html -->\n<iframe src=\"https://maps.example/embed?a=1\" width=\"600\"></iframe>\n<!-- /wp:html -->\n\n";
		$sentence              = 'WordPress would remove <iframe> from the German page, because %s may not publish that HTML, so it was not updated. Someone who may publish any HTML can retry it.';
		list( $post, $target ) = $this->translated_post();
		$before                = self::content( $target );
		$lena                  = $this->restricted_admin();
		$this->edit( $post, array( '<!-- wp:table -->' => $embed . '<!-- wp:table -->' ) );

		// A run for Lena, whose saves WordPress filters.
		$this->login_with_application_password( $lena );
		$job  = $this->start_ai( array( $post ) );
		$item = $this->work_unattended( $job )['items'][0];

		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] );
		$this->assertSame( array( 'iframe' ), $item['error']['details']['tags'] );
		$this->assertTrue( $item['error']['details']['nothing_written'] );
		$this->assertSame( sprintf( $sentence, 'Lena Hartmann' ), $item['error']['message'] );
		$this->assertSame( sprintf( $sentence, 'the person this run is for' ), Runner::unnamed_note( $item['error']['message'], $item['error']['details'], 'de' ) );
		$this->assertSame( $before, self::content( $target ) );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'], 'The update is still to do.' );

		// Without a run it is refused for the same reason, and so is its preview.
		$print = Fingerprint::source( ( new PostSegmenter() )->segment( get_post( $post ), true ) );

		foreach ( array( true, false ) as $dry_run ) {
			try {
				( new TranslationActions() )->update_without_texts( Actor::user( $lena ), $post, 'de', $print, $dry_run );
				$this->fail( 'Refused.' );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_html_removed', $error->error_code );
				$this->assertSame( 'WordPress would remove <iframe> from the German page, because you may not publish that HTML, so nothing was changed. Someone who may publish any HTML can make this update.', $error->getMessage() );
			}
		}

		$this->assertSame( $before, self::content( $target ) );

		// Someone who may publish any HTML retries it.
		$this->login_with_application_password( $this->unrestricted_admin() );
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$done  = $this->work_unattended( (string) $retry['job']['id'] )['items'][0];
		$this->assertSame( array( 'done', 'Updated. Nothing had to be translated.' ), array( $done['status'], $done['note'] ), (string) wp_json_encode( $done ) );
		$this->assertStringContainsString( $embed, self::content( $target ) );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_an_embed_beside_a_new_text_is_never_lost(): void {
		$embed = "<!-- wp:html -->\n<iframe src=\"https://maps.example/embed?a=1\" width=\"600\"></iframe>\n<!-- /wp:html -->\n\n";
		$lena  = $this->restricted_admin();
		$post  = $this->format_post( 'blocks-post.html' );
		$this->edit( $post, array( '<!-- wp:table -->' => $embed . '<!-- wp:table -->' ) );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];
		$before = self::content( $target );
		$this->assertStringContainsString( $embed, $before );

		// Only a text changes, but WordPress filters all of the page when it saves it for Lena.
		$this->edit( $post, array( 'Water the soil, not the plant.' => 'Water the soil, never the plant.' ) );
		$this->login_with_application_password( $lena );
		$job  = $this->start_ai( array( $post ) );
		$item = $this->work_unattended( $job )['items'][0];

		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] ?? '', (string) wp_json_encode( $item ) );
		$this->assertSame( $before, self::content( $target ) );
		$this->assertCount( 1, $this->ai->calls );

		$fetched = $this->fetch_all( $post, 'de', array( 'only' => 'changed' ) );
		$sent    = array(
			'batch_id' => $fetched['pages'][0]['batch_id'],
			'segments' => self::translated( $fetched['segments'] ),
		);

		foreach ( array( true, false ) as $dry_run ) {
			$answer = $this->api( 'PUT', "/content/post/{$post}/translations/de/segments", array(), $sent + array( 'dry_run' => $dry_run ) );
			$this->assertSame( 409, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
			$this->assertSame( 'sitechorus_html_removed', $answer->get_data()['code'] );
		}

		$this->assertSame( $before, self::content( $target ) );

		// The administrator's retry writes the text already paid for beside the embed.
		$this->login_with_application_password( $this->unrestricted_admin() );
		$offer = $this->estimate( array( 'selection' => array( 'job_items_failed_of' => $job ) ) )['estimate'];
		$this->assertSame( 1, $offer['reused']['parts'] );
		$this->assertStringContainsString( 'Nothing has to be translated. ' . $offer['reused']['sentence'], $offer['sentence'] );
		$this->assertStringNotContainsString( 'None of the texts changed', $offer['sentence'] );
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$done  = $this->work_unattended( (string) $retry['job']['id'] )['items'][0];
		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done ) );
		$this->assertCount( 1, $this->ai->calls, 'The retry sends nothing to the source.' );
		$this->assertStringContainsString( $embed, self::content( $target ) );
		$this->assertStringContainsString( 'DE Water the soil, never the plant.', self::content( $target ) );
	}

	public function test_someone_whose_html_is_filtered_still_carries_over_what_wordpress_keeps(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit( $post, self::CODE );
		$this->login_with_application_password( $this->restricted_admin() );

		$item = $this->work_unattended( $this->start_ai( array( $post ) ) )['items'][0];

		$this->assertSame( array( 'done', 'Updated. Nothing had to be translated.' ), array( $item['status'], $item['note'] ), (string) wp_json_encode( $item ) );
		$this->assertStringContainsString( '--litres=3', self::content( $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_waiting_update_waits_on_when_wordpress_would_remove_html_from_it(): void {
		$embed                 = "<!-- wp:html -->\n<iframe src=\"https://maps.example/embed?a=1\" width=\"600\"></iframe>\n<!-- /wp:html -->\n\n";
		list( $post, $target ) = $this->translated_post();
		$before                = self::content( $target );
		$lena                  = $this->restricted_admin();
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'draft' ) );
		$this->edit(
			$post,
			array(
				'<!-- wp:table -->'              => $embed . '<!-- wp:table -->',
				'Water the soil, not the plant.' => 'Water the soil, never the plant.',
			)
		);
		list( , $run ) = $this->update( $post );
		$this->assertSame( 'pending_update', $run['items'][0]['status'], (string) wp_json_encode( $run['items'] ) );

		$actions = new TranslationActions();

		try {
			$actions->handle_pending( Actor::user( $lena ), $post, 'de', TranslationActions::PENDING_APPLY, false );
			$this->fail( 'Refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_html_removed', $error->error_code );
			$this->assertSame( 'WordPress would remove <iframe> from the German page, because you may not publish that HTML, so nothing was changed. Someone who may publish any HTML can make this update.', $error->getMessage() );
		}

		$this->assertSame( $before, self::content( $target ) );
		$this->assertNotNull( $this->sync_report( $post )['pending_update'] );

		$actions->handle_pending( Actor::user( $this->unrestricted_admin() ), $post, 'de', TranslationActions::PENDING_APPLY, false );
		$this->assertStringContainsString( $embed, self::content( $target ) );
		$this->assertStringContainsString( 'DE Water the soil, never the plant.', self::content( $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_an_update_without_a_new_text_needs_no_source_and_no_confirmation(): void {
		list( $post, $target ) = $this->translated_post();
		$before                = self::content( $target );
		$path                  = "/content/post/{$post}/sync";

		// An agent translated it last, so there is no source to default to, and none is needed.
		$this->edit( $post, self::CODE );
		$dry = $this->data(
			$this->api(
				'POST',
				$path,
				array(),
				array(
					'edition' => 'de',
					'dry_run' => true,
				)
			)
		);
		$this->assertSame( '1 post. None of the texts changed, so nothing has to be translated and it costs nothing.', $dry['summary'][0] );
		$this->assertSame( $before, self::content( $target ) );

		$started = $this->api( 'POST', $path, array(), array( 'edition' => 'de' ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$run = $this->work( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( array( 'done', 'Updated. Nothing had to be translated.' ), array( $run['items'][0]['status'], $run['items'][0]['note'] ) );
		$this->assertSame( strtr( $before, self::CODE ), self::content( $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		$this->assertSame( 'agent', ( new Tracking() )->record( $target )?->updated_by, 'It wrote no text, so the last writer stays.' );
		$this->assertStringStartsWith( 'Update of "', $run['title'] );
		$this->assertStringEndsWith( '" in German', $run['title'] );
		$this->assertSame( '', RunChoices::of( get_current_user_id() )['source'], 'Nobody chose a source, so the dialog keeps its own.' );
		$this->assertMatchesRegularExpression( '/^Updated ".+" in German\.$/', ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['message'] );

		// Nothing to do any more.
		$again = $this->api( 'POST', $path, array(), array( 'edition' => 'de' ) );
		$this->assertSame( array( 200, null, 'Already up to date.' ), array( $again->get_status(), $this->data( $again )['job'], $this->data( $again )['note'] ) );

		// A source that costs money sends nothing either, so there is no price to confirm.
		$this->edit( $post, array( '--litres=3' => '--litres=4' ) );
		$paid = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
		);
		$this->assertNotContains( 'Confirm the estimate with confirm_estimate to start the run.', $this->data( $this->api( 'POST', $path, array(), $paid + array( 'dry_run' => true ) ) )['summary'] );
		$this->assertSame( 'done', $this->work( (string) $this->data( $this->api( 'POST', $path, array(), $paid ) )['job']['id'] )['items'][0]['status'] );
		$this->assertStringContainsString( '--litres=4', self::content( $target ) );
		$this->assertSame( array(), $this->ai->calls );

		// With a new text, a source is needed, and a paid one its confirmation.
		$this->edit(
			$post,
			array(
				'--litres=4'                     => '--litres=5',
				'Water the soil, not the plant.' => 'Water the soil, never the plant.',
			)
		);
		$this->assert_error( $this->api( 'POST', $path, array(), array( 'edition' => 'de' ) ), 400, 'sitechorus_source_required' );
		$this->assert_error( $this->api( 'POST', $path, array(), $paid ), 409, 'sitechorus_estimate_required' );
		$this->assertContains( 'Confirm the estimate with confirm_estimate to start the run.', $this->data( $this->api( 'POST', $path, array(), $paid + array( 'dry_run' => true ) ) )['summary'] );
		$this->assertSame(
			'Update it by hand.',
			$this->data(
				$this->api(
					'POST',
					$path,
					array(),
					array(
						'edition' => 'de',
						'source'  => 'manual',
					)
				)
			)['note']
		);
	}

	public function test_an_empty_list_of_parts_leaves_the_last_writer(): void {
		list( $post, $target ) = $this->translated_post();
		$this->edit( $post, array( 'Water the soil, not the plant.' => 'Water the soil, never the plant.' ) );
		$this->assertSame( 'done', $this->update( $post )[1]['items'][0]['status'] );
		$this->assertSame( 'wordpress-ai', ( new Tracking() )->record( $target )?->updated_by );

		$this->edit( $post, self::CODE );
		$page   = $this->fetch_all( $post )['pages'][0];
		$answer = $this->data(
			$this->put_parts(
				$post,
				array(
					'batch_id'           => $page['batch_id'],
					'source_fingerprint' => $page['source_fingerprint'],
					'segments'           => array(),
				)
			)
		);

		$this->assertSame( 'applied', $answer['structure'] );
		$this->assertSame( 'wordpress-ai', ( new Tracking() )->record( $target )?->updated_by );
	}

	public function test_a_part_without_a_place_is_left_to_a_person(): void {
		$text  = static fn ( string $words ): string => "<!-- wp:paragraph -->\n<p>$words</p>\n<!-- /wp:paragraph -->";
		$group = static fn ( string ...$inside ): string => "<!-- wp:group -->\n<div class=\"wp-block-group\">" . implode( "\n\n", $inside ) . "</div>\n<!-- /wp:group -->";
		$post  = $this->format_post( 'blocks-post.html' );
		$this->write( $post, $text( 'Water early.' ) . "\n\n" . $group( $text( 'Water often.' ) ) );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];
		$this->write( $target, explode( "\n\n", self::content( $target ) )[0] );
		$before = self::content( $target );

		// A new text in a group that a person took out of the translation.
		$this->write( $post, $text( 'Water early.' ) . "\n\n" . $group( $text( 'Water deeply.' ), $text( 'Water often.' ) ) );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'] );

		$answer = $this->api(
			'POST',
			"/content/post/{$post}/sync",
			array(),
			array(
				'edition' => 'de',
				'source'  => 'wordpress-ai',
			)
		);
		$this->assertSame( array( 200, null ), array( $answer->get_status(), $this->data( $answer )['job'] ) );
		$this->assertSame( '1 changed part of the original has no place in this translation, because the two are built differently there. Change the translation by hand, then mark it as up to date.', $this->data( $answer )['note'] );
		$this->assertSame( $before, self::content( $target ) );
	}

	public function test_an_adapted_version_is_left_alone(): void {
		list( $post ) = $this->translated_post();
		$member       = $this->data( $this->api( 'GET', '/content/post/' . $post ) )['members']['de'];
		$this->assertSame( 200, $this->api( 'POST', '/content/post/' . $member['id'] . '/role', array(), array( 'role' => 'adaptation' ) )->get_status() );

		$this->edit( $post, self::CODE );

		$report = $this->sync_report( $post );
		$this->assertSame( 'up_to_date', $report['status'] );
		$this->assertSame( array(), $report['change_set']['markup'] );
	}
}
