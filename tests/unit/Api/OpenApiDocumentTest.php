<?php
/**
 * The OpenAPI document.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Api;

use SiteChorus\Api\ErrorCatalogue;
use SiteChorus\Api\ExportSchemas;
use SiteChorus\Api\OpenApi;
use SiteChorus\Api\Routes;
use SiteChorus\Api\Schemas;
use SiteChorus\Tests\Support\OpenApiContract;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class OpenApiDocumentTest extends TestCase {

	public function test_the_document_is_valid_openapi_3_1(): void {
		$document = json_decode( OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), '1.2.3' ) ) );

		$this->assertSame( array(), OpenApiContract::document_problems( $document ) );
		$this->assertSame( '3.1.0', $document->openapi );
		$this->assertSame( '1.2.3', $document->info->version );
	}

	public function test_a_broken_document_is_rejected(): void {
		$document                                 = json_decode( OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), '1.2.3' ) ) );
		$document->paths->{'/me'}->get->responses = 'none';

		$this->assertNotSame( array(), OpenApiContract::document_problems( $document ) );
	}

	public function test_every_component_schema_compiles_and_every_reference_resolves(): void {
		$document = OpenApiContract::document();

		foreach ( array_keys( Schemas::components() ) as $name ) {
			OpenApiContract::compile_component( $name );
		}

		$references = array();
		array_walk_recursive(
			$document,
			static function ( mixed $value, mixed $key ) use ( &$references ): void {
				if ( '$ref' === $key ) {
					$references[] = (string) $value;
				}
			}
		);

		$this->assertNotEmpty( $references );

		foreach ( array_unique( $references ) as $reference ) {
			$this->assertMatchesRegularExpression( '@^#/components/(schemas|parameters|headers|examples)/[A-Za-z0-9_.]+$@', $reference );
			$parts = explode( '/', substr( $reference, 2 ) );
			$this->assertArrayHasKey( $parts[2], $document[ $parts[0] ][ $parts[1] ], $reference );
		}
	}

	public function test_the_fields_agents_meet_are_described(): void {
		$document = OpenApiContract::document();
		$schemas  = $document['components']['schemas'];
		$json     = OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), '1.2.3' ) );

		// Next steps of successful answers have the fields of an error's, without `docs`.
		$this->assertSame( array( 'text' ), $schemas['SuccessNextStep']['required'] );
		$this->assertSame( array( 'text', 'cli', 'wp_cli', 'api' ), array_keys( $schemas['SuccessNextStep']['properties'] ) );
		foreach ( array( 'SegmentsApplied', 'CopyResult', 'TermCopyResult', 'StringList', 'MenuTranslated' ) as $name ) {
			$this->assertContains( 'next_step', $schemas[ $name ]['required'], $name );
			$this->assertSame( '#/components/schemas/SuccessNextStep', $schemas[ $name ]['properties']['next_step']['anyOf'][0]['$ref'], $name );
			$this->assertNotEmpty( $schemas[ $name ]['properties']['next_step']['description'], $name );
		}
		$this->assertSame( array( 'string', 'null' ), $schemas['StringFiles']['properties']['next_step']['type'], 'The folder keeps its plain sentence.' );

		// The texts of a menu version that are still the main menu's, and the route that sets them.
		$this->assertContains( 'untranslated', $schemas['Menu']['required'] );
		$this->assertSame( array( 'array', 'null' ), $schemas['Menu']['properties']['untranslated']['type'] );
		$this->assertStringContainsString( 'Null for a main menu.', $schemas['Menu']['properties']['untranslated']['description'] );
		$this->assertSame( array( 'item', 'field', 'text' ), $schemas['MenuText']['required'] );
		$this->assertSame( array( 'title', 'description', 'attr_title' ), $schemas['MenuText']['properties']['field']['enum'] );
		$this->assertContains( 'untranslated', $schemas['MenuTranslated']['properties']['items']['required'] );
		$this->assertStringContainsString( 'On a dry run the version\'s items do not exist yet, so `item` is the ID of the main menu\'s item', $schemas['MenuTranslated']['properties']['items']['properties']['untranslated']['description'] );
		$this->assertSame( 200, $schemas['MenuTextsRequest']['properties']['items']['maxItems'] );
		$this->assertSame( array( 'item' ), $schemas['MenuTextsRequest']['properties']['items']['items']['required'] );
		$this->assertSame( array( 'action', 'dry_run', 'changed', 'menu', 'summary' ), $schemas['MenuTextsChanged']['required'] );
		$this->assertSame( 'What the call did, in the past tense, or for a dry run what it would do, in sentences for people.', $schemas['MenuTextsChanged']['properties']['summary']['description'] );

		// Titles in the lists of deleting a language and of a link.
		foreach ( array( 'moved', 'trashed', 'deleted_terms' ) as $list ) {
			$items = $schemas['EditionDeleted']['properties'][ $list ]['items'];
			// Only moved items say what they became.
			$this->assertSame( array_merge( array( 'kind', 'id', 'type', 'title', 'left_group', 'group_member' ), 'moved' === $list ? array( 'post_status', 'role', 'original' ) : array() ), $items['required'], $list );
			$this->assertNotEmpty( $items['properties']['left_group']['description'], $list );
			$this->assertNotEmpty( $items['properties']['title']['description'], $list );
			$this->assertSame( array( 'object', 'null' ), $items['properties']['group_member']['type'], $list );
			$this->assertSame( array( 'id', 'title' ), $items['properties']['group_member']['required'], $list );
		}
		$moved = $schemas['EditionDeleted']['properties']['moved']['items']['properties'];
		foreach ( array( 'post_status', 'role', 'original' ) as $field ) {
			$this->assertNotEmpty( $moved[ $field ]['description'], $field );
		}
		$this->assertSame( array( 'original', 'translation', 'adaptation', null ), $moved['role']['enum'] );
		// Whatever moves to another language names the slug it got there, only when it got one.
		foreach ( array( $schemas['EditionDeleted']['properties']['moved']['items'], $schemas['EditionAssigned'], $schemas['LinkResult']['properties']['assignments']['items'] ) as $mover ) {
			$this->assertStringContainsString( 'the free slug it gets there', $mover['properties']['new_slug']['description'] );
			$this->assertNotContains( 'new_slug', $mover['required'] );
		}
		$this->assertSame( array( 'id', 'title' ), $moved['original']['required'] );
		$this->assertStringContainsString( 'never by its `view` address', $schemas['ContentMember']['properties']['title']['description'] );
		$this->assertSame( array( 'id', 'title', 'post_status', 'role' ), array_slice( array_keys( $schemas['ContentMember']['properties'] ), 0, 4 ), 'The title and the publication status follow the ID.' );
		$this->assertStringContainsString( 'exactly as `title`', $schemas['ContentMember']['properties']['post_status']['description'] );
		$this->assertArrayNotHasKey( 'title', $schemas['TranslationEntry']['properties'], 'List items keep their translation entries without titles.' );

		// Whether the caller may edit each version and equivalent: always in the view of one object, never a check per row of a list.
		$this->assertContains( 'editable', $schemas['ContentMember']['required'] );
		$this->assertContains( 'editable', $schemas['ContentDetail']['properties']['equivalents']['additionalProperties']['required'] );
		$this->assertNotContains( 'editable', $schemas['TranslationEntry']['required'], 'The lists of GET /content share it and leave it out.' );
		$this->assertSame( 'boolean', $schemas['TranslationEntry']['properties']['editable']['type'] );
		$this->assertStringContainsString( 'the lists of `GET /content` leave it out', $schemas['TranslationEntry']['properties']['editable']['description'] );
		$this->assertStringContainsString( 'lead the person to `view`', $schemas['ContentMember']['properties']['editable']['description'] );
		$this->assertStringContainsString( 'lead the person to `url`', $schemas['ContentDetail']['properties']['equivalents']['additionalProperties']['properties']['editable']['description'] );
		foreach ( array( 'members', 'assignments' ) as $list ) {
			$this->assertContains( 'title', $schemas['LinkResult']['properties'][ $list ]['items']['required'], $list );
			$this->assertContains( 'type', $schemas['LinkResult']['properties'][ $list ]['items']['required'], $list );
		}
		$this->assertContains( 'summary', $schemas['LinkResult']['required'], 'A link always says what it did.' );
		$this->assertContains( 'summary', $schemas['SegmentsApplied']['required'], 'Parts say what they did on the real call too.' );
		$this->assertStringContainsString( 'on the real call too', $schemas['SegmentsApplied']['properties']['summary']['description'] );

		// Every delete says what it did on the real call too; other writes keep the summary of their dry run.
		foreach ( array( 'EditionDeleted', 'UnlinkResult', 'ConnectionEnded', 'ClientRemoved', 'MenuUnlinked', 'SourceDisconnected' ) as $name ) {
			$this->assertContains( 'summary', $schemas[ $name ]['required'], $name );
			$this->assertSame( 'What the call did, in the past tense, or for a dry run what it would do, in sentences for people.', $schemas[ $name ]['properties']['summary']['description'], $name );
		}
		$this->assertSame( 'Dry runs only: plain sentences saying what the write would do.', $schemas['EditionCreated']['properties']['summary']['description'] );

		// A decision's answer says where the translation then stands, also on a dry run.
		$resolved = $schemas['ConflictResolved']['properties'];
		$this->assertStringContainsString( 'after the decision (for a dry run, as it would be)', $resolved['status']['description'] );
		$this->assertStringContainsString( 'after the decision (for a dry run, as it would be)', $resolved['needs_update']['description'] );
		$this->assertSame( 'The decisions still open after this one (for a dry run, the ones that would stay open).', $resolved['conflicts']['description'] );
		$this->assertSame( 'What was done (for a dry run, what would be done), where the translation then stands, then `next_change`.', $resolved['summary']['description'] );
		$this->assertStringNotContainsString( 'after the decision', $schemas['SyncChanged']['properties']['status']['description'], 'The other answers keep the shared description.' );

		// Which languages' pages show the switcher, and what `found` lists.
		$this->assertContains( 'sentences', $schemas['SwitcherPlacements']['required'] );
		$this->assertStringContainsString( 'Every language, hidden ones included.', $schemas['SwitcherPlacements']['properties']['sentences']['description'] );
		$this->assertStringContainsString( 'That is not the list of languages the switcher offers', $schemas['SwitcherPlacements']['properties']['found']['description'] );
		$this->assertStringContainsString( 'not a language the switcher lists', $schemas['SwitcherPlacement']['properties']['edition']['description'] );
		foreach ( array( 'kind', 'menu', 'item', 'post' ) as $field ) {
			$this->assertNotEmpty( $schemas['SwitcherPlacement']['properties'][ $field ]['description'] ?? null, $field );
		}

		// A language's settings in words.
		$this->assertContains( 'content_policy_text', $schemas['Edition']['required'] );
		$this->assertStringContainsString( 'The main language always behaves as `hide`', $schemas['Edition']['properties']['content_policy']['description'] );
		$this->assertStringStartsWith( 'Read-only.', $schemas['Edition']['properties']['content_policy_text']['description'] );
		$this->assertArrayNotHasKey( 'content_policy_text', $schemas['EditionInput']['properties'] );
		$this->assertArrayNotHasKey( 'content_policy_text', $schemas['EditionChanges']['properties'] );
		$this->assertContains( 'form_of_address_text', $schemas['SegmentsBatch']['properties']['notes']['required'] );
		$this->assertStringContainsString( '`default` when the site has chosen none', $schemas['SegmentsBatch']['properties']['notes']['properties']['form_of_address']['description'] );

		// Launch and hide facts, named.
		$this->assertSame( array( '#/components/schemas/LaunchFacts', '#/components/schemas/HideFacts' ), array_column( $schemas['EditionChanged']['properties']['facts']['anyOf'], '$ref' ) );
		$this->assertStringNotContainsString( 'Dry runs of `launch` only', $json );
		foreach ( array( 'posts', 'terms', 'left_untranslated' ) as $field ) {
			$this->assertContains( $field, $schemas['LaunchFacts']['required'], $field );
		}
		$this->assertArrayNotHasKey( 'draft', $schemas['LaunchFacts']['properties']['terms']['properties'], 'Terms have no drafts.' );
		$this->assertSame( array( 'url', 'public', 'sentences' ), $schemas['HideFacts']['required'] );

		// What an estimate leaves out.
		foreach ( array( 'left_out', 'left_out_more' ) as $field ) {
			$this->assertContains( $field, $schemas['Estimate']['required'], $field );
			$this->assertNotEmpty( $schemas['Estimate']['properties'][ $field ]['description'], $field );
		}
		$this->assertSame( array( 'object', 'title', 'edition', 'status', 'note', 'error' ), $schemas['Estimate']['properties']['left_out']['items']['required'] );
		$this->assertStringContainsString( 'estimate.left_out', $schemas['Job']['properties']['items']['description'] );
		$this->assertStringContainsString( 'WordPress AI and DeepL never do', $schemas['Estimate']['properties']['cost']['description'] );

		// What coverage counts.
		$this->assertSame( array( 'post_types', 'taxonomies', 'sentence' ), $schemas['Coverage']['properties']['counted']['required'] );

		// The baseline, described where agents meet it.
		$baseline = $schemas['BaselineRef'];
		foreach ( array( 'id', 'created_at', 'source', 'by' ) as $field ) {
			$this->assertArrayHasKey( 'description', 'by' === $field ? $baseline['properties']['by']['properties']['channel'] : $baseline['properties'][ $field ], $field );
		}
		$this->assertStringContainsString( '`manual` for a copy', $baseline['properties']['source']['description'] );
		$this->assertStringContainsString( '`origin`', $baseline['description'] );
		$this->assertStringContainsString( 'nothing to compare against, not because the texts match', $schemas['SyncReport']['properties']['baseline']['description'] );
		$this->assertSame( '#/components/schemas/BaselineRef', $schemas['ContentDetail']['properties']['baseline']['anyOf'][0]['$ref'] );
		$this->assertStringNotContainsString( 'what the translation was made from', $json );
		$this->assertStringNotContainsString( 'How it was made', $json );

		// Caps, and the scopes in one wording.
		$usage = $schemas['Source']['properties']['usage']['anyOf'][0]['properties'];
		$this->assertStringContainsString( 'null when none is set, so no cap limits the runs', $usage['cap']['description'] );
		$this->assertStringContainsString( 'null when no cap is set', $usage['remaining']['description'] );

		$scopes = array_combine( \SiteChorus\Api\Scope::names(), array_map( static fn ( \SiteChorus\Api\Scope $scope ): string => $scope->description(), \SiteChorus\Api\Scope::cases() ) );
		$this->assertSame( $scopes, $document['components']['securitySchemes']['oauth2']['flows']['authorizationCode']['scopes'] );
		$this->assertSame( $scopes, $document['x-sitechorus-scopes'] );
		$this->assertStringContainsString( 'never starts a run and never spends money', $scopes['write'] );
	}

	public function test_every_route_declares_the_scope_and_policy_action_of_the_route_table(): void {
		$expected = array(
			'GET /'                                        => array( null, null ),
			'GET /guide'                                   => array( null, null ),
			'GET /me'                                      => array( null, null ),
			'GET /whoami'                                  => array( null, null ),
			'GET /openapi.json'                            => array( null, null ),
			'GET /editions'                                => array( 'read', 'list_editions' ),
			'GET /editions/{id}'                           => array( 'read', 'list_editions' ),
			'POST /editions'                               => array( 'manage', 'manage_editions' ),
			'PATCH /editions/{id}'                         => array( 'manage', 'manage_editions' ),
			'PUT /editions/{id}/market'                    => array( 'manage', 'manage_editions' ),
			'DELETE /editions/{id}/market'                 => array( 'manage', 'manage_editions' ),
			'POST /editions/{id}/launch'                   => array( 'manage', 'manage_editions' ),
			'POST /editions/{id}/hide'                     => array( 'manage', 'manage_editions' ),
			'POST /editions/{id}/dismiss-offer'            => array( 'translate', 'run_translations' ),
			'POST /editions/reorder'                       => array( 'manage', 'manage_editions' ),
			'DELETE /editions/{id}'                        => array( 'manage', 'delete_edition' ),
			'GET /content'                                 => array( 'read', 'read_content' ),
			'GET /content/{kind}/{id}'                     => array( 'read', 'read_content' ),
			'PATCH /content/{kind}/{id}'                   => array( 'write', 'link_objects' ),
			'POST /content/{kind}/{id}/translations'       => array( null, 'copy_post' ),
			'GET /content/{kind}/{id}/segments'            => array( 'read', 'read_sync' ),
			'PUT /content/{kind}/{id}/translations/{edition}/segments' => array( 'write', 'update_translation' ),
			'GET /content/{kind}/{id}/sync'                => array( 'read', 'read_sync' ),
			'POST /content/{kind}/{id}/sync'               => array( null, 'update_translation' ),
			'POST /content/{kind}/{id}/mark-up-to-date'    => array( 'write', 'update_translation' ),
			'POST /content/{kind}/{id}/leave-untranslated' => array( 'write', 'leave_untranslated' ),
			'POST /content/post/{id}/market-page'          => array( 'write', 'leave_untranslated' ),
			'POST /content/{kind}/{id}/role'               => array( 'write', 'change_role' ),
			'PUT /content/{kind}/{id}/equivalents'         => array( 'write', 'set_equivalents' ),
			'POST /content/{kind}/{id}/conflicts'          => array( null, 'update_translation' ),
			'GET /coverage'                                => array( 'read', 'read_content' ),
			'GET /status'                                  => array( 'read', 'read_content' ),
			'GET /media/{id}/texts'                        => array( 'read', 'read_content' ),
			'PUT /media/{id}/texts/{edition}'              => array( 'write', 'update_media_texts' ),
			'GET /media/{id}/versions'                     => array( 'read', 'read_content' ),
			'PUT /media/{id}/versions/{edition}'           => array( 'write', 'update_media_texts' ),
			'DELETE /media/{id}/versions/{edition}'        => array( 'write', 'update_media_texts' ),
			'GET /menus'                                   => array( 'read', 'read_content' ),
			'POST /menus/{id}/translations'                => array( 'write', 'translate_menus' ),
			'DELETE /menus/{id}/translations/{edition}'    => array( 'write', 'translate_menus' ),
			'PUT /menus/{id}/texts/{edition}'              => array( 'write', 'translate_menus' ),
			'GET /site-texts'                              => array( 'read', 'read_settings' ),
			'PUT /site-texts/{edition}'                    => array( 'write', 'change_site_texts' ),
			'GET /strings'                                 => array( 'read', 'read_strings' ),
			'PUT /strings/{id}/translations/{edition}'     => array( 'write', 'translate_strings' ),
			'POST /strings/scan'                           => array( 'manage', 'scan_strings' ),
			'GET /strings/scan'                            => array( 'read', 'read_strings' ),
			'POST /jobs/estimate'                          => array( 'translate', 'run_translations' ),
			'POST /jobs'                                   => array( 'translate', 'run_translations' ),
			'POST /imports/polylang'                       => array( 'manage', 'import_polylang' ),
			'GET /imports/{id}'                            => array( 'read', 'import_polylang' ),
			'GET /jobs'                                    => array( 'read', 'read_jobs' ),
			'GET /jobs/{id}'                               => array( 'read', 'read_jobs' ),
			'POST /jobs/{id}/cancel'                       => array( 'translate', 'run_translations' ),
			'POST /jobs/{id}/dismiss'                      => array( 'translate', 'run_translations' ),
			'GET /sources'                                 => array( 'read', 'read_sources' ),
			'GET /sources/unspar/balance'                  => array( 'translate', 'run_translations' ),
			'GET /sources/{id}'                            => array( 'read', 'read_sources' ),
			'PATCH /sources/{id}'                          => array( 'manage', 'manage_sources' ),
			'POST /sources/{id}/test'                      => array( 'manage', 'manage_sources' ),
			'POST /sources/unspar/connect'                 => array( 'manage', 'manage_sources' ),
			'DELETE /sources/unspar/connection'            => array( 'manage', 'manage_sources' ),
			'POST /groups'                                 => array( 'write', 'link_objects' ),
			'DELETE /groups/{group}/members/{kind}/{id}'   => array( 'write', 'unlink_object' ),
			'GET /settings'                                => array( 'read', 'read_settings' ),
			'PATCH /settings'                              => array( 'manage', 'change_settings' ),
			'GET /seo/alternates'                          => array( 'read', 'read_content' ),
			'GET /seo/check'                               => array( 'read', 'read_content' ),
			'POST /seo/check'                              => array( 'translate', 'check_seo' ),
			'GET /seo/links'                               => array( 'read', 'read_content' ),
			'GET /seo/images'                              => array( 'read', 'read_content' ),
			'GET /seo/titles'                              => array( 'read', 'read_content' ),
			'GET /switcher/placements'                     => array( 'read', 'read_settings' ),
			'POST /switcher/placements'                    => array( 'manage', 'place_switcher' ),
			'GET /export'                                  => array( 'manage', 'export_data' ),
			'GET /activity'                                => array( 'read', 'read_activity' ),
			'GET /connections'                             => array( 'read', 'own_connections' ),
			'DELETE /connections/{id}'                     => array( null, 'own_connections' ),
			'POST /tokens'                                 => array( 'manage', 'connect_tools' ),
			'GET /oauth/clients'                           => array( 'manage', 'all_connections' ),
			'DELETE /oauth/clients/{id}'                   => array( 'manage', 'all_connections' ),
			'GET /oauth/metadata'                          => array( null, null ),
			'POST /oauth/register'                         => array( null, null ),
			'POST /oauth/device'                           => array( null, null ),
			'POST /oauth/token'                            => array( null, null ),
			'POST /oauth/revoke'                           => array( null, null ),
		);

		$actual = array();
		foreach ( Routes::all() as $route ) {
			$actual[ $route->method . ' ' . $route->path ] = array( $route->scope?->value, $route->action?->value );

			$writes = in_array( $route->method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) && ! $route->protocol;

			$this->assertSame( $writes, $route->write, "{$route->method} {$route->path} is a write exactly when it changes a resource." );
			// Connecting UnSpar issues a new OAuth state on every call, so it is never replayed.
			$this->assertSame( $writes && ! in_array( $route->method . ' ' . $route->path, array( 'POST /tokens', 'POST /sources/unspar/connect' ), true ), $route->is_idempotent_write(), "{$route->method} {$route->path} takes dry_run and Idempotency-Key exactly when it writes without handing out a secret or a new state." );
			$this->assertSame( 'POST /tokens' === $route->method . ' ' . $route->path, $route->issues_secret );
			$this->assertSame( str_starts_with( $route->path, '/oauth/' ) && '/oauth/clients' !== $route->path && '/oauth/clients/{id}' !== $route->path, $route->protocol, "{$route->method} {$route->path}" );
		}

		ksort( $expected );
		ksort( $actual );
		$this->assertSame( $expected, $actual );

		$document = OpenApiContract::document();
		$this->assertSame( 'read', $document['paths']['/content']['get']['x-sitechorus-scope'] );
		$this->assertSame( 'read_content', $document['paths']['/content']['get']['x-sitechorus-policy-action']['id'] );
		$this->assertSame( array( array() ), $document['paths']['/']['get']['security'], 'Discovery is open.' );
	}

	public function test_every_request_body_accepts_dry_run_and_strict_bodies_refuse_other_fields(): void {
		$document = OpenApiContract::document();

		foreach ( Routes::all() as $route ) {
			if ( null !== $route->body && $route->is_idempotent_write() ) {
				$this->assertSame( 'boolean', $document['components']['schemas'][ $route->body ]['properties']['dry_run']['type'], $route->body );
			}
		}

		$this->assertSame(
			array(),
			OpenApiContract::request_problems(
				'POST',
				'/sitechorus/v1/content/post/12/translations',
				array(
					'edition' => 'de',
					'dry_run' => true,
				)
			)
		);
		$this->assertSame(
			array(),
			OpenApiContract::request_problems(
				'POST',
				'/sitechorus/v1/editions/reorder',
				array(
					'editions' => array( 'de', 'en' ),
					'dry_run'  => true,
				)
			)
		);
		$this->assertSame(
			array(),
			OpenApiContract::request_problems(
				'POST',
				'/sitechorus/v1/groups',
				array(
					'members' => array(
						array(
							'kind' => 'post',
							'id'   => 12,
						),
						array(
							'kind'    => 'post',
							'id'      => 34,
							'edition' => 'de',
						),
					),
					'dry_run' => true,
				)
			)
		);
		$this->assertNotSame(
			array(),
			OpenApiContract::request_problems(
				'POST',
				'/sitechorus/v1/content/post/12/translations',
				array(
					'edition' => 'de',
					'colour'  => 'red',
				)
			)
		);
		$this->assertNotSame( array(), OpenApiContract::request_problems( 'POST', '/sitechorus/v1/editions/de/launch', array( 'dry_run' => true ) ), 'Launch takes no body.' );
	}

	public function test_writes_whose_services_check_objects_recheck_them_before_a_replay(): void {
		foreach ( Routes::all() as $route ) {
			$checks_objects = in_array( $route->action?->value, array( 'delete_edition', 'link_objects', 'unlink_object', 'copy_post', 'update_translation', 'leave_untranslated', 'change_role', 'set_equivalents', 'update_media_texts' ), true ) || 'DELETE /connections/{id}' === $route->method . ' ' . $route->path;

			$this->assertSame( $checks_objects, null !== $route->replay_check, "{$route->method} {$route->path}" );
		}
	}

	public function test_operation_ids_are_unique_and_writes_document_idempotency_and_dry_run(): void {
		$document = OpenApiContract::document();
		$ids      = array();

		foreach ( $document['paths'] as $path => $operations ) {
			foreach ( $operations as $method => $operation ) {
				$ids[] = $operation['operationId'];

				if ( $operation['x-sitechorus-idempotent'] ) {
					$this->assertContains( array( '$ref' => '#/components/parameters/IdempotencyKey' ), $operation['parameters'], "{$method} {$path}" );
					$this->assertContains( 'dry_run', array_column( $operation['parameters'], 'name' ), "{$method} {$path}" );
					$this->assertContains( 'sitechorus_idempotency_conflict', $operation['responses'][409]['x-sitechorus-error-codes'], "{$method} {$path}" );
				}
			}
		}

		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
	}

	public function test_documented_error_codes_come_from_the_catalogue(): void {
		$document = OpenApiContract::document();
		$codes    = array_keys( ErrorCatalogue::all() );

		$this->assertSame( $codes, $document['components']['schemas']['Error']['properties']['code']['enum'] );

		foreach ( $document['paths'] as $operations ) {
			foreach ( $operations as $operation ) {
				foreach ( $operation['responses'] as $status => $response ) {
					foreach ( $response['x-sitechorus-error-codes'] ?? array() as $code ) {
						$this->assertContains( $status, ErrorCatalogue::all()[ $code ]['statuses'], $code );
					}
				}
			}
		}
	}

	public function test_protocol_endpoints_document_rfc_errors_and_request_encodings(): void {
		$document = OpenApiContract::document();
		$paths    = $document['paths'];

		$this->assertSame( array( 'application/x-www-form-urlencoded' ), array_keys( $paths['/oauth/token']['post']['requestBody']['content'] ) );
		$this->assertSame( array( 'application/x-www-form-urlencoded' ), array_keys( $paths['/oauth/revoke']['post']['requestBody']['content'] ) );
		$this->assertSame( array( 'application/x-www-form-urlencoded', 'application/json' ), array_keys( $paths['/oauth/device']['post']['requestBody']['content'] ) );
		$this->assertSame( array( 'application/json' ), array_keys( $paths['/oauth/register']['post']['requestBody']['content'] ) );
		$this->assertContains( 'authorization_pending', $paths['/oauth/token']['post']['responses'][400]['x-sitechorus-oauth-errors'] );
		$this->assertContains( 'slow_down', $paths['/oauth/token']['post']['responses'][400]['x-sitechorus-oauth-errors'] );
		$this->assertSame( array( 'temporarily_unavailable' ), $paths['/oauth/token']['post']['responses'][429]['x-sitechorus-oauth-errors'] );
		$this->assertSame( '#/components/schemas/OAuthError', $paths['/oauth/token']['post']['responses'][400]['content']['application/json']['schema']['$ref'] );
		$this->assertSame( array( array() ), $paths['/oauth/token']['post']['security'] );
		$this->assertTrue( $paths['/oauth/token']['post']['x-sitechorus-protocol'] );
		$this->assertFalse( $paths['/oauth/token']['post']['x-sitechorus-idempotent'] );
		$this->assertFalse( $paths['/tokens']['post']['x-sitechorus-idempotent'] );
		$this->assertNotContains( 'dry_run', array_column( $paths['/tokens']['post']['parameters'] ?? array(), 'name' ) );

		foreach ( $document['paths'] as $operations ) {
			foreach ( $operations as $operation ) {
				foreach ( $operation['responses'] as $response ) {
					foreach ( $response['x-sitechorus-oauth-errors'] ?? array() as $code ) {
						$this->assertArrayHasKey( $code, ErrorCatalogue::oauth_errors() );
					}
				}
			}
		}

		$schemes = $document['components']['securitySchemes'];
		$this->assertSame( array( 'oauth2', 'bearerToken', 'applicationPassword', 'cookieNonce' ), array_keys( $schemes ) );
		$this->assertSame( array( 'read', 'write', 'translate', 'manage' ), array_keys( $schemes['oauth2']['flows']['authorizationCode']['scopes'] ) );
		$this->assertContains( array( 'oauth2' => array( 'manage' ) ), $paths['/editions']['post']['security'] );
		$this->assertStringContainsString( '## OAuth protocol endpoints', ErrorCatalogue::markdown() );
	}

	public function test_the_committed_document_export_schema_and_error_catalogue_are_current(): void {
		$root = dirname( __DIR__, 3 );

		preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents( $root . '/sitechorus.php' ), $match );

		$this->assertSame(
			OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), $match[1] ) ),
			file_get_contents( $root . '/docs/openapi.json' ),
			'Run composer run openapi.'
		);
		$this->assertSame( OpenApi::to_json( ExportSchemas::standalone( $match[1] ) ), file_get_contents( $root . '/docs/export-schema.json' ), 'Run composer run openapi.' );
		$this->assertSame( ErrorCatalogue::markdown(), file_get_contents( $root . '/docs/developer/api-errors.md' ), 'Run composer run openapi.' );
	}
}
