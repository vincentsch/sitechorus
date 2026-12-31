<?php
/**
 * JSON schemas of the API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Auth\Clients;
use SiteChorus\Auth\Connection;
use SiteChorus\Auth\Lifetimes;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\TranslationState;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Settings\BasesInput;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\TranslationSettingsInput;
use SiteChorus\Content\Coverage;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\MarkupChanges;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\SameAsOriginal;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\SegmentPages;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Storage\ActivityLog;

/**
 * The request and response schemas, as JSON Schema 2020-12 for OpenAPI 3.1.
 * Responses keep `additionalProperties` open, so later versions can add
 * fields. Request bodies that the API checks itself use no references,
 * because WordPress's schema validator does not resolve them.
 */
final class Schemas {

	/**
	 * Every component schema by name.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$components = self::all_components() + RunSchemas::components() + MediaSchemas::components() + MenuSchemas::components() + SeoSchemas::components() + SwitcherSchemas::components() + StatusSchemas::components() + StringSchemas::components() + ImportSchemas::components() + ExportSchemas::components();

		// Change reports: a dry run adds its summary.
		foreach ( $components as $name => $schema ) {
			if ( in_array( 'dry_run', $schema['required'] ?? array(), true ) && ! isset( $schema['properties']['summary'] ) ) {
				$components[ $name ]['properties']['summary'] = self::summary();
			}
		}

		return $components;
	}

	/**
	 * Every component schema by name, before the shared additions.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function all_components(): array {
		$edition_fields = self::edition_fields();
		$content_item   = self::content_item();

		return array(
			'Error'                      => self::error(),
			'ObjectRef'                  => self::object(
				array(
					'kind' => self::kind(),
					'id'   => self::id(),
				)
			),
			'Discovery'                  => self::discovery(),
			'Guide'                      => array(
				'type'             => 'string',
				'contentMediaType' => 'text/markdown',
				'description'      => 'The guide in Markdown: what SiteChorus is, the site\'s languages with the main one, the translation sources and whether they are ready, what "costs money" means per source and what `usage.cap: null` and `cost: null` mean, the login (`sitechorus login <site> --no-browser`, the scopes it asks for and what each scope allows), the words of the answers (language and `edition`, original, part and `segment`, the baseline, `baseline: null`, and the states up to date, outdated, draft, missing and not checked yet) and what they mean to the person, what the counts of coverage, status and the launch facts count and what an estimate counts beyond them (`outside_coverage`, image texts included), what runs do with the texts of images, how to translate pages again (`again`, `include_edited`) and what the offer to do so (`notes_changed`) means, that links in content lead to the page\'s language when it is served and what `GET /seo/links` counts, how to read and start the SEO check and what each severity means for the person, when a run\'s row in Needs attention goes away or may be dismissed, what SiteChorus does after each action and never does by itself (which languages translate new pages and posts by themselves and what those runs do, parts edited by hand, `conflicts` against `locked`, how decisions are settled when the person\'s own words already decide them, which sources can take a part, where a decision\'s answer says the translation then stands, launching with the switcher only where one is placed, what the switcher placements\' `found` and `sentences` say, and hiding), what each content policy (`hide`, `fallback`) shows visitors where a page has no version, with each language\'s policy for callers who may see the settings, how to find things with every `status` value, the full copy of what SiteChorus knows (`GET /export`), theme and plugin texts and their scan, the three workflows (translate it yourself, following `notes.lines`, with what `notes.form_of_address` asks and what `default` means; run a source; keep the site up to date, whose decision step follows the same rule) with routes and `sitechorus` commands filled in with the site\'s address and language IDs, and the next steps, titles (`members[].title`, `group_member`) and summaries of successful answers, the parts answer\'s and every delete\'s included.',
			),
			'Me'                         => self::object(
				array(
					'user_id'        => self::id(),
					'display_name'   => array( 'type' => 'string' ),
					'email'          => array( 'type' => 'string' ),
					'capabilities'   => self::strings(),
					'authentication' => self::object(
						array(
							'method'     => array(
								'type' => 'string',
								'enum' => array( Caller::METHOD_COOKIE, Caller::METHOD_APPLICATION_PASSWORD, Caller::METHOD_WORDPRESS, Caller::METHOD_TOKEN ),
							),
							'scopes'     => self::scopes(),
							'expires_at' => self::nullable( self::timestamp() ),
							'client'     => self::nullable( self::ref( 'ClientRef' ) ),
							'connection' => self::nullable( array( 'type' => 'string' ) ),
						)
					),
				)
			),
			'Edition'                    => self::object( $edition_fields ),
			'EditionInput'               => array(
				'type'        => 'object',
				'description' => 'Edition fields. `id`, `language`, `locale` and `name` are required; the rest have defaults. The service validates every field and lists each problem in `details.errors`.',
				'required'    => array( 'id', 'language', 'locale', 'name' ),
				'properties'  => self::edition_input_fields( true ),
			),
			'EditionChanges'             => array(
				'type'        => 'object',
				'description' => 'Fields to change. The ID never changes.',
				'properties'  => self::edition_input_fields( false ),
			),
			'EditionList'                => self::page( '#/components/schemas/Edition' ),
			'EditionCreated'             => self::object(
				self::change_fields( 'create' ) + array(
					'edition' => self::ref( 'Edition' ),
				)
			),
			'EditionChanged'             => self::edition_changed(),
			'LaunchFacts'                => self::launch_facts(),
			'HideFacts'                  => self::hide_facts(),
			'ReorderRequest'             => array(
				'type'                 => 'object',
				'required'             => array( 'editions' ),
				'additionalProperties' => false,
				'properties'           => array(
					'editions' => array(
						'type'        => 'array',
						'description' => 'Every edition ID exactly once, in the new order.',
						'minItems'    => 1,
						'items'       => array( 'type' => 'string' ),
					),
					'dry_run'  => self::dry_run(),
				),
			),
			'EditionsReordered'          => self::object(
				self::change_fields( 'reorder' ) + array(
					'editions' => self::strings(),
				)
			),
			'EditionDeleted'             => self::object(
				self::change_fields( 'delete' ) + array(
					'edition'        => self::ref( 'Edition' ),
					'reassign_to'    => self::nullable( array( 'type' => 'string' ) ),
					'delete_content' => array( 'type' => 'boolean' ),
					'content'        => self::object(
						array(
							'posts' => array( 'type' => 'integer' ),
							'terms' => array( 'type' => 'integer' ),
						)
					),
					'moved'          => self::moved_items(),
					'trashed'        => self::moved_list( 'With `delete_content`: the posts sent to the trash. They leave their translations and move to the main language first, so restoring one gives an ordinary post in the main language.', 'True when the post was linked to translations.' ),
					'deleted_terms'  => self::moved_list( 'With `delete_content`: the categories, tags and other terms deleted.', 'True when the term was linked to translations.' ),
					'summary'        => self::summary_of_call(),
				)
			),
			'TranslationEntry'           => self::translation_entry(),
			'ContentMember'              => self::content_member(),
			'ContentItem'                => self::object( $content_item ),
			'ContentDetail'              => self::object(
				$content_item + array(
					'source_id'   => self::nullable( self::id() ),
					'origin'      => self::nullable(
						array(
							'type'        => 'string',
							'description' => 'Where the translation came from, written once when it was made: `human` (a person\'s copy or translation), `agent` (made through the segments workflow by an agent), `machine:<source id>` (made by a translation run) or `imported`. A person\'s copy no source has written into yet takes the origin of the first source that delivers text into it. Edits, updates and decisions never change it. Null for originals and objects outside a group.',
						)
					),
					'status'      => self::status(),
					'baseline'    => array(
						'description' => 'For a page or post translation: SiteChorus\'s record of the last time it was brought in line with its original (`BaselineRef`). Null when there is no such record, as for every Not checked yet translation, and for originals, terms and objects outside a group. Who first made the translation is `origin`, not the baseline\'s `source`.',
						'anyOf'       => array(
							self::ref( 'BaselineRef' ),
							array( 'type' => 'null' ),
						),
					),
					'members'     => array(
						'type'                 => 'object',
						'description'          => 'Every edition with its member, or a missing entry.',
						'additionalProperties' => self::ref( 'ContentMember' ),
					),
					'equivalents' => self::equivalents(),
				)
			),
			'ContentList'                => self::page( '#/components/schemas/ContentItem' ),
			'ContentUpdateRequest'       => array(
				'type'                 => 'object',
				'required'             => array( 'edition' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition' => array(
						'type'        => 'string',
						'description' => 'The edition the object is written in.',
						'pattern'     => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
					),
					'dry_run' => self::dry_run(),
				),
			),
			'EditionAssigned'            => self::with_new_slug(
				self::object(
					self::change_fields( 'assign_edition' ) + array(
						'object' => self::object(
							array(
								'kind' => array(
									'type' => 'string',
									'enum' => ObjectRef::KINDS,
								),
								'id'   => self::id(),
							)
						),
						'from'   => array(
							'type'        => 'string',
							'description' => 'The edition before.',
						),
						'to'     => array(
							'type'        => 'string',
							'description' => 'The edition after.',
						),
					)
				)
			),
			'Market'                     => self::market( false ),
			'MarketInput'                => self::market( true ),
			'MarketPageRequest'          => array(
				'type'                 => 'object',
				'required'             => array( 'edition', 'shown' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition' => array(
						'type'        => 'string',
						'description' => 'The market language: a language with market details, another one than the post\'s own.',
						'pattern'     => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
					),
					'shown'   => array(
						'type'        => 'boolean',
						'description' => '`false` leaves the original, and with it its whole group, out of the market language ("Leave out of German (Austria)"); `true` shows it there again.',
					),
					'dry_run' => self::dry_run(),
				),
			),
			'MarketPageChanged'          => self::object(
				self::change_fields( 'market_page' ) + array(
					'object'               => self::object(
						array(
							'kind' => array(
								'type' => 'string',
								'enum' => array( ObjectRef::POST ),
							),
							'id'   => self::id(),
						)
					),
					'edition'              => array(
						'type'        => 'string',
						'description' => 'The market language.',
					),
					'shown'                => array(
						'type'        => 'boolean',
						'description' => 'What was asked.',
					),
					'status'               => array(
						'type'        => 'string',
						'enum'        => array( TranslationState::STATUS_MARKET_PAGE, TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MISSING, TranslationState::STATUS_DRAFT, TranslationState::STATUS_UNKNOWN_BASELINE, TranslationState::STATUS_OUTDATED, TranslationState::STATUS_UP_TO_DATE ),
						'description' => 'The status in the market language afterwards (for a dry run, as it would be): the status of the language\'s own version when it has one (`draft` while that is not published), else `market_page` when the page is shown there, `left_untranslated` when it is left out, another page has its address there, or it is left untranslated for another reason, and `missing` when the language shows no market pages yet or no language it shows them from has a published version.',
					),
					'left_untranslated_by' => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( ...LeftUntranslated::REASONS, null ),
						'description' => 'For `status: "left_untranslated"`, why: `market_only`, `item`, `type` or `market`.',
					),
					'market_reason'        => self::market_reason(),
					'taken_by'             => self::taken_by(),
					'url'                  => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'uri',
						'description' => 'The market address while the language shows the page there, also while the language is hidden or its own version is not published yet; else null.',
					),
					'summary'              => array_merge( self::summary(), array( 'description' => 'What visitors get, on the dry run and the real call: "/at/impressum/ now leads to /impressum/." or "/at/impressum/ is a market page now." A second sentence follows while the language\'s own version is not published: "Its own version in German (Austria) is not published yet. Once it is, it is shown there instead."' ) ),
				)
			),
			'LeaveUntranslatedRequest'   => array(
				'type'                 => 'object',
				'required'             => array( 'edition', 'left' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition' => array(
						'type'        => 'string',
						'description' => 'The language it stays untranslated in, another one than the original\'s own.',
						'pattern'     => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
					),
					'left'    => array(
						'type'        => 'boolean',
						'description' => '`true` leaves it untranslated there on purpose; `false` takes that back, so it is missing again.',
					),
					'dry_run' => self::dry_run(),
				),
			),
			'LeftUntranslated'           => self::object(
				self::change_fields( 'leave_untranslated' ) + array(
					'object'               => self::object(
						array(
							'kind' => array(
								'type' => 'string',
								'enum' => ObjectRef::KINDS,
							),
							'id'   => self::id(),
						)
					),
					'edition'              => array(
						'type'        => 'string',
						'description' => 'The language.',
					),
					'left'                 => array(
						'type'        => 'boolean',
						'description' => 'What was asked.',
					),
					'status'               => array(
						'type'        => 'string',
						'enum'        => array( TranslationState::STATUS_MISSING, TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MARKET_PAGE, TranslationState::STATUS_DRAFT, TranslationState::STATUS_UNKNOWN_BASELINE, TranslationState::STATUS_OUTDATED, TranslationState::STATUS_UP_TO_DATE ),
						'description' => 'The status in the language afterwards (for a dry run, as it would be). A page a language shows as a market page is `market_page` there, marked or not.',
					),
					'left_untranslated_by' => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( ...LeftUntranslated::REASONS, null ),
						'description' => '`market_only` when the post is kept only in its own language (`POST /content/{kind}/{id}/role`), `item` when the item is marked, `type` when its post type or taxonomy is kept in its own language, `market` when a language that shows market pages does not show it (`market_reason` in `GET /content` says why), null when it is not left untranslated.',
					),
				)
			),
			'RoleRequest'                => array(
				'type'                 => 'object',
				'required'             => array( 'role' ),
				'additionalProperties' => false,
				'properties'           => array(
					'role'    => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( ...PostRoles::CHANGEABLE, null ),
						'description' => 'For a version made from another post: `adaptation` makes it an adapted version, which no run updates, `translation` a translation again. For a post without versions: `market_only` keeps it only in its own language, `null` ends that.',
					),
					'dry_run' => self::dry_run(),
				),
			),
			'RoleChanged'                => self::object(
				self::change_fields( 'change_role' ) + array(
					'object'        => self::ref( 'ObjectRef' ),
					'edition'       => array(
						'type'        => 'string',
						'description' => 'The post\'s language.',
					),
					'role'          => array( 'description' => 'Its role afterwards (for a dry run, as it would be). Null for a post without versions that is not kept only in its own language.' ) + self::role(),
					'previous_role' => array( 'description' => 'Its role until now.' ) + self::role(),
					'status'        => array( 'description' => 'For a version: its status, which a change of role never changes. Null for a post without versions.' ) + self::status(),
					'summary'       => self::summary_of_call(),
				)
			),
			'EquivalentsRequest'         => array(
				'type'                 => 'object',
				'description'          => 'Language ID → post ID. `null` removes the equivalent of that language; languages that are not named keep theirs. `dry_run` is the flag.',
				'properties'           => array(
					'dry_run' => self::dry_run(),
				),
				'additionalProperties' => array(
					'type'        => array( 'integer', 'null' ),
					'minimum'     => 1,
					'description' => 'A post of that language that is not a version of this one, or null.',
				),
			),
			'EquivalentsSet'             => self::object(
				self::change_fields( 'set_equivalents' ) + array(
					'object'      => self::ref( 'ObjectRef' ),
					'equivalents' => array(
						'type'                 => 'object',
						'description'          => 'Every equivalent the post has afterwards (for a dry run, would have): language ID → post ID.',
						'additionalProperties' => self::id(),
					),
					'linked_back' => array(
						'type'        => 'array',
						'description' => 'The posts that got this one as their equivalent in its language, because they had none there, each with the language it was named for.',
						'items'       => self::object(
							array(
								'object'  => self::ref( 'ObjectRef' ),
								'edition' => array( 'type' => 'string' ),
							)
						),
					),
					'summary'     => self::summary_of_call(),
				)
			),
			'CopyRequest'                => array(
				'type'                 => 'object',
				'required'             => array( 'edition' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition'          => array(
						'type'        => 'string',
						'description' => 'Edition to copy into.',
					),
					'method'           => array(
						'type'        => 'string',
						'enum'        => array( ContentController::METHOD_COPY, ContentController::METHOD_TRANSLATE ),
						'default'     => ContentController::METHOD_COPY,
						'description' => '`copy` (scope `write`) copies the post as it is; `translate` (scope `translate`) translates it with `source` as a one-post run.',
					),
					'role'             => array(
						'type'        => 'string',
						'enum'        => array( GroupMeta::ROLE_TRANSLATION, GroupMeta::ROLE_ADAPTATION ),
						'default'     => GroupMeta::ROLE_TRANSLATION,
						'description' => 'What a copy of a post is: a `translation`, or an adapted version (`adaptation`), whose text differs from its source on purpose and which no run updates; it starts from the version the language\'s market page shows, when there is one (`source_id` in the answer). Only for `method: "copy"` and posts.',
					),
					'source'           => array(
						'type'        => 'string',
						'description' => 'Translation source for `translate`, such as `wordpress-ai` or `manual`.',
					),
					'status'           => array(
						'type'        => 'string',
						'enum'        => PostCopier::STATUSES,
						'description' => 'Status of the new translation: a copy defaults to `draft`, a translation with a source to `publish` (by hand: always a draft). A translation is never more public than its original: the translation of a draft is a draft, of a pending post pending, of a private post private, of a scheduled post scheduled for the same moment, and the translation of a password-protected post asks for the same password.',
					),
					'confirm_estimate' => array(
						'type'        => 'string',
						'description' => 'Estimate ID from a dry run, confirming a `translate` with a paid source.',
					),
					'dry_run'          => self::dry_run(),
				),
			),
			'CopyResult'                 => self::copy_result(),
			'TermCopyResult'             => self::term_copy_result(),
			'TranslationCopied'          => array(
				'description' => 'The copy report: `CopyResult` for a post, `TermCopyResult` for a term.',
				'anyOf'       => array( self::ref( 'CopyResult' ), self::ref( 'TermCopyResult' ) ),
			),
			'LinkRequest'                => array(
				'type'                 => 'object',
				'required'             => array( 'members' ),
				'additionalProperties' => false,
				'properties'           => array(
					'members' => array(
						'type'        => 'array',
						'description' => 'Two or more posts of one post type, or terms of one taxonomy. An `edition` assigns the member to that edition first.',
						'minItems'    => 1,
						'items'       => array(
							'type'                 => 'object',
							'required'             => array( 'kind', 'id' ),
							'additionalProperties' => false,
							'properties'           => array(
								'kind'    => self::kind(),
								'id'      => self::id(),
								'edition' => array( 'type' => 'string' ),
							),
						),
					),
					'dry_run' => self::dry_run(),
				),
			),
			'LinkResult'                 => self::object(
				self::change_fields( 'link' ) + array(
					'group'       => self::nullable( array( 'type' => 'string' ) ),
					'new_group'   => array( 'type' => 'boolean' ),
					'members'     => array(
						'type'        => 'array',
						'description' => 'Every member of the group afterwards (for a dry run, as it would be), with its language and role.',
						'items'       => self::object(
							array(
								'kind'      => self::kind(),
								'id'        => self::id(),
								'type'      => self::listed_type(),
								'title'     => self::listed_title(),
								'edition'   => array( 'type' => 'string' ),
								'role'      => self::role(),
								'source_id' => self::nullable( self::id() ),
							)
						),
					),
					'assignments' => array(
						'type'        => 'array',
						'description' => 'Members moved to another language before they are linked. A moved member gets its address in the new language; nothing else changes its address.',
						'items'       => self::with_new_slug(
							self::object(
								array(
									'kind'  => self::kind(),
									'id'    => self::id(),
									'type'  => self::listed_type(),
									'title' => self::listed_title(),
									'from'  => array( 'type' => 'string' ),
									'to'    => array( 'type' => 'string' ),
								)
							)
						),
					),
					'summary'     => array_merge(
						self::summary(),
						array( 'description' => 'What the link did (for a dry run, would do), on the real call too: the members with their languages and the moves to another language first; that their texts and publication states stay as they are; that their addresses stay as they are, when no member moves (linking never changes a slug, and a move that would give two objects one address is refused); and for each page or post that joins as a published translation without a record of the version of its original it matches, that it is Not checked yet (`unknown_baseline`) until someone marks it as up to date, and that until then a change of the original does not mark it as outdated. A link that changes nothing says "Nothing would change." or "Nothing changed."' )
					),
				)
			),
			'UnlinkResult'               => self::object(
				self::change_fields( 'unlink' ) + array(
					'object'    => self::ref( 'ObjectRef' ),
					'group'     => array( 'type' => 'string' ),
					'dissolved' => array( 'type' => 'boolean' ),
					'original'  => self::nullable( self::ref( 'ObjectRef' ) ),
					'cleared'   => array(
						'type'  => 'array',
						'items' => self::ref( 'ObjectRef' ),
					),
					'updates'   => array(
						'type'  => 'array',
						'items' => self::object(
							array(
								'kind'      => self::kind(),
								'id'        => self::id(),
								'role'      => self::role(),
								'source_id' => self::nullable( self::id() ),
							)
						),
					),
					'summary'   => self::summary_of_call(),
				)
			),
			'Settings'                   => self::object(
				self::settings_fields() + array(
					'indexnow'       => self::indexnow_state(),
					'sources'        => array(
						'type'                 => 'object',
						'description'          => 'Settings per translation source ID: `monthly_cap` in the source\'s unit, for UnSpar `quality` (`economy` or `standard`), and `auto_update` (`{ on: true, by: <user ID>, since }`, absent when off). Change them with `PATCH /sources/{id}`.',
						'additionalProperties' => array(
							'type'       => 'object',
							'properties' => array(
								'monthly_cap' => array( 'type' => array( 'integer', 'null' ) ),
								'quality'     => array(
									'type' => 'string',
									'enum' => array( 'economy', 'standard' ),
								),
								'auto_update' => array(
									'type'       => 'object',
									'required'   => array( 'on', 'by', 'since' ),
									'properties' => array(
										'on'    => array( 'type' => 'boolean' ),
										'by'    => array( 'type' => 'integer' ),
										'since' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'translated_now' => self::object(
						array(
							'post_types' => self::strings(),
							'taxonomies' => self::strings(),
						)
					),
					'type_notes'     => array(
						'type'        => 'object',
						'description' => 'Read-only. What a translation does not get, one sentence by post type and by taxonomy, for the types that are not translated by default: WooCommerce\'s products, and the categories, tags, brands, attributes and other taxonomies only they use. Listed whether they are translated now or not; empty without WooCommerce. A change that makes such a type translatable repeats the sentence in its `summary`.',
						'required'    => array( 'post_types', 'taxonomies' ),
						'properties'  => array(
							'post_types' => array(
								'type'                 => 'object',
								'additionalProperties' => array( 'type' => 'string' ),
							),
							'taxonomies' => array(
								'type'                 => 'object',
								'additionalProperties' => array( 'type' => 'string' ),
							),
						),
						'examples'    => array(
							array(
								'post_types' => array( 'product' => 'WooCommerce products: a translation gets no price, stock, variations or gallery, so visitors cannot buy it.' ),
								'taxonomies' => array( 'product_cat' => 'WooCommerce product categories, tags, brands and attributes: a translation lists only translated products, which visitors cannot buy.' ),
							),
						),
					),
					'rule_sources'   => array(
						'type'        => 'object',
						'description' => 'Read-only. The rules in effect that came from the `wpml-config.xml` of the active theme, its parent or an active plugin, with the file and the theme or plugin that declared each: custom fields no list of the person names, post types and taxonomies while `translatable_post_types` or `translatable_taxonomies` is null, and option values translated as site texts. A person\'s own setting always wins, and file rules are never written into the settings.',
						'required'    => array( 'meta_keys', 'post_types', 'taxonomies', 'options' ),
						'properties'  => array(
							'meta_keys'  => self::rule_sources_map( array( 'translate', 'copy', 'ignore' ) ),
							'post_types' => self::rule_sources_map( array( 'translate' ) ),
							'taxonomies' => self::rule_sources_map( array( 'translate' ) ),
							'options'    => self::rule_sources_map( array( 'translate' ) ),
						),
						'examples'    => array(
							array(
								'meta_keys'  => array(
									'garden_shop_subtitle' => array(
										'rule'   => 'translate',
										'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
										'plugin' => 'Garden Shop Extras',
									),
								),
								'post_types' => array(),
								'taxonomies' => array(),
								'options'    => array(),
							),
						),
					),
					'bases_active'   => array(
						'type'        => 'boolean',
						'description' => 'Read-only. Whether translated bases have an effect: only with pretty permalinks (Settings → Permalinks). With plain permalinks bases are kept but do nothing.',
					),
					'bases_previous' => array(
						'type'                 => 'object',
						'description'          => 'Read-only. Earlier values of each translated base by edition ID, the front included, newest first, at most five per base. A request that uses one gets a 301 to the address with the current base. A value whose address something in that edition now has is dropped.',
						'additionalProperties' => self::bases_entry(
							array(
								'type'     => 'array',
								'items'    => array( 'type' => 'string' ),
								'maxItems' => Settings::PREVIOUS_BASES_LIMIT,
							)
						),
						'examples'             => array(
							array(
								'de' => array(
									'taxonomies' => array( 'category' => array( 'kategorie' ) ),
									'front'      => array( 'artikel' ),
								),
							),
						),
					),
					'bases_main'     => array_merge(
						self::bases_entry( self::strings() ),
						array(
							'type'        => 'object',
							'required'    => array( 'author', 'search', 'page', 'front' ),
							'description' => 'Read-only. The main language\'s words that each key of `bases` translates, in the shape of one edition\'s `bases_previous` entry, as Settings → Addresses shows them as placeholders: `taxonomies` and `post_types` by name (a post type lists its single and its archive word), `author`, `search` and `page`, each as `bases` takes them, without the front; and `front`, the fixed words at the start of the permalink structure, an empty list when the structure has none. With plain permalinks the words are the rewrite bases themselves.',
							'examples'    => array(
								array(
									'taxonomies' => array(
										'category' => array( 'category' ),
										'post_tag' => array( 'tag' ),
									),
									'post_types' => array( 'product' => array( 'product', 'products' ) ),
									'author'     => array( 'author' ),
									'search'     => array( 'search' ),
									'page'       => array( 'page' ),
									'front'      => array( 'thema' ),
								),
							),
						)
					),
				)
			),
			'SettingsChanges'            => array(
				'type'        => 'object',
				'description' => 'Settings to change. `null` for a type list means the default: every public type.',
				'properties'  => self::settings_fields() + array(
					'indexnow' => array(
						'type'                 => 'object',
						'description'          => 'Turn on or off telling search engines about new and changed pages through IndexNow. Only `enabled` can be changed; any other key is refused with `sitechorus_invalid_setting` at the field `indexnow`. Turning it on makes the key the first time; turning it off empties what waits to be sent and keeps the key.',
						'required'             => array( 'enabled' ),
						'additionalProperties' => false,
						'properties'           => array(
							'enabled' => array( 'type' => 'boolean' ),
						),
						'examples'             => array( array( 'enabled' => true ) ),
					),
					'dry_run'  => self::dry_run(),
				),
			),
			'SettingsChanged'            => self::object(
				self::change_fields( 'update_settings' ) + array(
					'fields'        => self::strings(),
					'notes_changed' => self::described(
						self::strings(),
						'The languages whose sources get other instructions from this change, by edition ID in display order: other lines of their translation notes, or other glossary entries for a pair of languages pages are translated between. Each pair from the main edition into another edition counts, and each pair from another edition into any edition, the main one included, that has translations, so the main edition is named too when a change reaches pages translated into it. The same on the dry run and the real call; empty when the change touches no language\'s instructions. On the real call, each of them with translations SiteChorus tracks gets the offer to translate again the translations of the originals whose pair changed (`notes_changed` under Needs attention of `GET /status`); a second change before the offer is taken joins them.'
					),
					'settings'      => self::ref( 'Settings' ),
					'summary'       => self::described(
						self::summary_of_call(),
						'On both calls: first what changed, in the words Activity uses ("Changed the translation notes.", "Nothing changed."; on a dry run "Would change the translation notes." or "Nothing would change."). A change of `translation_notes` or `glossary` then says what it leads to: "From now on, English and French pages are translated with the new instructions. SiteChorus offers to translate their 415 pages again under Needs attention." (on a dry run "From now on, English and French pages would be translated with the new instructions, and SiteChorus would offer to translate their 415 pages again."; a language without pages to translate again gets only the first half), or "No language\'s translation instructions change.". Then the sentences of fields that have their own: IndexNow turned on or off ("SiteChorus now tells search engines about new and changed pages (IndexNow)."), followed, when it is on, by the sentence of a site that discourages search engines, of plain permalinks or of another plugin that already sends; and an `x_default` that names a hidden language ("English is hidden. Pages get no x-default link until English goes live.").'
					),
				)
			),
			'ActivityEntry'              => self::object(
				array(
					'id'         => array( 'type' => 'string' ),
					'created_at' => self::timestamp(),
					'action'     => array( 'type' => 'string' ),
					'kind'       => array(
						'type'        => 'string',
						'enum'        => array_merge( array_keys( ActivityLog::KINDS ), array( 'other' ) ),
						'description' => 'The group of the action, as the `kind` filter uses it.',
					),
					'object'     => self::nullable( self::ref( 'ObjectRef' ) ),
					'edition'    => array( 'type' => 'string' ),
					'group'      => array( 'type' => 'string' ),
					'user_id'    => array( 'type' => 'integer' ),
					'channel'    => array( 'type' => 'string' ),
					'client'     => array( 'type' => 'string' ),
					'connection' => array( 'type' => 'string' ),
					'message'    => array( 'type' => 'string' ),
					'details'    => array( 'type' => 'object' ),
				)
			),
			'ActivityList'               => self::page( '#/components/schemas/ActivityEntry' ),
			'ClientRef'                  => self::object(
				array(
					'id'   => array( 'type' => 'string' ),
					'name' => array( 'type' => 'string' ),
				)
			),
			'Connection'                 => self::connection(),
			'ConnectionList'             => self::page( '#/components/schemas/Connection' ),
			'ConnectionEnded'            => self::object(
				self::change_fields( 'disconnect' ) + array(
					'connection' => self::ref( 'Connection' ),
					'summary'    => self::summary_of_call(),
				)
			),
			'PersonalAccessTokenRequest' => array(
				'type'                 => 'object',
				'required'             => array( 'name', 'scopes' ),
				'additionalProperties' => false,
				'properties'           => array(
					'name'            => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 100,
						'description' => 'A name to recognise the token by, such as "Deploy script".',
					),
					'scopes'          => array(
						'type'        => 'array',
						'minItems'    => 1,
						'items'       => array(
							'type' => 'string',
							'enum' => Scope::names(),
						),
						'description' => 'At most the scopes you may grant yourself.',
					),
					'expires_in_days' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Lifetimes::PERSONAL_MAX_DAYS,
						'default' => Lifetimes::PERSONAL_DEFAULT_DAYS,
					),
				),
			),
			'PersonalAccessTokenCreated' => self::object(
				array(
					'token'      => array(
						'type'        => 'string',
						'description' => 'The token, `sc_pat_...`. Shown in this response only.',
					),
					'token_type' => array(
						'type' => 'string',
						'enum' => array( 'Bearer' ),
					),
					'connection' => self::ref( 'Connection' ),
				)
			),
			'OAuthClient'                => self::object(
				array(
					'id'             => array( 'type' => 'string' ),
					'name'           => array( 'type' => 'string' ),
					'builtin'        => array( 'type' => 'boolean' ),
					'redirect_uris'  => self::strings(),
					'grant_types'    => self::strings(),
					'created_at'     => self::nullable( self::timestamp() ),
					'first_login_at' => self::nullable( self::timestamp() ),
					'connections'    => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				)
			),
			'ClientList'                 => self::page( '#/components/schemas/OAuthClient' ),
			'ClientRemoved'              => self::object(
				self::change_fields( 'remove_client' ) + array(
					'client'            => self::ref( 'OAuthClient' ),
					'ended_connections' => self::strings(),
					'summary'           => self::summary_of_call(),
				)
			),
		) + self::sync() + self::oauth() + array(
			'OpenApiDocument' => array(
				'type'     => 'object',
				'required' => array( 'openapi', 'info', 'paths' ),
			),
		);
	}

	/**
	 * Schemas of the agent workflow: segments, sync and coverage.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function sync(): array {
		$text          = array( 'type' => 'string' );
		$nullable_text = array( 'type' => array( 'string', 'null' ) );
		$sync_status   = array(
			'type'        => 'string',
			'enum'        => array( SyncState::STATUS_MISSING, SyncState::STATUS_DRAFT, SyncState::STATUS_UNKNOWN_BASELINE, SyncState::STATUS_OUTDATED, SyncState::STATUS_UP_TO_DATE ),
			'description' => 'Display status of the translation: the first of `missing`, `draft`, `unknown_baseline` (Not checked yet), `outdated`, `up_to_date` that applies. A term translation is `up_to_date` once it exists: terms have no versions to compare, so only page and post translations are ever Not checked yet.',
		);
		$needs_update  = array(
			'type'        => 'boolean',
			'description' => 'Whether work is outstanding, independent of publication.',
		);
		$part_keys     = array(
			'type'  => 'array',
			'items' => $text,
		);
		$change_item   = array(
			'type'       => 'object',
			'required'   => array( 'key', 'kind' ),
			'properties' => array(
				'key'             => $text,
				'kind'            => $text,
				'target'          => $nullable_text,
				'before'          => $nullable_text,
				'after'           => $nullable_text,
				'text'            => $nullable_text,
				'never_delivered' => array( 'type' => 'boolean' ),
				'failed'          => array(
					'type'        => 'boolean',
					'description' => 'Present and true when the latest run for this translation could not translate the part (its failed item\'s `error.details.parts`): the part is outstanding because the run failed, not because the original changed. Retry the run\'s failed items.',
				),
			),
		);
		$change_list   = array(
			'type'  => 'array',
			'items' => $change_item,
		);
		$common        = array(
			'source_id'    => self::id(),
			'edition'      => $text,
			'status'       => $sync_status,
			'needs_update' => $needs_update,
			'translation'  => self::ref( 'ContentDetail' ),
		);
		$per_part      = array(
			'key'       => $text,
			'code'      => array(
				'type'        => 'string',
				'description' => 'A full code of the error catalogue.',
			),
			'message'   => $text,
			'next_step' => self::ref( 'NextStep' ),
		);
		$counts        = array(
			'total'              => 'Items: the originals and unlinked objects of other editions.',
			'up_to_date'         => 'Translations that are published and answer their original as it is now.',
			'outdated'           => 'Published translations with work outstanding.',
			'missing'            => 'Items without a translation in the edition, except those left untranslated on purpose.',
			'draft'              => 'Translations that are not published.',
			'unknown_baseline'   => 'Page and post translations not checked yet (linked by hand, imported, or copied before tracking). A term translation is never Not checked yet: it counts as `up_to_date` once it exists.',
			'left_untranslated'  => 'Items without a translation that are left untranslated in the edition on purpose: the item is marked, or its type is kept in its own language, or a language that shows market pages does not show it there (`market_reason` in `GET /content` says why). They add nothing to `words_to_translate`.',
			'market_pages'       => 'Items without a version in the edition that it shows as market pages (`content_policy: "market_pages"`): pages and posts, and in the `kind: "term"` rows the categories, tags and other terms whose archives it shows; 0 in other editions. They add nothing to `words_to_translate`. `up_to_date + outdated + missing + draft + unknown_baseline + left_untranslated + market_pages = total`.',
			'needs_update'       => 'Translations with work outstanding, drafts included. Adapted versions (role `adaptation`) are not among them, as no run updates one; `outdated` counts them.',
			'conflicts'          => 'Translations with at least one decision waiting for a person. Adapted versions have none.',
			'words_to_translate' => 'Words of the missing items plus `words_outdated`. The words of a missing item are the words a new translation of it sends, counted as a run\'s estimate counts them (its parts and its slug), so the same selection gives the same number in `POST /jobs/estimate`.',
			'words_outdated'     => 'Words in changed and new parts of existing translations, not counting parts edited by hand and adapted versions.',
		);
		$row           = array(
			'edition' => $text,
			'kind'    => self::kind(),
			'type'    => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Post type or taxonomy with `by=type`; null with `by=edition`.',
			),
		);

		foreach ( $counts as $name => $description ) {
			$row[ $name ] = array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => $description,
			);
		}

		$report = self::object(
			array(
				'edition'            => $text,
				'source_id'          => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'The post the translation tracks.',
				),
				'translation_id'     => self::nullable( self::id() ),
				'status'             => $sync_status,
				'needs_update'       => $needs_update,
				'change_set'         => self::object(
					array(
						'changed' => $change_list,
						'added'   => $change_list,
						'moved'   => $change_list,
						'removed' => $change_list,
						'markup'  => self::markup_changes(),
					)
				) + array( 'description' => 'What changed in the original since the version the translation answers. Empty without a baseline: then nothing is compared, so an empty change set does not mean the texts match.' ),
				'conflicts'          => array(
					'type'        => 'array',
					'description' => 'Decisions: parts edited by hand whose original changed or was removed. An adapted version lists them too, so that one part can be kept, rewritten or translated; nothing waits for them there, as no update writes it.',
					'items'       => self::ref( 'Decision' ),
				),
				'baseline'           => array(
					'description' => 'The record of the last time the translation was brought in line with its original (`BaselineRef`). Null means that SiteChorus has no such record: then `change_set` is empty and `diff` is null because there is nothing to compare against, not because the texts match. Every Not checked yet translation (`unknown_baseline`) is like this.',
					'anyOf'       => array(
						self::ref( 'BaselineRef' ),
						array( 'type' => 'null' ),
					),
				),
				'pending_update'     => array(
					'description' => 'An update waiting to be applied: a run with a translation source updated a published translation in an edition whose `update_rule` is `draft` ("Save updates as drafts"), so visitors keep seeing the current text until a person applies the update or discards it (`POST …/sync` with `pending`). `parts` counts the parts it changes, and `texts` has one entry per part with the prepared translation, so it can be read before it is applied. Null means that no update is waiting right now; it does not say whether a run ever translated the post (`GET /jobs` and `GET /activity` show past runs).',
					'anyOf'       => array(
						array(
							'type'       => 'object',
							'required'   => array( 'id', 'created_at', 'source', 'parts', 'texts' ),
							'properties' => array(
								'id'         => $text,
								'created_at' => self::timestamp(),
								'source'     => $text,
								'by'         => array( 'type' => 'object' ),
								'parts'      => array(
									'type'        => 'integer',
									'minimum'     => 0,
									'description' => 'How many parts the update changes: the number of entries in `texts`.',
								),
								'texts'      => array(
									'type'        => 'array',
									'description' => 'One entry per part the update changes, in the original\'s order.',
									'items'       => array(
										'type'       => 'object',
										'required'   => array( 'key', 'text', 'current' ),
										'properties' => array(
											'key'     => array(
												'type' => 'string',
												'description' => 'The part\'s key in the original, as in `GET …/segments`.',
											),
											'text'    => array(
												'type' => 'string',
												'description' => 'The prepared translation: the text the translation gets when the update is applied.',
											),
											'current' => array(
												'type' => array( 'string', 'null' ),
												'description' => 'The translation\'s text of this part now; null for a part it does not have yet.',
											),
										),
									),
								),
							),
						),
						array( 'type' => 'null' ),
					),
				),
				'words_to_translate' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'diff'               => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'A unified text diff of the original since the versions the translation answers, for terminals; `""` when no text changed (`change_set.markup` lists what changed outside the texts). Null without a baseline, because nothing is compared.',
				),
			)
		);

		return array(
			'NextStep'             => array(
				'type'        => 'object',
				'required'    => array( 'text', 'docs' ),
				'description' => 'What to do next, with the real IDs of the request filled in. `text` and `docs` are always there.',
				'properties'  => array(
					'text'   => array(
						'type'        => 'string',
						'description' => 'One sentence in the imperative.',
					),
					'cli'    => array(
						'type'        => 'string',
						'description' => 'A complete command of the `sitechorus` command-line tool (not WP-CLI), such as `sitechorus jobs list`.',
					),
					'wp_cli' => array(
						'type'        => 'string',
						'description' => 'The same command of WP-CLI, such as `wp sitechorus jobs list`, where WP-CLI has it. Absent when only the `sitechorus` tool has the command (`login`, `content list`). Alone, without `cli`, where only a command in the server\'s own process helps, such as `wp sitechorus seo check --again` while the site\'s background tasks are not ready.',
					),
					'api'    => array(
						'type'        => 'object',
						'required'    => array( 'method', 'path' ),
						'description' => 'The route to call next, relative to the API root.',
						'properties'  => array(
							'method' => $text,
							'path'   => $text,
						),
					),
					'docs'   => array(
						'type'        => 'string',
						'description' => 'Where the code is explained.',
					),
					'link'   => array(
						'type'        => 'object',
						'required'    => array( 'label', 'url' ),
						'description' => 'Failed run items, and the findings and a failed run of the SEO check only: the wp-admin screen where a person takes the step, such as the source\'s settings after a refusal (`details.reason` `refused`), side by side, a page\'s edit screen or the Search engines screen, or a docs page when the step is outside wp-admin.',
						'properties'  => array(
							'label' => $text,
							'url'   => $text,
						),
					),
				),
			),
			'SuccessNextStep'      => array(
				'type'        => 'object',
				'required'    => array( 'text' ),
				'description' => 'What to do next after an answer that succeeded but leaves something the person should know, such as a new translation that visitors do not see yet. It has the fields of an error\'s `next_step` without `docs`: `text` always, and `cli`, `wp_cli` and `api` only where they apply; `cli` may hold a placeholder in angle brackets, such as `<text>`, for a value the person still has to write. `text` is in the language of the answer\'s other sentences, like `summary`. Tell the person before you follow it.',
				'properties'  => array(
					'text'   => array(
						'type'        => 'string',
						'description' => 'A fact, then what to do.',
					),
					'cli'    => array(
						'type'        => 'string',
						'description' => 'A complete command of the `sitechorus` command-line tool, such as `sitechorus strings scan`. A value the person still has to write appears as a placeholder in angle brackets, such as `<text>`, and `text` says what goes there.',
					),
					'wp_cli' => array(
						'type'        => 'string',
						'description' => 'The same command of WP-CLI, such as `wp sitechorus strings scan`, where WP-CLI has it.',
					),
					'api'    => array(
						'type'        => 'object',
						'required'    => array( 'method', 'path' ),
						'description' => 'The route to call next, relative to the API root.',
						'properties'  => array(
							'method' => $text,
							'path'   => $text,
						),
					),
				),
			),
			'SegmentsBatch'        => self::segments_batch(),
			'SegmentsApplyRequest' => array(
				'type'        => 'object',
				'required'    => array( 'batch_id', 'segments' ),
				'description' => 'Translated parts. Other fields are ignored, so a fetched batch can be sent back with its texts translated.',
				'properties'  => array(
					'batch_id'           => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => '`batch_id` of the batch the parts were fetched in; the same for every request of one batch.',
					),
					'source_fingerprint' => array(
						'type'        => array( 'string', 'null' ),
						'description' => '`source_fingerprint` of the batch. Removed and moved parts and changes outside the texts are applied only when it names the original as it is now.',
					),
					'segments'           => array(
						'type'        => 'array',
						'maxItems'    => SegmentPages::LIMIT_MAX,
						'description' => 'At most 200 parts; may be empty for an update that only removes or moves parts. A translation keeps its address once it exists: a `slug` part sent for an existing page or post translation (a batch fetched before it existed has one) is ignored, so it is in neither `applied`, `skipped` nor `rejected` of the answer.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'key', 'hash', 'text' ),
							'properties' => array(
								'key'         => array(
									'type'        => 'string',
									'description' => 'The part\'s `key` from the batch.',
								),
								'hash'        => array(
									'type'        => 'string',
									'description' => 'The part\'s `hash` from the batch: the version of the original that was translated.',
								),
								'text'        => array(
									'type'        => 'string',
									'description' => 'The translation, with every `<n>…</n>` and `<n/>` placeholder of the original exactly once and properly nested, at most `context.max_length` characters.',
								),
								'target_hash' => array(
									'type'        => array( 'string', 'null' ),
									'description' => 'The part\'s `target_hash` from the batch. When sent, the part is applied only if the translation\'s text is still the one fetched.',
								),
							),
						),
					),
					'status'             => array(
						'type'        => 'string',
						'enum'        => array( 'draft', 'publish' ),
						'description' => 'Status of the translation afterwards. A new translation is a draft unless `publish` (the answer\'s `next_step` says so when the original is published); it is saved as a draft first and gets `publish` only once every part sent is written, so with a refused part, or with `html_removed`, it stays a draft (a text that was written but reads back as more than one part, `sitechorus_part_not_kept`, does not hold it back). Sending the same parts again with `publish` publishes such a draft. Publishing needs the post type\'s publish permission. Never more public than the original: the parts of a draft give a draft. A translation keeps the original\'s password: a new one gets it, and an existing one without a password of its own gets it when it becomes scheduled or published.',
					),
					'edited_by_hand'     => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'The texts are a person\'s own: they are locked (edited by hand), and locked parts may be overwritten. A person in their browser (cookie and REST nonce) is recorded as `manual`; every other caller, a token included, as `agent`.',
					),
					'dry_run'            => self::dry_run(),
				),
			),
			'SegmentsApplied'      => array(
				'type'       => 'object',
				'required'   => array_merge( array( 'action', 'dry_run', 'changed', 'created', 'applied', 'skipped', 'rejected', 'structure', 'structure_changes', 'html_removed', 'summary', 'next_step' ), array_keys( $common ) ),
				'properties' => self::change_fields( 'apply_segments' ) + array(
					'created'           => array(
						'type'        => 'boolean',
						'description' => 'Whether the translation was (or for a dry run would be) created.',
					),
					'applied'           => array(
						'type'        => 'array',
						'description' => 'Keys of the parts applied.',
						'items'       => $text,
					),
					'skipped'           => array(
						'type'        => 'array',
						'description' => 'Parts edited by hand, kept with their current text. Settle them as decisions instead.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'key', 'code', 'text' ),
							'properties' => $per_part + array( 'text' => $nullable_text ),
						),
					),
					'rejected'          => array(
						'type'        => 'array',
						'description' => 'Parts not applied, each with a full catalogue code (`sitechorus_source_changed`, `sitechorus_placeholder_mismatch`, `sitechorus_text_too_long`, `sitechorus_target_changed`, `sitechorus_unknown_segment`) and details such as `current_hash`, `problems` or `max_length` beside it.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'key', 'code', 'message' ),
							'properties' => $per_part,
						),
					),
					'structure'         => array(
						'type'        => 'string',
						'enum'        => array( Sync::STRUCTURE_APPLIED, Sync::STRUCTURE_PENDING, Sync::STRUCTURE_STALE, Sync::STRUCTURE_NONE ),
						'description' => 'Removed and moved parts of the original, and what changed outside its texts: `applied` (the fingerprint matched; `structure_changes` counts them), `pending` (no fingerprint was sent and there are some), `stale` (the fingerprint is of another version), `none`.',
					),
					'structure_changes' => self::object(
						array(
							'removed' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'moved'   => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'markup'  => array(
								'type'        => 'integer',
								'minimum'     => 0,
								'description' => 'Changes outside the texts that were carried over, such as to a code block, an image or a heading\'s level.',
							),
						)
					),
					'html_removed'      => self::html_removed( 'the parts in `rejected` do not name, such as an `<iframe>` between two paragraphs. `POST /content/{kind}/{id}/sync` by someone who may publish any HTML puts it back. Also set when parts or `publish` are sent for a draft that still lacks it, which then gets the parts, stays a draft and has `structure` `pending`' ),
				) + array_merge(
					$common,
					array(
						'translation' => self::nullable( self::ref( 'ContentDetail' ) ),
						'summary'     => array(
							'type'        => 'array',
							'description' => 'What the parts did (for a dry run, would do), on the real call too: the new translation and its status, and the parts applied, kept, rejected, removed and moved, and the changes outside the texts carried over. Such as "Created a published German translation of "Contact".", "Applied 12 parts.", "Rejected 1 part; see rejected for why."; a dry run says "Create …", "Apply …". A new translation that the original\'s status capped is named with that status ("… Its status is "Private", like its original.").',
							'items'       => array( 'type' => 'string' ),
						),
						'next_step'   => self::success_next_step( 'Set when the parts create a translation of a published original as a draft because the request named no `status`: visitors do not see drafts, and sending the same parts again with `status: "publish"` publishes it (`api` names this route). With `html_removed`, that someone who may publish any HTML has to update the translation first (`api` names that route). Null otherwise, also when the request named `draft`, for an existing translation and for a term, which has no drafts.' ),
					)
				),
			),
			'Decision'             => self::object(
				array(
					'key'         => array(
						'type'        => 'string',
						'description' => 'The key to settle it with; `removed/<key>` for a part removed from the original.',
					),
					'reason'      => array(
						'type' => 'string',
						'enum' => array( PartState::DECISION_CHANGED, PartState::DECISION_REMOVED_BY_HAND, PartState::DECISION_REMOVED_IN_ORIGINAL ),
					),
					'kind'        => $text,
					'lock'        => array(
						'type' => array( 'string', 'null' ),
						'enum' => array( PartState::LOCK_EDITED, PartState::LOCK_REMOVED, null ),
					),
					'locked_at'   => self::nullable( self::timestamp() ),
					'before'      => $nullable_text,
					'after'       => $nullable_text,
					'translation' => $nullable_text,
					'target'      => $nullable_text,
				)
			),
			'BaselineRef'          => self::baseline_ref(),
			'SyncReport'           => $report,
			'SyncResult'           => array(
				'description' => 'With `edition`, one report; without it, the reports of every edition.',
				'anyOf'       => array(
					self::ref( 'SyncReport' ),
					self::object(
						array(
							'source_id' => self::id(),
							'editions'  => array(
								'type'  => 'array',
								'items' => self::ref( 'SyncReport' ),
							),
						)
					),
				),
			),
			'MarkUpToDateRequest'  => array(
				'type'                 => 'object',
				'required'             => array( 'edition' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition' => array(
						'type'        => 'string',
						'description' => 'The edition of the translation.',
					),
					'dry_run' => self::dry_run(),
				),
			),
			'SyncChanged'          => array(
				'type'       => 'object',
				'required'   => array_merge( array( 'action', 'dry_run', 'changed' ), array_keys( $common ), array( 'recorded', 'next_change', 'same_as_original', 'summary' ) ),
				'properties' => self::change_fields( 'mark_up_to_date' ) + $common + array(
					'recorded'         => array(
						'type'        => 'object',
						'description' => 'What marking as up to date records: the translation now counts as matching this version of the original, for every part. The translation\'s text does not change. For a dry run, what would be recorded.',
						'required'    => array( 'baseline', 'source_fingerprint', 'original_modified_at', 'original_revision' ),
						'properties'  => array(
							'baseline'             => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'ID of the record written; null for a dry run.',
							),
							'source_fingerprint'   => array(
								'type'        => 'string',
								'description' => 'The original\'s parts as they are now, as `GET …/segments` reports them.',
							),
							'original_modified_at' => self::nullable( self::timestamp() ),
							'original_revision'    => array(
								'type'        => array( 'integer', 'null' ),
								'description' => 'ID of the original\'s latest WordPress revision, which holds its current text; null when WordPress keeps no revisions of it.',
							),
						),
					),
					'next_change'      => array(
						'type'        => 'string',
						'description' => 'What happens when the original changes later: the translation shows as outdated again, with the parts that changed. Marking as up to date never stops the tracking.',
					),
					'same_as_original' => array(
						'type'        => 'object',
						'description' => 'The translation\'s parts whose text is still exactly the text of one of the original\'s parts, after trimming each text and collapsing runs of white space, and has at least ' . SameAsOriginal::MIN_WORDS . ' words (a word is a run of letters). So numbers, names and short terms do not count, and neither does the address. Between two variants of one language, such as `de` and `de-AT`, nothing counts. The mark goes ahead all the same and never changes these parts. Always present; `{"count": 0, "parts": []}` when none counts.',
						'required'    => array( 'count', 'parts' ),
						'properties'  => array(
							'count' => array(
								'type'        => 'integer',
								'minimum'     => 0,
								'description' => 'How many parts still have the original\'s text.',
							),
							'parts' => array(
								'type'        => 'array',
								'maxItems'    => SameAsOriginal::LISTED,
								'description' => 'The first ' . SameAsOriginal::LISTED . ' of them, in the translation\'s order.',
								'items'       => array(
									'type'       => 'object',
									'required'   => array( 'key', 'text' ),
									'properties' => array(
										'key'  => array(
											'type'        => 'string',
											'description' => 'The key of the translation\'s part, which `GET …/sync` reports as a part\'s `target`.',
										),
										'text' => array(
											'type'        => 'string',
											'description' => 'Its text as compared, with markers such as `<1>` and `</1>`.',
										),
									),
								),
							),
						),
					),
					'summary'          => array_merge( self::summary(), array( 'description' => 'When `same_as_original` counts any part, first a sentence that says how many and quotes the first, shortened to 60 characters. Then what was done (for a dry run, what would be done), then `next_change`.' ) ),
				),
			),
			'ConflictResolution'   => array(
				'type'                 => 'object',
				'required'             => array( 'edition', 'key', 'resolution' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition'          => array(
						'type'        => 'string',
						'description' => 'The edition of the translation.',
					),
					'key'              => array(
						'type'        => 'string',
						'description' => 'The decision\'s key.',
					),
					'resolution'       => array(
						'type'        => 'string',
						'enum'        => Conflicts::RESOLUTIONS,
						'description' => '`keep` the text edited by hand, save a new `text` as the person\'s own, or `take` a new translation of exactly this part from `source` (a part removed from the original is removed).',
					),
					'text'             => array(
						'type'        => 'string',
						'description' => 'The new text for `text`, with the original\'s placeholders.',
					),
					'source'           => array(
						'type'        => 'string',
						'description' => 'Translation source for `take`; defaults to the source that last updated the translation, and is required when that was a person or an agent.',
					),
					'confirm_estimate' => array(
						'type'        => 'string',
						'description' => 'Estimate ID from a dry run, confirming a `take` with a paid source.',
					),
					'source_options'   => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'quality' => array(
								'type'        => 'string',
								'enum'        => array( 'economy', 'standard' ),
								'description' => 'UnSpar only: `economy` (one pass) or `standard` (adds a review pass). Without it, the quality of the UnSpar card is used.',
							),
						),
						'description'          => 'For `take`: options of the source for the one-part run, checked by the source as `POST /jobs` checks them and part of the estimate\'s binding. Sources that take no options refuse any with 400 `sitechorus_invalid_parameter`.',
					),
					'dry_run'          => self::dry_run(),
				),
			),
			'ConflictResolved'     => array(
				'type'       => 'object',
				'required'   => array_merge( array( 'action', 'dry_run', 'changed', 'key', 'resolution', 'conflicts', 'part_state', 'locked', 'next_change', 'summary' ), array_keys( $common ) ),
				'properties' => self::change_fields( 'resolve_conflict' ) + array_merge(
					$common,
					array(
						'status'       => array_merge( $sync_status, array( 'description' => 'Display status of the translation after the decision (for a dry run, as it would be): `up_to_date` when nothing else is left, `outdated` while another decision is open or other parts of the original changed, `draft` for a translation that is not published.' ) ),
						'needs_update' => array_merge( $needs_update, array( 'description' => 'Whether work is outstanding after the decision (for a dry run, as it would be), independent of publication.' ) ),
					)
				) + array(
					'key'         => $text,
					'resolution'  => array(
						'type' => 'string',
						'enum' => Conflicts::RESOLUTIONS,
					),
					'conflicts'   => array(
						'type'        => 'array',
						'description' => 'The decisions still open after this one (for a dry run, the ones that would stay open).',
						'items'       => self::ref( 'Decision' ),
					),
					'part_state'  => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( PartState::UNCHANGED, PartState::MOVED, PartState::CHANGED, PartState::ADDED, PartState::REMOVED, PartState::UNKNOWN, null ),
						'description' => 'The part against the original afterwards: `unchanged` when the translation answers the original\'s current version. Null for a part the original no longer has, which leaves the tracking. For a dry run, what it would be.',
					),
					'locked'      => array(
						'type'        => 'boolean',
						'description' => 'Whether the part stays locked as edited by hand, so that no update replaces it. `keep` and `text` leave it locked; a part the original no longer has is not locked.',
					),
					'next_change' => array(
						'type'        => 'string',
						'description' => 'What happens to this part the next time the original changes: a locked part needs a decision again; a part the original no longer has is left alone.',
					),
					'summary'     => array_merge( self::summary(), array( 'description' => 'What was done (for a dry run, what would be done), where the translation then stands, then `next_change`.' ) ),
				),
			),
			'SyncRequest'          => array(
				'type'                 => 'object',
				'required'             => array( 'edition' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition'          => array(
						'type'        => 'string',
						'description' => 'The edition of the translation.',
					),
					'pending'          => array(
						'type'        => 'string',
						'enum'        => array( TranslationActions::PENDING_APPLY, TranslationActions::PENDING_DISCARD ),
						'description' => '`apply` or `discard` the update waiting under "Save updates as drafts". Without it, the translation is updated now with `source`.',
					),
					'source'           => array(
						'type'        => 'string',
						'description' => 'Translation source for an update now; defaults to the source that last updated the translation, and is required when that was a person or an agent.',
					),
					'confirm_estimate' => array(
						'type'        => 'string',
						'description' => 'Estimate ID from a dry run, confirming an update with a paid source.',
					),
					'dry_run'          => self::dry_run(),
				),
			),
			'PendingHandled'       => array(
				'type'       => 'object',
				'required'   => array_merge( array( 'action', 'dry_run', 'changed', 'pending' ), array_keys( $common ) ),
				'properties' => self::change_fields( 'apply_pending', 'discard_pending' ) + $common + array(
					'pending' => array(
						'type' => 'string',
						'enum' => array( TranslationActions::PENDING_APPLY, TranslationActions::PENDING_DISCARD ),
					),
					'summary' => self::summary(),
				),
			),
			'CoverageRow'          => self::object( $row ),
			'Coverage'             => self::object(
				array(
					'by'      => array(
						'type' => 'string',
						'enum' => Coverage::GROUPINGS,
					),
					'items'   => array(
						'type'        => 'array',
						'description' => 'One row per language and kind (`kind: "post"` for pages and posts, `kind: "term"` for categories and tags), with `by=type` one per post type and taxonomy. Adding the rows of one language together loses that split.',
						'items'       => self::ref( 'CoverageRow' ),
					),
					'counted' => self::object(
						array(
							'post_types' => self::described( self::strings(), 'The post types whose published originals the `post` rows count: every translatable post type that counts as content, so no site parts (templates, template parts, synced patterns, navigation menus).' ),
							'taxonomies' => self::described( self::strings(), 'The taxonomies whose terms the `term` rows count: every translatable taxonomy.' ),
							'sentence'   => array(
								'type'        => 'string',
								'description' => 'The same rule in a few words in the site\'s language, naming the site\'s own types, such as "Counts published pages, posts and products, and categories and tags, in rows of their own. Site parts such as templates and menus, and unpublished originals, are not counted. The content list shows them."',
							),
						)
					) + array( 'description' => 'What the rows count. They count the published originals of these types, and in each language the unlinked items of the other languages; they leave out site parts, unpublished originals and, in a language\'s own rows, the unlinked items written in that language. `GET /content` lists all of those, so its counts can be larger.' ),
					'media'   => array(
						'type'        => 'array',
						'description' => 'The images per language other than the main one, a list of its own (never rows of `items`, whose totals are added up per language). `images` counts the images whose own texts (alt text, caption, title, description) the counted content shows in that language, by the rule runs follow: for an original without a translation there, the images it shows; for one with a translation, the images both show; each image once. `missing` counts those that lack, in that language, a text the main language has: a run of everything missing, or the selection `{ "media": { "filter": { "edition": "<id>", "status": "missing" } } }`, fills them. Images are counted, not their words; an estimate names their words in `outside_coverage`. Read from the lists cached with the word counts, so a post the background count has not reached yet adds no image until it has.',
						'items'       => self::object(
							array(
								'edition' => array( 'type' => 'string' ),
								'images'  => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
								'missing' => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
							)
						),
					),
				)
			),
		);
	}

	/**
	 * The record of the last time a translation was brought in line with
	 * its original, as `Sync\Baseline::describe()` gives it.
	 *
	 * @return array<string,mixed>
	 */
	private static function baseline_ref(): array {
		return array(
			'type'        => 'object',
			'description' => 'SiteChorus\'s record of the last time the translation was brought in line with its original: when it was made from it, updated, or marked as up to date. It does not say who first made the translation: that is `origin` in `GET /content/{kind}/{id}` (`human`, `agent`, `machine:<source>` or `imported`).',
			'required'    => array( 'id', 'created_at', 'source', 'by' ),
			'properties'  => array(
				'id'         => array(
					'type'        => 'string',
					'description' => 'ULID of the record.',
				),
				'created_at' => self::described( self::timestamp(), 'When it was written.' ),
				'source'     => array(
					'type'        => 'string',
					'description' => 'What wrote it: `manual` for a copy, a person\'s own text saved in wp-admin, "Mark as up to date", or a decision settled with `keep` or `text`; `agent` for any other parts sent through the segments routes; or the ID of the source whose run wrote it, such as `wordpress-ai` or `unspar`.',
				),
				'by'         => self::object(
					array(
						'user'    => self::described( self::nullable( self::id() ), 'Who wrote it: the user\'s ID; null for SiteChorus itself.' ),
						'channel' => array(
							'type'        => 'string',
							'enum'        => array( 'admin', 'cli', 'api', 'system', 'automatic' ),
							'description' => 'From where: wp-admin, WP-CLI, the API, SiteChorus itself, or an automatic run.',
						),
					)
				),
			),
		);
	}

