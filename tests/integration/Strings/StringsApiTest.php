<?php
/**
 * Scanning, listing and translating theme and plugin texts through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Strings;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\StringSource;
use SiteChorus\Strings\StringsService;
use SiteChorus\Tests\Support\OAuthTestCase;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\StringsFixtures;
use WP_Translation_File;

final class StringsApiTest extends OAuthTestCase {

	use StringsFixtures;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();
		$this->login_with_application_password( $this->admin() );
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	/**
	 * The texts of a list.
	 *
	 * @param array<string,string> $query Query.
	 * @return array<string,mixed>
	 */
	private function strings( array $query = array() ): array {
		$response = $this->api( 'GET', '/strings', $query + array( 'edition' => 'de' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * The listed text with an original and context.
	 *
	 * @param string $text    Original.
	 * @param string $context Context.
	 * @return array<string,mixed>
	 */
	private function find( string $text, string $context = '' ): array {
		foreach ( $this->strings( array( 'search' => $text ) )['items'] as $item ) {
			if ( $item['text'] === $text && (string) $item['context'] === $context ) {
				return $item;
			}
		}

		$this->fail( "The text \"{$text}\" is not in the list." );
	}

	public function test_a_scan_runs_in_the_background_and_collects_the_theme_and_the_site_texts(): void {
		$started = $this->api( 'POST', '/strings/scan' );
		$this->assertSame( 202, $started->get_status() );
		$this->assertSame( 'scan_strings', $this->data( $started )['action'] );
		$this->assertTrue( $this->data( $started )['changed'] );
		$this->assertSame( 'queued', $this->data( $started )['scan']['status'] );
		$this->assertStringStartsWith( 'Reading texts from Birkenhof theme', $this->data( $started )['scan']['sentence'] );

		// A second request keeps the scan that is queued.
		$this->assertFalse( $this->data( $this->api( 'POST', '/strings/scan' ) )['changed'] );

		// One that never finished, its work lost, does not block a new scan.
		$stuck               = Scanner::state();
		$stuck['started_at'] = gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS );
		update_option( Scanner::STATE_OPTION, $stuck, false );
		$restarted = $this->data( $this->api( 'POST', '/strings/scan' ) );
		$this->assertTrue( $restarted['changed'] );
		$this->assertSame( 'queued', $restarted['scan']['status'] );

		( new Scanner() )->step();

		$scan = $this->data( $this->api( 'GET', '/strings/scan' ) );
		$this->assertSame( 'done', $scan['status'] );
		$this->assertMatchesRegularExpression( '/^Found \d+ texts\.$/', $scan['sentence'] );

		$list  = $this->strings( array( 'domain' => 'birkenhof' ) );
		$texts = array_map( static fn ( array $item ): string => $item['text'] . ( null === $item['context'] ? '' : ' | ' . $item['context'] ), $list['items'] );

		foreach ( array( 'Read more', 'Read more | button', 'Designed with %s', 'Garden notes', 'Garden notice | block title', 'Moss | Color name', '%d comment' ) as $expected ) {
			$this->assertContains( $expected, $texts );
		}

		$this->assertNotContains( 'From a dependency', $texts, 'node_modules is never read.' );
		$this->assertSame( count( $list['items'] ), $list['counts']['all'] );
		$this->assertSame( $list['counts']['all'], $list['counts']['untranslated'] );
		$this->assertSame( $scan['found'], $list['counts']['all'] + 2, 'The two texts the site added are counted too.' );

		$designed = $this->find( 'Designed with %s' );
		$this->assertSame( array( '%s' ), $designed['placeholders'] );
		$this->assertSame(
			array(
				'kind' => 'theme',
				'slug' => 'theme',
				'name' => 'Birkenhof',
			),
			$designed['source']
		);
		$this->assertSame( 2, $this->find( '%d comment' )['forms'] );

		$site = $this->strings( array( 'domain' => 'site' ) );
		$this->assertSame( array( 'Opening hours', 'Closed' ), array_column( $site['items'], 'text' ) );
		$this->assertSame( Scanner::SITE_DOMAIN, $site['items'][0]['domain'] );
		$this->assertSame( 'Texts you added', $site['items'][0]['source']['name'] );

		$this->assertContains( 'strings_scanned', array_column( ( new ActivityLog() )->recent( Actor::system() ), 'action' ) );
		$this->assertSame( array(), HttpRecorder::urls(), 'A scan makes no request.' );
	}

	public function test_an_empty_list_says_to_scan_first_and_to_wait_while_a_scan_runs(): void {
		$scan_first = array(
			'text'   => 'No texts are collected yet. Scan the theme and plugins first. The scan runs in the background, and GET /strings/scan says when it is done.',
			'cli'    => 'sitechorus strings scan',
			'wp_cli' => 'wp sitechorus strings scan',
			'api'    => array(
				'method' => 'POST',
				'path'   => '/strings/scan',
			),
		);

		$never = $this->strings();
		$this->assertSame( array(), $never['items'] );
		$this->assertSame( $scan_first, $never['next_step'] );
		$this->assertNull( $never['files']['next_step'], 'The folder keeps its own plain sentence.' );

		// A login without "manage" gets the same step; following it names the permission to ask for.
		$admin  = $this->admin();
		$tokens = $this->device_login( $admin, 'read write translate' );
		$listed = $this->data( $this->bearer( (string) $tokens['access_token'], 'GET', '/strings', array( 'edition' => 'de' ) ) );
		$this->assertSame( $scan_first, $listed['next_step'] );

		$error = $this->assert_error( $this->bearer( (string) $tokens['access_token'], 'POST', '/strings/scan' ), 403, 'sitechorus_insufficient_scope' );
		$this->assertSame( 'manage', $error['data']['details']['scope'] );
		$this->login_with_application_password( $admin );

		// While a scan collects texts, the list says to wait for it.
		$this->assertSame( 202, $this->api( 'POST', '/strings/scan' )->get_status() );
		$this->assertSame(
			array(
				'text' => 'A scan is still collecting texts, so this list may be incomplete. Wait until GET /strings/scan says it is done.',
				'api'  => array(
					'method' => 'GET',
					'path'   => '/strings/scan',
				),
			),
			$this->strings()['next_step']
		);

		( new Scanner() )->step();
		$this->assertSame( 'done', $this->data( $this->api( 'GET', '/strings/scan' ) )['status'] );

		$done = $this->strings();
		$this->assertNotSame( array(), $done['items'] );
		$this->assertNull( $done['next_step'] );

		// A list that its filters leave empty has nothing to add.
		$filtered = $this->strings( array( 'search' => 'No text says this' ) );
		$this->assertSame( array(), $filtered['items'] );
		$this->assertNull( $filtered['next_step'] );
	}

	public function test_a_plugin_that_ships_a_template_is_read_from_it(): void {
		$plugin = new StringSource( 'plugin', 'garden-shop', 'Garden Shop', self::strings_fixtures() . '/plugin', 'garden-shop' );
		$texts  = ( new Scanner() )->texts_of( $plugin );

		$this->assertSame( array( 'Add to basket', 'Free', '%d item', 'A long text that continues on the next line', "Say \"hello\"\n" ), array_map( static fn ( $text ): string => $text->original, $texts ) );
	}

	public function test_lists_page_by_100_with_a_cursor_and_filter_on_the_server(): void {
		$this->scan_now();

		$all   = $this->strings( array( 'limit' => '5' ) );
		$next  = $this->strings(
			array(
				'limit'  => '5',
				'cursor' => (string) $all['next_cursor'],
			)
		);
		$first = array_column( $all['items'], 'id' );

		$this->assertCount( 5, $first );
		$this->assertSame( array(), array_intersect( $first, array_column( $next['items'], 'id' ) ) );
		$this->assertSame( array( 'Search the garden' ), array_column( $this->strings( array( 'search' => 'search the g' ) )['items'], 'text' ) );
		$this->assertSame( array( 'Opening hours', 'Opening hours' ), array_column( $this->strings( array( 'search' => 'opening h' ) )['items'], 'text' ), 'The theme and the site both have it, in their own text domains.' );
		$this->assert_error( $this->api( 'GET', '/strings', array( 'cursor' => 'nonsense!' ) ), 400, 'sitechorus_invalid_cursor' );
		$this->assert_error( $this->api( 'GET', '/strings', array( 'edition' => 'xx' ) ), 404, 'sitechorus_edition_not_found' );
	}

	public function test_the_context_filter_lists_only_the_texts_of_that_context(): void {
		$this->scan_now();

		$buttons = $this->strings( array( 'context' => 'button' ) );

		$this->assertSame( array( 'Read more' ), array_column( $buttons['items'], 'text' ) );
		$this->assertSame( array( 'button' ), array_column( $buttons['items'], 'context' ) );
		$this->assertSame(
			array(
				'untranslated' => 1,
				'translated'   => 0,
				'all'          => 1,
			),
			$buttons['counts'],
			'The counts follow the filter.'
		);
		$this->assertSame( array_column( $buttons['items'], 'id' ), array_column( $this->strings( array( 'context' => 'BUTTON' ) )['items'], 'id' ), 'Without regard to case.' );
		$this->assertSame( array( 'bed contents' ), array_column( $this->strings( array( 'context' => 'contents' ) )['items'], 'context' ), 'Words in the context.' );
		$this->assertSame( array(), $this->strings( array( 'context' => 'nothing has this' ) )['items'] );
		$this->assertSame(
			array( 'Read more' ),
			array_column(
				$this->strings(
					array(
						'context' => 'button',
						'search'  => 'read',
					)
				)['items'],
				'text'
			),
			'It combines with search.'
		);
	}

	public function test_a_translation_by_hand_is_compiled_into_a_file_wordpress_reads(): void {
		$this->scan_now();
		$read_more = $this->find( 'Read more' );
		$comments  = $this->find( '%d comment' );
		$button    = $this->find( 'Read more', 'button' );

		// A dry run changes nothing.
		$dry = $this->data(
			$this->api(
				'PUT',
				'/strings/' . $read_more['id'] . '/translations/de',
				array(),
				array(
					'text'    => 'Weiterlesen',
					'dry_run' => true,
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'Translate "Read more" into German.' ), $dry['summary'] );
		$this->assertNull( $this->find( 'Read more' )['translation'] );

		$saved = $this->data( $this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => 'Weiterlesen' ) ) );
		$this->assertSame( 'translate_string', $saved['action'] );
		$this->assertTrue( $saved['changed'] );
		$this->assertSame( 'Weiterlesen', $saved['string']['translation']['text'] );
		$this->assertSame( 'person', $saved['string']['translated_by'] );
		$this->assertTrue( $saved['files']['writable'] );

		$this->api( 'PUT', '/strings/' . $comments['id'] . '/translations/de', array(), array( 'plural' => array( '%d Kommentar', '%d Kommentare' ) ) );
		$this->api( 'PUT', '/strings/' . $button['id'] . '/translations/de', array(), array( 'text' => 'Mehr' ) );

		// The file holds the person's translations in WordPress's format.
		$file = Compiler::file( 'de', 'birkenhof' );
		$this->assertFileExists( $file );
		$this->assertSame( array( 'de' => array( 'birkenhof' ) ), Compiler::listed() );
		$this->assertArrayHasKey( Compiler::FILES_OPTION, wp_load_alloptions(), 'The list of files is autoloaded.' );

		$read = WP_Translation_File::create( $file );
		$this->assertInstanceOf( WP_Translation_File::class, $read );
		$this->assertSame( 'Weiterlesen', $read->translate( 'Read more' ) );
		$this->assertSame( 'Mehr', $read->translate( "button\4Read more" ) );
		$this->assertSame( "%d Kommentar\0%d Kommentare", $read->translate( '%d comment' ) );
		$this->assertSame( 0, $read->get_plural_form( 1 ) );
		$this->assertSame( 1, $read->get_plural_form( 5 ) );
		$this->assertNull( $read->error() );
		$this->assertStringNotContainsString( 'Opening hours', (string) file_get_contents( $file ), 'Only translated texts are written.' );

		// Lists and counts know the translations.
		$translated = $this->strings( array( 'status' => 'translated' ) );
		$this->assertSame( 3, $translated['counts']['translated'] );
		$this->assertSame( array( 'Weiterlesen' ), array_column( array_column( $this->strings( array( 'search' => 'Weiterl' ) )['items'], 'translation' ), 'text' ), 'Search covers translations.' );

		// An empty text removes it; a file without translations is removed.
		foreach ( array( $read_more, $button ) as $item ) {
			$this->api( 'PUT', '/strings/' . $item['id'] . '/translations/de', array(), array( 'text' => '' ) );
		}
		$this->assertSame( "%d Kommentar\0%d Kommentare", WP_Translation_File::create( $file )->translate( '%d comment' ) );

		$removed = $this->data( $this->api( 'PUT', '/strings/' . $comments['id'] . '/translations/de', array(), array( 'plural' => array( '', '' ) ) ) );
		$this->assertNull( $removed['string']['translation'] );
		$this->assertFileDoesNotExist( $file );
		$this->assertSame( array(), Compiler::listed() );
		$this->assertFalse( get_option( Compiler::FILES_OPTION ) );

		$entries = array_values( array_filter( ( new ActivityLog() )->recent( Actor::system() ), static fn ( array $entry ): bool => 'strings_translated' === $entry['action'] ) );
		$this->assertNotEmpty( $entries );
		$this->assertStringNotContainsString( 'Weiterlesen', (string) wp_json_encode( $entries ), 'Activity counts texts and never holds them.' );
	}

	public function test_a_translation_keeps_the_placeholders_and_fits_the_plural_forms(): void {
		$this->scan_now();
		$designed = $this->find( 'Designed with %s' );
		$comments = $this->find( '%d comment' );

		$refused = $this->assert_error( $this->api( 'PUT', '/strings/' . $designed['id'] . '/translations/de', array(), array( 'text' => 'Gestaltet mit WordPress' ) ), 400, 'sitechorus_string_placeholder_mismatch' );
		$this->assertSame( 'Keep %s; WordPress fills it in.', $refused['message'] );
		$this->assertSame( '%s', $refused['data']['details']['placeholder'] );
		$this->assertNotEmpty( $refused['data']['next_step']['text'] );

		$this->assertSame( 'Gestaltet mit %s', $this->data( $this->api( 'PUT', '/strings/' . $designed['id'] . '/translations/de', array(), array( 'text' => 'Gestaltet mit %s' ) ) )['string']['translation']['text'] );

		$this->assert_error( $this->api( 'PUT', '/strings/' . $comments['id'] . '/translations/de', array(), array( 'text' => '%d Kommentare' ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error( $this->api( 'PUT', '/strings/' . $comments['id'] . '/translations/de', array(), array( 'plural' => array( '%d Kommentare' ) ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error( $this->api( 'PUT', '/strings/999999/translations/de', array(), array( 'text' => 'Nichts' ) ), 404, 'sitechorus_string_not_found' );
		$this->assert_error( $this->api( 'PUT', '/strings/' . $designed['id'] . '/translations/xx', array(), array( 'text' => 'Nichts %s' ) ), 404, 'sitechorus_edition_not_found' );
	}

	public function test_translations_keep_the_html_of_posts_unless_the_person_may_post_unfiltered_html(): void {
		$this->scan_now();
		$read_more = $this->find( 'Read more' );
		$text      = '<strong>Weiter</strong><script>alert(1)</script>';

		// An author who translates may not post unfiltered HTML.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		$this->login_with_application_password( $author );

		$cleaned = $this->data( $this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => $text ) ) );
		$this->assertSame( '<strong>Weiter</strong>alert(1)', $cleaned['string']['translation']['text'] );

		// The trusted command line may.
		wp_set_current_user( 0 );
		$kept = ( new StringsService() )->set( Actor::command_line(), (int) $read_more['id'], 'de', array( 'text' => $text ) );
		$this->assertSame( $text, $kept['string']['translation']['text'] );
		$this->assertStringContainsString( var_export( $text, true ), (string) file_get_contents( Compiler::file( 'de', 'birkenhof' ) ), 'The file holds the text as exported data.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Compares with the exported form.

		// Translating needs the translate capability; scanning needs manage.
		$this->login_with_application_password( $author );
		$this->assert_error( $this->api( 'POST', '/strings/scan' ), 403, 'sitechorus_forbidden' );
		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $reader )->add_cap( Capabilities::MANAGE );
		$this->login_with_application_password( $reader );
		$this->assertSame( 200, $this->api( 'GET', '/strings', array( 'edition' => 'de' ) )->get_status() );
		$this->assert_error( $this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => 'Mehr' ) ), 403, 'sitechorus_forbidden' );
	}

	public function test_a_folder_that_cannot_be_written_keeps_the_translations_and_says_what_to_do(): void {
		$this->scan_now();
		$read_more = $this->find( 'Read more' );

		// A file where the folder should be: nothing can be written there.
		Compiler::remove_all();
		wp_mkdir_p( dirname( Compiler::directory() ) );
		file_put_contents( Compiler::directory(), 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Blocks the folder for the test.

		$saved = $this->data( $this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => 'Weiterlesen' ) ) );
		$this->assertSame( 'Weiterlesen', $saved['string']['translation']['text'], 'The translation is saved.' );
		$this->assertFalse( $saved['files']['writable'] );
		$this->assertTrue( $saved['files']['pending'] );

		// People are shown the folder they make writable, `wp-content/languages/sitechorus` on a
		// site (the test suite keeps its languages folder elsewhere), never the site's own folder in it.
		$this->assertStringEndsWith( '/languages/sitechorus', $saved['files']['directory'] );
		$this->assertSame( 'Let the web server write to the folder ' . $saved['files']['directory'] . '. Your translations are saved and show on the site as soon as it can.', $saved['files']['next_step'] );
		$this->assertFalse( $this->strings()['files']['writable'] );

		// Once the folder can be written, the next list writes the waiting files.
		unlink( Compiler::directory() );
		$list = $this->strings();
		$this->assertTrue( $list['files']['writable'] );
		$this->assertFalse( $list['files']['pending'] );
		$this->assertSame( 'Weiterlesen', WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Read more' ) );

		// A file that went missing, as after a deployment, is written again by the next list.
		unlink( Compiler::file( 'de', 'birkenhof' ) );
		$this->strings();
		$this->assertFileExists( Compiler::file( 'de', 'birkenhof' ) );
	}

	public function test_the_real_call_says_what_happened_and_whether_visitors_see_it(): void {
		$this->scan_now();
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
		$read_more = $this->find( 'Read more' );
		$comments  = $this->find( '%d comment' );
		$moss      = $this->find( 'Moss', 'Color name' );
		$this->assertFalse( $moss['shown_to_visitors'], 'A palette label shows only in the editors.' );

		$summary = function ( array $text, string $edition, array $body ): array {
			$response = $this->api( 'PUT', '/strings/' . $text['id'] . '/translations/' . $edition, array(), $body );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertFalse( $this->data( $response )['dry_run'] );

			return $this->data( $response )['summary'];
		};

		// A saved text in a live language, where nothing keeps visitors from it.
		$this->assertSame(
			array(
				'Saved "Weiterlesen" as the German text of "Read more".',
				'Visitors of German see it wherever the theme or plugin shows this text.',
			),
			$summary( $read_more, 'de', array( 'text' => 'Weiterlesen' ) )
		);
		$this->assertSame( array( 'Nothing changed.' ), $summary( $read_more, 'de', array( 'text' => 'Weiterlesen' ) ), 'The same text again changes nothing, and nothing more is said.' );
		$this->assertSame( 'Saved "%d Kommentar" as the German text of "%d comment".', $summary( $comments, 'de', array( 'plural' => array( '%d Kommentar', '%d Kommentare' ) ) )[0], 'A text with plural forms is named by its first form.' );

		// A removed translation, and a removal with nothing to remove.
		$this->assertSame( array( 'Removed the German translation of "Read more". The language pack\'s text or the original shows instead.' ), $summary( $read_more, 'de', array( 'text' => '' ) ) );
		$this->assertSame( array( 'Nothing changed.' ), $summary( $read_more, 'de', array( 'text' => '' ) ) );

		// A hidden language comes before "wherever the theme or plugin shows this text".
		$this->assertSame(
			array(
				'Saved "Lire la suite" as the French text of "Read more".',
				'French is hidden, so visitors see it once French goes live.',
			),
			$summary( $read_more, 'fr', array( 'text' => 'Lire la suite' ) )
		);

		// A folder SiteChorus cannot write to comes before a hidden language.
		Compiler::remove_all();
		wp_mkdir_p( dirname( Compiler::directory() ) );
		file_put_contents( Compiler::directory(), 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Blocks the folder for the test.

		$this->assertSame(
			array(
				'Saved "Plus" as the French text of "Read more".',
				'Visitors do not see it yet, because SiteChorus cannot write its language files.',
			),
			$summary( $read_more, 'fr', array( 'text' => 'Plus' ) )
		);

		// A text that shows only in the admin comes first of all.
		$this->assertSame(
			array(
				'Saved "Mousse" as the French text of "Moss".',
				'Visitors do not see this text; it shows only in the admin.',
			),
			$summary( $moss, 'fr', array( 'text' => 'Mousse' ) )
		);

		unlink( Compiler::directory() );
	}

	public function test_each_site_writes_and_removes_files_only_in_its_own_folder(): void {
		// The site's folder is named after its table prefix, `wptests_` in the test suite.
		$this->assertSame( WP_LANG_DIR . '/sitechorus/wptests', Compiler::directory() );

		$this->scan_now();
		$read_more = $this->find( 'Read more' );
		$contents  = "<?php\nreturn array();\n";

		// Another site of the same code root, and a site whose files are still where they were before.
		$others = array(
			WP_LANG_DIR . '/sitechorus/www_example_net/de/birkenhof.l10n.php',
			WP_LANG_DIR . '/sitechorus/de/birkenhof.l10n.php',
		);

		foreach ( $others as $file ) {
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file, $contents );
		}

		try {
			$this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => 'Weiterlesen' ) );
			$this->assertFileExists( WP_LANG_DIR . '/sitechorus/wptests/de/birkenhof.l10n.php' );

			// Without translations, the site's own file goes; the others' files of the same language and domain stay.
			$this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => '' ) );
			$this->assertFileDoesNotExist( Compiler::file( 'de', 'birkenhof' ) );

			// Uninstalling removes the site's folder and keeps the `sitechorus` folder the others use.
			$this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => 'Weiterlesen' ) );
			Compiler::remove_all();
			$this->assertDirectoryDoesNotExist( Compiler::directory() );
			$this->assertDirectoryExists( Compiler::base_directory() );

			foreach ( $others as $file ) {
				$this->assertSame( $contents, file_get_contents( $file ), 'Another site\'s file stays as it was.' );
			}
		} finally {
			foreach ( $others as $file ) {
				wp_delete_file( $file );
				rmdir( dirname( $file ) );
			}

			rmdir( WP_LANG_DIR . '/sitechorus/www_example_net' );
		}

		// Once no other site has files there, uninstalling removes the `sitechorus` folder too.
		$this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => 'Weiterlesen' ) );
		Compiler::remove_all();
		$this->assertDirectoryDoesNotExist( Compiler::base_directory() );
	}

	public function test_a_writable_sitechorus_folder_is_enough_in_a_languages_folder_that_is_not(): void {
		$this->scan_now();
		$read_more = $this->find( 'Read more' );

		// As a host sets it up when asked to let the web server write to the `sitechorus` folder.
		wp_mkdir_p( Compiler::base_directory() );
		$mode = fileperms( WP_LANG_DIR ) & 0777;
		chmod( WP_LANG_DIR, 0555 );

		try {
			if ( wp_is_writable( WP_LANG_DIR ) ) {
				$this->markTestSkipped( 'Folder permissions do not apply to this user.' );
			}

			$this->assertDirectoryDoesNotExist( Compiler::directory() );
			$this->assertTrue( $this->strings()['files']['writable'] );

			$saved = $this->data( $this->api( 'PUT', '/strings/' . $read_more['id'] . '/translations/de', array(), array( 'text' => 'Weiterlesen' ) ) );
			$this->assertTrue( $saved['files']['writable'] );
			$this->assertFalse( $saved['files']['pending'] );
			$this->assertSame( 'Weiterlesen', WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Read more' ) );
		} finally {
			chmod( WP_LANG_DIR, $mode );
		}
	}

	public function test_texts_no_longer_found_keep_their_translations(): void {
		$this->scan_now();
		$closed = $this->strings( array( 'domain' => 'site' ) )['items'][1];
		$this->api( 'PUT', '/strings/' . $closed['id'] . '/translations/de', array(), array( 'text' => 'Geschlossen' ) );

		remove_filter( 'sitechorus_strings', array( self::class, 'site_texts' ) );
		$this->scan_now();

		$after = $this->strings( array( 'domain' => 'site' ) )['items'][1];
		$this->assertFalse( $after['seen'] );
		$this->assertSame( 'Geschlossen', $after['translation']['text'] );
		$this->assertTrue( $this->find( 'Read more' )['seen'] );
	}

	public function test_language_pack_texts_count_as_translated_and_are_never_copied(): void {
		$this->install_german_pack(
			array(
				'Read more'     => 'Mehr lesen',
				'Opening hours' => 'Öffnungszeiten',
				'%d comment'    => "%d Kommentar\0%d Kommentare",
			)
		);
		$scan = $this->scan_now();

		$this->assertSame( 3, $scan['from_packs'], 'The theme\'s three texts; the site\'s own texts have no language pack.' );
		$this->assertMatchesRegularExpression( '/^Found \d+ texts, 3 already translated by language packs\.$/', $scan['sentence'] );

		$read_more = $this->find( 'Read more' );
		$this->assertSame( 'translated', $read_more['status'] );
		$this->assertSame( 'language_pack', $read_more['translated_by'] );
		$this->assertSame( array( 'text' => 'Mehr lesen' ), $read_more['language_pack'] );
		$this->assertNull( $read_more['translation'] );
		$this->assertSame( array( 'plural' => array( '%d Kommentar', '%d Kommentare' ) ), $this->find( '%d comment' )['language_pack'] );
		$this->assertSame( 3, $this->strings( array( 'status' => 'translated' ) )['counts']['translated'] );
		$this->assertSame(
			'untranslated',
			$this->strings(
				array(
					'domain' => 'site',
					'search' => 'Opening',
				)
			)['items'][0]['status'],
			'The site\'s own text is not the theme\'s.'
		);
		$this->assertNotContains( $read_more['id'], array_column( $this->strings( array( 'status' => 'untranslated' ) )['items'], 'id' ) );
		$this->assertSame( array(), Compiler::listed(), 'Nothing is compiled from the language pack.' );
	}
}
