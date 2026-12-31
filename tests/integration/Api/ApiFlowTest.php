<?php
/**
 * The API end to end with an application password.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Api\OpenApi;
use SiteChorus\Api\Routes;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\Scanner;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\ImageFixtures;
use SiteChorus\Tests\Support\OpenApiContract;

final class ApiFlowTest extends ApiTestCase {

	use ImageFixtures;

	public function test_an_application_password_client_runs_the_whole_workflow(): void {
		$admin = $this->admin();
		$this->login_with_application_password( $admin );

		// Discovery and who am I.
		$discovery = $this->data( $this->api( 'GET', '/' ) );
		$this->assertSame( 'sitechorus/v1', $discovery['api']['namespace'] );
		$this->assertSame( SITECHORUS_VERSION, $discovery['plugin_version'] );
		$this->assertSame( 'en', $discovery['main_edition'] );
		$this->assertTrue( $discovery['authentication']['authenticated'] );
		$this->assertContains( 'application_password', $discovery['authentication']['methods'] );
		$this->assertStringEndsWith( 'sitechorus/v1/openapi.json', $discovery['api']['openapi'] );
		$this->assertSame( $discovery['api']['guide'], rest_url( 'sitechorus/v1/guide' ) );
		$this->assertStringStartsWith( '# SiteChorus on ', (string) $this->api( 'GET', '/guide' )->get_data() );

		$me = $this->data( $this->api( 'GET', '/me' ) );
		$this->assertSame( $admin, $me['user_id'] );
		$this->assertSame( get_userdata( $admin )->user_email, $me['email'] );
		$this->assertSame( array( 'sitechorus_manage', 'sitechorus_translate' ), $me['capabilities'] );
		$this->assertSame( 'application_password', $me['authentication']['method'] );
		$this->assertSame( array( 'read', 'write', 'translate', 'manage' ), $me['authentication']['scopes'] );
		$this->assertSame( $me, $this->data( $this->api( 'GET', '/whoami' ) ) );

		// List and create editions; the new one starts hidden.
		$this->assertSame( array( 'en' ), array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], 'id' ) );

		$created = $this->api(
			'POST',
			'/editions',
			array(),
			array(
				'id'          => 'de',
				'language'    => 'de',
				'locale'      => 'de_DE',
				'name'        => 'German',
				'native_name' => 'Deutsch',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( 'hidden', $this->data( $created )['edition']['state'] );
		$this->assertSame( 'hidden', $this->data( $this->api( 'GET', '/editions/de' ) )['state'] );

		$this->assertSame( 'German', $this->data( $this->api( 'PATCH', '/editions/de', array(), array( 'name' => 'German' ) ) )['edition']['name'] );
		$this->assertSame( array( 'name' ), $this->data( $this->api( 'PATCH', '/editions/de', array(), array( 'name' => 'Deutsch (Deutschland)' ) ) )['fields'] );

		$launched = $this->data( $this->api( 'POST', '/editions/de/launch' ) );
		$this->assertTrue( $launched['changed'] );
		$this->assertSame( 'live', $launched['edition']['state'] );

		// Copy a post into the new edition.
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Hello world',
				'post_content' => '<!-- wp:paragraph --><p>Hello there, reader.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);
		$copy   = $this->api( 'POST', '/content/post/' . $source . '/translations', array(), array( 'edition' => 'de' ) );
		$this->assertSame( 201, $copy->get_status() );
		$copy_data = $this->data( $copy );
		$this->assertSame( 'de', $copy_data['post']['edition'] );
		$this->assertSame( 'draft', $copy_data['post']['status'] );
		$this->assertSame( $copy_data['group'], $copy_data['post']['group'] );
		$this->assertSame( array( 'category' ), array_column( $copy_data['terms']['left_off'], 'taxonomy' ), 'The category has no German translation, so it is reported.' );
		$this->assertSame( 'draft', get_post_status( (int) $copy_data['post_id'] ) );

		// Translate the copy part by part, and see where it stands.
		$batch = $this->data( $this->api( 'GET', '/content/post/' . $source . '/segments', array( 'edition' => 'de' ) ) );
		$this->assertSame( 'title', $batch['segments'][0]['key'] );
		$this->assertContains( 'blocks/0/p', array_column( $batch['segments'], 'key' ) );
		$parts   = array_map(
			static fn ( array $part ): array => array(
				'key'  => $part['key'],
				'hash' => $part['hash'],
				'text' => 'DE ' . $part['text'],
			),
			$batch['segments']
		);
		$applied = $this->data(
			$this->api(
				'PUT',
				'/content/post/' . $source . '/translations/de/segments',
				array(),
				array(
					'batch_id'           => $batch['batch_id'],
					'source_fingerprint' => $batch['source_fingerprint'],
					'segments'           => $parts,
					'status'             => 'publish',
				)
			)
		);
		$this->assertSame( 'up_to_date', $applied['status'] );
		$this->assertSame( 'up_to_date', $this->data( $this->api( 'GET', '/content/post/' . $source . '/sync', array( 'edition' => 'de' ) ) )['status'] );
		$this->assertSame( 'mark_up_to_date', $this->data( $this->api( 'POST', '/content/post/' . $source . '/mark-up-to-date', array(), array( 'edition' => 'de' ) ) )['action'] );
		$this->assertSame(
			'up_to_date',
			$this->data(
				$this->api(
					'POST',
					'/content/post/' . $source . '/leave-untranslated',
					array(),
					array(
						'edition' => 'de',
						'left'    => false,
					)
				)
			)['status'],
			'Translated, so it is not left untranslated.'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $source . '/conflicts',
				array(),
				array(
					'edition'    => 'de',
					'key'        => 'blocks/0/p',
					'resolution' => 'keep',
				)
			),
			404,
			'sitechorus_conflict_not_found'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $source . '/sync',
				array(),
				array(
					'edition' => 'de',
					'pending' => 'apply',
				)
			),
			404,
			'sitechorus_no_pending_update'
		);
		$this->assertSame( 'edition', $this->data( $this->api( 'GET', '/coverage' ) )['by'] );
		// German is live, so the live Overview answers: no checklist.
		$this->assertNull( $this->data( $this->api( 'GET', '/status' ) )['setup'] );

		// Translation sources, and a run by hand that copies a post as a draft.
		$sources = $this->data( $this->api( 'GET', '/sources' ) );
		$this->assertSame( array( 'manual', 'agent', 'wordpress-ai', 'deepl', 'unspar' ), array_column( $sources['items'], 'id' ) );
		$this->assertSame( $sources['items'][0], $this->data( $this->api( 'GET', '/sources/manual' ) ) );
		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/manual/test' ) )['ok'] );
		$this->assertSame( 'update_source', $this->data( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => 20000 ) ) )['action'] );

		$other    = self::factory()->post->create(
			array(
				'post_title'   => 'Second post',
				'post_content' => '<!-- wp:paragraph --><p>More words for the reader.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);
		$run_body = array(
			'selection' => array( 'ids' => array( $other ) ),
			'editions'  => array( 'de' ),
			'source'    => 'manual',
		);
		$estimate = $this->api( 'POST', '/jobs/estimate', array(), $run_body );
		$this->assertSame( 201, $estimate->get_status() );
		$this->assertSame( 1, $this->data( $estimate )['items']['create'] );
		$this->assertFalse( $this->data( $estimate )['paid'] );

		$started = $this->api( 'POST', '/jobs', array(), $run_body );
		$this->assertSame( 202, $started->get_status() );
		$job_id = (string) $this->data( $started )['job']['id'];
		$this->assertContains( $job_id, array_column( $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'id' ) );

		( new \SiteChorus\Jobs\Runner() )->run( $job_id );
		$job = $this->data( $this->api( 'GET', '/jobs/' . $job_id ) );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( 'draft', get_post_status( (int) $job['items'][0]['translation'] ) );
		$this->assert_error( $this->api( 'POST', '/jobs/' . $job_id . '/cancel' ), 409, 'sitechorus_job_finished' );
		// A run that went well has no row in Needs attention to dismiss.
		$dismissed = $this->data( $this->api( 'POST', '/jobs/' . $job_id . '/dismiss', array( 'dry_run' => 'true' ) ) );
		$this->assertFalse( $dismissed['changed'] );
		$this->assertSame( array( 'Nothing to dismiss.' ), $dismissed['summary'] );
		$this->assert_error( $this->api( 'POST', '/jobs/01JCXRVNVNKN0WN00000000000/dismiss' ), 404, 'sitechorus_job_not_found' );
		// Nobody changed German's notes, so there is no offer to translate it again.
		$offer = $this->data( $this->api( 'POST', '/editions/de/dismiss-offer', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( 'dismiss_offer', $offer['action'] );
		$this->assertFalse( $offer['changed'] );
		$this->assertSame( array( 'Nothing to dismiss.' ), $offer['summary'] );
		$this->assert_error( $this->api( 'POST', '/editions/xx/dismiss-offer' ), 404, 'sitechorus_edition_not_found' );

		// A market language: its details with a dry run first, the German post as its market page, left out and shown again.
		$austria = $this->api(
			'POST',
			'/editions',
			array(),
			array(
				'id'               => 'de-at',
				'language'         => 'de-at',
				'locale'           => 'de_AT',
				'name'             => 'German (Austria)',
				'fallback_edition' => 'de',
			)
		);
		$this->assertSame( 201, $austria->get_status() );
		$market = array(
			'country'  => 'AT',
			'currency' => 'EUR',
		);
		$this->assertTrue( $this->data( $this->api( 'PUT', '/editions/de-at/market', array( 'dry_run' => 'true' ), $market ) )['changed'] );
		$this->assertNull( $this->data( $this->api( 'GET', '/editions/de-at' ) )['market'], 'The dry run changed nothing.' );
		$this->assertSame( 'AT', $this->data( $this->api( 'PUT', '/editions/de-at/market', array(), $market ) )['edition']['market']['country'] );
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'market_page_post_types' => array( 'post' ) ) )->get_status() );
		$this->assertSame( 'market_pages', $this->data( $this->api( 'PATCH', '/editions/de-at', array(), array( 'content_policy' => 'market_pages' ) ) )['edition']['content_policy'] );

		$left = array(
			'edition' => 'de-at',
			'shown'   => false,
		);
		$this->assertSame( 'market', $this->data( $this->api( 'POST', '/content/post/' . $source . '/market-page', array(), $left ) )['left_untranslated_by'] );
		$this->assertSame( 'market_page', $this->data( $this->api( 'POST', '/content/post/' . $source . '/market-page', array(), array( 'shown' => true ) + $left ) )['status'] );

		// The German version becomes an adapted version, which runs leave alone, and a translation again.
		$role = $this->data( $this->api( 'POST', '/content/post/' . $copy_data['post_id'] . '/role', array(), array( 'role' => 'adaptation' ) ) );
		$this->assertSame( array( 'change_role', 'translation', 'adaptation' ), array( $role['action'], $role['previous_role'], $role['role'] ) );
		$this->assertSame( 'adaptation', $this->data( $this->api( 'GET', '/content/post/' . $copy_data['post_id'] ) )['role'] );
		$this->assertSame( 'translation', $this->data( $this->api( 'POST', '/content/post/' . $copy_data['post_id'] . '/role', array(), array( 'role' => 'translation' ) ) )['role'] );

		$this->assert_error( $this->api( 'DELETE', '/editions/de-at/market' ), 409, 'sitechorus_market_required' );
		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de-at', array(), array( 'content_policy' => 'hide' ) )->get_status() );
		$this->assertNull( $this->data( $this->api( 'DELETE', '/editions/de-at/market' ) )['edition']['market'] );
		$this->api( 'DELETE', '/editions/de-at' );
		$this->assertNotContains( 'de-at', array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], 'id' ) );

		// Link two existing posts, assigning one of them to the new edition.
		$english = self::factory()->post->create( array( 'post_title' => 'About us' ) );
		$german  = self::factory()->post->create( array( 'post_title' => 'Über uns' ) );
		$linked  = $this->api(
			'POST',
			'/groups',
			array(),
			array(
				'members' => array(
					array(
						'kind' => 'post',
						'id'   => $english,
					),
					array(
						'kind'    => 'post',
						'id'      => $german,
						'edition' => 'de',
					),
				),
			)
		);
		$this->assertSame( 201, $linked->get_status() );
		$link = $this->data( $linked );
		$this->assertTrue( $link['new_group'] );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $german ) ) );

		$detail = $this->data( $this->api( 'GET', '/content/post/' . $german ) );
		$this->assertSame( 'translation', $detail['role'] );
		$this->assertSame( $english, $detail['source_id'] );
		$this->assertSame( 'human', $detail['origin'] );

		$this->assertNotEmpty( $this->data( $this->api( 'GET', '/content', array( 'edition' => 'de' ) ) )['items'] );

		// A post written in German but still in the main language changes its language; linked ones refuse.
		$written = self::factory()->post->create( array( 'post_title' => 'Kontakt' ) );
		$this->assertSame( 'de', $this->data( $this->api( 'PATCH', '/content/post/' . $written, array(), array( 'edition' => 'de' ) ) )['to'] );
		wp_delete_post( $written, true );
		$this->assert_error( $this->api( 'PATCH', '/content/post/' . $german, array(), array( 'edition' => 'en' ) ), 409, 'sitechorus_object_linked' );

		// Give an image its German texts.
		$image = self::factory()->attachment->create( array( 'post_title' => 'tomatoes' ) );
		update_post_meta( $image, '_wp_attachment_image_alt', 'Tomato plants' );
		$texts = $this->data( $this->api( 'PUT', '/media/' . $image . '/texts/de', array(), array( 'alt' => 'Tomatenpflanzen' ) ) );
		$this->assertSame( 'update_media_texts', $texts['action'] );
		$this->assertTrue( $texts['changed'] );
		$media = $this->data( $this->api( 'GET', '/media/' . $image . '/texts' ) );
		$this->assertSame( 'Tomato plants', $media['main']['alt'] );
		$this->assertSame( 'Tomatenpflanzen', $media['editions']['de']['alt'] );

		// Give an image a German version, read it, and remove it again.
		$logo    = $this->image_with_sizes( 'flow-logo', 600, 200, array( 'title' => 'Logo' ) );
		$version = $this->image_with_sizes( 'flow-logo-de', 600, 200, array( 'title' => 'Logo (Deutsch)' ) );
		$set     = $this->data( $this->api( 'PUT', '/media/' . $logo . '/versions/de', array(), array( 'image' => $version ) ) );
		$this->assertSame( 'set_media_version', $set['action'] );
		$this->assertTrue( $set['changed'] );
		$this->assertSame( array( 'de' ), array_column( $this->data( $this->api( 'GET', '/media/' . $logo . '/versions' ) )['versions'], 'edition' ) );
		$this->assert_error( $this->api( 'PUT', '/media/' . $logo . '/versions/en', array(), array( 'image' => $version ) ), 409, 'sitechorus_main_edition_media_versions' );
		$removed = $this->data( $this->api( 'DELETE', '/media/' . $logo . '/versions/de' ) );
		$this->assertSame( 'remove_media_version', $removed['action'] );
		$this->assertTrue( $removed['changed'] );

		// Make the German version of a menu, list it, set a text it copied, and unlink it again.
		$menu = (int) wp_create_nav_menu( 'Main menu' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-object-id' => $english,
				'menu-item-object'    => 'post',
				'menu-item-type'      => 'post_type',
				'menu-item-title'     => 'Our story',
				'menu-item-status'    => 'publish',
			)
		);
		$translated = $this->api( 'POST', '/menus/' . $menu . '/translations', array(), array( 'edition' => 'de' ) );
		$this->assertSame( 201, $translated->get_status() );
		$version = $this->data( $translated )['menu']['id'];
		$this->assertSame( array( 'de' => $version ), $this->data( $this->api( 'GET', '/menus' ) )['menus'][0]['versions'] );
		$copied = $this->data( $translated )['items']['untranslated'];
		$this->assertSame( array( 'title' ), array_column( $copied, 'field' ) );
		$texts = $this->data(
			$this->api(
				'PUT',
				'/menus/' . $menu . '/texts/de',
				array(),
				array(
					'items' => array(
						array(
							'item'  => $copied[0]['item'],
							'title' => 'Unsere Geschichte',
						),
					),
				)
			)
		);
		$this->assertSame( array( 'update_menu_texts', array() ), array( $texts['action'], $texts['menu']['untranslated'] ) );
		$this->assertSame( 'unlink_menu', $this->data( $this->api( 'DELETE', '/menus/' . $menu . '/translations/de' ) )['action'] );

		// Add the language switcher to that menu, and find it.
		$placed = $this->data(
			$this->api(
				'POST',
				'/switcher/placements',
				array(),
				array(
					'placement' => 'menu',
					'menu_id'   => $menu,
				)
			)
		);
		$this->assertSame( 'place_switcher', $placed['action'] );
		$this->assertSame( array( $menu ), array_column( $placed['changes'], 'menu' ) );
		$this->assertTrue( $this->data( $this->api( 'GET', '/switcher/placements' ) )['placed'] );

		// Give German its own tagline.
		$site_texts = $this->data( $this->api( 'PUT', '/site-texts/de', array(), array( 'texts' => array( 'blogdescription' => 'Nur ein Test' ) ) ) );
		$this->assertSame( 'update_site_texts', $site_texts['action'] );
		$this->assertSame( 'Nur ein Test', $this->data( $this->api( 'GET', '/site-texts' ) )['texts'][1]['editions']['de'] );

		// A site without Polylang data has nothing to import.
		$this->assertSame( 'sitechorus_polylang_not_found', $this->data( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => true ) ) )['code'] );
		$this->assertSame( 404, $this->api( 'GET', '/imports/01JD5A7K3Q8R2M4N6P8S0T2V4W' )->get_status() );

		// Collect the texts the site added and translate one into German.
		$added = static fn ( array $texts ): array => array_merge( $texts, array( array( 'text' => 'Opening hours' ) ) );
		add_filter( 'sitechorus_strings', $added );
		$this->assertSame( 202, $this->api( 'POST', '/strings/scan' )->get_status() );
		( new Scanner() )->step();
		$this->assertSame( 'done', $this->data( $this->api( 'GET', '/strings/scan' ) )['status'] );
		$opening = $this->data(
			$this->api(
				'GET',
				'/strings',
				array(
					'edition' => 'de',
					'domain'  => 'site',
				)
			)
		)['items'][0];
		$this->assertSame( 'Opening hours', $opening['text'] );
		$this->assertSame( 'Öffnungszeiten', $this->data( $this->api( 'PUT', '/strings/' . $opening['id'] . '/translations/de', array(), array( 'text' => 'Öffnungszeiten' ) ) )['string']['translation']['text'] );
		remove_filter( 'sitechorus_strings', $added );
		Compiler::remove_all();

		// Ask what the English post tells search engines.
		$alternates = $this->data( $this->api( 'GET', '/seo/alternates', array( 'url' => get_permalink( $english ) ) ) );
		$this->assertSame( 'singular', $alternates['request'] );
		$this->assertSame( array( 'en', 'de' ), array_column( $alternates['alternates'], 'edition' ) );
		$this->assert_error( $this->api( 'GET', '/seo/alternates', array( 'url' => 'https://elsewhere.example/' ) ), 404, 'sitechorus_url_not_found' );

		// Count where the German pages' links lead.
		$links = $this->data( $this->api( 'GET', '/seo/links', array( 'edition' => 'de' ) ) );
		$this->assertSame( 'de', $links['edition'] );
		$this->assertSame( $links['links'], $links['own_language'] + $links['mapped'] + $links['other_language'] + $links['other_addresses'] + $links['not_checked'] );
		$this->assert_error( $this->api( 'GET', '/seo/links', array( 'edition' => 'xx' ) ), 404, 'sitechorus_edition_not_found' );

		// Which images of the German pages miss their alt text or version.
		$images = $this->data( $this->api( 'GET', '/seo/images', array( 'edition' => 'de' ) ) );
		$this->assertSame( 'de', $images['edition'] );
		$this->assertLessThanOrEqual( $images['images'], $images['alt_missing'] );
		$this->assert_error( $this->api( 'GET', '/seo/images', array( 'edition' => 'xx' ) ), 404, 'sitechorus_edition_not_found' );

		// Which titles more than one German page uses.
		$titles = $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) );
		$this->assertSame( 'de', $titles['edition'] );
		$this->assertLessThanOrEqual( $titles['titles'], count( $titles['items'] ) );
		$this->assert_error( $this->api( 'GET', '/seo/titles', array( 'edition' => 'xx' ) ), 404, 'sitechorus_edition_not_found' );

		// Check what search engines may get wrong, and read the result.
		$this->assertNull( $this->data( $this->api( 'GET', '/seo/check' ) )['findings'] );
		$this->assertSame( 202, $this->api( 'POST', '/seo/check' )->get_status() );
		$this->assertSame( 'queued', $this->data( $this->api( 'GET', '/seo/check' ) )['status'] );
		$check = (string) ( SeoCheckState::get()['running']['id'] ?? '' );
		do {
			$outcome = ( new SeoCheck() )->step( $check );
		} while ( SeoCheckState::RUNNING === $outcome );
		$checked = $this->data( $this->api( 'GET', '/seo/check' ) );
		$this->assertSame( 'done', $checked['status'] );
		$this->assertCount( (int) array_sum( $checked['counts'] ), $checked['findings'] );

		// Take a copy of everything SiteChorus knows.
		$export = $this->data( $this->api( 'GET', '/export' ) );
		$this->assertSame( array( 'sitechorus.export.v1', array( 'en', 'de' ) ), array( $export['format'], array_column( $export['editions'], 'id' ) ) );
		$this->assertContains( $link['group'], array_column( $export['groups'], 'id' ) );
		$this->assertSame( 'Nur ein Test', $export['site_texts']['de']['blogdescription'] );
		$this->assertSame( 'Öffnungszeiten', $export['strings'][0]['translations']['de']['text'] );

		// Unlink one of them.
		$unlinked = $this->data( $this->api( 'DELETE', '/groups/' . $link['group'] . '/members/post/' . $german ) );
		$this->assertTrue( $unlinked['dissolved'] );
		$this->assertNull( $this->group_meta( ObjectRef::post( $german ) )['group'] );

		// Two separate pages now: each can stand for the other where the language switcher finds no version.
		$equivalents = $this->data( $this->api( 'PUT', '/content/post/' . $english . '/equivalents', array(), array( 'de' => $german ) ) );
		$this->assertSame( 'set_equivalents', $equivalents['action'] );
		$this->assertSame( array( 'de' => $german ), $equivalents['equivalents'] );
		$this->assertSame( $english, $this->data( $this->api( 'GET', '/content/post/' . $german ) )['equivalents']['en']['id'] );
		$this->assertTrue( $this->data( $this->api( 'PUT', '/content/post/' . $english . '/equivalents', array(), array( 'de' => null ) ) )['changed'] );

		// Read and change settings.
		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertFalse( $settings['delete_data_on_uninstall'] );
		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'delete_data_on_uninstall' => true ) ) );
		$this->assertSame( array( 'delete_data_on_uninstall' ), $changed['fields'] );
		$this->assertTrue( $this->data( $this->api( 'GET', '/settings' ) )['delete_data_on_uninstall'] );

		// Reorder, hide and delete with a dry run first.
		$this->assertSame( array( 'de', 'en' ), $this->data( $this->api( 'POST', '/editions/reorder', array(), array( 'editions' => array( 'de', 'en' ) ) ) )['editions'] );
		$this->assertSame( 'hidden', $this->data( $this->api( 'POST', '/editions/de/hide' ) )['edition']['state'] );

		$preview = $this->data(
			$this->api(
				'DELETE',
				'/editions/de',
				array(
					'reassign_to' => 'en',
					'dry_run'     => 'true',
				)
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 3, $preview['content']['posts'], 'The copy, the copy by hand and the linked post.' );
		$this->assertCount( 2, $this->data( $this->api( 'GET', '/editions' ) )['items'], 'The dry run deleted nothing.' );

		$deleted = $this->data( $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'en' ) ) );
		$this->assertFalse( $deleted['dry_run'] );
		$this->assertSame( array( 'en' ), array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], 'id' ) );

		// The activity shows every change, made through the API by this user.
		$activity = $this->data( $this->api( 'GET', '/activity', array( 'limit' => 200 ) ) );
		$actions  = array_column( $activity['items'], 'action' );
		foreach ( array( 'edition_created', 'edition_launched', 'copied', 'market_page_changed', 'linked', 'unlinked', 'settings_changed', 'editions_reordered', 'edition_hidden', 'edition_deleted' ) as $action ) {
			$this->assertContains( $action, $actions );
		}
		$this->assertSame( 'edition_deleted', $activity['items'][0]['action'], 'Newest first.' );
		$this->assertSame( array( 'api' ), array_values( array_unique( array_column( $activity['items'], 'channel' ) ) ) );
		$this->assertSame( array( $admin ), array_values( array_unique( array_column( $activity['items'], 'user_id' ) ) ) );

		// Connected tools: the OAuth endpoints and the routes that manage connections.
		$_SERVER['HTTPS'] = 'on';

		$metadata = $this->data( $this->api( 'GET', '/oauth/metadata' ) );
		$this->assertSame( rest_url( 'sitechorus/v1/oauth/token' ), $metadata['token_endpoint'] );
		$client = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'Flow test',
					'grant_types' => array( 'urn:ietf:params:oauth:grant-type:device_code' ),
				)
			)
		);
		$device = $this->data( $this->form( '/oauth/device', array( 'client_id' => $client['client_id'] ) ) );
		$this->assertSame(
			'authorization_pending',
			$this->data(
				$this->form(
					'/oauth/token',
					array(
						'grant_type'  => 'urn:ietf:params:oauth:grant-type:device_code',
						'client_id'   => $client['client_id'],
						'device_code' => $device['device_code'],
					)
				)
			)['error']
		);
		$this->assertSame(
			200,
			$this->form(
				'/oauth/revoke',
				array(
					'client_id' => 'sitechorus-cli',
					'token'     => 'sc_at_unknown',
				)
			)->get_status()
		);

		$token = $this->data(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Flow test',
					'scopes' => array( 'read' ),
				)
			)
		);
		$this->assertSame( array( $token['connection']['id'] ), array_column( $this->data( $this->api( 'GET', '/connections' ) )['items'], 'id' ) );
		$this->assertSame( 'disconnect', $this->data( $this->api( 'DELETE', '/connections/' . $token['connection']['id'] ) )['action'] );
		$this->assertContains( $client['client_id'], array_column( $this->data( $this->api( 'GET', '/oauth/clients' ) )['items'], 'id' ) );
		$this->assertSame( 'remove_client', $this->data( $this->api( 'DELETE', '/oauth/clients/' . $client['client_id'] ) )['action'] );

		// UnSpar: nothing to disconnect, and a connect that names no screen is refused before UnSpar is contacted.
		$this->assertFalse( $this->data( $this->api( 'DELETE', '/sources/unspar/connection' ) )['changed'] );
		$this->assert_error( $this->api( 'GET', '/sources/unspar/balance' ), 409, 'sitechorus_source_unavailable' );
		$this->assert_error( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'nowhere' ) ) ), 400, 'sitechorus_invalid_parameter' );

		unset( $_SERVER['HTTPS'] );

		// The served OpenAPI document validates and is the committed one apart from its servers.
		$response = $this->api( 'GET', '/openapi.json' );
		$served   = $this->data( $response );
		$this->assertSame( array(), OpenApiContract::document_problems( json_decode( (string) wp_json_encode( $response->get_data() ) ) ) );
		$this->assertSame( rest_url( 'sitechorus/v1' ), $served['servers'][0]['url'] );
		$committed            = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/openapi.json' ), true );
		$committed['servers'] = $served['servers'];
		$flow                 = $served['components']['securitySchemes']['oauth2']['flows']['authorizationCode'];
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-authorize' ), $flow['authorizationUrl'] );
		$this->assertSame( rest_url( 'sitechorus/v1/oauth/token' ), $flow['tokenUrl'] );
		$committed['components']['securitySchemes']['oauth2']['flows']['authorizationCode'] = $flow + $committed['components']['securitySchemes']['oauth2']['flows']['authorizationCode'];
		$this->assertSame( $committed, $served );

		// Every route was exercised and every response matched the document.
		$routes = array_map( static fn ( $route ): string => $route->method . ' ' . $route->path, Routes::all() );
		$this->assertSame( array(), array_values( array_diff( $routes, array_keys( self::$exercised ) ) ) );
		$this->assertSame( OpenApi::VERSION, $served['openapi'] );
	}

	public function test_every_language_says_what_it_shows_where_a_page_has_no_version(): void {
		$this->login_with_application_password( $this->admin() );
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'nl', 'Dutch', true, array( 'content_policy' => 'fallback' ) );

		$main     = 'English lists show only English pages. Where a page has no English version, the switcher links the English home.';
		$hide     = 'German lists show only German pages. Where a page has no German version, the switcher links the German home.';
		$fallback = 'Dutch lists show the English page where a Dutch one is missing. Search engines are asked not to index Dutch pages that show only English content.';

		$this->assertSame(
			array(
				'en' => $main,
				'de' => $hide,
				'nl' => $fallback,
			),
			array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], 'content_policy_text', 'id' )
		);
		$this->assertSame( $hide, $this->data( $this->api( 'GET', '/editions/de' ) )['content_policy_text'] );
		$this->assertSame( $fallback, $this->data( $this->api( 'GET', '/editions/nl' ) )['content_policy_text'] );

		// A changed policy changes its sentence; `before` keeps the old one.
		$changed = $this->data( $this->api( 'PATCH', '/editions/de', array(), array( 'content_policy' => 'fallback' ) ) );
		$this->assertSame( 'German lists show the English page where a German one is missing. Search engines are asked not to index German pages that show only English content.', $changed['edition']['content_policy_text'] );
		$this->assertSame( $hide, $changed['before']['content_policy_text'] );

		// The main language never falls back, even with `fallback` stored on it.
		$main_changed = $this->data( $this->api( 'PATCH', '/editions/en', array(), array( 'content_policy' => 'fallback' ) ) );
		$this->assertSame( 'fallback', $main_changed['edition']['content_policy'] );
		$this->assertSame( $main, $main_changed['edition']['content_policy_text'] );
		$this->assertSame( $main, $this->data( $this->api( 'GET', '/editions/en' ) )['content_policy_text'] );

		// The sentence is read-only.
		$this->assert_error( $this->api( 'PATCH', '/editions/nl', array(), array( 'content_policy_text' => 'x' ) ), 400, 'sitechorus_unknown_field' );
	}

	public function test_lists_page_with_an_opaque_cursor(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->login_with_application_password( $this->admin() );

		$first = $this->data( $this->api( 'GET', '/editions', array( 'limit' => 2 ) ) );
		$this->assertSame( array( 'en', 'de' ), array_column( $first['items'], 'id' ) );
		$this->assertIsString( $first['next_cursor'] );

		$second = $this->data(
			$this->api(
				'GET',
				'/editions',
				array(
					'limit'  => 2,
					'cursor' => $first['next_cursor'],
				)
			)
		);
		$this->assertSame( array( 'fr' ), array_column( $second['items'], 'id' ) );
		$this->assertNull( $second['next_cursor'] );

		$this->assert_error( $this->api( 'GET', '/editions', array( 'cursor' => 'nonsense' ) ), 400, 'sitechorus_invalid_cursor' );
		$this->assert_error( $this->api( 'GET', '/activity', array( 'cursor' => $first['next_cursor'] ) ), 400, 'sitechorus_invalid_cursor' );
		$this->assert_error( $this->api( 'GET', '/editions', array( 'limit' => 201 ) ), 400, 'sitechorus_invalid_parameter' );

		$page_one = $this->data( $this->api( 'GET', '/activity', array( 'limit' => 1 ) ) );
		$page_two = $this->data(
			$this->api(
				'GET',
				'/activity',
				array(
					'limit'  => 1,
					'cursor' => $page_one['next_cursor'],
				)
			)
		);
		$this->assertCount( 1, $page_two['items'] );
		$this->assertNotSame( $page_one['items'][0]['id'], $page_two['items'][0]['id'] );
	}
}
