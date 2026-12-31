<?php
/**
 * The export through the API, the Settings screen and WP-CLI.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Export;

use ReflectionProperty;
use SiteChorus\Admin\ExportDownload;
use SiteChorus\Cli\ExportCommand;
use SiteChorus\Tests\Support\ExportTestCase;
use SiteChorus\Tests\Support\RefusingStream;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;
use WPDieException;

final class ExportAccessTest extends ExportTestCase {

	/**
	 * A folder for exported files.
	 *
	 * @var string
	 */
	private string $folder = '';

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->folder = get_temp_dir() . 'sitechorus-export-' . wp_generate_password( 8, false );
		mkdir( $this->folder );
	}

	public function tear_down(): void {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, false );
		RefusingStream::unregister();
		array_map( 'unlink', array_map( fn ( string $name ): string => $this->folder . '/' . $name, $this->files() ) );
		rmdir( $this->folder );

		parent::tear_down();
	}

	/**
	 * Press "Download the export" and return the file, or the sentence and
	 * status WordPress answers instead.
	 *
	 * @param int  $user_id  Who presses it.
	 * @param bool $verified Whether the form carries its nonce.
	 * @return array{file:string,refusal:string,status:int}
	 */
	private function download( int $user_id, bool $verified = true ): array {
		wp_set_current_user( $user_id );
		$_POST    = array(
			'action'                    => ExportDownload::ACTION,
			ExportDownload::NONCE_FIELD => $verified ? wp_create_nonce( ExportDownload::ACTION ) : 'wrong',
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		$refusal  = '';
		$status   = 200;
		$die      = static function () use ( &$refusal, &$status ): callable {
			return static function ( mixed $message, mixed $title, mixed $args ) use ( &$refusal, &$status ): void {
				$refusal = wp_strip_all_tags( (string) $message );
				$status  = (int) ( is_array( $args ) ? ( $args['response'] ?? 500 ) : 500 );
				throw new WPDieException( $refusal );
			};
		};

		add_filter( 'wp_die_handler', $die, 99 );
		ob_start();

		try {
			do_action( 'admin_post_' . ExportDownload::ACTION );
		} catch ( WPDieException $exception ) {
			$this->assertNotSame( '', $refusal );
		} finally {
			$file = (string) ob_get_clean();
			remove_filter( 'wp_die_handler', $die, 99 );
			wp_set_current_user( 0 );
		}

		return array(
			'file'    => $file,
			'refusal' => $refusal,
			'status'  => $status,
		);
	}

	/**
	 * Run `wp sitechorus export`.
	 *
	 * @param array<string,string> $options Options.
	 * @return array{printed:string,error:string,code:int}
	 */
	private function command( array $options = array() ): array {
		$logger = new Execution();
		$code   = 0;
		WP_CLI::set_logger( $logger );
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		ob_start();

		try {
			( new ExportCommand() )->__invoke( array(), $options );
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$printed = (string) ob_get_clean();
			WP_CLI::set_logger( null );
		}

		return array(
			'printed' => $printed,
			'error'   => $logger->stderr,
			'code'    => $code,
		);
	}

	/**
	 * The files in the folder, hidden ones too.
	 *
	 * @return list<string>
	 */
	private function files(): array {
		return array_values( array_diff( (array) scandir( $this->folder ), array( '.', '..' ) ) );
	}

	/**
	 * A document without the time it was made, and whether it is laid out
	 * for people.
	 *
	 * @param string $json Document.
	 * @return array<string,mixed>
	 */
	private function without_time( string $json ): array {
		$document = json_decode( $json, true );
		$this->assertIsArray( $document, $json );
		$this->assertSame( 'sitechorus.export.v1', $document['format'] );
		unset( $document['exported_at'] );

		return $document;
	}

	public function test_the_api_the_download_and_wp_cli_give_the_same_document(): void {
		ExportDownload::register_hooks();
		$this->build_site();

		$this->login_with_application_password( $this->manager );
		$response = $this->api( 'GET', '/export' );
		$this->assertSame( 200, $response->get_status() );
		$expected = $this->without_time( (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 5, $expected['groups'] );

		// The download is the file itself: laid out for people, with umlauts and addresses as they are.
		$download = $this->download( $this->manager );
		$this->assertSame( '', $download['refusal'] );
		$this->assertSame( $expected, $this->without_time( $download['file'] ) );
		$this->assertStringStartsWith( "{\n    \"format\": \"sitechorus.export.v1\",\n", $download['file'] );
		$this->assertStringEndsWith( "\n}\n", $download['file'] );
		$this->assertStringContainsString( '"blogdescription": "Gärten für jede Jahreszeit"', $download['file'] );
		$this->assertStringContainsString( '"guid": "https://example.org/about-us/"', $download['file'] );

		// WP-CLI prints the same text and nothing else.
		$printed = $this->command();
		$this->assertSame( 0, $printed['code'] );
		$this->assertSame( '', $printed['error'] );
		$time = '/"exported_at": "[^"]+"/';
		$this->assertSame( preg_replace( $time, '', $download['file'] ), preg_replace( $time, '', $printed['printed'] ) );

		// With --out it writes that text, replacing an older file others could read.
		$file = $this->folder . '/export.json';
		file_put_contents( $file, str_repeat( 'An older and longer export. ', 5000 ) );
		chmod( $file, 0644 );
		$written = $this->command( array( 'out' => $file ) );
		clearstatcache();
		$contents = (string) file_get_contents( $file );
		$this->assertSame( 0, $written['code'] );
		$this->assertSame( preg_replace( $time, '', $printed['printed'] ), preg_replace( $time, '', $contents ) );
		$this->assertSame(
			array(
				'schema_version' => 1,
				'file'           => $file,
				'bytes'          => strlen( $contents ),
			),
			json_decode( $written['printed'], true )
		);
		$this->assertSame( 0600, fileperms( $file ) & 0777 );
		$this->assertSame( 0, $this->command( array( 'out' => $this->folder . '/new.json' ) )['code'] );
		$this->assertSame( 0600, fileperms( $this->folder . '/new.json' ) & 0777 );

		// A file that cannot be written is named.
		$missing = $this->folder . '/no-such-folder/export.json';
		$failed  = $this->command( array( 'out' => $missing ) );
		$this->assertSame( 1, $failed['code'] );
		$this->assertSame( '', $failed['printed'] );
		$this->assertStringContainsString( "Cannot write the export to {$missing}.", $failed['error'] );
		$unnamed = $this->command( array( 'out' => '' ) );
		$this->assertSame( 1, $unnamed['code'] );
		$this->assertStringContainsString( 'Name the file with --out=<file>', $unnamed['error'] );
	}

	public function test_only_people_and_tools_that_may_manage_get_it(): void {
		ExportDownload::register_hooks();
		$this->add_edition( 'de', 'German' );
		$translator = $this->translator();

		// Someone who translates: refused by the API and by the form, with nothing sent.
		$this->login_with_application_password( $translator );
		$refused = $this->assert_error( $this->api( 'GET', '/export' ), 403, 'sitechorus_forbidden' );
		$this->assertSame( 'You do not have permission to export the SiteChorus data.', $refused['message'] );
		$this->assertSame(
			array(
				'file'    => '',
				'refusal' => 'You do not have permission to export the SiteChorus data.',
				'status'  => 403,
			),
			$this->download( $translator )
		);

		// A form without its nonce gets nothing either, whoever sent it.
		$unverified = $this->download( $this->manager, false );
		$this->assertSame( '', $unverified['file'] );
		$this->assertSame( 403, $unverified['status'] );

		// A tool needs the manage permission, also one that acts for an administrator.
		$error = $this->assert_error( $this->bearer( $this->device_login( $this->manager, 'read write translate manage', array( 'read', 'write', 'translate' ) )['access_token'], 'GET', '/export' ), 403, 'sitechorus_insufficient_scope' );
		$this->assertSame( 'manage', $error['data']['details']['scope'] ?? null );
		$this->assertSame( 200, $this->bearer( $this->device_login( $this->manager )['access_token'], 'GET', '/export' )->get_status() );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$this->assert_error( $this->api( 'GET', '/export' ), 401, 'sitechorus_authentication_required' );
	}

	public function test_the_file_is_named_after_the_site_and_the_day(): void {
		$day = gmdate( 'Y-m-d' );

		$this->assertSame( "sitechorus-export-www.my.shop.example-{$day}.json", ExportDownload::file_name( 'https://www.my.shop.example/' ) );
		$this->assertSame( "sitechorus-export-localhost-{$day}.json", ExportDownload::file_name( 'http://localhost:8460/blog/' ) );
	}

	public function test_a_database_that_does_not_answer_is_a_failure_on_the_server_everywhere(): void {
		global $wpdb;

		ExportDownload::register_hooks();
		$this->build_site();
		$this->login_with_application_password( $this->manager );

		// The export's read of the stored meta gets no answer.
		$break      = static fn ( mixed $query ): mixed => str_contains( (string) $query, 'AS id, meta_key, meta_value FROM' ) ? 'SELECT nothing FROM a_table_that_is_not_there' : $query;
		$sentence   = 'The export was not made, because the database did not answer in full. Nothing was changed.';
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		try {
			$error    = $this->assert_error( $this->api( 'GET', '/export' ), 500, 'sitechorus_export_failed' );
			$download = $this->download( $this->manager );
			$printed  = $this->command();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertStringStartsWith( $sentence, $error['message'] );

		$this->assertSame( 500, $download['status'] );
		$this->assertStringStartsWith( $sentence, $download['refusal'] );

		$this->assertSame( 1, $printed['code'], 'An unexpected failure, not a refusal.' );
		$this->assertSame( 'sitechorus_export_failed', json_decode( $printed['printed'], true )['error']['code'] );
	}

	public function test_a_write_that_stops_halfway_leaves_the_old_export_as_it_was(): void {
		$this->build_site();
		$file = $this->folder . '/export.json';
		file_put_contents( $file, 'The export of yesterday.' );
		chmod( $file, 0644 );

		// The disk is full after 4 KB of the new file.
		RefusingStream::register();
		RefusingStream::$limit = 4096;
		$failed                = $this->command( array( 'out' => RefusingStream::url( $file ) ) );
		clearstatcache();

		$this->assertTrue( RefusingStream::$refused, 'The export is longer than what the disk takes.' );
		$this->assertSame( 1, $failed['code'] );
		$this->assertSame( '', $failed['printed'] );
		$this->assertStringContainsString( 'Cannot write the export to ' . RefusingStream::url( $file ) . '.', $failed['error'] );
		$this->assertSame( 'The export of yesterday.', file_get_contents( $file ) );
		$this->assertSame( 0644, fileperms( $file ) & 0777 );
		$this->assertSame( array( 'export.json' ), $this->files(), 'No temporary file is left behind.' );

		// With room, the new export replaces it, readable only by its owner.
		RefusingStream::$limit = PHP_INT_MAX;
		$written               = $this->command( array( 'out' => RefusingStream::url( $file ) ) );
		clearstatcache();

		$this->assertSame( 0, $written['code'], $written['error'] );
		$this->assertSame( 'sitechorus.export.v1', json_decode( (string) file_get_contents( $file ), true )['format'] );
		$this->assertSame( 0600, fileperms( $file ) & 0777 );
		$this->assertSame( array( 'export.json' ), $this->files() );
	}

	public function test_the_next_export_removes_what_a_killed_one_left_behind(): void {
		$this->build_site();

		// Commands killed while they wrote left their hidden files more than ten minutes ago;
		// the others are not an export's own.
		foreach ( array( '.export.json.3f9a0c7be214.tmp', '.export.json.0b1c2d3e4f5a.tmp', '.notes.json.3f9a0c7be214.tmp', '.export.json.3f9a0c7b.tmp', '.export.json.3F9A0C7BE214.tmp', '.export.json.3f9a0c7be214.tmp.keep' ) as $name ) {
			file_put_contents( $this->folder . '/' . $name, '{"format":"sitechorus.export.v1","groups":[' );
			touch( $this->folder . '/' . $name, time() - ExportCommand::LEFTOVER_AGE - 60 );
		}

		// Another export to the same file, started by a cron job, is writing its own right now.
		file_put_contents( $this->folder . '/.export.json.5d6e7f8a9b0c.tmp', '{"format":"sitechorus.export.v1",' );
		touch( $this->folder . '/.export.json.5d6e7f8a9b0c.tmp', time() - 30 );

		$written = $this->command( array( 'out' => $this->folder . '/export.json' ) );
		clearstatcache();

		$this->assertSame( 0, $written['code'], $written['error'] );
		$this->assertSame( 'sitechorus.export.v1', json_decode( (string) file_get_contents( $this->folder . '/export.json' ), true )['format'] );
		$this->assertSame(
			array( '.export.json.3F9A0C7BE214.tmp', '.export.json.3f9a0c7b.tmp', '.export.json.3f9a0c7be214.tmp.keep', '.export.json.5d6e7f8a9b0c.tmp', '.notes.json.3f9a0c7be214.tmp', 'export.json' ),
			$this->files(),
			'Only the hidden files an export to the same file writes are removed, once nothing has written to them for ten minutes: the other export can still finish.'
		);
	}
}
