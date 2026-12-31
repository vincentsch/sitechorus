<?php
/**
 * The setting that translates new pages and posts into a language: turned
 * on, changed and off through the API and WP-CLI, with its checks, its
 * answer object and its sentence, and kept by every other change.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editions;

use ReflectionProperty;
use SiteChorus\Cli\EditionsCommand;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\JobsTestCase;
use WP_CLI;
use WP_CLI\ExitException;

final class AutoTranslateNewSettingTest extends JobsTestCase {

	/**
	 * The administrator logged in, named Lena Hartmann.
	 *
	 * @var int
	 */
	private int $me;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->me = get_current_user_id();
		wp_update_user(
			array(
				'ID'           => $this->me,
				'display_name' => 'Lena Hartmann',
			)
		);
		delete_option( AutoTranslations::OPTION );
	}

	public function tear_down(): void {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, false );

		parent::tear_down();
	}

	/**
	 * Change German's setting over the API.
	 *
	 * @param mixed $value   Source ID or null.
	 * @param bool  $dry_run Only report.
	 * @return \WP_REST_Response
	 */
	private function patch( mixed $value, bool $dry_run = false ): \WP_REST_Response {
		return $this->api( 'PATCH', '/editions/de', $dry_run ? array( 'dry_run' => 'true' ) : array(), array( 'auto_translate_new' => $value ) );
	}

	/**
	 * German's stored setting.
	 *
	 * @return array{source:string,by:int,since:string}|null
	 */
	private function stored(): ?array {
		return ( new EditionRegistry() )->get( 'de' )->auto_translate_new;
	}

	/**
	 * The newest activity entry of an action.
	 *
	 * @param string $action Action.
	 * @return array{message:string,details:array<string,mixed>,user_id:int,channel:string}|null
	 */
	private function latest_activity( string $action ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT message, details, user_id, channel FROM %i WHERE action = %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'sitechorus_activity', $action ), ARRAY_A );

		return is_array( $row ) ? array(
			'message' => (string) $row['message'],
			'details' => (array) json_decode( (string) $row['details'], true ),
			'user_id' => (int) $row['user_id'],
			'channel' => (string) $row['channel'],
		) : null;
	}

	/**
	 * Run a WP-CLI command and read its JSON and its exit code.
	 *
	 * @param callable $command The command.
	 * @return array{0:array<string,mixed>,1:int}
	 */
	private function run_command( callable $command ): array {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		$code = 0;
		ob_start();

		try {
			$command();
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return array( $data, $code );
	}

	public function test_turning_it_on_records_who_and_when_and_the_answer_says_it_in_a_sentence(): void {
		$response = $this->patch( 'wordpress-ai' );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$answer = $this->data( $response );

		$this->assertTrue( $answer['changed'] );
		$this->assertSame( array( 'auto_translate_new' ), $answer['fields'] );
		$this->assertTrue( $answer['edition']['auto_translate_new']['on'] );
		$this->assertSame( 'wordpress-ai', $answer['edition']['auto_translate_new']['source'] );
		$this->assertSame(
			array(
				'id'   => $this->me,
				'name' => 'Lena Hartmann',
			),
			$answer['edition']['auto_translate_new']['by']
		);
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $answer['edition']['auto_translate_new']['since'] );
		$this->assertSame( 'New pages and posts in English are translated into German with WordPress AI a few minutes after they are published.', $answer['edition']['auto_translate_new']['sentence'] );
		$this->assertFalse( $answer['before']['auto_translate_new']['on'], 'The answer shows the language before the change too.' );

		$stored = $this->stored();
		$this->assertSame( 'wordpress-ai', $stored['source'] ?? null );
		$this->assertSame( $this->me, $stored['by'] ?? null );

		$entry = $this->latest_activity( 'edition_updated' );
		$this->assertSame( 'Turned on automatic translation of new pages and posts into German with WordPress AI.', $entry['message'] ?? null );
		$this->assertSame( 'wordpress-ai', $entry['details']['source'] ?? null );
		$this->assertSame( array( 'auto_translate_new' ), $entry['details']['fields'] ?? null );
		$this->assertSame( $this->me, $entry['user_id'] ?? null, 'The log shows who.' );

		// Every answer about a language carries it, always as an object.
		$listed = array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], null, 'id' );
		$this->assertSame( $answer['edition']['auto_translate_new'], $listed['de']['auto_translate_new'] );
		$this->assertSame(
			array(
				'on'       => false,
				'source'   => null,
				'by'       => null,
				'since'    => null,
				'sentence' => null,
			),
			$listed['en']['auto_translate_new'],
			'The main language has no sentence: new pages and posts are written there.'
		);
		$this->assertSame( $answer['edition']['auto_translate_new'], $this->data( $this->api( 'GET', '/editions/de' ) )['auto_translate_new'] );
	}

	public function test_a_new_source_is_recorded_with_its_person_and_time_and_the_same_source_changes_nothing(): void {
		$this->patch( 'wordpress-ai' );
		$first = $this->stored();

		// The same source again: nothing changes, so who and since stay.
		$again = $this->data( $this->patch( 'wordpress-ai' ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( $first, $this->stored() );

		// Another person chooses a new source.
		$other = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Jonas Weber',
			)
		);
		$this->login_with_application_password( $other );
		$stored          = $first;
		$stored['since'] = '2026-01-01T00:00:00Z';
		$document        = ( new EditionRegistry() )->document();
		( new \SiteChorus\Editions\EditionsStore() )->save( $document->with( $document->get( 'de' )->with( array( 'auto_translate_new' => $stored ) ) ) );

		$changed = $this->data( $this->patch( 'unspar' ) );

		$this->assertTrue( $changed['changed'] );
		$this->assertSame( 'unspar', $changed['edition']['auto_translate_new']['source'] );
		$this->assertSame( 'Jonas Weber', $changed['edition']['auto_translate_new']['by']['name'] );
		$this->assertNotSame( '2026-01-01T00:00:00Z', $changed['edition']['auto_translate_new']['since'], 'A new source has a new time.' );
		$this->assertSame( 'New pages and posts in English are translated into German with UnSpar a few minutes after they are published.', $changed['edition']['auto_translate_new']['sentence'] );
		$this->assertSame( 'Automatic translation of new pages and posts into German now uses UnSpar.', $this->latest_activity( 'edition_updated' )['message'] ?? null );
	}

	public function test_turning_it_off_removes_it_and_the_dry_run_changes_nothing(): void {
		$this->patch( 'wordpress-ai' );
		$before = $this->stored();

		$dry = $this->data( $this->patch( null, true ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertFalse( $dry['edition']['auto_translate_new']['on'], 'The dry run answers the result.' );
		$this->assertSame( $before, $this->stored(), 'A dry run changes nothing.' );

		$off = $this->data( $this->patch( null ) );
		$this->assertTrue( $off['changed'] );
		$this->assertSame(
			array(
				'on'       => false,
				'source'   => null,
				'by'       => null,
				'since'    => null,
				'sentence' => 'New pages and posts in English are not translated into German automatically.',
			),
			$off['edition']['auto_translate_new']
		);
		$this->assertNull( $this->stored() );
		$this->assertStringNotContainsString( 'auto_translate_new', (string) get_option( 'sitechorus_editions' ), 'Off, the field is removed from the stored document.' );
		$entry = $this->latest_activity( 'edition_updated' );
		$this->assertSame( 'Turned off automatic translation of new pages and posts into German.', $entry['message'] ?? null );
		$this->assertArrayHasKey( 'source', $entry['details'] ?? array() );
		$this->assertNull( $entry['details']['source'] );

		// Off where it is off already changes nothing, also on the main language.
		$this->assertFalse( $this->data( $this->patch( null ) )['changed'] );
		$main = $this->api( 'PATCH', '/editions/en', array(), array( 'auto_translate_new' => null ) );
		$this->assertSame( 200, $main->get_status() );
		$this->assertFalse( $this->data( $main )['changed'] );
	}

	public function test_turning_it_on_is_refused_where_the_rules_say_so(): void {
		$invalid = $this->assert_error( $this->patch( 41 ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( 'Send auto_translate_new as a source ID, such as "unspar", or without a value to turn it off.', $invalid['message'] );
		$this->assertSame( 'auto_translate_new', $invalid['data']['details']['errors'][0]['field'] ?? null );
		$this->assert_error( $this->patch( '' ), 400, 'sitechorus_invalid_setting' );
		$this->assert_error( $this->patch( array( 'unspar' ) ), 400, 'sitechorus_invalid_setting' );

		$main = $this->assert_error( $this->api( 'PATCH', '/editions/en', array(), array( 'auto_translate_new' => 'wordpress-ai' ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( 'The main language is where new pages and posts are written, so nothing is translated into it.', $main['message'] );

		$unknown = $this->assert_error( $this->patch( 'babelfish' ), 404, 'sitechorus_source_not_found' );
		$this->assertContains( 'unspar', $unknown['data']['details']['available'] ?? array() );

		foreach ( array( 'manual', 'agent' ) as $source ) {
			$refused = $this->assert_error( $this->patch( $source ), 400, 'sitechorus_invalid_setting' );
			$this->assertSame( 'By hand and the coding agent do not translate by themselves. Choose a source that translates in runs, such as UnSpar or WordPress AI.', $refused['message'] );
		}

		$this->assertNull( $this->stored(), 'Nothing was turned on.' );
	}

	public function test_turning_it_on_needs_the_right_to_start_runs_and_turning_it_off_only_the_right_to_manage(): void {
		$this->patch( 'wordpress-ai' );

		// Someone who may manage SiteChorus but not translate.
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $manager )->add_cap( 'sitechorus_manage' );
		$this->login_with_application_password( $manager );

		$refused = $this->assert_error( $this->patch( 'unspar' ), 403, 'sitechorus_forbidden' );
		$this->assertSame( 'You can turn on automatic translation only if you may start translation runs yourself.', $refused['message'] );
		$this->assertSame( 'wordpress-ai', $this->stored()['source'] ?? null );

		// The source German has already changes nothing and is never refused.
		$this->assertFalse( $this->data( $this->patch( 'wordpress-ai' ) )['changed'] );

		$off = $this->patch( null );
		$this->assertSame( 200, $off->get_status() );
		$this->assertNull( $this->stored() );
	}

	public function test_the_trusted_command_line_turns_it_off_but_needs_a_user_to_turn_it_on(): void {
		wp_set_current_user( 0 );

		[ $refused, $code ] = $this->run_command( static fn () => ( new EditionsCommand() )->update( array( 'de' ), array( 'auto-translate-new' => 'wordpress-ai' ) ) );
		$this->assertSame( 2, $code );
		$this->assertSame( 'sitechorus_invalid_setting', $refused['error']['code'] );
		$this->assertSame( 'Automatic translation runs for the person who turns it on. Turn it on as a WordPress user (in WP-CLI with --user).', $refused['error']['message'] );

		// With --user it turns on, for that person.
		wp_set_current_user( $this->me );
		[ $on, $code ] = $this->run_command( static fn () => ( new EditionsCommand() )->update( array( 'de' ), array( 'auto-translate-new' => 'wordpress-ai' ) ) );
		$this->assertSame( 0, $code );
		$this->assertSame( 1, $on['schema_version'] );
		$this->assertTrue( $on['edition']['auto_translate_new']['on'] );
		$this->assertSame( $this->me, $on['edition']['auto_translate_new']['by']['id'] );
		$this->assertSame( 'New pages and posts in English are translated into German with WordPress AI a few minutes after they are published.', $on['edition']['auto_translate_new']['sentence'] );

		// An unknown source is "not found".
		[ $unknown, $code ] = $this->run_command( static fn () => ( new EditionsCommand() )->update( array( 'de' ), array( 'auto-translate-new' => 'babelfish' ) ) );
		$this->assertSame( 3, $code );
		$this->assertSame( 'sitechorus_source_not_found', $unknown['error']['code'] );

		// Another field from the command line keeps it, with who and since.
		$kept = $this->stored();
		wp_set_current_user( 0 );
		[ $renamed ] = $this->run_command( static fn () => ( new EditionsCommand() )->update( array( 'de' ), array( 'name' => 'Deutsch' ) ) );
		$this->assertSame( array( 'name' ), $renamed['fields'] );
		$this->assertSame( $kept, $this->stored() );

		// Off works without --user.
		[ $off, $code ] = $this->run_command( static fn () => ( new EditionsCommand() )->update( array( 'de' ), array( 'auto-translate-new' => 'off' ) ) );
		$this->assertSame( 0, $code );
		$this->assertFalse( $off['edition']['auto_translate_new']['on'] );
		$this->assertNull( $this->stored() );
	}

	public function test_a_change_of_another_field_keeps_it_with_who_and_since(): void {
		$this->patch( 'wordpress-ai' );
		$kept = $this->stored();

		$renamed = $this->data( $this->api( 'PATCH', '/editions/de', array(), array( 'name' => 'Deutsch' ) ) );
		$this->assertSame( array( 'name' ), $renamed['fields'] );
		$this->assertSame( $kept, $this->stored(), 'A new name keeps the setting.' );
		$this->assertSame( 'New pages and posts in English are translated into Deutsch with WordPress AI a few minutes after they are published.', $renamed['edition']['auto_translate_new']['sentence'] );

		// Both in one change: the activity line says the other change and then this one.
		$both = $this->data(
			$this->api(
				'PATCH',
				'/editions/de',
				array(),
				array(
					'name'               => 'German',
					'auto_translate_new' => null,
				)
			)
		);
		$this->assertSame( array( 'name', 'auto_translate_new' ), $both['fields'] );
		$this->assertSame( 'Changed the name of German. Turned off automatic translation of new pages and posts into German.', $this->latest_activity( 'edition_updated' )['message'] ?? null );

		// Launch and hide keep it too.
		$this->patch( 'wordpress-ai' );
		$kept = $this->stored();
		( new EditionService() )->hide( Actor::system(), 'de' );
		( new EditionService() )->launch( Actor::system(), 'de' );
		$this->assertSame( $kept, $this->stored() );
	}

	public function test_a_new_language_starts_with_it_off_and_creating_one_does_not_take_it(): void {
		$created = $this->api(
			'POST',
			'/editions',
			array(),
			array(
				'id'       => 'fr',
				'language' => 'fr',
				'locale'   => 'fr_FR',
				'name'     => 'French',
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$this->assertFalse( $this->data( $created )['edition']['auto_translate_new']['on'] );
		$this->assertSame( 'New pages and posts in English are not translated into French automatically.', $this->data( $created )['edition']['auto_translate_new']['sentence'] );

		$refused = $this->api(
			'POST',
			'/editions',
			array(),
			array(
				'id'                 => 'es',
				'language'           => 'es',
				'locale'             => 'es_ES',
				'name'               => 'Spanish',
				'auto_translate_new' => 'wordpress-ai',
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertNull( ( new EditionRegistry() )->find( 'es' ) );
	}

	public function test_the_answer_of_a_deleted_language_carries_it(): void {
		$this->add_edition( 'fr', 'French', false );
		$this->api( 'PATCH', '/editions/fr', array(), array( 'auto_translate_new' => 'wordpress-ai' ) );

		$deleted = $this->api( 'DELETE', '/editions/fr' );
		$this->assertSame( 200, $deleted->get_status(), (string) wp_json_encode( $deleted->get_data() ) );
		$this->assertTrue( $this->data( $deleted )['edition']['auto_translate_new']['on'] );
	}
}