	/**
	 * The segment exchange batch as served to agents, with every field
	 * described.
	 *
	 * @return array<string,mixed>
	 */
	private static function segments_batch(): array {
		$nullable_text = array( 'type' => array( 'string', 'null' ) );

		return array(
			'type'        => 'object',
			'description' => 'A `sitechorus.segments.v1` batch: the parts of a post to translate into an edition, with what the translation holds for each. The same document every translation source receives.',
			'required'    => array( 'format', 'batch_id', 'source_fingerprint', 'source_language', 'target_language', 'source_edition', 'target_edition', 'content_format', 'object', 'segments', 'structure', 'translation', 'glossary', 'notes', 'next_cursor' ),
			'properties'  => array(
				'format'             => array(
					'type' => 'string',
					'enum' => array( SegmentBatch::FORMAT ),
				),
				'batch_id'           => array(
					'type'        => 'string',
					'description' => 'ULID of the batch, the same on every page. Send it back with the parts.',
				),
				'source_fingerprint' => array(
					'type'        => 'string',
					'description' => '`sha256:` fingerprint of the original\'s parts and of the markup around them: the version this batch describes. Send it back to have removed and moved parts and changes outside the texts applied.',
				),
				'source_language'    => array(
					'type'        => 'string',
					'description' => 'Language tag of the original.',
				),
				'target_language'    => array(
					'type'        => 'string',
					'description' => 'Language tag to translate into.',
				),
				'source_edition'     => array(
					'type'        => 'string',
					'description' => 'Edition ID of the original.',
				),
				'target_edition'     => array(
					'type'        => 'string',
					'description' => 'Edition ID to translate into, as used in routes.',
				),
				'content_format'     => array(
					'type' => 'string',
					'enum' => array_map( static fn ( ContentFormat $format ): string => $format->value, ContentFormat::cases() ),
				),
				'object'             => array(
					'type'        => 'object',
					'required'    => array( 'kind', 'id', 'url', 'title' ),
					'description' => 'The original: a post with its post `type`, or a term with its `taxonomy`.',
					'properties'  => array(
						'kind'     => self::kind(),
						'id'       => self::id(),
						'type'     => array(
							'type'        => 'string',
							'description' => 'Post type, for a post.',
						),
						'taxonomy' => array(
							'type'        => 'string',
							'description' => 'Taxonomy, for a term.',
						),
						'url'      => array( 'type' => 'string' ),
						'title'    => array(
							'type'        => 'string',
							'description' => 'The post\'s title or the term\'s name.',
						),
					),
				),
				'segments'           => array(
					'type'        => 'array',
					'description' => 'Parts in post order (title, slug when the translation is created, excerpt, content, custom fields), then the decisions about parts removed from the original. A term: name, slug when the translation is created, then its description.',
					'items'       => array(
						'type'       => 'object',
						'required'   => array( 'key', 'hash', 'text', 'kind', 'context', 'existing_translation', 'target_hash', 'locked', 'status', 'reason', 'change' ),
						'properties' => array(
							'key'                  => array(
								'type'        => 'string',
								'description' => 'Where the part is in this version of the original. Opaque; keys change when the original changes.',
							),
							'hash'                 => array(
								'type'        => array( 'string', 'null' ),
								'description' => '`sha256:` hash of the part\'s normalised text and the markup of its placeholders. Null for a part removed from the original.',
							),
							'text'                 => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'The text to translate. Inline markup such as links is `<n>…</n>` or `<n/>`; code, URLs and shortcodes are already protected. Every placeholder must come back exactly once and properly nested; their order may change. Null for a part removed from the original.',
							),
							'kind'                 => array(
								'type' => 'string',
								'enum' => Segment::KINDS,
							),
							'context'              => array(
								'type'       => 'object',
								'required'   => array( 'field', 'max_length', 'before', 'after' ),
								'properties' => array(
									'field'      => array(
										'type'        => 'string',
										'description' => '`title`, `slug`, `excerpt`, `content`, `meta/<key>` or the SEO plugin\'s `seo/<name>` (`title`, `description`, `og_title`, `og_description`, `twitter_title`, `twitter_description`; see `features.seo` in `GET /`); for a term `name`, `slug`, `description` or `seo/<name>`.',
									),
									'max_length' => array(
										'type'        => array( 'integer', 'null' ),
										'description' => 'Most characters the translation may have (200 for the slug), or null.',
									),
									'before'     => array_merge( $nullable_text, array( 'description' => 'The previous part\'s text, without placeholders, at most 200 characters.' ) ),
									'after'      => array_merge( $nullable_text, array( 'description' => 'The next part\'s text, without placeholders, at most 200 characters.' ) ),
								),
							),
							'existing_translation' => array_merge( $nullable_text, array( 'description' => 'The translation\'s current text of the part, or null.' ) ),
							'target_hash'          => array_merge( $nullable_text, array( 'description' => '`sha256:` hash of the normalised current translation (Unicode NFC, whitespace collapsed), or null. Send it back to have the part applied only if nobody changed the translation since.' ) ),
							'locked'               => array(
								'type'        => 'boolean',
								'description' => 'Edited by hand: do not send it; settle it as a decision instead.',
							),
							'status'               => array(
								'type'        => 'string',
								'enum'        => SegmentPages::STATUSES,
								'description' => '`missing` (no translation yet), `unknown` (the translation is not checked yet), `added` (new or never delivered), `changed` (see `change`), `conflict` (edited by hand and the original changed or was removed; see `reason`), `up_to_date`.',
							),
							'reason'               => array(
								'type'        => array( 'string', 'null' ),
								'enum'        => array( PartState::DECISION_CHANGED, PartState::DECISION_REMOVED_BY_HAND, PartState::DECISION_REMOVED_IN_ORIGINAL, null ),
								'description' => 'Why a `conflict` needs a decision.',
							),
							'change'               => array(
								'description' => 'For changed parts and decisions: the original\'s text the translation answers (`before`) and now (`after`, null when removed).',
								'anyOf'       => array(
									array(
										'type'       => 'object',
										'required'   => array( 'before', 'after' ),
										'properties' => array(
											'before' => $nullable_text,
											'after'  => $nullable_text,
										),
									),
									array( 'type' => 'null' ),
								),
							),
						),
					),
				),
				'structure'          => array(
					'type'        => 'object',
					'required'    => array( 'removed', 'moved', 'markup' ),
					'description' => 'Work that needs no text: keys of parts the original removed, and of parts that moved, and what changed outside the texts. Applied by sending `source_fingerprint` with the parts, or with an empty `segments` list.',
					'properties'  => array(
						'removed' => self::strings(),
						'moved'   => self::strings(),
						'markup'  => self::markup_changes(),
					),
				),
				'translation'        => array(
					'description' => 'The translation in the edition, or null when it does not exist yet.',
					'anyOf'       => array(
						self::object(
							array(
								'id'           => self::id(),
								'status'       => array( 'type' => 'string' ),
								'needs_update' => array( 'type' => 'boolean' ),
								'conflicts'    => array(
									'type'        => 'integer',
									'minimum'     => 0,
									'description' => 'Parts that wait for a decision, as in `GET /content/{kind}/{id}`: 0 for an adapted version.',
								),
							)
						),
						array( 'type' => 'null' ),
					),
				),
				'glossary'           => array(
					'type'  => 'array',
					'items' => self::object(
						array(
							'source' => array( 'type' => 'string' ),
							'target' => array( 'type' => 'string' ),
							'note'   => array( 'type' => 'string' ),
						)
					),
				),
				'notes'              => array(
					'type'        => 'object',
					'description' => 'The translation notes for the target edition, as set in Settings → General, Translation notes (`translation_notes`): the form of address, the site\'s instructions, and `lines`, the English sentences every translation source gets for this language.',
					'required'    => array( 'form_of_address', 'form_of_address_text', 'instructions', 'lines' ),
					'properties'  => array(
						'form_of_address'      => self::form_of_address(),
						'form_of_address_text' => array(
							'type'        => 'string',
							'readOnly'    => true,
							'description' => 'What `form_of_address` asks of the translator, in a sentence in the site\'s language.',
						),
						'instructions'         => array(
							'type'        => 'string',
							'description' => 'The site\'s own instructions for this language, empty when there are none. Follow them.',
						),
						'lines'                => self::translator_lines( 'What SiteChorus asks every translation source for this language, in English, made from the language\'s translation notes and its market details: the form of address (no line for `default`), where its readers live (the place its notes name, else the country of its own market details, else the region of its tag, else many countries), its market\'s units when it has market details of its own and measurements are converted ("The readers use metric units." or "The readers use imperial units."), how to write measurements, facts that hold in one country, numbers and dates, and last the site\'s instructions ("Instructions from the site: …"), which refine everything above. WordPress AI and UnSpar get exactly these lines; follow them as they do. DeepL gets the form of address as its formality and the other lines as its instructions where it takes them, the market\'s units joined to where its readers live as one instruction (`notes` in `GET /sources/deepl`). The same as `translator_lines` of the target edition (`GET /editions/{id}`).' ),
					),
				),
				'next_cursor'        => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'Pass as `cursor` for the next page; null on the last page.',
				),
			),
		);
	}

	/**
	 * The English lines of a language's translation notes, as every
	 * translation source gets them: the defaults of a plain language, and
	 * of a language with Austria's market details.
	 *
	 * @param string $description What the field holds.
	 * @return array<string,mixed>
	 */
	private static function translator_lines( string $description ): array {
		return array(
			'type'        => 'array',
			'readOnly'    => true,
			'description' => $description,
			'items'       => array( 'type' => 'string' ),
			'examples'    => array(
				array(
					'The readers live in many countries, so do not assume they live where the original was written.',
					'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".',
					'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.',
					'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.',
					'Write numbers, dates and times the way readers of the target language write them.',
				),
				array(
					'The readers live in this country or region: Austria.',
					'The readers use metric units.',
					'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".',
					'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.',
					'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.',
					'Write numbers, dates and times the way readers of the target language write them.',
				),
			),
		);
	}

	/**
	 * A language's form of address, as the settings store it and the parts
	 * of pages, posts and terms carry it.
	 *
	 * @return array<string,mixed>
	 */
	private static function form_of_address(): array {
		return array(
			'type'        => 'string',
			'enum'        => Settings::FORMS_OF_ADDRESS,
			'description' => 'The form of address for this language: `formal` or `informal` as the site asks, or `default` when the site has chosen none. With `default`, translation sources get no instruction about it and choose one themselves. Set in Settings → General, Translation notes (`translation_notes`).',
		);
	}

	/**
	 * The `summary` of a write whose service says what it did on the real
	 * call too, as every delete does.
	 *
	 * @return array<string,mixed>
	 */
	public static function summary_of_call(): array {
		return array(
			'type'        => 'array',
			'description' => 'What the call did, in the past tense, or for a dry run what it would do, in sentences for people.',
			'items'       => array( 'type' => 'string' ),
		);
	}

	/**
	 * The `summary` of a dry run.
	 *
	 * @return array<string,mixed>
	 */
	private static function summary(): array {
		return array(
			'type'        => 'array',
			'description' => 'Dry runs only: plain sentences saying what the write would do.',
			'items'       => array( 'type' => 'string' ),
		);
	}

	/**
	 * Schemas of the OAuth protocol endpoints.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function oauth(): array {
		$string = array( 'type' => 'string' );

		return array(
			'OAuthError'                 => array(
				'type'       => 'object',
				'required'   => array( 'error' ),
				'properties' => array(
					'error'             => array(
						'type' => 'string',
						'enum' => array_keys( ErrorCatalogue::oauth_errors() ),
					),
					'error_description' => $string,
				),
			),
			'OAuthMetadata'              => array(
				'type'       => 'object',
				'required'   => array( 'issuer', 'authorization_endpoint', 'token_endpoint', 'device_authorization_endpoint', 'registration_endpoint', 'revocation_endpoint', 'scopes_supported', 'response_types_supported', 'grant_types_supported', 'code_challenge_methods_supported' ),
				'properties' => array(
					'issuer'                           => $string,
					'authorization_endpoint'           => $string,
					'token_endpoint'                   => $string,
					'device_authorization_endpoint'    => $string,
					'registration_endpoint'            => $string,
					'revocation_endpoint'              => $string,
					'scopes_supported'                 => self::scopes(),
					'response_types_supported'         => self::strings(),
					'grant_types_supported'            => self::strings(),
					'token_endpoint_auth_methods_supported' => self::strings(),
					'code_challenge_methods_supported' => self::strings(),
				),
			),
			'ClientRegistrationRequest'  => array(
				'type'       => 'object',
				'required'   => array( 'client_name' ),
				'properties' => array(
					'client_name'                => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'redirect_uris'              => self::strings(),
					'grant_types'                => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => Clients::GRANT_TYPES,
						),
					),
					'response_types'             => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => array( 'code' ),
						),
					),
					'token_endpoint_auth_method' => array(
						'type' => 'string',
						'enum' => array( 'none' ),
					),
				),
			),
			'ClientRegistration'         => array(
				'type'       => 'object',
				'required'   => array( 'client_id', 'client_id_issued_at', 'client_name', 'redirect_uris', 'grant_types', 'token_endpoint_auth_method' ),
				'properties' => array(
					'client_id'                  => $string,
					'client_id_issued_at'        => array( 'type' => 'integer' ),
					'client_name'                => $string,
					'redirect_uris'              => self::strings(),
					'grant_types'                => self::strings(),
					'response_types'             => self::strings(),
					'token_endpoint_auth_method' => array(
						'type' => 'string',
						'enum' => array( 'none' ),
					),
				),
			),
			'DeviceAuthorizationRequest' => array(
				'type'       => 'object',
				'required'   => array( 'client_id' ),
				'properties' => array(
					'client_id'      => array(
						'type'        => 'string',
						'description' => '`sitechorus-cli`, `sitechorus-mcp` or a registered client.',
					),
					'scope'          => array(
						'type'        => 'string',
						'description' => 'Space-separated scopes. Every scope when left out.',
					),
					'device_name'    => array(
						'type'        => 'string',
						'description' => 'Shown on the approval screen and in the list of connected tools.',
					),
					'client_version' => $string,
				),
			),
			'DeviceAuthorization'        => array(
				'type'       => 'object',
				'required'   => array( 'device_code', 'user_code', 'verification_uri', 'verification_uri_complete', 'expires_in', 'interval' ),
				'properties' => array(
					'device_code'               => $string,
					'user_code'                 => array(
						'type'    => 'string',
						'pattern' => '^[A-Z]{4}-[A-Z]{4}$',
					),
					'verification_uri'          => $string,
					'verification_uri_complete' => $string,
					'expires_in'                => array( 'type' => 'integer' ),
					'interval'                  => array( 'type' => 'integer' ),
				),
			),
			'TokenRequest'               => array(
				'type'        => 'object',
				'description' => 'Fields per grant type. Device code: `device_code`. Authorization code: `code`, `redirect_uri`, `code_verifier`. Refresh token: `refresh_token`, optional narrower `scope`.',
				'required'    => array( 'grant_type', 'client_id' ),
				'properties'  => array(
					'grant_type'    => array(
						'type' => 'string',
						'enum' => Clients::GRANT_TYPES,
					),
					'client_id'     => $string,
					'device_code'   => $string,
					'code'          => $string,
					'redirect_uri'  => $string,
					'code_verifier' => $string,
					'refresh_token' => $string,
					'scope'         => $string,
				),
			),
			'TokenResponse'              => array(
				'type'       => 'object',
				'required'   => array( 'access_token', 'token_type', 'expires_in', 'refresh_token', 'scope', 'site' ),
				'properties' => array(
					'access_token'  => $string,
					'token_type'    => array(
						'type' => 'string',
						'enum' => array( 'Bearer' ),
					),
					'expires_in'    => array( 'type' => 'integer' ),
					'refresh_token' => $string,
					'scope'         => $string,
					'site'          => self::object(
						array(
							'url'      => $string,
							'name'     => $string,
							'api_root' => $string,
						)
					),
				),
			),
			'RevokeRequest'              => array(
				'type'       => 'object',
				'required'   => array( 'token' ),
				'properties' => array(
					'token'           => $string,
					'token_type_hint' => array(
						'type' => 'string',
						'enum' => array( 'access_token', 'refresh_token' ),
					),
					'client_id'       => $string,
				),
			),
			'Empty'                      => array(
				'type'                 => 'object',
				'additionalProperties' => false,
			),
		);
	}

	/**
	 * A connection.
	 *
	 * @return array<string,mixed>
	 */
	private static function connection(): array {
		return self::object(
			array(
				'id'             => array( 'type' => 'string' ),
				'kind'           => array(
					'type' => 'string',
					'enum' => array( Connection::KIND_OAUTH, Connection::KIND_PERSONAL ),
				),
				'name'           => array( 'type' => 'string' ),
				'user_id'        => array( 'type' => 'integer' ),
				'client'         => self::nullable( self::ref( 'ClientRef' ) ),
				'scopes'         => self::scopes(),
				'created_at'     => self::timestamp(),
				'expires_at'     => self::nullable( self::timestamp() ),
				'last_used_at'   => self::nullable( self::timestamp() ),
				'last_used_from' => self::nullable(
					self::object(
						array(
							'ip'         => array( 'type' => 'string' ),
							'user_agent' => array( 'type' => 'string' ),
						)
					)
				),
			)
		);
	}

	/**
	 * A list of scopes.
	 *
	 * @return array<string,mixed>
	 */
	private static function scopes(): array {
		return array(
			'type'  => 'array',
			'items' => array(
				'type' => 'string',
				'enum' => Scope::names(),
			),
		);
	}

	/**
	 * One component schema.
	 *
	 * @param string $name Schema name.
	 * @return array<string,mixed>
	 */
	public static function component( string $name ): array {
		return self::components()[ $name ] ?? array();
	}

	/**
	 * The error shape.
	 *
	 * @return array<string,mixed>
	 */
	private static function error(): array {
		return self::object(
			array(
				'code'    => array(
					'type' => 'string',
					'enum' => array_keys( ErrorCatalogue::all() ),
				),
				'message' => array(
					'type'        => 'string',
					'description' => 'Plain sentence for people. May change and is translated.',
				),
				'data'    => self::object(
					array(
						'status'     => array( 'type' => 'integer' ),
						'request_id' => array(
							'type'        => 'string',
							'description' => 'ULID of this answer, the same as the `X-SiteChorus-Request-Id` header.',
						),
						'details'    => array(
							'type'        => 'object',
							'description' => 'Extra data for programs, never secrets. Validation errors list every problem in `errors` (`field`, `code`, `message`). `hidden` is true when the error is about a post you may not see: it is then not named.',
						),
						'next_step'  => self::ref( 'NextStep' ),
					)
				),
			)
		);
	}

	/**
	 * The discovery document.
	 *
	 * @return array<string,mixed>
	 */
	private static function discovery(): array {
		return self::object(
			array(
				'name'           => array( 'type' => 'string' ),
				'url'            => array( 'type' => 'string' ),
				'plugin_version' => array( 'type' => 'string' ),
				'api'            => self::object(
					array(
						'namespace' => array( 'type' => 'string' ),
						'version'   => array( 'type' => 'integer' ),
						'root'      => array( 'type' => 'string' ),
						'openapi'   => array( 'type' => 'string' ),
						'guide'     => array(
							'type'        => 'string',
							'description' => 'Address of `GET /guide`, the Markdown guide to this site for agents.',
						),
						'docs'      => array(
							'type'        => 'string',
							'description' => 'The API documentation on the SiteChorus website.',
						),
					)
				),
				'permalinks'     => array(
					'type'        => 'string',
					'enum'        => array( 'pretty', 'plain' ),
					'description' => 'With `plain`, routes are reached with `?rest_route=/sitechorus/v1/...`; `api.root` is always the right base.',
				),
				'authentication' => self::object(
					array(
						'methods'              => self::strings(),
						'authenticated'        => array( 'type' => 'boolean' ),
						'oauth_metadata'       => array(
							'type'        => 'string',
							'description' => 'Address of the OAuth authorization server metadata.',
						),
						'authorization_header' => array(
							'type'        => 'boolean',
							'description' => 'Whether this request\'s `Authorization` header reached WordPress. When a tool sent one and this is false, the host strips it: send `X-SiteChorus-Authorization` instead, or let the web server pass `Authorization` on.',
						),
						'login_hint'           => array(
							'type'        => 'string',
							'description' => 'The `sitechorus` command that logs the command-line tool in to this site. An agent starts it with `--no-browser` and gives the person the link and the code (`GET /guide`, Logging in).',
						),
					)
				),
				'main_edition'   => array( 'type' => 'string' ),
				'features'       => self::object(
					array(
						'segments'           => array(
							'type'        => 'boolean',
							'description' => 'The segments workflow: `GET …/segments`, `PUT …/segments`, `GET …/sync`, decisions and marking as up to date.',
						),
						'coverage'           => array(
							'type'        => 'boolean',
							'description' => '`GET /coverage`.',
						),
						'jobs'               => array(
							'type'        => 'boolean',
							'description' => 'Translation runs: `POST /jobs/estimate`, `POST /jobs`, `GET /jobs`.',
						),
						'markets'            => array(
							'type'        => 'boolean',
							'description' => 'Markets: market details of languages (`PUT /editions/{id}/market`), market pages (`content_policy: "market_pages"`, `market_page_post_types` and `market_page_taxonomies` in `GET /settings`, `POST /content/post/{id}/market-page`), the status `market_page` and the `market_pages` counts. Sites without this field have none of them.',
						),
						'polylang_data'      => array(
							'type'        => 'boolean',
							'description' => 'Whether the site has Polylang data to take over and no import from Polylang has finished yet: `POST /imports/polylang` with `dry_run: true` shows what an import would do.',
						),
						'waiting_for_import' => array(
							'type'        => 'boolean',
							'description' => 'Whether SiteChorus is waiting for the import from Polylang: Polylang is active and no import has finished, so SiteChorus changes nothing visitors receive (routing, queries, links, the page language, head tags, sitemaps, the switcher) and adds nothing to the editing screens until the import starts. The API, WP-CLI and the import keep working. `GET /status` says the same with the warning `waiting_for_import`.',
						),
						'sources'            => array(
							'type'        => 'array',
							'description' => 'Every translation source with its readiness, from local facts and stored checks only (`reason` as in `GET /sources`).',
							'items'       => self::object(
								array(
									'id'     => array( 'type' => 'string' ),
									'ready'  => array( 'type' => array( 'boolean', 'null' ) ),
									'reason' => array( 'type' => array( 'string', 'null' ) ),
								)
							),
						),
						'seo'                => self::object(
							array(
								'integration' => array(
									'type'        => array( 'string', 'null' ),
									'enum'        => array( 'tsf', 'yoast', 'rank-math', null ),
									'description' => 'The SEO plugin SiteChorus works with (The SEO Framework, Yoast SEO or Rank Math), or null when none is active or its version lacks what SiteChorus needs.',
								),
								'fields'      => array(
									'type'        => 'array',
									'description' => 'Its title and description fields, which posts and terms have as parts keyed `seo/<name>`.',
									'items'       => array(
										'type' => 'string',
										'enum' => array( 'title', 'description', 'og_title', 'og_description', 'twitter_title', 'twitter_description' ),
									),
								),
							)
						),
					)
				),
				'limits'         => self::object(
					array(
						'list_limit_max'   => array(
							'type'        => 'integer',
							'description' => 'The largest `limit` of a list.',
						),
						'segments_per_put' => array(
							'type'        => 'integer',
							'description' => 'The most parts one `PUT …/segments` takes.',
						),
						'job_items_max'    => array(
							'type'        => 'integer',
							'description' => 'The most pairs of a post and an edition one run takes.',
						),
					)
				),
				'editions'       => array(
					'type'        => 'array',
					'description' => 'Live editions; hidden ones too for callers with the `read` scope who may see them.',
					'items'       => self::object(
						array(
							'id'          => array( 'type' => 'string' ),
							'language'    => array( 'type' => 'string' ),
							'locale'      => array( 'type' => 'string' ),
							'name'        => array( 'type' => 'string' ),
							'native_name' => array( 'type' => 'string' ),
							'direction'   => array(
								'type' => 'string',
								'enum' => Edition::DIRECTIONS,
							),
							'state'       => self::state(),
							'main'        => array( 'type' => 'boolean' ),
							'url'         => array( 'type' => 'string' ),
						)
					),
				),
			)
		);
	}

	/**
	 * Edition fields as the API returns them.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function edition_fields(): array {
		return array(
			'id'                  => array( 'type' => 'string' ),
			'language'            => array(
				'type'        => 'string',
				'description' => 'BCP 47 language tag.',
			),
			'locale'              => array(
				'type'        => 'string',
				'description' => 'WordPress locale.',
			),
			'fallback_locale'     => self::nullable( array( 'type' => 'string' ) ),
			'name'                => array( 'type' => 'string' ),
			'native_name'         => array( 'type' => 'string' ),
			'direction'           => array(
				'type' => 'string',
				'enum' => Edition::DIRECTIONS,
			),
			'address'             => self::address(),
			'fallback_edition'    => self::nullable( array( 'type' => 'string' ) ),
			'state'               => self::state(),
			'flag'                => self::nullable( array( 'type' => 'string' ) ),
			'market'              => array_merge(
				self::nullable( self::ref( 'Market' ) ),
				array( 'description' => 'The market details, or null for a plain language. `PUT /editions/{id}/market` sets them and `DELETE /editions/{id}/market` removes them; `PATCH` takes them too.' )
			),
			'content_policy'      => array(
				'type'        => 'string',
				'enum'        => Edition::CONTENT_POLICIES,
				'description' => 'What the language\'s pages show where a page, post, category or tag has no version in it. `hide` ("Leave it out", the default): its lists and menus show only its own, and its home shows its own latest posts when the home page has no version. `fallback` ("Show the original, hidden from search engines"): where its own version is missing, its lists of pages and posts show the version in its fallback language (`fallback_edition`), or else in the main language, and its menus link to that version, also for categories and tags. Its lists of categories and tags leave out those without a version. A home page or posts page without a version is shown in place, with a notice. Search engines are asked not to index the language\'s pages that show only content of other languages. `market_pages` ("Show the original as a market page", only for a language with market details): German (Austria) shows the chosen kinds of German pages at its own address, with its own details, where it has no version of its own, and the archives of the chosen categories, tags and other terms, which list what German (Austria) shows. Other pages, posts and archives stay at their German address. The chosen kinds are `market_page_post_types` and `market_page_taxonomies` in `GET /settings`; the pages come from the languages of its fallback chain (`fallback_edition`) with its base language, the nearest with a version first, and `content_policy_text` names them all ("German (Austria) or German"); a language whose chain has none shows no market pages and behaves as `hide`. Its other categories and tags without a version, and its menus, behave as under `fallback`, naming the language that stands in. The main language always behaves as `hide`: no other language stands in for it. Under every policy, the switcher links the language\'s home from a page that has no version in it, by default (the switcher\'s `missing` option). The language\'s address of a page that exists only in another language leads to that page. `content_policy_text` says it in a sentence.',
			),
			'content_policy_text' => array(
				'type'        => 'string',
				'description' => 'Read-only. What `content_policy` shows visitors, in a sentence in the site\'s language.',
			),
			'update_rule'         => array(
				'type'        => 'string',
				'enum'        => Edition::UPDATE_RULES,
				'description' => 'What happens when a translation source updates a translation in this edition: `publish` saves the update right away (drafts stay drafts), `draft` keeps a published translation as it is and stores the update as `pending_update` until a person applies it, `flag_only` lets no source update it (the translation is only marked outdated). The rule applies whenever a translation source updates a translation, in a run a person started or in an automatic update of a source with `auto_update.on` (`GET /sources`), not to parts sent through the segments routes or to edits by hand.',
			),
			'update_rule_text'    => array(
				'type'        => 'string',
				'description' => 'Read-only. What `update_rule` does, in the sentences the Language edit screen shows, in the site\'s language, followed by one more: the rule is only for translation sources, so parts a person or an agent sends (`PUT …/segments`, `sitechorus segments apply`) and edits by hand are saved right away.',
			),
			'auto_translate_new'  => self::auto_translate_new(),
			'translator_lines'    => self::translator_lines( 'Read-only. The exact lines SiteChorus sends every translation source for this edition, in English, from its translation notes (`translation_notes` in `GET /settings`, set in Settings → General, Translation notes) and its market details: the form of address, where its readers live (the place its notes name, else the country of its own market details, else the region of its tag, else many countries), its market\'s units when it has market details of its own and measurements are converted ("The readers use metric units." or "The readers use imperial units."), how to write measurements and facts that hold in one country, numbers and dates, and last the site\'s instructions. The same lines reach WordPress AI\'s prompt, UnSpar\'s batch notes and agents in `notes.lines` of the segments document; DeepL gets the form of address as its formality and the other lines as its instructions where it takes them, the market\'s units joined to where its readers live as one instruction. The main language has them too; they apply when a page written in another language is translated into it.' ),
			'order'               => array( 'type' => 'integer' ),
			'main'                => array( 'type' => 'boolean' ),
			'previous_addresses'  => array(
				'type'        => 'array',
				'description' => 'Read-only. Earlier prefixes and domains, newest first, at most five, with the time the edition left them. Requests there get a 301 to the same path at the current address. An address another edition now uses is dropped.',
				'maxItems'    => Edition::PREVIOUS_ADDRESSES_LIMIT,
				'items'       => array(
					'type'       => 'object',
					'required'   => array( 'mode', 'until' ),
					'properties' => array(
						'mode'   => array(
							'type' => 'string',
							'enum' => array( EditionAddress::PREFIX, EditionAddress::DOMAIN ),
						),
						'prefix' => array( 'type' => 'string' ),
						'domain' => array( 'type' => 'string' ),
						'until'  => self::timestamp(),
					),
				),
				'examples'    => array(
					array(
						array(
							'mode'   => 'prefix',
							'prefix' => 'deutsch',
							'until'  => '2026-11-20T10:00:00Z',
						),
					),
				),
			),
		);
	}

	/**
	 * A language's automatic translation of new pages and posts, as every
	 * answer about a language carries it.
	 *
	 * @return array<string,mixed>
	 */
	private static function auto_translate_new(): array {
		return array(
			'type'        => 'object',
			'description' => 'Whether new pages and posts of the main language are translated into this edition by themselves, a few minutes after they are published, and with which source. Always an object, so `on` is always a boolean; off by default. Only pages and posts that become published count (a scheduled one when it goes live), never drafts, pending or private posts or what is left untranslated on purpose, and an existing translation is never changed. The translation is published like its original, together with the post\'s categories and tags that have no version in this edition yet. The runs start for the person in `by` without a confirmed estimate (turning it on approved them), within the source\'s monthly cap; `GET /jobs` lists them with `by.channel: "automatic"` and `by.automatic: "new"`. Turn it on, change its source or turn it off with `PATCH /editions/{id}` and `auto_translate_new`; every other change keeps it as it is, with `by` and `since`.',
			'required'    => array( 'on', 'source', 'by', 'since', 'sentence' ),
			'properties'  => array(
				'on'       => array( 'type' => 'boolean' ),
				'source'   => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'The source that translates them, such as `unspar` or `wordpress-ai`; null when off.',
				),
				'by'       => array(
					'type'        => array( 'object', 'null' ),
					'description' => 'Who turned it on, the person the automatic runs start for; null when off. `name` is null when that person no longer exists.',
					'required'    => array( 'id', 'name' ),
					'properties'  => array(
						'id'   => array( 'type' => 'integer' ),
						'name' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				'since'    => self::nullable( self::timestamp() ),
				'sentence' => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'Read-only. The setting in one sentence in the site\'s language, the same on the language\'s page, in the Translate dialog, in `GET /status` and in the guide: "New pages and posts in German are translated into English with UnSpar a few minutes after they are published." or "New pages and posts in German are not translated into English automatically." Null for the main language, where new pages and posts are written.',
				),
			),
			'examples'    => array(
				array(
					'on'       => true,
					'source'   => 'unspar',
					'by'       => array(
						'id'   => 2,
						'name' => 'Lena Hartmann',
					),
					'since'    => '2026-11-23T10:00:00Z',
					'sentence' => 'New pages and posts in German are translated into English with UnSpar a few minutes after they are published.',
				),
			),
		);
	}

	/**
	 * Edition fields a request may send.
	 *
	 * @param bool $create Whether the edition is new.
	 * @return array<string,array<string,mixed>>
	 */
	private static function edition_input_fields( bool $create ): array {
		$fields = self::edition_fields();

		unset( $fields['main'], $fields['previous_addresses'], $fields['update_rule_text'], $fields['content_policy_text'], $fields['auto_translate_new'], $fields['translator_lines'] );
		if ( ! $create ) {
			unset( $fields['id'] );

			$fields['auto_translate_new'] = array(
				'type'        => array( 'string', 'null' ),
				'description' => 'Turn the automatic translation of new pages and posts on with the ID of a source that translates in runs (`unspar`, `wordpress-ai`), change its source the same way, or turn it off with null. The source the edition has already changes nothing, so `by` and `since` stay. Turning it on needs a WordPress user who may start translation runs (403 `sitechorus_forbidden` otherwise; WP-CLI needs `--user`), who becomes the person its runs start for; turning it off needs only the right to manage languages. Refused with 400 `sitechorus_invalid_setting` for a value that is neither a source ID nor null, for the main language and for By hand and the coding agent, and with 404 `sitechorus_source_not_found` (with `details.available`) for an unknown source. The source need not be ready: when it is not when a run is due, `GET /status` says so in `attention[]`. New editions start with it off.',
				'examples'    => array( 'unspar' ),
			);
		}

		$fields['address'] = array(
			'type'        => 'object',
			'description' => '`mode` is `root`, `prefix` or `domain`. A prefix defaults to the ID.',
			'properties'  => array(
				'mode'   => array(
					'type' => 'string',
					'enum' => array( EditionAddress::ROOT, EditionAddress::PREFIX, EditionAddress::DOMAIN ),
				),
				'prefix' => array( 'type' => 'string' ),
				'domain' => array( 'type' => 'string' ),
			),
		);
		$fields['main']    = array(
			'type'        => 'boolean',
			'description' => 'Choosing a different main edition is refused in this version.',
		);
		$fields['dry_run'] = self::dry_run();

		return $fields;
	}

	/**
	 * Content item fields.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function content_item(): array {
		return array(
			'id'           => self::id(),
			'kind'         => self::kind(),
			'type'         => array(
				'type'        => 'string',
				'description' => 'Post type or taxonomy.',
			),
			'title'        => array( 'type' => 'string' ),
			'edition'      => array( 'type' => 'string' ),
			'group'        => self::nullable( array( 'type' => 'string' ) ),
			'role'         => self::role(),
			'post_status'  => self::nullable( array( 'type' => 'string' ) ),
			'modified_at'  => self::nullable( self::timestamp() ),
			'words'        => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'links'        => self::object(
				array(
					'admin' => array( 'type' => 'string' ),
					'view'  => self::nullable( array( 'type' => 'string' ) ),
					'api'   => array( 'type' => 'string' ),
				)
			),
			'translations' => array(
				'type'                 => 'object',
				'description'          => 'Every other edition with its member, or a missing entry.',
				'additionalProperties' => self::ref( 'TranslationEntry' ),
			),
		);
	}

	/**
	 * A group member in an edition. `editable` is optional, because only the
	 * view of one object says it: the lists of `GET /content` share this
	 * schema and leave it out, so no row costs a check.
	 *
	 * @return array<string,mixed>
	 */
	private static function translation_entry(): array {
		$entry = self::object(
			array(
				'id'                   => self::nullable( self::id() ),
				'role'                 => self::role(),
				'status'               => self::status(),
				'needs_update'         => array(
					'type'        => 'boolean',
					'description' => 'Whether work is outstanding: changed, new, moved or removed parts, parts never delivered, or decisions. Independent of publication, so a draft that fell behind is `true`. `false` for missing members, originals and translations without a baseline.',
				),
				'conflicts'            => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Parts edited by hand that need a decision because their original changed or was removed. 0 for an adapted version, which no update writes: there they count in `changed_parts`.',
				),
				'left_untranslated_by' => array(
					'type'        => array( 'string', 'null' ),
					'enum'        => array( ...LeftUntranslated::REASONS, null ),
					'description' => 'For `status: "left_untranslated"`: `market_only` when the post is kept only in its own language (`role: "market_only"`, `POST /content/{kind}/{id}/role`), which comes before every other reason, `item` when the original is marked for this language (`POST /content/{kind}/{id}/leave-untranslated`), `type` when its post type or taxonomy is kept in its own language (`untranslated_post_types`, `untranslated_taxonomies` in the settings), `market` when a language that shows market pages does not show it, which `market_reason` explains. `item` and `type` come first, so you know where to change it. A page or archive a language shows as a market page is `market_page` there, marked or not. Null for every other status.',
				),
				'market_reason'        => self::market_reason(),
				'taken_by'             => self::taken_by(),
				'url'                  => array(
					'type'        => array( 'string', 'null' ),
					'format'      => 'uri',
					'description' => 'For `status: "market_page"`: the market address, where the language shows the page, or the archive of the category, tag or other term (for a hidden language, where it will once it is live). Null for every other status.',
				),
				'changed_parts'        => self::nullable(
					array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'For an `outdated` translation: its changed, new and removed parts without a decision, a text written anew once, and one for everything that changed outside the texts, or for an adapted version all of its parts (moves never count), as the chip "Outdated · 3 parts" says. The view of one object counts them now in its `members`; the lists of `GET /content`, and its `translations`, read the count kept when the translation was last compared, so no row is compared while listing. There it is null for a translation not compared since that count was kept, until the next save of it or its original. Null for other statuses, or when a post\'s format cannot be read.',
					)
				),
			)
		);

		$entry['properties']['editable'] = array(
			'type'        => 'boolean',
			'description' => 'Whether the caller may edit this language\'s version: WordPress\'s `edit_post` for a page or post, `edit_term` for a category, tag or other term. False for a missing one (`id: null`). Only where one object is described in full (`ContentDetail`, such as `GET /content/{kind}/{id}`); the lists of `GET /content` leave it out, so no row costs a check. Lead a person who may not edit a version to its public address (`view` in the detail\'s `members`), not to its edit screen, which refuses them.',
		);

		return $entry;
	}

	/**
	 * Why a market language does not show an object.
	 *
	 * @return array<string,mixed>
	 */
	private static function market_reason(): array {
		return array(
			'type'        => array( 'string', 'null' ),
			'enum'        => array( ...MarketReasons::ALL, null ),
			'description' => 'For `left_untranslated_by: "market"`, why the language does not show it, the first that applies: `type`, its post type or taxonomy is not one of `market_page_post_types` and `market_page_taxonomies` in `GET /settings`; `left_out`, the post is left out of the language (`POST /content/post/{id}/market-page`; pages and posts only); `address`, another published page, or another term, has the address it would get there (`taken_by` names it); `empty`, the archive lists nothing in the language (terms only). Null otherwise.',
		);
	}

	/**
	 * The page or term that has the address an object would get in a market.
	 *
	 * @return array<string,mixed>
	 */
	private static function taken_by(): array {
		return array(
			'type'        => array( 'object', 'null' ),
			'description' => 'For `market_reason: "address"`, the page or term that has the address in the language: rename one of the two, or link them as versions of each other. Null when you may not read it, and for every other reason.',
			'required'    => array( 'kind', 'id', 'edition', 'title' ),
			'properties'  => array(
				'kind'     => array(
					'type' => 'string',
					'enum' => ObjectRef::KINDS,
				),
				'id'       => self::id(),
				'edition'  => array(
					'type'        => 'string',
					'description' => 'Its language: the market language, or a language whose pages it shows first.',
				),
				'title'    => array(
					'type'        => 'string',
					'description' => 'Its title or name, without markup.',
				),
				'editable' => array(
					'type'        => 'boolean',
					'description' => 'Whether the caller may edit it: WordPress\'s `edit_post` for a page or post, `edit_term` for a term. Only where one object is described in full (`ContentDetail`, such as `GET /content/{kind}/{id}`); the lists of `GET /content` leave it out, so no row costs a check. When it is false, lead the person to `view`, not to its edit screen, which refuses them.',
				),
				'view'     => array(
					'type'        => array( 'string', 'null' ),
					'format'      => 'uri',
					'description' => 'Its page: the address of the published page or post, or the archive of the term. Only where one object is described in full, as `editable`.',
				),
			),
		);
	}

	/**
	 * A member of one object's group, as `GET /content/{kind}/{id}` lists
	 * it: the translation entry plus what the editor screens show.
	 *
	 * @return array<string,mixed>
	 */
	private static function content_member(): array {
		$entry = self::translation_entry();

		$entry['properties']  = array_slice( $entry['properties'], 0, 1, true ) + array(
			'title'       => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'The title of this language\'s version, or a term\'s name, as plain text. Null for a missing version and when the caller may not read it. Name the version by this, never by its `view` address.',
			),
			'post_status' => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'WordPress\'s status of this language\'s version of a page or post (`publish`, `draft`, `pending`, `private`, `future`), as `post_status` of the object itself: only a published version is seen by visitors, and only while its language is live. Null for terms, for a missing version, and when the version is gone or the caller may not read it, exactly as `title`.',
			),
		) + $entry['properties'];
		$entry['properties'] += array(
			'source'             => self::nullable(
				array(
					'type'        => 'string',
					'description' => 'The last writer: the source that wrote the translation\'s current state (`manual`, `agent`, `wordpress-ai`, …), from its record\'s `updated_by`; null without a record. Where the translation came from is the detail\'s `origin`.',
				)
			),
			'origin'             => self::nullable(
				array(
					'type'        => 'string',
					'description' => 'Where the translation came from (`human`, `agent`, `machine:<source id>`, `imported`), as the detail\'s `origin` of that member: hand edits never change it, so a translation made by a source keeps its source here after a person corrected a part. Automatic updates follow it. Null for missing members and originals.',
				)
			),
			'translating'        => array(
				'type'        => 'boolean',
				'description' => 'Whether a queued or running translation run is working on this edition of the object now.',
			),
			'auto_update_queued' => array(
				'type'        => 'boolean',
				'description' => 'Whether an automatic update of this translation is queued: its source has automatic updates on and updates it by itself a few minutes after the original\'s latest save (then `translating` is true while the run works). Always false for originals, missing members and terms.',
			),
			'view'               => self::nullable(
				array(
					'type'        => 'string',
					'format'      => 'uri',
					'description' => 'Address of the published member\'s page; null for missing, unpublished members and terms.',
				)
			),
		);
		$entry['required']    = array_keys( $entry['properties'] );

		// Always here, in the view of one object; the entries of the lists leave it out.
		$entry['properties']['editable']['description'] = 'Whether the caller may edit this language\'s version: WordPress\'s `edit_post` for a page or post, `edit_term` for a category, tag or other term. False for a missing one (`id: null`). When it is false, lead the person to `view`, the published version\'s page, not to its edit screen, which refuses them; a version without `view`, such as a draft, has no page to lead to.';

		return $entry;
	}

	/**
	 * The answer of changing, launching or hiding an edition. Launching and
	 * hiding add `facts` and `summary` when they change something, in the
	 * dry run and the real call.
	 *
	 * @return array<string,mixed>
	 */
	private static function edition_changed(): array {
		$schema = self::object(
			self::change_fields( 'update', 'launch', 'hide' ) + array(
				'fields'  => self::strings(),
				'edition' => self::ref( 'Edition' ),
				'before'  => self::ref( 'Edition' ),
			)
		);

		$schema['properties']['facts']   = array(
			'description' => 'Launching and hiding, when they change something, in the dry run and the real call: what visitors and search engines get. A launch answers `LaunchFacts`, hiding `HideFacts`. Absent when nothing changes (the language was already live or hidden) and for other changes.',
			'anyOf'       => array( self::ref( 'LaunchFacts' ), self::ref( 'HideFacts' ) ),
		);
		$schema['properties']['summary'] = array_merge(
			self::summary(),
			array( 'description' => 'Plain sentences. A launch or a hide that changes something answers its facts\' `sentences` here, also on the real call, where they say what was done ("French is live at example.com/fr/.", "French is hidden. …"); one that changes nothing says "Nothing changed." on the real call and "Nothing would change." on the dry run. Setting and removing market details (`PUT` and `DELETE /editions/{id}/market`) answer theirs on both calls too. Other changes have a summary on the dry run only.' )
		);

		return $schema;
	}

	/**
	 * What going live changes, or changed.
	 *
	 * @return array<string,mixed>
	 */
	private static function launch_facts(): array {
		$count = static fn ( string $description ): array => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => $description,
		);
		$posts = array(
			'total'             => $count( 'Pages and posts `GET /coverage` counts for the language (its `kind: "post"` rows): published originals and unlinked items of other languages, site parts left out.' ),
			'translated'        => $count( 'Of them, those with a published translation, which visitors can see: up to date, outdated or not checked yet.' ),
			'draft'             => $count( 'Of them, those whose translation is not published yet.' ),
			'missing'           => $count( 'Of them, those without a translation.' ),
			'left_untranslated' => $count( 'Of them, those left untranslated in the language on purpose: neither translated nor missing.' ),
			'market_pages'      => $count( 'Of them, those the language shows as market pages (`content_policy: "market_pages"`), which visitors see too: neither translated nor missing. 0 in other languages.' ),
		);
		$terms = array(
			'total'             => $count( 'Categories, tags and other terms `GET /coverage` counts for the language (its `kind: "term"` rows). Terms have no drafts.' ),
			'translated'        => $count( 'Of them, those with a translation.' ),
			'missing'           => $count( 'Of them, those without a translation.' ),
			'left_untranslated' => $count( 'Of them, those left untranslated in the language on purpose.' ),
			'market_pages'      => $count( 'Of them, those whose archives the language shows as market pages (`market_page_taxonomies` in `GET /settings`). 0 in other languages.' ),
		);

		return array(
			'type'        => 'object',
			'description' => 'The facts of launching a language, as the Go live confirmation shows them, from the dry run and, written as done, from the launch itself. At every level `total = translated + draft + missing + left_untranslated + market_pages` (terms have no `draft`): `posts` counts pages and posts, `terms` categories and tags, and the top level both together. `translated` leaves out items left untranslated on purpose and market pages, as the Overview and `GET /status` do. The sentence about pages and posts counts pages and posts only: "of N" is `posts.total - posts.left_untranslated - posts.market_pages`, and the number visitors see is `posts.translated`. In a language that shows market pages it says instead how many market pages and pages of its own visitors will see, and how many pages and posts stay at the address of a language that stands in ("Visitors will see 76 market pages and 3 pages of its own in German (Austria) at …/at/. 430 pages and posts stay at their German address."); pages of its own are `posts.translated` and the published pages and posts written in the language, which none of the counts holds, and what stays counts the items left untranslated there that are published in a language that stands in, as the Overview counts them, so a page that exists only in English is not said to stay at a German address. Each part is there only when its count is not 0. A sentence of its own says which archives a language shows ("4 categories and 2 tags are shown as market pages."). The sentence about the other categories and tags counts `terms.missing`, and in a language that shows market pages `terms.left_untranslated` too: none is missing there, but its menus link them at another address. The sentences name the language that stands in: under `fallback` the first language of the fallback chain, under `market_pages` every one with the language\'s base language, nearest first ("German (Austria) or German" for a German (Switzerland) that falls back to German (Austria)).',
			'required'    => array( 'url', 'total', 'translated', 'draft', 'missing', 'left_untranslated', 'market_pages', 'posts', 'terms', 'content_policy', 'switcher_placed', 'indexnow', 'x_default', 'sentences' ),
			'properties'  => array(
				'url'               => array(
					'type'        => 'string',
					'format'      => 'uri',
					'description' => 'The language\'s home, which visitors can reach once it is live.',
				),
				'total'             => $count( 'Pages, posts and terms together: `posts.total + terms.total`.' ),
				'translated'        => $count( '`posts.translated + terms.translated`.' ),
				'draft'             => $count( '`posts.draft`; terms have no drafts.' ),
				'missing'           => $count( '`posts.missing + terms.missing`.' ),
				'left_untranslated' => $count( '`posts.left_untranslated + terms.left_untranslated`.' ),
				'market_pages'      => $count( '`posts.market_pages + terms.market_pages`.' ),
				'posts'             => array(
					'type'        => 'object',
					'description' => 'Pages and posts.',
					'required'    => array_keys( $posts ),
					'properties'  => $posts,
				),
				'terms'             => array(
					'type'        => 'object',
					'description' => 'Categories, tags and other terms.',
					'required'    => array_keys( $terms ),
					'properties'  => $terms,
				),
				'content_policy'    => array(
					'type'        => 'string',
					'enum'        => Edition::CONTENT_POLICIES,
					'description' => 'What visitors get where a page or post is a draft or missing: `hide` leaves it out of the language\'s pages, `fallback` shows the version of the language that stands in (the first of its fallback chain) instead, hidden from search engines, and `market_pages` shows the chosen kinds of pages of the language that stands in at the language\'s own address, with its own details, while other pages and posts stay at their own address; the archives of the chosen categories, tags and other terms likewise.',
				),
				'switcher_placed'   => array(
					'type'        => 'boolean',
					'description' => 'Whether the language switcher is placed: stored on the site, or asked for by a page within the last 30 days, as `placed` of `GET /switcher/placements` says.',
				),
				'indexnow'          => array(
					'type'        => 'boolean',
					'description' => 'Whether search engines are also told through IndexNow, a few minutes after the launch: the setting `indexnow` is on, the site does not discourage search engines and its addresses are readable (no plain permalinks). A sentence then follows the one about language links and the sitemap.',
				),
				'x_default'         => array(
					'type'        => 'boolean',
					'description' => 'Whether the setting `x_default` names this language, so that once it is live its pages are the default version for search engines (`x-default`). A sentence then says so, after the search engine sentences.',
				),
				'sentences'         => array(
					'type'        => 'array',
					'description' => 'The same facts in words, also the answer\'s `summary`. The dry run says what going live will change ("French becomes visible at example.com/fr/.", "Visitors will see 1 of 31 pages and posts in French. 30 are missing. They are left out of French pages."), the launch what it changed ("French is live at example.com/fr/.", "Visitors can see 1 of 31 pages and posts in French. …"). When categories or tags have no version in the language (`terms.missing` above zero, in a language that shows market pages also `terms.left_untranslated`), one sentence after the one about pages and posts (or after the address) says what visitors see of them, the same before and after going live and worded by `content_policy`: under `fallback` and `market_pages` "6 categories and tags have no French version yet. French lists of categories and tags leave them out, and French menus link to their English versions instead.", otherwise "6 categories and tags have no French version yet, so French pages leave them out, also in menus." In other languages, items left untranslated on purpose never count. WordPress\'s default category counts until it has a version, so most first launches have this sentence.',
					'items'       => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * What hiding a language does, or did.
	 *
	 * @return array<string,mixed>
	 */
	private static function hide_facts(): array {
		return array(
			'type'        => 'object',
			'description' => 'The facts of hiding a language, in the words of the Hide dialog, from the dry run and, written as done, from the hide itself. Hiding gives visitors a 404 on the language\'s pages and takes it out of the language switcher, the language links and the sitemap, so search engines drop its pages over time; its translations stay. It is not a harmless undo of launching.',
			'required'    => array( 'url', 'public', 'sentences' ),
			'properties'  => array(
				'url'       => array(
					'type'        => 'string',
					'format'      => 'uri',
					'description' => 'The language\'s home, which answers 404 to visitors while the language is hidden.',
				),
				'public'    => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Pages and posts visitors see in the language now, which start to answer 404: its published translations and its market pages (the launch facts\' `posts.translated` and `posts.market_pages`), and the published pages and posts written in it.',
				),
				'sentences' => array(
					'type'        => 'array',
					'description' => 'The same facts in words, also the answer\'s `summary`: "Visitors get a 404 on French pages until you make French live again. 1 page or post is public in French now.", "The language switcher, the language links and the sitemap leave French out. Search engines drop the French pages over time." and "Your French translations stay." The hide itself starts with "French is hidden. Visitors get a 404 on French pages until you make French live again."',
					'items'       => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * A post's equivalents, as `GET /content/{kind}/{id}` lists them.
	 *
	 * @return array<string,mixed>
	 */
	private static function equivalents(): array {
		return array(
			'type'                 => 'object',
			'description'          => 'Language ID → the post of that language that stands for this one without being a version of it (`PUT /content/{kind}/{id}/equivalents`). Posts that moved to another language, or became a version of this one, are left out. Empty for terms.',
			'additionalProperties' => self::object(
				array(
					'id'       => self::id(),
					'title'    => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Its title as plain text; null when the caller may not read it.',
					),
					'status'   => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'WordPress\'s status of it (`publish`, `draft`, …); null when the caller may not read it.',
					),
					'url'      => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'uri',
						'description' => 'Its address once it is published, else null.',
					),
					'editable' => array(
						'type'        => 'boolean',
						'description' => 'Whether the caller may edit it (WordPress\'s `edit_post`). When it is false, lead the person to `url`, not to its edit screen, which refuses them; without a `url` it has no page to lead to.',
					),
				)
			),
		);
	}

	/**
	 * The result of copying a post.
	 *
	 * @return array<string,mixed>
	 */
	private static function copy_result(): array {
		$term_list = array(
			'type'  => 'array',
			'items' => array( 'type' => 'object' ),
		);

		$schema = self::object(
			self::change_fields( 'copy' ) + array(
				'post_id'      => self::nullable( self::id() ),
				'source_id'    => self::id(),
				'edition'      => array( 'type' => 'string' ),
				'role'         => array(
					'type'        => 'string',
					'enum'        => array( GroupMeta::ROLE_TRANSLATION, GroupMeta::ROLE_ADAPTATION ),
					'description' => 'What the copy is: the `role` the request asked for.',
				),
				'status'       => array(
					'type'        => 'string',
					'enum'        => InheritedStatus::ORDER,
					'description' => 'The status the copy got: the one asked for, unless the original is less public, and `draft` with `html_removed`.',
				),
				'group'        => self::nullable( array( 'type' => 'string' ) ),
				'parent'       => self::object(
					array(
						'source'              => array( 'type' => 'integer' ),
						'copy'                => array( 'type' => 'integer' ),
						'missing_translation' => array( 'type' => 'boolean' ),
					)
				),
				'terms'        => self::object(
					array(
						'mapped'   => $term_list,
						'copied'   => $term_list,
						'left_off' => array(
							'description' => 'Terms of translated taxonomies (`taxonomy`, `term`, `name`) the original carries that have no version in the copy\'s language yet. They wait: the copy gets each one as soon as it has a version in that language, whichever way the version is made (a run, an agent\'s parts, a copy or a link), and WordPress\'s default category of another language that stood in for them goes then. A dry run writes nothing.',
						) + $term_list,
					)
				),
				'post'         => self::nullable( self::ref( 'ContentDetail' ) ),
				'next_step'    => self::success_next_step( 'Set when the copy is not published (a draft, or a pending, private or scheduled copy, since a copy is never more public than its original): it still has the original\'s text, so translate its parts next (`cli` and `api` fetch them), and publish it with them when the original is published. For an adapted version: change what differs, then publish it (`cli` and `api` open the copy). Null for a published copy.' ),
				'unlinked_id'  => self::nullable(
					self::id() + array(
						'description' => 'The post of the language\'s version in the trash, which does not count: the copy takes its place, and it left the page\'s translations, still in the trash (on a dry run, it would; the dry run changes nothing). Null when the language has no version in the trash.',
					)
				),
				'html_removed' => self::html_removed( 'the original has. The first update by someone who may publish any HTML puts it back; an adapted version, which no update writes into, gets it back in the editor' ),
			)
		);

		$schema['properties']['summary'] = array( 'description' => 'On every dry run, and on the real call for an adapted version (what it does, and the address a child page gets when its parent has no version in the language), for a post that was kept only in its own language until this copy, and with `html_removed`, whose `message` it repeats.' ) + self::summary();

		return $schema;
	}

	/**
	 * What WordPress removed from a new translation.
	 *
	 * @param string $what What of it, and how it comes back, to end the first sentence.
	 * @return array<string,mixed>
	 */
	private static function html_removed( string $what ): array {
		return self::nullable(
			self::object(
				array(
					'code'    => array(
						'type'        => 'string',
						'description' => '`sitechorus_html_removed`.',
					),
					'message' => array( 'type' => 'string' ),
					'tags'    => array(
						'type'        => 'array',
						'description' => 'What was removed, as `details.tags` of `sitechorus_html_removed` names it: elements (`iframe`), attributes (`img srcset`) and so on.',
						'items'       => array( 'type' => 'string' ),
					),
				)
			) + array(
				'description' => 'Set when WordPress removed HTML from the new translation while saving it (for a dry run, when it would), because the caller may not publish that HTML, and the translation is therefore a draft: what ' . $what . '. Null when nothing is missing.',
			)
		);
	}

	/**
	 * The report of a term copy: the post copy's envelope with `term_id` in
	 * place of `post_id` and no `terms` list.
	 *
	 * @return array<string,mixed>
	 */
	private static function term_copy_result(): array {
		return self::object(
			self::change_fields( 'copy' ) + array(
				'term_id'   => self::nullable( self::id() ),
				'source_id' => self::id(),
				'edition'   => array( 'type' => 'string' ),
				'taxonomy'  => array( 'type' => 'string' ),
				'group'     => self::nullable( array( 'type' => 'string' ) ),
				'parent'    => self::object(
					array(
						'source'              => array(
							'type'        => 'integer',
							'description' => 'The original\'s parent term, 0 at the top level.',
						),
						'id'                  => array(
							'type'        => 'integer',
							'description' => 'The parent of the new term: the parent\'s translation in the edition, 0 when it has none.',
						),
						'missing_translation' => array( 'type' => 'boolean' ),
					)
				),
				'term'      => self::nullable( self::ref( 'ContentDetail' ) ),
				'next_step' => self::success_next_step( 'Always null: terms have no drafts.' ),
			)
		);
	}

	/**
	 * A map of rules from files by name, for `rule_sources`.
	 *
	 * @param array $rules Rules a name can have.
	 * @phpstan-param list<string> $rules
	 * @return array<string,mixed>
	 */
	private static function rule_sources_map( array $rules ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => array(
				'type'                 => 'object',
				'required'             => array( 'rule', 'file', 'plugin' ),
				'additionalProperties' => false,
				'properties'           => array(
					'rule'   => array(
						'type' => 'string',
						'enum' => $rules,
					),
					'file'   => array(
						'type'        => 'string',
						'description' => 'The file, from the WordPress folder.',
					),
					'plugin' => array(
						'type'        => 'string',
						'description' => 'The name of the theme or plugin.',
					),
				),
			),
		);
	}

	/**
	 * Settings fields.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function settings_fields(): array {
		return array(
			'delete_data_on_uninstall'           => array( 'type' => 'boolean' ),
			'translatable_post_types'            => self::described( self::nullable( self::strings() ), 'Post types that are translated. Default null: every public post type except WooCommerce\'s products, the parts a site is built from, and the post types a `wpml-config.xml` declares translatable. A list replaces the default; one that names `product` translates WooCommerce\'s products (see `type_notes`).' ),
			'translatable_taxonomies'            => self::described( self::nullable( self::strings() ), 'Taxonomies that are translated. Default null: every public taxonomy except those only WooCommerce\'s products use, and those a `wpml-config.xml` declares translatable. A list replaces the default.' ),
			'untranslated_post_types'            => self::described( self::strings(), 'Post types kept in their own language: their items are left untranslated in every other language on purpose (status `left_untranslated`, not missing). They stay translatable, so a run or copy that names an item still translates it. Default empty.' ),
			'untranslated_taxonomies'            => self::described( self::strings(), 'Taxonomies kept in their own language, as `untranslated_post_types`. Default empty.' ),
			'market_page_post_types'             => self::described( self::strings(), 'Post types a market language (`content_policy: "market_pages"`) shows as market pages: where it has no version of its own, it shows the version of the nearest language of its fallback chain that shares its base language, at its own address and with its own details. Only translatable, public post types and WooCommerce\'s products: media files and the parts a site is built from never can be, and naming one is refused with 400 `sitechorus_invalid_setting`. WooCommerce\'s products need not be translatable: a market page shows the one product with its price and stock, and every other language leaves it untranslated (`left_untranslated`). A type that stops being translatable leaves the list by itself. Default empty, so no page is a market page until a type is chosen.' ),
			'market_page_taxonomies'             => self::described( self::strings(), 'Taxonomies whose archives a market language (`content_policy: "market_pages"`) shows as market pages: where a category, tag or other term has no version in it, it shows the archive of the nearest language of its fallback chain that shares its base language, at its own address. The archive lists the pages and posts the market language shows, and is shown only while it lists at least one. Only translatable taxonomies with public archives and those of WooCommerce\'s products, translatable or not; naming another is refused with 400 `sitechorus_invalid_setting`. A taxonomy that stops being translatable leaves the list by itself. Default empty.' ),
			'glossary'                           => array(
				'type'        => 'array',
				'maxItems'    => Settings::GLOSSARY_LIMIT,
				'description' => 'Terms that are always translated the same way. `term` is in the main language; `translations` holds the text per edition ID. Sent to every translation source with the batch. A change replaces the whole list.',
				'items'       => array(
					'type'       => 'object',
					'required'   => array( 'term' ),
					'properties' => array(
						'term'         => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => TranslationSettingsInput::TEXT_LIMIT,
						),
						'translations' => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'      => 'string',
								'maxLength' => TranslationSettingsInput::TEXT_LIMIT,
							),
						),
						'note'         => array(
							'type'      => 'string',
							'maxLength' => TranslationSettingsInput::TEXT_LIMIT,
						),
					),
				),
			),
			'translation_notes'                  => array(
				'type'                 => 'object',
				'description'          => 'The translation notes of each edition, by edition ID: the form of address, where the readers live, how to write measurements and facts that hold in one country, and the site\'s instructions. SiteChorus turns them into English lines that every translation source gets for that edition, agents included (`translator_lines` of `GET /editions/{id}`, `notes.lines` of the segments document). A change replaces the whole object, and fields a note leaves out take their defaults; a note with only defaults is not stored. Editions without an entry use the defaults: `default` form of address, no instructions, the default readers (`readers` absent: the country of their own market details, else the region of their language tag, else many countries), `original_first` and `explain`. Each problem is refused with 400 `sitechorus_invalid_setting` at its field, such as `translation_notes.en.readers`.',
				'additionalProperties' => array(
					'type'       => 'object',
					'properties' => array(
						'form_of_address' => self::form_of_address(),
						'instructions'    => array(
							'type'        => 'string',
							'maxLength'   => Settings::INSTRUCTIONS_LIMIT,
							'description' => 'The site\'s own instructions, sent last, so they can refine every line above them. Empty for none.',
						),
						'readers'         => array(
							'type'        => array( 'string', 'null' ),
							'minLength'   => 1,
							'maxLength'   => Settings::READERS_PLACE_LIMIT,
							'description' => 'Where the readers live: `everywhere` for readers in many countries, or the name of a country or region as plain text, such as "United Kingdom". Absent (or null in a change) for the language\'s default, the first that applies: the English name of the country of its own market details (`market.country` `DE` gives "Germany", also for a plain `de` tag; never details it borrows along its fallback chain), the region of a tag with a region subtag that the bundled languages list has (`en-GB` gives "United Kingdom", `de-AT` "Austria"), else `everywhere` (`en`, `de`, `es-419`, `ca-valencia`). A change that names the default stores it as absent, so `everywhere` is stored for a language whose default is a place. A language without a stored place follows its default when its market details change.',
							'examples'    => array( 'everywhere', 'United Kingdom' ),
						),
						'measurements'    => array(
							'type'        => 'string',
							'enum'        => Settings::MEASUREMENTS,
							'default'     => Settings::MEASUREMENTS[0],
							'description' => 'How the translation writes measurements: `original_first` (the default) keeps the original\'s values and adds the readers\' units in brackets, `readers_first` gives the readers\' units with the original\'s values in brackets, `as_written` keeps them as the original writes them. Doses, lab values and nutrients are never converted unless the instructions ask for it. For an edition with market details of its own, `original_first` and `readers_first` also name the market\'s units ("The readers use metric units." or "The readers use imperial units.").',
						),
						'local_facts'     => array(
							'type'        => 'string',
							'enum'        => Settings::LOCAL_FACTS,
							'default'     => Settings::LOCAL_FACTS[0],
							'description' => 'Facts that hold in one country, such as laws, health insurance, public offices, phone numbers and prices: `explain` (the default) says which country they apply to, with a short hint for readers elsewhere where it helps; `keep` translates them as the original states them.',
						),
					),
				),
			),
			'translatable_meta_keys'             => array(
				'type'        => 'array',
				'description' => 'Custom fields (post meta keys) whose text is translated. Keys starting with `_sitechorus_`, `_wp_` or `_edit_` are refused. The filter `sitechorus_translatable_meta_keys` adjusts the list per post type.',
				'items'       => array(
					'type'      => 'string',
					'minLength' => 1,
				),
			),
			'copied_meta_keys'                   => array(
				'type'        => 'array',
				'description' => 'Custom fields (post meta keys) copied unchanged into new translations, default empty. The key rules of `translatable_meta_keys` apply, and a key may be in only one of `translatable_meta_keys`, `copied_meta_keys` and `ignored_meta_keys`. A key in none of them follows the rule a theme\'s or plugin\'s `wpml-config.xml` declares (see `rule_sources`), else it is left alone.',
				'items'       => array(
					'type'      => 'string',
					'minLength' => 1,
				),
			),
			'ignored_meta_keys'                  => array(
				'type'        => 'array',
				'description' => 'Custom fields (post meta keys) a person chose to leave alone, default empty: neither translated nor copied, whatever a theme\'s or plugin\'s `wpml-config.xml` declares. The key rules of `translatable_meta_keys` apply, and a key may be in only one of the three lists.',
				'items'       => array(
					'type'      => 'string',
					'minLength' => 1,
				),
			),
			'roles'                              => array(
				'type'                 => 'object',
				'description'          => 'Who may translate (`sitechorus_translate`) and manage languages and settings (`sitechorus_manage`), by role name. Reads list every role of the site: the stored setting, or the defaults as they are applied when nothing is stored. A change sets the rights it names; other roles keep theirs. Unknown roles are refused, and so is a change that leaves no role with `manage`. The stored setting is the source of truth: it is applied to the roles at once and again whenever the plugin updates its capabilities.',
				'additionalProperties' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'translate' => array( 'type' => 'boolean' ),
						'manage'    => array( 'type' => 'boolean' ),
					),
				),
				'examples'             => array(
					array(
						'administrator' => array(
							'translate' => true,
							'manage'    => true,
						),
						'editor'        => array(
							'translate' => true,
							'manage'    => false,
						),
					),
				),
			),
			'run_paid_jobs_without_confirmation' => array(
				'type'        => 'boolean',
				'description' => 'Whether runs with a paid source start without a confirmed estimate. Default false. Caps still apply.',
			),
			'keep_activity'                      => array(
				'type'        => 'string',
				'enum'        => Settings::KEEP_ACTIVITY,
				'default'     => Settings::KEEP_ACTIVITY_DEFAULT,
				'description' => 'How long Activity keeps an entry: `90_days`, `1_year` (the default), `2_years` or `forever`. Once a day, the daily cleanup deletes older entries in batches, except `personal_data_erased` and `roles_changed` entries, which are kept; `forever` deletes none. Another value is refused with 400 `sitechorus_invalid_setting`, which names the allowed values.',
			),
			'keep_old_change_records'            => array(
				'type'        => 'string',
				'enum'        => Settings::KEEP_OLD_CHANGE_RECORDS,
				'default'     => Settings::KEEP_OLD_CHANGE_RECORDS_DEFAULT,
				'description' => 'How long a translation\'s previous baseline (its record of the original before it was last brought up to date) is kept once a newer one replaced it, counted from when the newer one was made: `3_months`, `1_year` (the default) or `forever`. The daily cleanup deletes older ones; the current baseline (`BaselineRef`) and a pending update are always kept. Another value is refused with 400 `sitechorus_invalid_setting`, which names the allowed values.',
			),
			'x_default'                          => array(
				'type'        => array( 'string', 'null' ),
				'pattern'     => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
				'description' => 'Which version search engines show to people whose language the site does not have (`x-default` in hreflang links and sitemaps): an edition\'s ID, hidden or live, `none` to leave `x-default` out, or null (the default) for the main edition. `x-default` appears only on pages whose hreflang links include that edition\'s version, so a hidden edition gives pages no `x-default` until it goes live. Deleting the edition sets it back to null.',
				'examples'    => array( 'de', 'none' ),
			),
			'suggestion'                         => self::suggestion_field(),
			'setup'                              => array(
				'type'                 => 'object',
				'description'          => 'Answers to the setup checklist of the Overview: `translate_by_hand` ("I will translate by hand", step 2) and `switcher_placed` ("Place it myself", step 3). A change sets the flags it names. Adding a language clears `translate_by_hand`, so step 2 asks again for the new language.',
				'additionalProperties' => false,
				'properties'           => array(
					'translate_by_hand' => array( 'type' => 'boolean' ),
					'switcher_placed'   => array( 'type' => 'boolean' ),
				),
			),
			'bases'                              => array(
				'type'                 => 'object',
				'description'          => 'Translated address bases by non-main edition ID: `taxonomies` and `post_types` by name (every translatable one with a rewrite base or an archive), `author`, `search`, `page` (the pagination word) and `front`: the fixed words at the start of the permalink structure (`thema` of `/thema/%postname%/`, without slashes; several segments such as `blog/artikel` allowed). With a translated front, every address WordPress builds with it starts with the edition\'s front: posts, date and author archives, and the taxonomies and post types whose rewrite uses the front, each with its own translated base after it; pages, search and the home\'s feeds never carry it. The front works only with readable addresses and a structure that starts with fixed words; otherwise it is kept and has no effect. `bases_main` lists what each key translates. Every key is optional; a missing or empty value means the main edition\'s base. A post type\'s one value replaces both its single and its archive base. Values are lowercase slug segments, slashes allowed between them, at most ' . BasesInput::MAX_LENGTH . ' characters; the first segment is neither an edition prefix nor a word WordPress reserves. Within one edition no two parts may have the same address: full paths are compared, the front included, counting the main bases it keeps, and the front keeps its main path too, whose addresses redirect. The main edition always uses the permalink settings of WordPress. A change replaces the whole entry of each edition it names.',
				'additionalProperties' => self::bases_entry( array( 'type' => array( 'string', 'null' ) ) ),
				'examples'             => array(
					array(
						'de' => array(
							'taxonomies' => array(
								'category' => 'c',
								'post_tag' => 't',
							),
							'post_types' => array( 'product' => 'produkte' ),
							'author'     => 'autor',
							'search'     => 'suche',
							'page'       => 'seite',
							'front'      => 'beitraege',
						),
					),
				),
			),
		);
	}

	/**
	 * The suggestion bar's settings.
	 *
	 * @return array<string,mixed>
	 */
	private static function suggestion_field(): array {
		$text = array(
			'type'      => array( 'string', 'null' ),
			'maxLength' => Settings::SUGGESTION_TEXT_LIMIT,
		);

		return array(
			'type'                 => 'object',
			'description'          => 'The bar that suggests a visitor\'s language (off by default). When on, front-end pages for visitors who cannot translate get a 2 KB deferred script that compares the browser\'s languages with the live languages, reads the page\'s hreflang links and shows a bar linking the page in the first matching language, or that language\'s home with `home_when_missing`. It never redirects and sets no cookie. `texts` holds the texts a person changed per edition ID (each at most ' . Settings::SUGGESTION_TEXT_LIMIT . ' characters; a text sets it, null or an empty text goes back to the plugin\'s translation, null for an edition removes all of its texts). A change sets the fields it names; the others stay.',
			'additionalProperties' => false,
			'properties'           => array(
				'enabled'           => array( 'type' => 'boolean' ),
				'position'          => array(
					'type' => 'string',
					'enum' => Settings::SUGGESTION_POSITIONS,
				),
				'home_when_missing' => array(
					'type'        => 'boolean',
					'description' => 'Suggest the language\'s home page when the page has no version in it.',
				),
				'texts'             => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'                 => array( 'object', 'null' ),
						'additionalProperties' => false,
						'properties'           => array(
							'message'      => $text,
							'home_message' => $text,
							'go'           => $text,
							'close'        => $text,
						),
					),
				),
			),
			'examples'             => array(
				array(
					'enabled'           => true,
					'position'          => 'bottom',
					'home_when_missing' => false,
					'texts'             => array( 'de' => array( 'message' => 'Diese Seite gibt es auch auf Deutsch.' ) ),
				),
			),
		);
	}

	/**
	 * One edition's entry of the translated bases.
	 *
	 * @param array<string,mixed> $value Schema of one value.
	 * @return array<string,mixed>
	 */
	private static function bases_entry( array $value ): array {
		return array(
			'type'                 => array( 'object', 'null' ),
			'additionalProperties' => false,
			'properties'           => array(
				'taxonomies' => array(
					'type'                 => 'object',
					'additionalProperties' => $value,
				),
				'post_types' => array(
					'type'                 => 'object',
					'additionalProperties' => $value,
				),
				'author'     => $value,
				'search'     => $value,
				'page'       => $value,
				'front'      => $value,
			),
		);
	}

	/**
	 * Fields every change report has.
	 *
	 * @param string ...$actions Action names.
	 * @return array<string,array<string,mixed>>
	 */
	private static function change_fields( string ...$actions ): array {
		return array(
			'action'  => array(
				'type' => 'string',
				'enum' => $actions,
			),
			'dry_run' => array( 'type' => 'boolean' ),
			'changed' => array(
				'type'        => 'boolean',
				'description' => 'Whether something changed, or for a dry run would change.',
			),
		);
	}

	/**
	 * What `GET /settings` answers about IndexNow.
	 *
	 * @return array<string,mixed>
	 */
	private static function indexnow_state(): array {
		$last = self::object(
			array(
				'at'        => self::timestamp(),
				'kind'      => self::described(
					array(
						'type' => 'string',
						'enum' => array( 'changes', 'launch' ),
					),
					'`changes` for new and changed pages, `launch` for a language that went live, and for the market pages of a live market language that started showing pages of another language (its `sentence` says "market pages").'
				),
				'edition'   => self::described( self::nullable( array( 'type' => 'string' ) ), 'The language of a launch; null for changed pages.' ),
				'host'      => self::described( array( 'type' => 'string' ), 'The host the request was for, such as `www.example.com`.' ),
				'addresses' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'result'    => self::described(
					array(
						'type' => 'string',
						'enum' => array( 'accepted', 'refused', 'waiting', 'unclear' ),
					),
					'`accepted` (200 or 202), `refused` (400, 403 or 422: not sent again), `waiting` (429: everything unsent waits for `Retry-After` or an hour) or `unclear` (no answer, a timeout or another status: not sent again).'
				),
				'status'    => self::described( self::nullable( array( 'type' => 'integer' ) ), 'The HTTP status; null for an unclear outcome.' ),
				'sentence'  => self::described( array( 'type' => 'string' ), 'The result in one sentence, with what to fix after a refusal. After a 403 (IndexNow could not read the key file) it holds the key file\'s address only for people with the capability `sitechorus_manage`.' ),
			)
		);

		return array_merge(
			self::object(
				array(
					'enabled'      => self::described( array( 'type' => 'boolean' ), 'Whether search engines are told about new and changed pages through IndexNow. Off by default.' ),
					'key_url'      => self::described( self::nullable( array( 'type' => 'string' ) ), 'The key file on the site\'s own address. Whoever has the key can send addresses to IndexNow in the site\'s name, so this is null for everyone without the capability `sitechorus_manage`; also null while the setting is off, and on the dry run that turns it on for the first time, because the key is made then. While it is on, `/<key>.txt` answers with the key on every host the site answers (with pretty permalinks).' ),
					'other_sender' => self::described( self::nullable( array( 'type' => 'string' ) ), 'An active plugin that already tells search engines about new and changed pages (`IndexNow` or `Rank Math`, or a name the filter `sitechorus_indexnow_sender` gives), or null. SiteChorus then sends only languages that go live.' ),
					'pending'      => self::object(
						array(
							'pages'    => self::described(
								array(
									'type'    => 'integer',
									'minimum' => 0,
								),
								'New and changed pages that wait to be sent.'
							),
							'launches' => self::described( self::strings(), 'Languages whose launch still waits to be sent, oldest first: those that went live, and live market languages that started showing pages of another language, whose market pages and the archives they show wait.' ),
						)
					),
					'last'         => self::described( self::nullable( $last ), 'The last run\'s result; null before the first run that sent something. When a run sent to several hosts, a refusal or an unclear outcome shows before a success.' ),
					'sentence'     => self::described( array( 'type' => 'string' ), 'What SiteChorus does now, in one sentence. While the setting is on and nothing goes out, it says why: the site discourages search engines, or its addresses are not readable (plain permalinks), so IndexNow cannot fetch the key.' ),
				)
			),
			array(
				'description' => 'Read-only state of telling search engines about new and changed pages through IndexNow; change it with `indexnow: { enabled }`. A few minutes after a page in a live language is published, loses its password or changes its title, content, excerpt or address, a background action sends its address to api.indexnow.org, at most one request per host every 10 minutes and 10,000 addresses per request; a language that goes live sends its home, categories and tags, and pages and posts once. Pages with a password and addresses on a host that is not the home of a live language are never sent.',
				'examples'    => array(
					array(
						'enabled'      => true,
						'key_url'      => 'https://www.example.com/5f1c0e2b9a4d4c7e8f3a6b1d2c9e0f47.txt',
						'other_sender' => null,
						'pending'      => array(
							'pages'    => 3,
							'launches' => array(),
						),
						'last'         => array(
							'at'        => '2026-12-16T09:40:12Z',
							'kind'      => 'changes',
							'edition'   => null,
							'host'      => 'www.example.com',
							'addresses' => 12,
							'result'    => 'accepted',
							'status'    => 202,
							'sentence'  => 'Told search engines about 12 new or changed pages.',
						),
						'sentence'     => 'SiteChorus tells search engines about new and changed pages in your live languages a few minutes after they change.',
					),
				),
			)
		);
	}

	/**
	 * The market details of a language, as editions carry them, or as the
	 * body of `PUT /editions/{id}/market`, which also takes `dry_run`.
	 *
	 * @param bool $input Whether it is the request body.
	 * @return array<string,mixed>
	 */
	private static function market( bool $input ): array {
		$schema = array(
			'type'                 => 'object',
			'description'          => 'The market details of a language: the country it is for, with its currency, its units and extra details themes and plugins read (`sitechorus_market()`). They let the language show market pages (`content_policy: "market_pages"`). Translation sources are told that the readers live in the country, unless the language\'s notes name a place, and which units they use when measurements are converted (`translator_lines`). A change that alters those lines offers to translate the language again (`notes_changed` in `GET /status`), except for the main language.',
			'required'             => array( 'country' ),
			'additionalProperties' => false,
			'properties'           => array(
				'country'  => array(
					'type'        => 'string',
					'pattern'     => '^[A-Z]{2}$',
					'description' => 'ISO 3166-1 country code, such as `AT`. It may differ from the region of the language\'s tag.',
					'examples'    => array( 'AT' ),
				),
				'currency' => array(
					'type'        => array( 'string', 'null' ),
					'pattern'     => '^[A-Z]{3}$',
					'description' => 'ISO 4217 currency code, such as `EUR`, or null.',
					'examples'    => array( 'EUR' ),
				),
				'units'    => array(
					'type'        => 'string',
					'enum'        => array( 'metric', 'imperial' ),
					'default'     => 'metric',
					'description' => 'The units its pages use.',
				),
				'data'     => array(
					'type'                 => 'object',
					'default'              => (object) array(),
					'description'          => 'Extra details by short lowercase key (`^[a-z0-9_]{1,64}$`): text of at most 1,000 characters, numbers, or true and false, such as `{ "partner_tag": "at-21", "vat_rate": 20 }`. Numbers and true and false keep their type.',
					'additionalProperties' => array(
						'type' => array( 'string', 'number', 'boolean' ),
					),
				),
			),
		);

		if ( $input ) {
			$schema['properties']['dry_run'] = self::dry_run();
		}

		return $schema;
	}

	/**
	 * The `dry_run` flag a write's JSON body may carry instead of the query string.
	 *
	 * @return array<string,mixed>
	 */
	private static function dry_run(): array {
		return array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Report what would happen without changing anything. Same as the `dry_run` query parameter.',
		);
	}

	/**
	 * Objects moved or removed when an edition is deleted.
	 *
	 * @param string $description What the list holds.
	 * @param string $left_group  What `left_group` says for it.
	 * @return array<string,mixed>
	 */
	private static function moved_list( string $description, string $left_group ): array {
		return array(
			'type'        => 'array',
			'description' => $description,
			'items'       => self::object(
				array(
					'kind'         => self::kind(),
					'id'           => self::id(),
					'type'         => array(
						'type'        => 'string',
						'description' => 'The post type or taxonomy, such as `page` or `category`.',
					),
					'title'        => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'The title, or a term\'s name, as plain text from before the change, so a deleted term is still named; null when the caller may not read it.',
					),
					'left_group'   => array(
						'type'        => 'boolean',
						'description' => $left_group,
					),
					'group_member' => array(
						'type'        => array( 'object', 'null' ),
						'description' => 'For a move that leaves its group (`left_group: true`): the group\'s member that is already in the target language and stays linked to the original. The moved object becomes a separate page or term in that language. Null otherwise, and always for posts sent to the trash and deleted terms.',
						'required'    => array( 'id', 'title' ),
						'properties'  => array(
							'id'    => self::id(),
							'title' => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'The member\'s title, or a term\'s name, as plain text; null when the caller may not read it.',
							),
						),
					),
				)
			),
		);
	}

	/**
	 * The posts and terms deleting a language moved to another one: the
	 * list of `moved_list()` with what each item is afterwards.
	 *
	 * @return array<string,mixed>
	 */
	private static function moved_items(): array {
		$list = self::moved_list( 'With `reassign_to`: the posts and terms moved to that language, which get its addresses. Each says what it is afterwards: its `post_status`, its `role` in its group and the `original` it is now a translation of. The `summary` says what visitors of that language see of them.', 'True when the object leaves its translations because the target language already has a version of the same original.' );

		$list['items']['properties'] += array(
			'post_status' => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'WordPress\'s status of a moved page or post (`publish`, `draft`, `pending`, `private`, `future`), which the move does not change: visitors of the target language see it only when it is `publish` and the language is live. Null for terms.',
			),
			'role'        => array(
				'type'        => array( 'string', 'null' ),
				'enum'        => array( GroupMeta::ROLE_ORIGINAL, GroupMeta::ROLE_TRANSLATION, GroupMeta::ROLE_ADAPTATION, null ),
				'description' => 'Its role in its translation group after the move: `original`, `translation` or `adaptation` (an adapted version). Null when it is in no group afterwards, because it had none or it left its group (`left_group: true`).',
			),
			'original'    => array(
				'type'        => array( 'object', 'null' ),
				'description' => 'For `role: "translation"` and `"adaptation"`: the original it is now a version of, in the target language\'s group. Null otherwise.',
				'required'    => array( 'id', 'title' ),
				'properties'  => array(
					'id'    => self::id(),
					'title' => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'The original\'s title, or a term\'s name, as plain text; null when the caller may not read it.',
					),
				),
			),
		);
		$list['items']['required']    = array_keys( $list['items']['properties'] );
		$list['items']                = self::with_new_slug( $list['items'] );

		return $list;
	}

	/**
	 * What the original changed outside its texts.
	 *
	 * @return array<string,mixed>
	 */
	private static function markup_changes(): array {
		return array(
			'type'        => 'array',
			'description' => 'What the original changed outside its texts and an update carries over, unless someone changed the same in the translation. Nothing is translated for it, and all of it counts as one changed part. Empty for an adapted version and for a translation in another format than its original.',
			'items'       => array(
				'type'       => 'object',
				'required'   => array( 'change', 'what', 'about' ),
				'properties' => array(
					'change' => array(
						'type' => 'string',
						'enum' => array( MarkupChanges::CHANGED, MarkupChanges::ADDED, MarkupChanges::REMOVED, MarkupChanges::MOVED ),
					),
					'what'   => array(
						'type'        => 'string',
						'enum'        => array( MarkupChanges::LINK, MarkupChanges::LAYOUT, MarkupChanges::CODE, MarkupChanges::IMAGE, MarkupChanges::OTHER ),
						'description' => '`link`: a link\'s address in a text whose words stayed; `layout`: the markup around texts, such as a heading\'s level or a section\'s color; `code`: a code block, or code in a text whose words stayed; `image`: an image that was replaced, or one without a text; `other`: anything else without a text, such as a form, a video or a ruler.',
					),
					'about'  => array(
						'type'        => 'string',
						'description' => 'What to find it by, at most 80 characters: the text around a link, the first line of code, an image\'s file name, the first text of a section, or the name of anything else, such as `separator`. Empty when there is nothing to name it by.',
					),
				),
			),
		);
	}

	/**
	 * An object that moved to another language, with the slug it got there
	 * when that is not the one it had.
	 *
	 * @param array<string,mixed> $schema Schema of the object.
	 * @return array<string,mixed>
	 */
	private static function with_new_slug( array $schema ): array {
		$schema['properties']['new_slug'] = array(
			'type'        => 'string',
			'description' => 'Only for a site part (a template, template part, synced pattern, navigation menu or another post visitors cannot open) that cannot keep its slug in the language: the free slug it gets there, so the language goes on showing its own. Absent when the slug stays. Pages, posts and terms always keep theirs.',
		);

		return $schema;
	}

	/**
	 * The post type or taxonomy of an object in a list.
	 *
	 * @return array<string,mixed>
	 */
	private static function listed_type(): array {
		return array(
			'type'        => array( 'string', 'null' ),
			'description' => 'The post type or taxonomy, such as `page` or `category`; null when the object no longer exists.',
		);
	}

	/**
	 * The title of an object in a list.
	 *
	 * @return array<string,mixed>
	 */
	private static function listed_title(): array {
		return array(
			'type'        => array( 'string', 'null' ),
			'description' => 'The title, or a term\'s name, as plain text; null when the object no longer exists or the caller may not read it.',
		);
	}

	/**
	 * A list page.
	 *
	 * @param string $item Reference of the item schema.
	 * @return array<string,mixed>
	 */
	private static function page( string $item ): array {
		return self::object(
			array(
				'items'       => array(
					'type'  => 'array',
					'items' => array( '$ref' => $item ),
				),
				'next_cursor' => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'Pass as `cursor` for the next page; null on the last page.',
				),
			)
		);
	}

	/**
	 * An edition address.
	 *
	 * @return array<string,mixed>
	 */
	private static function address(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'mode' ),
			'properties' => array(
				'mode'   => array(
					'type' => 'string',
					'enum' => array( EditionAddress::ROOT, EditionAddress::PREFIX, EditionAddress::DOMAIN ),
				),
				'prefix' => array( 'type' => 'string' ),
				'domain' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * An object with every listed property required.
	 *
	 * @param array<string,array<string,mixed>> $properties Properties.
	 * @return array<string,mixed>
	 */
	private static function object( array $properties ): array {
		return array(
			'type'       => 'object',
			'required'   => array_keys( $properties ),
			'properties' => $properties,
		);
	}

	/**
	 * A schema with a description.
	 *
	 * @param array<string,mixed> $schema      Schema.
	 * @param string              $description Description.
	 * @return array<string,mixed>
	 */
	private static function described( array $schema, string $description ): array {
		return $schema + array( 'description' => $description );
	}

	/**
	 * A schema that also allows null.
	 *
	 * @param array<string,mixed> $schema Schema.
	 * @return array<string,mixed>
	 */
	private static function nullable( array $schema ): array {
		if ( isset( $schema['$ref'] ) ) {
			return array(
				'anyOf' => array(
					$schema,
					array( 'type' => 'null' ),
				),
			);
		}

		$schema['type'] = array( $schema['type'], 'null' );

		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) ) {
			$schema['enum'][] = null;
		}

		return $schema;
	}

	/**
	 * The `next_step` of a successful answer: a `SuccessNextStep`, or null
	 * when there is nothing to add.
	 *
	 * @param string $description When it is set.
	 * @return array<string,mixed>
	 */
	public static function success_next_step( string $description ): array {
		return array(
			'description' => $description,
			'anyOf'       => array(
				self::ref( 'SuccessNextStep' ),
				array( 'type' => 'null' ),
			),
		);
	}

	/**
	 * A reference to a component schema.
	 *
	 * @param string $name Schema name.
	 * @return array<string,string>
	 */
	private static function ref( string $name ): array {
		return array( '$ref' => '#/components/schemas/' . $name );
	}

	/**
	 * A list of strings.
	 *
	 * @return array<string,mixed>
	 */
	private static function strings(): array {
		return array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
	}

	/**
	 * A post or term ID.
	 *
	 * @return array<string,mixed>
	 */
	private static function id(): array {
		return array(
			'type'    => 'integer',
			'minimum' => 1,
		);
	}

	/**
	 * `post` or `term`.
	 *
	 * @return array<string,mixed>
	 */
	private static function kind(): array {
		return array(
			'type' => 'string',
			'enum' => ObjectRef::KINDS,
		);
	}

	/**
	 * A role in a group, or null outside a group.
	 *
	 * @return array<string,mixed>
	 */
	private static function role(): array {
		return self::nullable(
			array(
				'type' => 'string',
				'enum' => GroupMeta::ROLES,
			)
		);
	}

	/**
	 * Translation status, null for originals and unlinked objects.
	 *
	 * @return array<string,mixed>
	 */
	private static function status(): array {
		return self::nullable(
			array(
				'type' => 'string',
				'enum' => ContentCatalog::STATUSES,
			)
		);
	}

	/**
	 * `hidden` or `live`.
	 *
	 * @return array<string,mixed>
	 */
	private static function state(): array {
		return array(
			'type' => 'string',
			'enum' => Edition::STATES,
		);
	}

	/**
	 * An ISO 8601 UTC timestamp.
	 *
	 * @return array<string,mixed>
	 */
	private static function timestamp(): array {
		return array(
			'type'   => 'string',
			'format' => 'date-time',
		);
	}
}
