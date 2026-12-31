<?php
/**
 * The API error catalogue.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Api;

use SiteChorus\Api\ErrorCatalogue;
use SiteChorus\Api\NextStep;
use SiteChorus\Editions\Edition;
use SiteChorus\Jobs\JobItem;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class ErrorCatalogueTest extends TestCase {

	public function test_every_error_code_the_code_raises_is_in_the_catalogue(): void {
		$raised = array();
		$files  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 3 ) . '/src' ) );

		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}

			$source = (string) file_get_contents( $file->getPathname() );

			// Service errors, validation errors, API errors, mapped WordPress errors, source failures and failed run items.
			preg_match_all( "/(?:ServiceError::[a-z_]+|->error|Errors::error|new ServiceError|SourceFailure::[a-z_]+|new SourceFailure|->fail)\(\s*(?:[$]item,\s*)?'(sitechorus_[a-z_]+)'\s*,/", $source, $matches );
			preg_match_all( "/array\(\s*'(sitechorus_[a-z_]+)',\s*__\(/", $source, $mapped );
			$raised = array_merge( $raised, $matches[1], $mapped[1] );
		}

		// Choice fields of an edition raise sitechorus_invalid_<field>.
		foreach ( array( 'direction', 'state', 'content_policy', 'update_rule' ) as $field ) {
			$raised[] = 'sitechorus_invalid_' . $field;
		}

		$raised = array_values( array_unique( $raised ) );
		sort( $raised );

		$this->assertGreaterThan( 40, count( $raised ) );
		$this->assertSame( array(), array_values( array_diff( $raised, array_keys( ErrorCatalogue::all() ) ) ), 'Add these codes to ErrorCatalogue.' );
		$this->assertContains( 'sitechorus_invalid_direction', array_keys( ErrorCatalogue::all() ) );
		$this->assertSame( array( 'ltr', 'rtl' ), Edition::DIRECTIONS );
	}

	public function test_statuses_are_http_errors_and_the_markdown_lists_every_code(): void {
		$markdown = ErrorCatalogue::markdown();

		foreach ( ErrorCatalogue::all() as $code => $entry ) {
			$this->assertMatchesRegularExpression( '/^sitechorus_[a-z_]+$/', $code );
			$this->assertNotEmpty( $entry['statuses'] );

			foreach ( $entry['statuses'] as $status ) {
				$this->assertGreaterThanOrEqual( 400, $status );
				$this->assertLessThan( 600, $status );
			}

			$this->assertStringContainsString( '| <a id="' . $code . '"></a>`' . $code . '` |', $markdown, "{$code}: the docs have the anchor its next step links to." );
		}

		$this->assertSame( array( 'sitechorus_idempotency_conflict', 'sitechorus_idempotency_in_progress' ), array_values( array_intersect( ErrorCatalogue::codes_for_status( 409 ), array( 'sitechorus_idempotency_conflict', 'sitechorus_idempotency_in_progress' ) ) ) );
	}

	public function test_every_item_error_code_of_runs_has_a_next_step(): void {
		$catalogue = ErrorCatalogue::all();

		foreach ( JobItem::ERROR_CODES as $code ) {
			$this->assertArrayHasKey( $code, $catalogue, "{$code} is not in the catalogue." );
			$this->assertNotSame( '', $catalogue[ $code ]['next_step']['text'] ?? '', "{$code} has no next step." );
		}
	}

	public function test_every_code_has_a_next_step_template(): void {
		$placeholders = array( 'site', 'main', 'kind', 'id', 'edition', 'key', 'source', 'scope', 'group', 'import' );

		foreach ( ErrorCatalogue::all() as $code => $entry ) {
			$this->assertArrayHasKey( 'next_step', $entry, "{$code} has no next step." );

			$step = $entry['next_step'];
			$this->assertMatchesRegularExpression( '/^[A-Z].*\.$/u', $step['text'], "{$code}: one sentence in the imperative." );
			$this->assertStringNotContainsString( 'segment', strtolower( $step['text'] ), "{$code}: say part, not segment." );

			if ( str_contains( $step['text'], '{' ) ) {
				$this->assertArrayHasKey( 'fallback', $step, "{$code}: a text with placeholders needs a fallback." );
			}

			if ( isset( $step['cli'] ) ) {
				$this->assertStringStartsWith( 'sitechorus ', $step['cli'], $code );
			}

			if ( isset( $step['api'] ) ) {
				$this->assertContains( $step['api']['method'], array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), $code );
				$this->assertStringStartsWith( '/', $step['api']['path'], $code );
			}

			foreach ( array( $step['text'], $step['cli'] ?? '', $step['api']['path'] ?? '' ) as $template ) {
				preg_match_all( '/\{([a-z_]+)\}/', $template, $used );
				$this->assertSame( array(), array_diff( $used[1], $placeholders ), "{$code} uses an unknown placeholder." );
			}

			$this->assertStringContainsString( self::cell( $step['text'] ), ErrorCatalogue::markdown(), "{$code}: the docs list the next step." );
		}
	}

	public function test_next_steps_are_filled_with_the_request_ids_and_leave_out_what_cannot_be_filled(): void {
		$step = NextStep::for_code(
			'sitechorus_segment_locked',
			array(
				'kind'    => 'post',
				'id'      => 41,
				'edition' => 'en',
				'key'     => 'blocks/3/p',
			)
		);

		$this->assertSame( 'This part was edited by hand. Resolve it instead of overwriting it.', $step['text'] );
		$this->assertSame( 'sitechorus conflicts resolve 41 --edition en --part blocks/3/p --keep', $step['cli'] );
		$this->assertSame(
			array(
				'method' => 'POST',
				'path'   => '/content/post/41/conflicts',
			),
			$step['api']
		);
		$this->assertSame( 'https://www.sitechorus.com/docs/api/errors/#sitechorus_segment_locked', $step['docs'] );

		$partial = NextStep::for_code( 'sitechorus_segment_locked', array( 'id' => 41 ) );
		$this->assertArrayNotHasKey( 'cli', $partial, 'A command with an unknown value is left out, not guessed.' );
		$this->assertArrayNotHasKey( 'api', $partial );

		$this->assertSame( 'Log in again and allow the translate permission.', NextStep::for_code( 'sitechorus_insufficient_scope', array( 'scope' => 'translate' ) )['text'] );
		$this->assertSame( 'Log in again and allow the permission this request needs.', NextStep::for_code( 'sitechorus_insufficient_scope', array() )['text'] );
		$this->assertSame( 'Address the translation through post 20.', NextStep::for_code( 'sitechorus_tracks_other_source', array(), 'Address the translation through post 20.' )['text'], 'A sentence the service gave wins.' );
		$this->assertSame(
			"sitechorus conflicts resolve 41 --edition en --part 'it'\''s' --keep",
			NextStep::for_code(
				'sitechorus_segment_locked',
				array(
					'kind'    => 'post',
					'id'      => 41,
					'edition' => 'en',
					'key'     => "it's",
				)
			)['cli'],
			'Values are quoted for the shell.'
		);
		$this->assertSame(
			'/content/post/41/segments?edition=pt%20br',
			NextStep::for_code(
				'sitechorus_unknown_segment',
				array(
					'kind'    => 'post',
					'id'      => 41,
					'edition' => 'pt br',
				)
			)['api']['path'],
			'Values are encoded in addresses.'
		);
	}

	public function test_cli_next_steps_name_the_sitechorus_tool_and_wp_cli_gets_its_own_where_it_has_the_command(): void {
		$wp_cli = array( 'conflicts', 'editions', 'jobs', 'mark-up-to-date', 'segments', 'sources', 'sync', 'translate' );
		// The tool calls these differently from WP-CLI, or reaches them through its API command.
		$named = array(
			'sitechorus_object_linked'         => 'unlink',
			'sitechorus_has_versions'          => 'unlink',
			'sitechorus_placement_unavailable' => 'switcher',
			'sitechorus_term_not_updated'      => 'segments',
		);
		$used  = array();
		// Only a command in the server's own process helps with these.
		$server = array( 'sitechorus_seo_check_unavailable' => 'wp sitechorus seo check --again' );

		foreach ( ErrorCatalogue::all() as $code => $entry ) {
			$step = $entry['next_step'];

			if ( ! isset( $step['cli'] ) ) {
				if ( isset( $server[ $code ] ) ) {
					$this->assertSame( $server[ $code ], $step['wp_cli'] ?? null, $code );
				} else {
					$this->assertArrayNotHasKey( 'wp_cli', $step, $code );
				}

				continue;
			}

			$this->assertStringStartsWith( 'sitechorus ', $step['cli'], $code );
			$command = $named[ $code ] ?? explode( ' ', $step['cli'] )[1];
			// WP-CLI shows what changed with the command that also updates.
			$command = 'diff' === $command ? 'sync' : $command;

			if ( isset( $named[ $code ] ) || in_array( $command, $wp_cli, true ) ) {
				$this->assertArrayHasKey( 'wp_cli', $step, $code . ': WP-CLI has "' . $command . '" too.' );
				$this->assertStringStartsWith( 'wp sitechorus ' . $command . ' ', $step['wp_cli'] . ' ', $code );
				$this->assertStringNotContainsString( '--json', $step['wp_cli'], 'WP-CLI prints JSON by default.' );
				$used[ $step['cli'] ] = true;
			} else {
				$this->assertArrayNotHasKey( 'wp_cli', $step, $code . ': only the sitechorus tool has "' . $command . '".' );
			}
		}

		$this->assertSame( array(), array_diff( array_keys( ErrorCatalogue::WP_CLI ), array_keys( $used ) ), 'Every WP-CLI command is used by a next step.' );

		$filled = NextStep::for_code(
			'sitechorus_segment_locked',
			array(
				'kind'    => 'post',
				'id'      => 41,
				'edition' => 'en',
				'key'     => 'blocks/3/p',
			)
		);
		$this->assertSame( 'wp sitechorus conflicts resolve 41 --edition=en --part=blocks/3/p --keep', $filled['wp_cli'] );
		$this->assertSame( 'https://www.sitechorus.com/docs/api/errors/#sitechorus_segment_locked', $filled['docs'] );
		$this->assertArrayNotHasKey( 'wp_cli', NextStep::for_code( 'sitechorus_authentication_required', array( 'site' => 'https://example.com' ) ), 'WP-CLI has no login.' );
	}

	/**
	 * A text as the Markdown table writes it.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function cell( string $text ): string {
		return str_replace( '|', '\\|', $text );
	}
}
