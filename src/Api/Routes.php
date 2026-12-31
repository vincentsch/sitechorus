<?php
/**
 * The routes of `sitechorus/v1`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Auth\OAuthServer;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Export\Exporter;
use SiteChorus\Security\PolicyAction;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\SegmentPages;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Every resource route with the scope it needs and the policy action it
 * performs. Registration and the OpenAPI document are built from this list.
 */
final class Routes {

	/**
	 * Every route.
	 *
	 * @return list<Route>
	 */
	public static function all(): array {
		$edition_id     = array(
			'id' => array(
				'description' => 'Edition ID.',
				'schema'      => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
				),
			),
		);
		$object         = array(
			'kind' => array(
				'description' => '`post` or `term`.',
				'schema'      => array(
					'type' => 'string',
					'enum' => ObjectRef::KINDS,
				),
			),
			'id'   => array(
				'description' => 'Post ID, or the term ID for terms.',
				'schema'      => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
		$page           = array(
			'limit'  => array(
				'description' => 'Items per page.',
				'schema'      => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 200,
					'default' => 50,
				),
			),
			'cursor' => array(
				'description' => '`next_cursor` of the previous page.',
				'schema'      => array( 'type' => 'string' ),
			),
		);
		$edition        = array( 'sitechorus_edition_not_found' );
		$target_edition = array(
			'edition' => array(
				'description' => 'The edition of the translation.',
				'schema'      => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
				),
			),
		);
		$segment_page   = array(
			'limit'  => array(
				'description' => 'Parts per page.',
				'schema'      => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => SegmentPages::LIMIT_MAX,
					'default' => 50,
				),
			),
			'cursor' => array(
				'description' => '`next_cursor` of the previous page.',
				'schema'      => array( 'type' => 'string' ),
			),
		);
		$run_errors     = array( 'sitechorus_source_not_found', 'sitechorus_source_not_runnable', 'sitechorus_source_unavailable', 'sitechorus_strings_unsupported', 'sitechorus_media_unsupported', 'sitechorus_again_unsupported', 'sitechorus_invalid_selection', 'sitechorus_selection_too_large', 'sitechorus_invalid_status', 'sitechorus_estimate_required', 'sitechorus_estimate_not_found', 'sitechorus_estimate_expired', 'sitechorus_estimate_mismatch', 'sitechorus_estimate_changed', 'sitechorus_estimate_used', 'sitechorus_spending_cap_reached', 'sitechorus_run_busy', 'sitechorus_unsupported_language', 'sitechorus_source_failed', 'sitechorus_rate_limited', 'sitechorus_unspar_unreachable', 'sitechorus_invalid_parameter' );
		$job_id         = array(
			'id' => array(
				'description' => 'Run ID.',
				'schema'      => array(
					'type'    => 'string',
					'pattern' => '^[0-9A-HJKMNP-TV-Z]{26}$',
				),
			),
		);
		$source_id      = array(
			'id' => array(
				'description' => 'Translation source ID, such as `wordpress-ai`.',
				'schema'      => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
				),
			),
		);
		$media_id       = array(
			'id' => array(
				'description' => 'Attachment ID of the media file.',
				'schema'      => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
		$menu_id        = array(
			'id' => array(
				'description' => 'Term ID of the menu.',
				'schema'      => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
		$addressing     = array( 'sitechorus_object_not_found', 'sitechorus_type_not_translatable', 'sitechorus_edition_not_found', 'sitechorus_edition_taken', 'sitechorus_segments_unsupported', 'sitechorus_tracks_other_source', 'sitechorus_not_a_translation' );
		$validation     = array(
			'sitechorus_invalid_edition_id',
			'sitechorus_edition_id_immutable',
			'sitechorus_invalid_language',
			'sitechorus_invalid_locale',
			'sitechorus_invalid_name',
			'sitechorus_invalid_address',
			'sitechorus_invalid_prefix',
			'sitechorus_invalid_domain',
			'sitechorus_invalid_direction',
			'sitechorus_invalid_state',
			'sitechorus_invalid_content_policy',
			'sitechorus_invalid_update_rule',
			'sitechorus_invalid_flag',
			'sitechorus_invalid_market',
			'sitechorus_invalid_order',
			'sitechorus_fallback_edition_not_found',
			'sitechorus_fallback_cycle',
			'sitechorus_root_address_not_main',
			'sitechorus_duplicate_prefix',
			'sitechorus_duplicate_domain',
			'sitechorus_duplicate_language',
			'sitechorus_main_edition_change_refused',
			'sitechorus_unknown_field',
			'sitechorus_main_edition_must_be_live',
		);

		return array(
			new Route(
				method: 'GET',
				path: '/',
				operation_id: 'getDiscovery',
				summary: 'Discovery: versions, site, permalink mode, login methods and editions.',
				tag: 'Site',
				handler: self::handler( SiteController::class, 'discovery' ),
				responses: array( 200 => 'Discovery' ),
				login: false,
				description: 'Open to everyone. Hidden editions are listed only for callers with the `read` scope who may see them.'
			),
			new Route(
				method: 'GET',
				path: '/guide',
				operation_id: 'getGuide',
				summary: 'A short guide to this site for agents, in Markdown: its languages and sources, the login command, the words of the answers and the three workflows with this site\'s IDs.',
				tag: 'Site',
				handler: self::handler( SiteController::class, 'guide' ),
				responses: array( 200 => 'Guide' ),
				login: false,
				description: 'Open to everyone; answers `text/markdown`, generated for this site and cached for a minute. It explains what SiteChorus does after each action: which translation sources update translations by themselves (per source for callers who may see the languages\' settings), update rules, a waiting update (`pending_update`), parts edited by hand and their decisions (`conflicts` counts decisions only, `locked` marks every hand edit; a decision is settled as the person\'s own words decide it, else after asking, also in the update workflow; only WordPress AI, DeepL and UnSpar can take a part), marking as up to date, and launching (the switcher shows a language only where one is placed). It says that a decision\'s answer also says where the translation then stands (on the dry run as it would be), what `found` and `sentences` of the switcher placements say, what the form of address in the parts\' `notes` asks (and that `default` means the site chose none), and what each content policy shows visitors where a page has no version. It also says what an estimate counts beyond coverage (`outside_coverage`), every `status` value of `GET /content`, and which answers name items by `title` and say what they did in `summary`, every delete included. Hidden editions and each edition\'s update rule and content policy appear only for callers with the `read` scope who may see hidden editions, as in discovery. It never contains user names, tokens or other settings.',
				response_type: Guide::MEDIA_TYPE
			),
			new Route(
				method: 'GET',
				path: '/me',
				operation_id: 'getMe',
				summary: 'The logged-in user, their SiteChorus capabilities and their login.',
				tag: 'Site',
				handler: self::handler( SiteController::class, 'me' ),
				responses: array( 200 => 'Me' )
			),
			new Route(
				method: 'GET',
				path: '/whoami',
				operation_id: 'getWhoAmI',
				summary: 'Alias of `GET /me`.',
				tag: 'Site',
				handler: self::handler( SiteController::class, 'me' ),
				responses: array( 200 => 'Me' )
			),
			new Route(
				method: 'GET',
				path: '/openapi.json',
				operation_id: 'getOpenApi',
				summary: 'This OpenAPI document.',
				tag: 'Site',
				handler: self::handler( SiteController::class, 'openapi' ),
				responses: array( 200 => 'OpenApiDocument' ),
				login: false
			),
			new Route(
				method: 'GET',
				path: '/editions',
				operation_id: 'listEditions',
				summary: 'Every edition, including hidden ones, in display order.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'list' ),
				responses: array( 200 => 'EditionList' ),
				scope: Scope::Read,
				action: PolicyAction::ListEditions,
				query: $page,
				errors: array( 'sitechorus_invalid_cursor' )
			),
			new Route(
				method: 'POST',
				path: '/editions',
				operation_id: 'createEdition',
				summary: 'Add an edition. New editions start hidden.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'create' ),
				responses: array(
					201 => 'EditionCreated',
					200 => 'EditionCreated',
				),
				scope: Scope::Manage,
				action: PolicyAction::ManageEditions,
				body: 'EditionInput',
				write: true,
				errors: array_merge( array( 'sitechorus_edition_exists', 'sitechorus_new_edition_hidden' ), $validation ),
				description: '201 when created, 200 for a dry run.'
			),
			new Route(
				method: 'POST',
				path: '/editions/reorder',
				operation_id: 'reorderEditions',
				summary: 'Put the editions in a new order.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'reorder' ),
				responses: array( 200 => 'EditionsReordered' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageEditions,
				body: 'ReorderRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_invalid_order' )
			),
			new Route(
				method: 'GET',
				path: '/editions/{id}',
				operation_id: 'getEdition',
				summary: 'One edition.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'get' ),
				responses: array( 200 => 'Edition' ),
				scope: Scope::Read,
				action: PolicyAction::ListEditions,
				path_params: $edition_id,
				errors: $edition
			),
			new Route(
				method: 'PATCH',
				path: '/editions/{id}',
				operation_id: 'updateEdition',
				summary: 'Change fields of an edition. The ID never changes.',
				description: 'When the prefix or domain changes, the previous one is kept in `previous_addresses` (at most five) and requests there get a 301 to the same path at the new address. A previous address another edition now uses is dropped. `auto_translate_new` turns the automatic translation of new pages and posts on with a source ID, changes its source, or turns it off with null; every other change keeps it as it is, with `by` and `since`, and the answer shows the result with its `sentence`.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'update' ),
				responses: array( 200 => 'EditionChanged' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageEditions,
				path_params: $edition_id,
				body: 'EditionChanges',
				write: true,
				errors: array_merge( $edition, $validation, array( 'sitechorus_invalid_setting', 'sitechorus_source_not_found', 'sitechorus_market_required' ) )
			),
			new Route(
				method: 'DELETE',
				path: '/editions/{id}',
				operation_id: 'deleteEdition',
				summary: 'Delete an edition, moving its content with `reassign_to` or removing it with `delete_content`.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'delete' ),
				responses: array( 200 => 'EditionDeleted' ),
				scope: Scope::Manage,
				action: PolicyAction::DeleteEdition,
				path_params: $edition_id,
				query: array(
					'reassign_to'    => array(
						'description' => 'Edition to move every post and term to. Objects whose group already has a member there leave their group first.',
						'schema'      => array( 'type' => 'string' ),
					),
					'delete_content' => array(
						'description' => 'Move posts to the trash (unlinked, in the main edition) and delete terms.',
						'schema'      => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				write: true,
				errors: array_merge(
					$edition,
					array( 'sitechorus_main_edition_delete_refused', 'sitechorus_edition_is_fallback', 'sitechorus_edition_has_content', 'sitechorus_trash_refused', 'sitechorus_delete_options_conflict', 'sitechorus_reassign_to_same', 'sitechorus_slug_taken', 'sitechorus_forbidden_objects' )
				),
				description: 'Run it with `dry_run=true` first to see what would move or be removed; the real call returns the same report. With `reassign_to`, every object that would share its address with a post or term already in that edition is listed at once in a `sitechorus_slug_taken` refusal, and nothing changes. Templates, template parts, synced patterns and navigation menus have no address: where the edition uses their slug, they get a free one (`new_slug` in `moved`), and the edition goes on showing its own. The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done): the language, and how many posts and terms moved, went to the trash or were deleted, and for moved content what visitors of the target language see of it. Everything else kept for the language goes in the same call (its notes for translators, texts for the language suggestion, address words, texts on images, image versions, translate-again offers and the choice of pages left out of its market pages), so a new language with the same ID starts without them, and an `x_default` that names it becomes null (the main language); the `summary` names the notes, suggestion texts and image texts that go, and the `x_default` change. Each item of `moved` says what it is afterwards (`post_status`, `role`, `original`).',
				replay_check: self::replay_check( EditionsController::class, 'recheck_delete' )
			),
			new Route(
				method: 'POST',
				path: '/editions/{id}/launch',
				operation_id: 'launchEdition',
				summary: 'Make an edition live.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'launch' ),
				responses: array( 200 => 'EditionChanged' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageEditions,
				path_params: $edition_id,
				write: true,
				errors: $edition
			),
			new Route(
				method: 'POST',
				path: '/editions/{id}/hide',
				operation_id: 'hideEdition',
				summary: 'Hide an edition. The main edition cannot be hidden.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'hide' ),
				responses: array( 200 => 'EditionChanged' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageEditions,
				path_params: $edition_id,
				write: true,
				errors: array_merge( $edition, array( 'sitechorus_main_edition_must_be_live' ) )
			),
			new Route(
				method: 'PUT',
				path: '/editions/{id}/market',
				operation_id: 'setEditionMarket',
				summary: 'Set the market details of an edition: its country, currency, units and extra details.',
				description: 'The body is the whole market: `country` (two capital letters, such as `AT`), `currency` (three capital letters, such as `EUR`, or null), `units` (`metric`, the default, or `imperial`) and `data` (short lowercase keys with text, numbers or true and false; `{}` by default). A country that differs from the region of the language\'s tag is allowed, and the `summary` says so in a second sentence. Answers the edition as `PATCH /editions/{id}` does, with a `summary` on the dry run ("German (Austria) gets market details: Austria, Euro, metric units, and 2 extra details.") and on the real call ("German (Austria) now has market details: …"). Market details let the edition show market pages (`content_policy: "market_pages"`), and themes and plugins read them with `sitechorus_market()`. Recorded in the activity log.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'set_market' ),
				responses: array( 200 => 'EditionChanged' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageEditions,
				path_params: $edition_id,
				body: 'MarketInput',
				write: true,
				errors: array_merge( $edition, array( 'sitechorus_invalid_market', 'sitechorus_market_required' ) )
			),
			new Route(
				method: 'DELETE',
				path: '/editions/{id}/market',
				operation_id: 'removeEditionMarket',
				summary: 'Remove the market details of an edition.',
				description: 'Sets `market` to null. Refused with 409 `sitechorus_market_required` while the edition shows market pages (`content_policy: "market_pages"`): choose another content policy first. Answers the edition as `PATCH /editions/{id}` does, with a `summary` on the dry run and the real call. Recorded in the activity log.',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'remove_market' ),
				responses: array( 200 => 'EditionChanged' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageEditions,
				path_params: $edition_id,
				write: true,
				errors: array_merge( $edition, array( 'sitechorus_market_required' ) )
			),
			new Route(
				method: 'POST',
				path: '/editions/{id}/dismiss-offer',
				operation_id: 'dismissEditionOffer',
				summary: 'Remove the offer to translate an edition again from Needs attention, for everyone ("Not now").',
				tag: 'Editions',
				handler: self::handler( EditionsController::class, 'dismiss_offer' ),
				responses: array( 200 => 'OfferDismissed' ),
				scope: Scope::Translate,
				action: PolicyAction::RunTranslations,
				path_params: $edition_id,
				write: true,
				errors: array( 'sitechorus_edition_not_found' ),
				description: 'When a saved change of `translation_notes` or `glossary`, or of a language\'s market details, changes what an edition\'s translation sources get, and the edition has translations with a baseline, `GET /status` lists the attention kind `notes_changed` for it: an offer to translate again its translations of the originals whose instructions changed (`POST /jobs` with `again: true` and the filter `source_edition`); the main edition gets one too when a change reaches pages translated into it. The offer goes when a run that translates the edition again starts, when the edition is deleted, or with this route, which records `translate_again_offer_dismissed` in Activity. Without an offer it answers `changed: false` with the summary "Nothing to dismiss.". Its pages can still be translated again at any time.'
			),
			new Route(
				method: 'GET',
				path: '/content',
				operation_id: 'listContent',
				summary: 'Posts and terms with their translation state, posts first, then by ascending ID.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'list' ),
				responses: array( 200 => 'ContentList' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				query: array(
					'kind'           => array(
						'description' => '`post` or `term`.',
						'schema'      => array(
							'type' => 'string',
							'enum' => ObjectRef::KINDS,
						),
					),
					'post_type'      => array(
						'description' => 'Only posts of this post type.',
						'schema'      => array( 'type' => 'string' ),
					),
					'taxonomy'       => array(
						'description' => 'Only terms of this taxonomy.',
						'schema'      => array( 'type' => 'string' ),
					),
					'edition'        => array(
						'description' => 'Without `status` and `conflicts`: objects in this edition. With either: the target edition.',
						'schema'      => array( 'type' => 'string' ),
					),
					'status'         => array(
						'description' => 'Originals whose member in `edition` has this status; `any` lists every original not in `edition`, whatever its member\'s status, and the unlinked objects written in `edition` (run selections leave those out). Needs `edition`. `up_to_date` and `outdated` come from the status cached for each tracked translation. A term with a translation is `up_to_date`; terms are never `draft`, `outdated` or `unknown_baseline`. `market_page` lists the originals and unlinked objects a language that shows market pages shows there (pages and posts, and the categories, tags and other terms whose archives it shows), each translation entry with the market address as `url`; a pair whose member there is a draft stays `draft`.',
						'schema'      => array(
							'type' => 'string',
							'enum' => array_merge( ContentCatalog::STATUSES, array( ContentCatalog::STATUS_ANY ) ),
						),
					),
					'conflicts'      => array(
						'description' => '`true`: originals whose member in `edition` has parts edited by hand that need a decision. Needs `edition`; combines with `status`. Posts only: limits the list to posts, and with `kind=term` or `taxonomy` it is 400 `sitechorus_filter_unsupported`.',
						'schema'      => array(
							'type' => 'string',
							'enum' => array( 'true', 'false' ),
						),
					),
					'author'         => array(
						'description' => 'Posts by this user (user ID). Posts only: limits the list to posts, and with `kind=term` or `taxonomy` it is 400 `sitechorus_filter_unsupported`.',
						'schema'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'include'        => array(
						'description' => 'Only these IDs, separated by commas (at most 100). Without `kind` a post and a term with a listed ID both match. Used to refresh the rows a screen shows.',
						'schema'      => array(
							'type'    => 'string',
							'pattern' => '^[0-9]+(,[0-9]+)*$',
						),
					),
					'search'         => array(
						'description' => 'Text in the title or term name.',
						'schema'      => array( 'type' => 'string' ),
					),
					'modified_after' => array(
						'description' => 'Posts modified after this time (ISO 8601). Posts only; limits the list to posts.',
						'schema'      => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
					),
					'source_edition' => array(
						'description' => 'Objects whose original is in this edition, or in one of several separated by commas, such as `en` or `de,en`: an original or an unlinked object by its own edition, a translation by its original\'s. The main edition is a value like any other. With `edition` and `status` it narrows the originals to those languages, so `edition=fr&status=any&source_edition=en` lists the English originals with their French versions, which the offer to translate French again (`notes_changed`) selects.',
						'schema'      => array( 'type' => 'string' ),
					),
				) + $page,
				errors: array( 'sitechorus_invalid_filter', 'sitechorus_filter_unsupported', 'sitechorus_invalid_cursor', 'sitechorus_edition_not_found' ),
				description: '`GET /content?edition=de&status=missing` lists everything not yet in German, `GET /content?edition=de&conflicts=true` the originals whose German translation needs a decision, `GET /content?edition=de&status=any&author=3` everything user 3 wrote that is not in German itself. An unlinked object counts as the original of its own group. The list also holds site parts (templates, template parts, synced patterns, navigation menus), unpublished originals and, with `status=any`, the unlinked objects written in `edition`, which `GET /coverage` leaves out, so its counts can be larger than the coverage\'s.'
			),
			new Route(
				method: 'GET',
				path: '/content/{kind}/{id}',
				operation_id: 'getContent',
				summary: 'One post or term with its provenance and its group members per edition.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'get' ),
				responses: array( 200 => 'ContentDetail' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				path_params: $object,
				errors: array( 'sitechorus_object_not_found' )
			),
			new Route(
				method: 'PATCH',
				path: '/content/{kind}/{id}',
				operation_id: 'updateContent',
				summary: 'Change the edition of a post or term that is not linked to translations.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'update' ),
				responses: array( 200 => 'EditionAssigned' ),
				scope: Scope::Write,
				action: PolicyAction::LinkObjects,
				path_params: $object,
				body: 'ContentUpdateRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_edition_not_found', 'sitechorus_type_not_translatable', 'sitechorus_object_linked', 'sitechorus_slug_taken', 'sitechorus_forbidden_objects' ),
				description: 'For a post or term written in another language than the one it is in. A linked object is refused with 409 `sitechorus_object_linked`: unlink it first (`DELETE /groups/{group}/members/{kind}/{id}`). When the object would share its address with one already in the edition, the change is refused with 409 `sitechorus_slug_taken` and nothing changes; a template, template part, synced pattern or navigation menu has no address and gets a free slug instead (`new_slug`). Needs `edit_post` or `edit_term` on the object. A dry run answers with `summary`.',
				replay_check: self::replay_check( ContentController::class, 'recheck_update' )
			),
			new Route(
				method: 'POST',
				path: '/content/{kind}/{id}/leave-untranslated',
				operation_id: 'leaveUntranslated',
				summary: 'Leave an original untranslated in a language on purpose, or translate it after all.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'leave_untranslated' ),
				responses: array( 200 => 'LeftUntranslated' ),
				scope: Scope::Write,
				action: PolicyAction::LeaveUntranslated,
				path_params: $object,
				body: 'LeaveUntranslatedRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_type_not_translatable', 'sitechorus_not_an_original', 'sitechorus_edition_taken', 'sitechorus_forbidden_objects' ),
				description: 'An original left untranslated in a language is not missing there: it is listed with the status `left_untranslated` (`GET /content?edition=<e>&status=left_untranslated`), counted in the coverage row\'s `left_untranslated`, adds nothing to `words_to_translate` and is left out of every run selection by `filter` or `all`. Visitors get the language\'s listing policy for it, as for any item without a translation. A run or copy that names it still translates it, and creating its translation clears the mark. `left: false` takes the mark back; an item whose type is kept in its own language (`untranslated_post_types`, `untranslated_taxonomies` in `PATCH /settings`) then stays `left_untranslated` with `left_untranslated_by: "type"`, and a post kept only in its own language (`POST /content/{kind}/{id}/role`) with `"market_only"`. Needs `edit_post` or `edit_term` on the original. Recorded in the activity log.',
				replay_check: self::replay_check( ContentController::class, 'recheck_leave_untranslated' )
			),
			new Route(
				method: 'POST',
				path: '/content/post/{id}/market-page',
				operation_id: 'setMarketPage',
				summary: 'Show an original as a market page in a market language again, or leave it out there.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'market_page' ),
				responses: array( 200 => 'MarketPageChanged' ),
				scope: Scope::Write,
				action: PolicyAction::LeaveUntranslated,
				path_params: array( 'id' => $object['id'] ),
				body: 'MarketPageRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_type_not_translatable', 'sitechorus_not_an_original', 'sitechorus_edition_not_found', 'sitechorus_not_a_market', 'sitechorus_slug_taken', 'sitechorus_forbidden_objects' ),
				description: 'A language with market details that shows market pages (`content_policy: "market_pages"`) shows the chosen kinds of pages (`market_page_post_types` in `GET /settings`) of the nearest language of its fallback chain that shares its base language, at its own address, where it has no published version of its own. `shown: false` leaves the original, and with it its whole group, out of that language: it is then `left_untranslated` there with `left_untranslated_by: "market"`, and its market address leads to its own address. `shown: true` takes the mark back. One address shows one page: where another published post that is not a version of this one already answers at the market address (one of the language\'s own, or of a language it shows first, with the same path), the original is not shown there, and `shown: true`, also as a dry run, is refused with 409 `sitechorus_slug_taken`, whose `details.conflicts` names that post. Link the two, or change the address of one of them. The mark can be set before the language shows market pages, so a site can prepare. The answer gives the pair\'s `status` afterwards (`market_page`, `left_untranslated`, `missing` or the status of the language\'s own version), the market address as `url` while the language shows the page there (also while the language is hidden, or its own version is not published yet), and a `summary` of what visitors get ("/at/impressum/ now leads to /impressum/."). Needs `edit_post` on the original. Recorded in the activity log.',
				replay_check: self::replay_check( ContentController::class, 'recheck_market_page' )
			),
			new Route(
				method: 'POST',
				path: '/content/{kind}/{id}/role',
				operation_id: 'changeRole',
				summary: 'Make a version an adapted version or a translation again, or keep a post without versions only in its own language.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'change_role' ),
				responses: array( 200 => 'RoleChanged' ),
				scope: Scope::Write,
				action: PolicyAction::ChangeRole,
				path_params: $object,
				body: 'RoleRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_type_not_translatable', 'sitechorus_posts_only', 'sitechorus_not_a_translation', 'sitechorus_has_versions', 'sitechorus_forbidden_objects' ),
				description: 'A version made from another post is a `translation` or an adapted version (`adaptation`): a version whose text differs from its source on purpose, such as the Austrian one of a German page. No run and no automatic update writes an adapted version: a run leaves it `left_outdated` before anything is sent or reserved, and it counts as `outdated` in the coverage, but in neither `needs_update` nor the words to translate. Its tracking goes on, so `GET …/segments?only=changed` says what changed since a person last brought it in line; agents may still write parts with `PUT …/segments`. Making it a `translation` again sends nothing at once: the next run or automatic update brings it up to date, and parts edited by hand stay locked. A post that has no versions can be kept only in its own language (`market_only`), for example a legal page that exists only in German (Austria): every other language lists it as `left_untranslated` with `left_untranslated_by: "market_only"`, none shows it in its lists or as a market page, and runs leave it alone unless they name it. `null` ends that, and so does giving it a version (copying, translating, linking). `market_only` for a post with versions is 409 `sitechorus_has_versions`, `translation` or `adaptation` for a post that was not made from another one 409 `sitechorus_not_a_translation`, and a category, tag or other term 409 `sitechorus_posts_only`. Needs `edit_post` on the post. Recorded in the activity log as `role_changed`.',
				replay_check: self::replay_check( ContentController::class, 'recheck_change_role' )
			),
			new Route(
				method: 'PUT',
				path: '/content/{kind}/{id}/equivalents',
				operation_id: 'setEquivalents',
				summary: 'Name the posts of other languages that stand for a post without being a version of it.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'set_equivalents' ),
				responses: array( 200 => 'EquivalentsSet' ),
				scope: Scope::Write,
				action: PolicyAction::SetEquivalents,
				path_params: $object,
				body: 'EquivalentsRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_type_not_translatable', 'sitechorus_edition_not_found', 'sitechorus_posts_only', 'sitechorus_forbidden_objects' ),
				description: 'An equivalent is another page that stands for this one in a language, such as the review of an Austrian shop for the review of a German one. It is not a translation: nothing tracks it and the language links for search engines never name it, but the language switcher leads there where the post has neither a version nor a market page. The body is a flat map from language ID to post ID, `{"de-at": 123}`; `null` removes the one of that language, and languages the body does not name keep theirs (`dry_run` is the flag, never a language). Each post must be in the language it is named for and must not be a version of this post; otherwise the request is 400 `sitechorus_invalid_parameter` and nothing changes. Setting an equivalent also sets the way back on the other post when that has none in this post\'s language yet (an existing one is never replaced), and removing one removes the way back when it points here; `linked_back` lists the posts that got this one. Changing the other post needs `edit_post` there; without it that side stays and the `summary` says so. Categories, tags and other terms have no equivalents: 409 `sitechorus_posts_only`. Deleting a post permanently removes it from every map, moving it to the trash does not. Needs `edit_post` on the post. Recorded in the activity log as one `equivalents_set` line per request.',
				replay_check: self::replay_check( ContentController::class, 'recheck_set_equivalents' )
			),
			new Route(
				method: 'POST',
				path: '/content/{kind}/{id}/translations',
				operation_id: 'createTranslation',
				summary: 'Copy a post or term into another edition, or translate it with a translation source as a one-post (or one-term) run.',
				tag: 'Content',
				handler: self::handler( ContentController::class, 'copy' ),
				responses: array(
					201 => 'TranslationCopied',
					202 => 'JobStarted',
					200 => 'CopyOrRunResult',
				),
				action: PolicyAction::CopyPost,
				path_params: $object,
				body: 'CopyRequest',
				validate_body: true,
				write: true,
				errors: array_merge( array( 'sitechorus_object_not_found', 'sitechorus_edition_not_found', 'sitechorus_type_not_translatable', 'sitechorus_edition_taken', 'sitechorus_tracks_other_source', 'sitechorus_not_a_translation', 'sitechorus_invalid_status', 'sitechorus_copy_failed', 'sitechorus_posts_only', 'sitechorus_term_not_updated', 'sitechorus_format_unavailable', 'sitechorus_forbidden_objects' ), $run_errors ),
				description: '`method: "copy"` (default, `write` scope) copies the post: the response lists the parent and terms that could not be mapped to the edition, and the group; 201 when created. With `role: "adaptation"` the copy is an adapted version: its text will differ on purpose, so no run ever updates it (`POST /content/{kind}/{id}/role`). It starts from the version that stands in for the language, the one its market page shows (the nearest published version in the same base language), whichever version the path names, and from the post the path names when there is none; `source_id` in the answer says which. It also takes that version\'s slug when the language has it free, so once published it answers where the market page was, and the answer says in `summary` what it does and, for a child page whose parent has no version in the language, which address it gets. `role: "adaptation"` with `method: "translate"` is 400 `sitechorus_invalid_parameter`. A copy of a post kept only in its own language (`role: "market_only"`) ends that, and the `summary` says so. A copy that WordPress removes HTML from, because you may not publish it, is a draft, whatever `status` says, and `html_removed` names what is missing. A term is copied with its name, slug and description (`TermCopyResult`: `term_id`, the `parent` mapped to its translation or the top level, the group and `term`); copying a term needs the taxonomy\'s `edit_terms` (policy action `copy_term`), and `status` does not apply to it. `method: "translate"` (`translate` scope) translates it with `source` as a one-post or one-term run and answers 202 with the run (a term that already has a translation in the edition is 409 `sitechorus_term_not_updated`: runs create terms, never update them); a paid source needs `confirm_estimate` from a dry run, which returns the estimate. Dry runs answer 200.',
				replay_check: self::replay_check( ContentController::class, 'recheck_copy' ),
				scope_for: static fn ( WP_REST_Request $request ): Scope => ContentController::translation_scope( $request ),
				costs_money: true
			),
			new Route(
				method: 'GET',
				path: '/content/{kind}/{id}/segments',
				operation_id: 'getSegments',
				summary: 'The parts of a post to translate into an edition, as a `sitechorus.segments.v1` batch, page by page.',
				tag: 'Sync',
				handler: self::handler( SyncController::class, 'segments' ),
				responses: array( 200 => 'SegmentsBatch' ),
				scope: Scope::Read,
				action: PolicyAction::ReadSync,
				path_params: $object,
				query: array(
					'edition' => array(
						'description' => 'The edition to translate into.',
						'schema'      => array( 'type' => 'string' ),
						'required'    => true,
					),
					'only'    => array(
						'description' => '`changed`: what an update needs (changed and added parts, and the decisions the change raised); `missing`: parts never delivered; `conflicts`: the decisions.',
						'schema'      => array(
							'type' => 'string',
							'enum' => SegmentPages::FILTERS,
						),
					),
				) + $segment_page,
				errors: array_merge( $addressing, array( 'sitechorus_format_unavailable', 'sitechorus_source_changed', 'sitechorus_invalid_cursor' ) ),
				description: '`{id}` is the post the translation is made from, usually the original. Translate every part that is not `locked`, keep the `<n>…</n>` placeholders and respect `context.max_length`, then send the parts back with `PUT /content/{kind}/{id}/translations/{edition}/segments`, with this `batch_id` and `source_fingerprint`. Every page of a batch has the same `batch_id` and `source_fingerprint`; when the original changes between pages, the next page answers `sitechorus_source_changed` and the parts must be fetched again from the first page. A term\'s parts are its `name`, its `slug` (while the translation is missing) and its description (`description/…`); terms are never tracked, so an existing translation\'s parts are `unknown`, matched by key.'
			),
			new Route(
				method: 'PUT',
				path: '/content/{kind}/{id}/translations/{edition}/segments',
				operation_id: 'applySegments',
				summary: 'Send translated parts back; the translation is created when it is missing.',
				tag: 'Sync',
				handler: self::handler( SyncController::class, 'apply' ),
				responses: array( 200 => 'SegmentsApplied' ),
				scope: Scope::Write,
				action: PolicyAction::UpdateTranslation,
				path_params: $object + $target_edition,
				body: 'SegmentsApplyRequest',
				write: true,
				errors: array_merge( $addressing, array( 'sitechorus_format_unavailable', 'sitechorus_too_many_segments', 'sitechorus_segments_rejected', 'sitechorus_html_removed', 'sitechorus_source_changed', 'sitechorus_translation_changed', 'sitechorus_adapted_version_in_trash', 'sitechorus_translation_busy', 'sitechorus_original_not_public', 'sitechorus_copy_failed', 'sitechorus_save_failed', 'sitechorus_forbidden_objects' ) ),
				description: 'For a term, a missing translation is created from the parts (copy rules, `edit_terms`); an existing one gets the parts sent by key and keeps the others (`edit_term` on it). Terms are never tracked: no baseline is written and `structure` is always `none`. Each part is checked against the original\'s current `hash`, and against its `target_hash` when one is sent. Removed and moved parts of the original, and what changed outside its texts, are applied only when `source_fingerprint` names the original as it is now, also with an empty `segments` list; otherwise `structure` is `pending` or `stale`. The answer lists per part what was `applied`, `skipped` (edited by hand, with the current text) or `rejected`, each with a full error code and its next step, and its `summary` says in sentences what was done, on the real call too (for a dry run, what would be done). 200 when anything was applied or the request changed nothing; 409 `sitechorus_segments_rejected` when parts were sent and none of them, and no structure, could be applied; 409 `sitechorus_original_not_public`, also for a dry run and for parts edited by hand, when an existing translation is more public than its original (the original is not published, or has a password the scheduled or published translation lacks; `details.reason`), and nothing is written; 400 for a malformed body. `status` never makes a translation more public than its original, and a translation of a protected original that it makes scheduled or published gets the original\'s password, unless it has its own. A new translation that WordPress removed HTML from stays a draft, whatever `status` says, and `html_removed` names what is missing. At most 200 parts per request.',
				replay_check: self::replay_check( SyncController::class, 'recheck_apply' ),
				examples: self::apply_examples()
			),
			new Route(
				method: 'GET',
				path: '/content/{kind}/{id}/sync',
				operation_id: 'getSync',
				summary: 'Where the translation of a post stands in an edition, or in every edition: status, change set, decisions and a text diff.',
				tag: 'Sync',
				handler: self::handler( SyncController::class, 'sync' ),
				responses: array( 200 => 'SyncResult' ),
				scope: Scope::Read,
				action: PolicyAction::ReadSync,
				path_params: $object,
				query: array(
					'edition' => array(
						'description' => 'The edition of the translation. Without it, every edition but the post\'s own.',
						'schema'      => array( 'type' => 'string' ),
					),
				),
				errors: array_merge( $addressing, array( 'sitechorus_format_unavailable' ) ),
				description: 'Use it to verify an update (`status: "up_to_date"`) and to explain what changed: `diff` is a unified diff of the original since the versions the translation answers.'
			),
			new Route(
				method: 'POST',
				path: '/content/{kind}/{id}/mark-up-to-date',
				operation_id: 'markUpToDate',
				summary: 'Accept a translation as matching its original as it is now.',
				tag: 'Sync',
				handler: self::handler( SyncController::class, 'mark_up_to_date' ),
				responses: array( 200 => 'SyncChanged' ),
				scope: Scope::Write,
				action: PolicyAction::UpdateTranslation,
				path_params: $object,
				body: 'MarkUpToDateRequest',
				validate_body: true,
				write: true,
				errors: array_merge( $addressing, array( 'sitechorus_translation_missing', 'sitechorus_format_unavailable', 'sitechorus_translation_busy', 'sitechorus_forbidden_objects' ) ),
				description: 'Works for every status but missing, also for a translation not checked yet. Check the translation side by side first. The dry run and the answer count, in `same_as_original`, the translation\'s parts whose text is still exactly the text of one of the original\'s parts and has at least three words, such as list items nobody translated; nothing counts between two variants of one language, such as `de` and `de-AT`. When any part counts, the first `summary` sentence says how many and quotes one. The mark goes ahead all the same and never changes these parts.',
				replay_check: self::replay_check( SyncController::class, 'recheck_write' )
			),
			new Route(
				method: 'POST',
				path: '/content/{kind}/{id}/conflicts',
				operation_id: 'resolveConflict',
				summary: 'Settle a decision about a part edited by hand: keep it, write a new text, or take a new translation.',
				tag: 'Sync',
				handler: self::handler( SyncController::class, 'resolve' ),
				responses: array(
					200 => 'ConflictResolvedOrRun',
					202 => 'JobStarted',
				),
				action: PolicyAction::UpdateTranslation,
				path_params: $object,
				body: 'ConflictResolution',
				validate_body: true,
				write: true,
				errors: array_merge( $addressing, array( 'sitechorus_translation_missing', 'sitechorus_conflict_not_found', 'sitechorus_invalid_resolution', 'sitechorus_resolution_unavailable', 'sitechorus_placeholder_mismatch', 'sitechorus_text_too_long', 'sitechorus_format_unavailable', 'sitechorus_source_changed', 'sitechorus_translation_changed', 'sitechorus_translation_busy', 'sitechorus_original_not_public', 'sitechorus_forbidden_objects', 'sitechorus_baseline_unknown', 'sitechorus_source_required' ), $run_errors ),
				description: 'The scope depends on the resolution: `keep` and `text` need `write` and answer 200; `take` needs `translate`, because it runs a translation source: it starts a one-part run (202 with the run) under the same estimate, confirmation and cap rules, and its dry run returns the one-part estimate. The hand-edited text and its lock stay until the new text is applied; a failed, cancelled or stale `take` changes nothing. `source` defaults to the source that last updated the translation and is required when that was a person or an agent. A part the original no longer has (`removed_in_original`) is removed by `take` without a source. `text` and `take` of a translation that is more public than its original (the original is not published, or has a password the scheduled or published translation lacks) are 409 `sitechorus_original_not_public`, also as dry runs; `keep` writes nothing and still works. Find the decisions with `GET …/segments?only=conflicts` or `GET …/sync`.',
				replay_check: self::replay_check( SyncController::class, 'recheck_write' ),
				scope_for: static fn ( WP_REST_Request $request ): Scope => SyncController::resolve_scope( $request ),
				costs_money: true
			),
			new Route(
				method: 'POST',
				path: '/content/{kind}/{id}/sync',
				operation_id: 'syncTranslation',
				summary: 'Update a translation now as a one-post run, or apply or discard the update waiting under "Save updates as drafts".',
				tag: 'Sync',
				handler: self::handler( SyncController::class, 'update' ),
				responses: array(
					200 => 'PendingHandledOrRun',
					202 => 'JobStarted',
				),
				action: PolicyAction::UpdateTranslation,
				path_params: $object,
				body: 'SyncRequest',
				validate_body: true,
				write: true,
				errors: array_merge( $addressing, array( 'sitechorus_translation_missing', 'sitechorus_no_pending_update', 'sitechorus_source_changed', 'sitechorus_translation_changed', 'sitechorus_html_removed', 'sitechorus_translation_busy', 'sitechorus_original_not_public', 'sitechorus_format_unavailable', 'sitechorus_forbidden_objects', 'sitechorus_baseline_unknown', 'sitechorus_source_required' ), $run_errors ),
				description: 'Without `pending` (`translate` scope) it updates the translation now with `source` as a one-post run: only the outstanding parts are sent, parts edited by hand are kept, and the edition\'s update rule applies. It answers 202 with the run, or 200 with `job: null` and a `note` when there is nothing to do. `source` defaults to the source that last updated the translation and is required when that was a person or an agent. An update that needs no new text (parts moved or went, or only something outside the texts changed) needs neither a source nor a confirmation; every other one with a paid source needs `confirm_estimate` from a dry run. Parts that have no place in the translation, because a person built it differently, stay for a person, and the `note` says so. With `pending` (`write` scope) it applies or discards the update waiting under "Save updates as drafts"; a pending update whose original or translation changed since it was prepared is dropped and refused. One that WordPress would remove HTML from, because you may not publish it, is refused with `sitechorus_html_removed` and keeps waiting. A translation that is more public than its original (the original is not published, or has a password the scheduled or published translation lacks) is not updated: 409 `sitechorus_original_not_public` with `details.reason`, also as a dry run.',
				replay_check: self::replay_check( SyncController::class, 'recheck_write' ),
				scope_for: static fn ( WP_REST_Request $request ): Scope => SyncController::update_scope( $request ),
				costs_money: true
			),
			new Route(
				method: 'GET',
				path: '/status',
				operation_id: 'getStatus',
				summary: 'Where the site stands: the setup checklist, what needs a person, the runs working now, warnings, site facts and stats.',
				tag: 'Site',
				handler: self::handler( StatusController::class, 'get' ),
				responses: array( 200 => 'SiteStatus' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				description: 'The same answer the Overview screen and `wp sitechorus status` show. `setup` is null for callers without `sitechorus_manage`. Every action names the admin screen and, where there is one, the API route that does the same. Reads cached statuses and counts only; it never segments posts or contacts a translation source.'
			),
			new Route(
				method: 'GET',
				path: '/coverage',
				operation_id: 'getCoverage',
				summary: 'How far each edition is translated: counts by status and the words left, per edition or per post type and taxonomy.',
				tag: 'Content',
				handler: self::handler( CoverageController::class, 'get' ),
				responses: array( 200 => 'Coverage' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				query: array(
					'by' => array(
						'description' => '`edition` (one row per edition for posts and one for terms) or `type` (one row per edition and post type or taxonomy).',
						'schema'      => array(
							'type'    => 'string',
							'enum'    => Coverage::GROUPINGS,
							'default' => Coverage::BY_EDITION,
						),
					),
				),
				description: 'Counts the published originals and unlinked objects of other editions among the items `GET /content?edition=<e>&status=<s>` lists, by the status of their member in the edition. An original that is not published (draft, pending, private, scheduled) is not counted, so it is never `missing` and adds no `words_to_translate`; `GET /content` still lists it. A translation that is not published counts as `draft`, never as up to date. Site parts (templates, template parts, synced patterns, navigation menus) are listed by `GET /content` but not counted as content. Terms have rows of their own: a term is `missing` (or `left_untranslated`) without a translation and `up_to_date` with one, so `unknown_baseline` (Not checked yet) only ever counts page and post translations. In a language that shows market pages, the pages and posts it shows as market pages, and the categories, tags and other terms whose archives it shows, count as `market_pages`, and those it does not show as `left_untranslated`: they stay at their own address. `counted` names market pages on a site that has them. Hidden editions appear only for callers who may see them.'
			),
			new Route(
				method: 'GET',
				path: '/media/{id}/texts',
				operation_id: 'getMediaTexts',
				summary: 'The alt text, caption, title and description of a media file in every edition.',
				tag: 'Media',
				handler: self::handler( MediaController::class, 'texts' ),
				responses: array( 200 => 'MediaTexts' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				path_params: $media_id,
				errors: array( 'sitechorus_object_not_found' ),
				description: '`main` holds the main edition\'s texts, which are the file\'s own fields in WordPress. `editions` holds every other edition\'s own texts, null where it has none and the main edition\'s text shows; `from_main` lists those fields. Hidden editions appear only for callers who may see them. The file must be published (attached to a published post, or not attached) or editable by the caller.'
			),
			new Route(
				method: 'PUT',
				path: '/media/{id}/texts/{edition}',
				operation_id: 'updateMediaTexts',
				summary: 'Set or remove the texts of a media file in an edition other than the main one.',
				tag: 'Media',
				handler: self::handler( MediaController::class, 'update' ),
				responses: array( 200 => 'MediaTextsChanged' ),
				scope: Scope::Write,
				action: PolicyAction::UpdateMediaTexts,
				path_params: $media_id + $target_edition,
				body: 'MediaTextsRequest',
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_edition_not_found', 'sitechorus_main_edition_media_texts', 'sitechorus_invalid_parameter', 'sitechorus_text_too_long', 'sitechorus_forbidden_objects' ),
				description: 'A text sets the edition\'s own, null or an empty text removes it (the main edition\'s text shows instead), and a field left out stays as it is. Each text is at most 1,000 characters; problems are listed in `details.errors`. The alt text and the title are stored as plain text; the caption and the description keep the HTML allowed in posts unless the caller may post unfiltered HTML. The main edition\'s texts are the file\'s own fields and are refused with 409 `sitechorus_main_edition_media_texts`: change them in the WordPress media library.',
				replay_check: self::replay_check( MediaController::class, 'recheck_update' )
			),
			new Route(
				method: 'GET',
				path: '/media/{id}/versions',
				operation_id: 'getMediaVersions',
				summary: 'The images each edition\'s pages show instead of an image, and the images it stands in for.',
				tag: 'Media',
				handler: self::handler( MediaController::class, 'versions' ),
				responses: array( 200 => 'MediaVersions' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				path_params: $media_id,
				errors: array( 'sitechorus_object_not_found' ),
				description: 'An image version is another image from the media library that an edition\'s front-end pages show wherever this image appears: featured images (also a translation\'s while it is still the original\'s image), images in content (by their `wp-image-<id>` class or by their address, `-scaled` files and sizes included), galleries, the custom logo, the site logo block, the site icon and the images SEO plugins print. WordPress keeps rendering this image\'s ID, so the version shows with this image\'s texts in that edition (`GET /media/{id}/texts`), and with the main edition\'s where the edition has none. Use versions for images with words in them, such as a logo, a featured image with a headline or an infographic; for other images, their texts are enough. `versions` lists the editions with a version, `version_of` the editions where this image is another image\'s version. Hidden editions appear only for callers who may see them. The file must be published (attached to a published post, or not attached) or editable by the caller.'
			),
			new Route(
				method: 'PUT',
				path: '/media/{id}/versions/{edition}',
				operation_id: 'setMediaVersion',
				summary: 'Set the image an edition\'s pages show instead of an image.',
				tag: 'Media',
				handler: self::handler( MediaController::class, 'set_version' ),
				responses: array( 200 => 'MediaVersionChanged' ),
				scope: Scope::Write,
				action: PolicyAction::UpdateMediaTexts,
				path_params: $media_id + $target_edition,
				body: 'MediaVersionRequest',
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_edition_not_found', 'sitechorus_main_edition_media_versions', 'sitechorus_invalid_media_version', 'sitechorus_media_versions_full', 'sitechorus_invalid_parameter', 'sitechorus_forbidden_objects' ),
				description: 'Needs the right to translate and `edit_post` on the image, as its texts do, and the version must be an image the caller may read (403 `sitechorus_forbidden_objects` otherwise). Only front-end pages of the edition change: stored content, texts, the admin, the editors, REST and WP-CLI see the image as it is. Refusals are `sitechorus_invalid_media_version` with `details.reason`: 400 `not_image` (the image or the version is not an image) and `same_image` (the version is the image itself, or the same file); 409 `chained` (one level only: a version has no versions of its own, and an image with versions is nobody\'s version) and `taken` (the version already stands in for another image in this edition, named in `details.image`). The main edition shows the image itself: 409 `sitechorus_main_edition_media_versions`. Every edition\'s versions together are at most 32 KB, about 500 images: 409 `sitechorus_media_versions_full`. Setting the version an image already has answers `changed: false`. `summary` says what was done, or for a dry run what would be done. A change is logged as `media_version_changed` with the version\'s ID.',
				replay_check: self::replay_check( MediaController::class, 'recheck_version' )
			),
			new Route(
				method: 'DELETE',
				path: '/media/{id}/versions/{edition}',
				operation_id: 'removeMediaVersion',
				summary: 'Remove an image\'s version in an edition, so its pages show the image itself again.',
				tag: 'Media',
				handler: self::handler( MediaController::class, 'remove_version' ),
				responses: array( 200 => 'MediaVersionChanged' ),
				scope: Scope::Write,
				action: PolicyAction::UpdateMediaTexts,
				path_params: $media_id + $target_edition,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_edition_not_found', 'sitechorus_main_edition_media_versions', 'sitechorus_forbidden_objects' ),
				description: 'Needs the right to translate and `edit_post` on the image. An image without a version in the edition answers `changed: false` with "Nothing to remove." in `summary`. A removal is logged as `media_version_changed` with `version: null`. Deleting the image, its version or the edition removes the version too.',
				replay_check: self::replay_check( MediaController::class, 'recheck_version' )
			),
			new Route(
				method: 'GET',
				path: '/menus',
				operation_id: 'listMenus',
				summary: 'Every classic menu with its theme locations, its language and its versions in the other languages.',
				tag: 'Menus',
				handler: self::handler( MenusController::class, 'all' ),
				responses: array( 200 => 'MenuList' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				description: 'A main menu has `edition` set to the main edition, `of: null`, `versions` with every other edition (the version\'s menu ID, or null) and `untranslated: null`. A version has its own `edition`, `of` (the main menu\'s ID), `versions: null` and, in `untranslated`, its labels, descriptions and title attributes that are still the same as in the main menu (switcher items are never listed); `PUT /menus/{id}/texts/{edition}` sets them. On pages of an edition, its version replaces the main menu wherever the main menu appears. Hidden editions appear only for callers who may see them.',
				examples: self::menu_examples( 'list' )
			),
			new Route(
				method: 'POST',
				path: '/menus/{id}/translations',
				operation_id: 'translateMenu',
				summary: 'Make a menu\'s version in another edition: a copy whose items point to their translations there.',
				tag: 'Menus',
				handler: self::handler( MenusController::class, 'translate' ),
				responses: array(
					201 => 'MenuTranslated',
					200 => 'MenuTranslated',
				),
				scope: Scope::Write,
				action: PolicyAction::TranslateMenus,
				path_params: $menu_id,
				body: 'MenuTranslationRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_menu_not_found', 'sitechorus_edition_not_found', 'sitechorus_main_edition_menu', 'sitechorus_menu_is_version', 'sitechorus_menu_version_exists', 'sitechorus_copy_failed' ),
				description: 'Creates "<menu name> (<language name>)". Items that point to posts and terms point to their translations in the edition, whatever their publication state, so drafts can be published later (visitors are never sent to a draft: such items show the edition\'s fallback or are left out until it is published). Items without a translation are left off and listed in `items.left_off`; their children move up to the nearest remaining item. Labels, descriptions and title attributes are copied as they are: `items.untranslated` lists those that are still the same as in the main menu, with the version\'s item IDs (on a dry run, which makes no items, with the main menu\'s), and `next_step` points to `PUT /menus/{id}/texts/{edition}`, which sets them, and to `sitechorus menus texts set` (null when nothing is listed). The order is kept and the main menu is not changed. A dry run answers 200 with the same report, `menu.id: null` and a `summary` that names the texts.',
				examples: self::menu_examples( 'translate' )
			),
			new Route(
				method: 'DELETE',
				path: '/menus/{id}/translations/{edition}',
				operation_id: 'unlinkMenuVersion',
				summary: 'Unlink a menu\'s version in an edition. Both menus stay; the version becomes an ordinary menu.',
				tag: 'Menus',
				handler: self::handler( MenusController::class, 'unlink' ),
				responses: array( 200 => 'MenuUnlinked' ),
				scope: Scope::Write,
				action: PolicyAction::TranslateMenus,
				path_params: $menu_id + $target_edition,
				write: true,
				errors: array( 'sitechorus_menu_not_found', 'sitechorus_edition_not_found', 'sitechorus_menu_version_not_found' ),
				description: '`id` is the main menu, or the version itself. Afterwards the edition\'s pages show the main menu with its links pointing to the edition\'s translations. The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done).'
			),
			new Route(
				method: 'PUT',
				path: '/menus/{id}/texts/{edition}',
				operation_id: 'updateMenuTexts',
				summary: 'Set the labels, descriptions and title attributes of items in a menu\'s version in another edition.',
				tag: 'Menus',
				handler: self::handler( MenusController::class, 'texts' ),
				responses: array( 200 => 'MenuTextsChanged' ),
				scope: Scope::Write,
				action: PolicyAction::TranslateMenus,
				path_params: $menu_id + $target_edition,
				body: 'MenuTextsRequest',
				write: true,
				errors: array( 'sitechorus_menu_not_found', 'sitechorus_edition_not_found', 'sitechorus_menu_version_not_found', 'sitechorus_save_failed' ),
				description: '`id` is the main menu, or the version itself. The body names at most 200 of the version\'s items by their ID (`item`, as `untranslated` in `GET /menus` lists them) with the texts to change: `title` (the label), `description` and `attr_title` (the title attribute). A text that is sent replaces the item\'s own, a field that is left out stays as it is, and an empty `title` removes the label of its own from an item of a page, post or term, which then shows its title. Every other field of an item stays as it is: its link, type, page or term, target, classes, parent and position. Only items of the edition\'s version are accepted: an item of another menu, an empty label on a custom link or a text that is not a string is refused with 400 `sitechorus_invalid_parameter`, each problem naming its item in `details.errors`, and nothing is changed. The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done), and `menu` is the version as `GET /menus` lists it.',
				examples: self::menu_examples( 'texts' )
			),
			new Route(
				method: 'GET',
				path: '/site-texts',
				operation_id: 'getSiteTexts',
				summary: 'The site title, the tagline and other registered site texts in every edition.',
				tag: 'Site texts',
				handler: self::handler( SiteTextsController::class, 'get' ),
				responses: array( 200 => 'SiteTexts' ),
				scope: Scope::Read,
				action: PolicyAction::ReadSettings,
				description: '`main` is the real option value of the main edition (null when it is not a text). `editions` holds every other edition\'s own text, null where the main text shows. Plugins add texts with the filter `sitechorus_translatable_options`. Hidden editions appear only for callers who may see them.',
				examples: self::site_text_examples( 'get' )
			),
			new Route(
				method: 'PUT',
				path: '/site-texts/{edition}',
				operation_id: 'updateSiteTexts',
				summary: 'Set or remove site texts of an edition other than the main one.',
				tag: 'Site texts',
				handler: self::handler( SiteTextsController::class, 'update' ),
				responses: array( 200 => 'SiteTextsChanged' ),
				scope: Scope::Write,
				action: PolicyAction::ChangeSiteTexts,
				path_params: array(
					'edition' => array(
						'description' => 'Edition ID.',
						'schema'      => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
						),
					),
				),
				body: 'SiteTextsRequest',
				write: true,
				errors: array( 'sitechorus_edition_not_found', 'sitechorus_main_edition_site_texts', 'sitechorus_invalid_setting', 'sitechorus_site_texts_too_large' ),
				description: 'The body is `{ "texts": { key: text } }`, such as `{ "texts": { "blogname": "Birkengarten", "blogdescription": null } }`; the keys are those of `GET /site-texts`. A body without `texts` (a bare object of keys) is refused with 400 `sitechorus_invalid_setting` whose message names the expected shape, with `details.errors` (field `texts`) and `details.expected`. A text sets the edition\'s own, null or an empty text removes it (the main text shows instead), and keys left out stay as they are. Texts are plain text of at most 1,000 characters; all site texts together are at most 32 KB (409 `sitechorus_site_texts_too_large`). Unknown keys and wrong values are listed together in `details.errors` of a 400 `sitechorus_invalid_setting`, and nothing is saved. The main edition\'s texts are the site\'s own: change them under Settings → General (409 `sitechorus_main_edition_site_texts`).',
				examples: self::site_text_examples( 'update' )
			),
			new Route(
				method: 'GET',
				path: '/strings',
				operation_id: 'listStrings',
				summary: 'Texts of the active theme and plugins and of the site, with their translation in one edition.',
				tag: 'Strings',
				handler: self::handler( StringsController::class, 'list' ),
				responses: array( 200 => 'StringList' ),
				scope: Scope::Read,
				action: PolicyAction::ReadStrings,
				query: array(
					'edition' => array(
						'description' => 'The edition of the translations. Default: the first edition that is not the main one.',
						'schema'      => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
						),
					),
					'status'  => array(
						'description' => '`untranslated`, `translated` (by a person, a run, an import or a language pack) or `all`.',
						'schema'      => array(
							'type'    => 'string',
							'enum'    => array( 'untranslated', 'translated', 'all' ),
							'default' => 'all',
						),
					),
					'domain'  => array(
						'description' => 'Only texts of this text domain, or of the theme or plugin with this slug (`site` for the texts the site added).',
						'schema'      => array( 'type' => 'string' ),
					),
					'search'  => array(
						'description' => 'Words in the original or the translation.',
						'schema'      => array( 'type' => 'string' ),
					),
					'context' => array(
						'description' => 'Words in the text\'s gettext context (`context`), matched without regard to case, as `search` matches the text. To find button texts, filter by `context=button`.',
						'schema'      => array( 'type' => 'string' ),
					),
					'shown'   => array(
						'description' => '`visitors`: only texts visitors see on the site\'s pages (`shown_to_visitors`), as the Strings screen lists them by default. `all`: also the texts only the editors show.',
						'schema'      => array(
							'type'    => 'string',
							'enum'    => array( 'visitors', 'all' ),
							'default' => 'all',
						),
					),
					'limit'   => array(
						'description' => 'Texts per page.',
						'schema'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
							'default' => 100,
						),
					),
					'cursor'  => $page['cursor'],
				),
				errors: array( 'sitechorus_edition_not_found', 'sitechorus_invalid_cursor' ),
				description: 'Texts in catalogue order. Each lists its placeholders, the language pack\'s translation in the edition\'s locale when one is installed (`language_pack`), and its own translation by a person, a run or an import (`translation`), which wins over the pack on the site. `counts` has the chips\' numbers for the same domain, search, context and `shown`, `files` whether the compiled translation files can be written (with a next step when not). Texts built at runtime are never found by a scan. To find button texts, filter by `context=button`.',
				examples: self::string_examples( 'list' )
			),
			new Route(
				method: 'PUT',
				path: '/strings/{id}/translations/{edition}',
				operation_id: 'translateString',
				summary: 'Translate a theme or plugin text into an edition, or remove the translation with an empty text.',
				tag: 'Strings',
				handler: self::handler( StringsController::class, 'update' ),
				responses: array( 200 => 'StringTranslated' ),
				scope: Scope::Write,
				action: PolicyAction::TranslateStrings,
				path_params: array(
					'id' => array(
						'description' => 'ID of the text.',
						'schema'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				) + $target_edition,
				body: 'StringTranslationRequest',
				write: true,
				errors: array( 'sitechorus_string_not_found', 'sitechorus_edition_not_found', 'sitechorus_string_placeholder_mismatch', 'sitechorus_text_too_long', 'sitechorus_invalid_parameter' ),
				description: 'Send `text`, or `plural` with one text per plural form of the language (`forms` in the list). A translation keeps every placeholder of the original (`%s`, `%1$d`) and adds none, else 400 `sitechorus_string_placeholder_mismatch`. It keeps the HTML allowed in posts unless you may post unfiltered HTML. Your translation wins over the language pack and survives its updates; runs never overwrite it. The edition\'s compiled file is written again at once; `files` says when it cannot be written yet (the translation is saved anyway). The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done), and after a saved text whether visitors see it.',
				examples: self::string_examples( 'update' )
			),
			new Route(
				method: 'POST',
				path: '/strings/scan',
				operation_id: 'scanStrings',
				summary: 'Collect the texts of the active theme and plugins and the texts the site added, in the background.',
				tag: 'Strings',
				handler: self::handler( StringsController::class, 'scan' ),
				responses: array(
					202 => 'StringScanStarted',
					200 => 'StringScanStarted',
				),
				scope: Scope::Manage,
				action: PolicyAction::ScanStrings,
				write: true,
				description: 'Reads each theme\'s and plugin\'s shipped `.pot` file, or else its PHP files (gettext calls with literal texts), JavaScript files (`__`, `_x`, `_n`, `_nx`) and `block.json` and `theme.json`; files are read, never run, and nothing leaves the site. Texts no longer found keep their translations. While a scan is queued or running, a new request returns it (`changed: false`). Follow it with `GET /strings/scan`.'
			),
			new Route(
				method: 'GET',
				path: '/strings/scan',
				operation_id: 'getStringScan',
				summary: 'The running or last scan: its progress sentence or its result.',
				tag: 'Strings',
				handler: self::handler( StringsController::class, 'scan_state' ),
				responses: array( 200 => 'StringScan' ),
				scope: Scope::Read,
				action: PolicyAction::ReadStrings,
				description: '`status` is `never`, `queued`, `running` or `done`. `sentence` says what the screen shows, such as "Reading texts from Birkenhof theme and 3 plugins…" or "Found 252 texts, 40 already translated by language packs.". Cheap to poll; cacheable for a second.'
			),
			new Route(
				method: 'POST',
				path: '/jobs/estimate',
				operation_id: 'estimateJob',
				summary: 'What a run would send and cost: words, parts and cost in the source\'s unit, stored for an hour to confirm a start.',
				tag: 'Jobs',
				handler: self::handler( JobsController::class, 'estimate' ),
				responses: array(
					201 => 'Estimate',
					200 => 'Estimate',
				),
				scope: Scope::Translate,
				action: PolicyAction::RunTranslations,
				body: 'RunRequest',
				write: true,
				errors: array_merge( $run_errors, array( 'sitechorus_edition_not_found', 'sitechorus_job_not_found', 'sitechorus_invalid_filter', 'sitechorus_filter_unsupported' ) ),
				description: 'Selection: `{ ids: [...] }` (posts, each the source for every edition), `{ objects: [ { kind, id } ] }` (posts and terms; a post and a term may share an ID), `{ filter: {...} }` (the filters of `GET /content`; `kind` narrows it to posts or terms), `{ all: true }` (posts and terms of translated types), or `{ job_items_failed_of: "<run>" }` (exactly the failed pairs of that run, with their kind, without `editions`). `posts` and `terms` count the objects of each kind; terms only get created, and a term that already has a translation is skipped with `sitechorus_term_not_updated`. Parts edited by hand are never sent and are counted in `kept`. The estimate is bound to you (user and connection), the source, the editions, the operation, the creation status and the items with each original\'s state; pass its `id` as `confirm_estimate` to `POST /jobs` within an hour. Asking for an estimate checks the source, which may contact its provider. A dry run computes the estimate without storing it.\n\nUnSpar prices whole requests, so its estimate asks UnSpar (one call per request of up to 200 items; usually one): `cost` is the credits of the run after free words and words translated before, with `available`, `free_words`, `memory_words`, `credits_missing`, `purchase_url` and `quality`. `source_options: { quality }` chooses the quality of this run (default: the UnSpar card\'s). When the team cannot pay the whole run but its free words cover a part, `free_run` offers that part with its own estimate. Pass `previous_estimate` when you refresh an estimate, and `price_change` says why the price changed. A selection with a language UnSpar does not translate is refused before any call with 409 `sitechorus_unsupported_language`. Parts longer than UnSpar accepts (20,000 characters) are left out; their item fails with `sitechorus_part_too_long` when the run reaches it.'
			),
			new Route(
				method: 'POST',
				path: '/jobs',
				operation_id: 'createJob',
				summary: 'Start a translation run in the background: translate what is missing or update what is outdated.',
				tag: 'Jobs',
				handler: self::handler( JobsController::class, 'start' ),
				responses: array(
					202 => 'JobStarted',
					200 => 'JobStarted',
				),
				scope: Scope::Translate,
				action: PolicyAction::RunTranslations,
				body: 'RunRequest',
				write: true,
				errors: array_merge( $run_errors, array( 'sitechorus_edition_not_found', 'sitechorus_job_not_found', 'sitechorus_invalid_filter', 'sitechorus_filter_unsupported' ) ),
				description: 'A paid source (WordPress AI spends the site\'s key, DeepL the characters of the site\'s DeepL plan) needs `confirm_estimate` with an unused estimate made for exactly this request, unless the site runs paid jobs without confirmation or nothing of the run is sent to the source; the start then reserves the estimate against the source\'s monthly cap. A dry run returns the estimate and, for a paid source, stores it for an hour so the real call can confirm it; it starts nothing and changes no content. New translations get `status` (default `publish`; by hand always drafts); existing ones keep their publication state. Follow the run with `GET /jobs/{id}`.\n\nWith UnSpar, a start with `confirm_estimate` asks UnSpar nothing: it compares the planned items and `source_options` with the estimate and takes over UnSpar\'s priced requests, which the run then submits one after the other and polls. The run reserves the estimate\'s credits; items carry no money of their own (`reserved` and `spent` stay 0), the run\'s `spent` is what UnSpar reserved for requests in flight and, once each settled, what it charged.\n\nWith `again: true` the run translates the selected translations again with today\'s notes and glossary (`operation: "again"`), every part anew without the current translation, as an update that keeps the parts edited by hand unless `include_edited` is true and never changes an address; the language\'s update rule applies. Estimate it first like any run: an estimate made without `again` never confirms a run with it, and the reverse (`sitechorus_estimate_mismatch`). UnSpar keeps unchanged inputs free (`memory_words`). A tool should check that the answer\'s `operation` is `again`: a site older than this field starts a normal run instead.',
				examples: self::job_examples(),
				costs_money: true
			),
			new Route(
				method: 'GET',
				path: '/jobs',
				operation_id: 'listJobs',
				summary: 'Translation runs, newest first.',
				tag: 'Jobs',
				handler: self::handler( JobsController::class, 'list' ),
				responses: array( 200 => 'JobList' ),
				scope: Scope::Read,
				action: PolicyAction::ReadJobs,
				query: array(
					'status' => array(
						'description' => 'Only runs with this status. `failed` also lists runs that finished as `done` with at least one failed item.',
						'schema'      => array(
							'type' => 'string',
							'enum' => array( 'queued', 'running', 'done', 'cancelled', 'failed' ),
						),
					),
				) + $page,
				errors: array( 'sitechorus_invalid_cursor' )
			),
			new Route(
				method: 'GET',
				path: '/jobs/{id}',
				operation_id: 'getJob',
				summary: 'One run with its progress, cost and items, or a stored estimate for whoever made it.',
				tag: 'Jobs',
				handler: self::handler( JobsController::class, 'get' ),
				responses: array( 200 => 'Job' ),
				scope: Scope::Read,
				action: PolicyAction::ReadJobs,
				path_params: $job_id,
				errors: array( 'sitechorus_job_not_found' ),
				description: 'A run has `status` `queued`, `running`, or one of the final `done`, `cancelled` and `failed`; poll until it is final. A run that is `done` may have failed items (`progress.failed`). Item IDs are ULID strings. Item titles are shown only for posts and terms you may read; other items show their IDs only. Each item names its `object` (kind and ID); `post` is null for a term.\n\nA stored estimate (the `id` of an estimate from a dry run or `POST /jobs/estimate`) answers with `status: "estimated"`, its `estimate`, `expires_at`, no items, and in `confirm` the request that starts it: `POST /jobs` with the same body and `confirm_estimate`. Only the user and connection (or personal access token) that made it can read it; everyone else gets 404 `sitechorus_job_not_found`, as for an unknown ID. Cancelling or retrying an estimate is refused the same way. Cheap to poll; cacheable for a second. Reading a run that waits for UnSpar never contacts UnSpar; while its next poll is due, the read starts Action Scheduler\'s queue runner on this site (a loopback request, at most every two seconds per run), so results are applied without a delay.'
			),
			new Route(
				method: 'POST',
				path: '/jobs/{id}/cancel',
				operation_id: 'cancelJob',
				summary: 'Stop a run: every item that has not started is stopped; the item that is running finishes.',
				tag: 'Jobs',
				handler: self::handler( JobsController::class, 'cancel' ),
				responses: array( 200 => 'JobCancelled' ),
				scope: Scope::Translate,
				action: PolicyAction::RunTranslations,
				path_params: $job_id,
				write: true,
				errors: array( 'sitechorus_job_not_found', 'sitechorus_job_finished' ),
				description: 'Items already translated stay. Parts not started are not charged; the unused reservation is released when the run ends. With UnSpar, each request UnSpar works on is cancelled there by the run\'s next action (tried again while UnSpar cannot be reached); parts UnSpar already finished are applied, because they are paid for, and the run then ends `cancelled`.'
			),
			new Route(
				method: 'POST',
				path: '/jobs/{id}/dismiss',
				operation_id: 'dismissJob',
				summary: 'Remove a run\'s row from Needs attention, for everyone; the run, its items and Retry stay.',
				tag: 'Jobs',
				handler: self::handler( JobsController::class, 'dismiss' ),
				responses: array( 200 => 'JobDismissed' ),
				scope: Scope::Translate,
				action: PolicyAction::RunTranslations,
				path_params: $job_id,
				write: true,
				errors: array( 'sitechorus_job_not_found' ),
				description: 'Needs attention (`attention[]` in `GET /status`, kinds `run_failed_items` and `run_stopped`) lists the runs of the last seven days that stopped or still have failed items that are not settled. A failed item is settled once a later run translated it, or its page and language are in order now (a translation with a baseline that needs no update, such as one marked as up to date; a term\'s translation; a theme or plugin text\'s translation; an original that is gone, in the trash or left untranslated on purpose), so a run\'s row goes by itself once its items are in order. Dismissing removes the row for everyone for as long as it would last, seven days after the run ended, and records `run_dismissed` in Activity. A run without a row answers `changed: false` with the summary "Nothing to dismiss.".'
			),
			new Route(
				method: 'POST',
				path: '/imports/polylang',
				operation_id: 'importPolylang',
				summary: 'Preview or start taking over a Polylang site: its languages, translations, menus and texts, without changing an address or ID.',
				tag: 'Imports',
				handler: self::handler( ImportsController::class, 'polylang' ),
				responses: array(
					202 => 'Import',
					200 => 'PolylangImportPreview',
				),
				scope: Scope::Manage,
				action: PolicyAction::ImportPolylang,
				body: 'PolylangImportRequest',
				write: true,
				errors: array( 'sitechorus_polylang_not_found', 'sitechorus_invalid_content_policy', 'sitechorus_import_blocked', 'sitechorus_import_running' ),
				description: 'Reads Polylang\'s data from the database (Polylang may be active, inactive or deleted) and never changes it. While Polylang is active and no import has finished, SiteChorus changes nothing visitors receive (`GET /status` has the warning `waiting_for_import`). `content_policies` chooses what each language lists where its own version is missing (`hide` by default). `{ "dry_run": true }` answers 200 with the report and writes nothing: the languages and the editions they become (Polylang\'s codes are kept), the content per type and language (drafts apart), the menus, the texts, what stays the same, what changes (addresses included), what is not taken over, the items skipped and why, what blocks the import, and how to go back. `{ "dry_run": false }` answers 202 with the import: it switches Polylang off (its data stays), drops the stored address rules so the next request builds SiteChorus\'s, and works in the background (about a minute on a typical site; meanwhile pages of the other languages that are not placed yet may answer 404); follow it with `GET /imports/{id}` until `status` is `done`, `done_with_problems` or `failed`. Each step is safe to repeat; a second import of the same data changes nothing. 409 `sitechorus_import_blocked` lists the reasons in `details.blocking`, each with its next step; 409 `sitechorus_import_running` names the running import in `details.import`.',
				examples: self::import_examples()
			),
			new Route(
				method: 'GET',
				path: '/imports/{id}',
				operation_id: 'getImport',
				summary: 'One import with its progress, counts, report, verification and next step.',
				tag: 'Imports',
				handler: self::handler( ImportsController::class, 'get' ),
				responses: array( 200 => 'Import' ),
				scope: Scope::Read,
				action: PolicyAction::ImportPolylang,
				path_params: array(
					'id' => array(
						'description' => 'Import ID.',
						'schema'      => array(
							'type'    => 'string',
							'pattern' => '^[0-9A-HJKMNP-TV-Z]{26}$',
						),
					),
				),
				errors: array( 'sitechorus_import_not_found' ),
				description: '`status` is `queued`, `running`, `verifying`, `done` (verification passed), `done_with_problems` (`verification.problems` lists each mismatch with Polylang and its next step) or `failed` (`error` names the step and the reason; failures are never retried automatically). Cheap to poll; cacheable for a second.'
			),
			new Route(
				method: 'GET',
				path: '/export',
				operation_id: 'export',
				summary: 'Everything SiteChorus knows about the site as one document: languages, translation groups, where translations came from, choices, translated texts and settings.',
				tag: 'Export',
				handler: self::handler( ExportController::class, 'export' ),
				responses: array( 200 => 'Export' ),
				scope: Scope::Manage,
				action: PolicyAction::ExportData,
				errors: array( 'sitechorus_export_failed' ),
				description: 'For a backup, for comparing two states of a site, or for moving away. The document is `sitechorus.export.v1`, the same one "Download the export" (Settings → Data and privacy) and `wp sitechorus export` give; `docs/export-schema.json` in the plugin\'s repository is its JSON Schema. IDs are this site\'s, and `guid`, `path` and `file` find the same object on another site with the same content. Hidden languages and unpublished versions are in it. Every list has a fixed order, so two exports of an unchanged site differ only in `exported_at`. The pages, menus and images themselves are in WordPress\'s own export. Never in it: keys, passwords, tokens and connections, anything about people, what SiteChorus rebuilds by itself, the settings of the translation sources, runs, Activity and change records. It is built in one request, so on a site with many thousand pages it can take some seconds. It changes nothing and is not recorded in Activity.',
				examples: self::export_examples()
			),
			new Route(
				method: 'GET',
				path: '/sources',
				operation_id: 'listSources',
				summary: 'Translation sources with their readiness, capabilities, and this month\'s spending, reservations and cap.',
				tag: 'Sources',
				handler: self::handler( SourcesController::class, 'list' ),
				responses: array( 200 => 'SourceList' ),
				scope: Scope::Read,
				action: PolicyAction::ReadSources,
				description: 'Readiness comes from local facts and the last stored check; this never contacts a provider. `ready: null` means not checked yet: the source can still be chosen, and the check runs on a source test, an estimate or a run start.'
			),
			new Route(
				method: 'GET',
				path: '/sources/{id}',
				operation_id: 'getSource',
				summary: 'One translation source with its readiness, capabilities, and this month\'s spending, reservations and cap.',
				tag: 'Sources',
				handler: self::handler( SourcesController::class, 'get' ),
				responses: array( 200 => 'Source' ),
				scope: Scope::Read,
				action: PolicyAction::ReadSources,
				path_params: $source_id,
				errors: array( 'sitechorus_source_not_found' ),
				description: 'The same item as in `GET /sources`. Readiness comes from local facts and the last stored check; this never contacts a provider. To check a source for real, call `POST /sources/{id}/test`.'
			),
			new Route(
				method: 'PATCH',
				path: '/sources/{id}',
				operation_id: 'updateSource',
				summary: 'Change a translation source\'s settings: its monthly cap in the source\'s unit, automatic updates, and the key of a source that takes one.',
				tag: 'Sources',
				handler: self::handler( SourcesController::class, 'update' ),
				responses: array( 200 => 'SourceChanged' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageSources,
				path_params: $source_id,
				body: 'SourceChanges',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_source_not_found', 'sitechorus_unknown_field', 'sitechorus_invalid_setting', 'sitechorus_unspar_key_invalid', 'sitechorus_unspar_unreachable', 'sitechorus_deepl_key_invalid', 'sitechorus_deepl_unreachable', 'sitechorus_source_failed', 'sitechorus_rate_limited' ),
				description: '`monthly_cap` is a whole number in the source\'s unit (words for WordPress AI, characters for DeepL, credits for UnSpar), or null for no cap. Only sources that spend money take a cap. `quality` (UnSpar only) is `economy` (one pass) or `standard` (adds a review pass). `api_key` (UnSpar and DeepL, write-only) is never shown again. For UnSpar it connects with a team API key: SiteChorus reads `whoami` with it, checks that it may register sites, registers the site and stores the key sealed. A key ends an OAuth connection. A refused key is 400 `sitechorus_unspar_key_invalid` and nothing is stored; null is refused with 400 (disconnect UnSpar instead). For DeepL it saves or replaces the site\'s DeepL API key: DeepL\'s usage endpoint checks it first, and only an accepted key is stored sealed, with the plan\'s use and DeepL\'s languages. A refused key is 400 `sitechorus_deepl_key_invalid`, no answer from DeepL 409 `sitechorus_deepl_unreachable`, and nothing is stored either way. `api_key: null` removes the DeepL key, its use, languages and glossary IDs on this site without contacting DeepL; glossaries SiteChorus made stay in the DeepL account. Adding, replacing and removing the key are recorded in Activity without the key. `auto_update` (sources that translate in runs: WordPress AI, DeepL, UnSpar) turns automatic updates on or off: a changed published original then updates the translations this source made a few minutes later, in one run per edition started for the person who turned them on, without a confirmed estimate and within the monthly cap. Turning them on needs a WordPress user who may start runs (403 `sitechorus_forbidden`); By hand and the coding agent refuse it with 400 `sitechorus_invalid_setting`. A dry run contacts nobody.'
			),
			new Route(
				method: 'POST',
				path: '/sources/unspar/connect',
				operation_id: 'connectUnSpar',
				summary: 'Start connecting UnSpar by OAuth: the address of UnSpar\'s approval page, to open in the same browser tab.',
				tag: 'Sources',
				handler: self::handler( SourcesController::class, 'connect_unspar' ),
				responses: array( 200 => 'UnSparAuthorization' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageSources,
				body: 'UnSparConnect',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_unspar_https_required', 'sitechorus_unspar_address_mismatch', 'sitechorus_unspar_unreachable', 'sitechorus_source_failed', 'sitechorus_rate_limited', 'sitechorus_unknown_field' ),
				description: 'Reads UnSpar\'s authorization server metadata (stored for a day), registers this site once as an OAuth client, and remembers the approval for ten minutes under a new `state` with the person and `return`. The person approves in UnSpar and comes back to SiteChorus\'s callback screen in wp-admin, which finishes the connection and returns to the screen named in `return.screen` (`settings` comes back to the UnSpar card; `overview`, `translations`, `editor`, `strings` and `translate`, the dialog\'s page, open the Translate dialog again with the stored `selection` and `options` and UnSpar chosen). SiteChorus builds that address itself; it never redirects to an address it was given. This route takes no `Idempotency-Key` and no `dry_run`: every call issues a new `state`. On a site whose admin is not on HTTPS, talking to the production UnSpar, it answers 409 `sitechorus_unspar_https_required`; on a site whose site address and admin are on different hosts (or ports), which UnSpar would refuse after the approval, it answers 409 `sitechorus_unspar_address_mismatch` with both hosts in `details`. Both refuse before any call to UnSpar; connect with a team API key instead (`PATCH /sources/unspar { api_key }`).',
				examples: array(
					'request' => array(
						'settings' => array(
							'summary' => 'Come back to the UnSpar card',
							'value'   => array( 'return' => array( 'screen' => 'settings' ) ),
						),
					),
					200       => array(
						'started' => array(
							'summary' => 'Send the browser here',
							'value'   => array( 'authorization_url' => 'https://app.unspar.com/mcp/oauth/authorize?response_type=code&client_id=9d1c&redirect_uri=https%3A%2F%2Fbirkenhof-gartenbau.de%2Fwp-admin%2Fadmin.php%3Fpage%3Dsitechorus-unspar-callback&scope=translations&state=Q2h1bmtzX29mX3JhbmRvbV9ieXRlc19hc19hX3N0YXRl&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM&code_challenge_method=S256&resource=https%3A%2F%2Fapp.unspar.com%2Fapi%2Fv1&ui_locales=de_DE' ),
						),
					),
				),
				idempotent: false
			),
			new Route(
				method: 'GET',
				path: '/sources/unspar/balance',
				operation_id: 'getUnSparBalance',
				summary: 'The UnSpar team\'s credits and free words, read from UnSpar now: for a dialog that waits for a purchase in another tab.',
				tag: 'Sources',
				handler: self::handler( SourcesController::class, 'unspar_balance' ),
				responses: array( 200 => 'UnSparBalance' ),
				scope: Scope::Translate,
				action: PolicyAction::RunTranslations,
				errors: array( 'sitechorus_source_unavailable', 'sitechorus_unspar_unreachable', 'sitechorus_source_failed', 'sitechorus_rate_limited' ),
				description: 'Unlike every other read, this contacts UnSpar (`GET /api/v1/whoami`, which has its own rate limit there), by design: the Translate dialog calls it every three seconds for up to ten minutes while a purchase is open in another tab. At most one UnSpar read happens every two seconds per site; within that time the last answer is returned. The answer is stored as the account facts the UnSpar card shows.'
			),
			new Route(
				method: 'DELETE',
				path: '/sources/unspar/connection',
				operation_id: 'disconnectUnSpar',
				summary: 'Disconnect UnSpar: end the site\'s connection in UnSpar and forget it here.',
				tag: 'Sources',
				handler: self::handler( SourcesController::class, 'disconnect_unspar' ),
				responses: array( 200 => 'SourceDisconnected' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageSources,
				write: true,
				description: 'UnSpar is asked to end the site\'s connection (`DELETE /api/v1/connected-sites/{id}`), then the tokens or the key are forgotten. With a team API key the site is removed from UnSpar\'s Connected sites, and the key itself stays valid in UnSpar. When UnSpar does not answer, the connection is still forgotten here and `note` says so: an OAuth connection then ends in UnSpar after 30 days without use, and a site connected with a key stays listed in UnSpar until it is removed there. A copy of the site (another address than the one the connection was made for) never calls UnSpar with it; it only forgets it, and so does a connection that already ended. Translations already in the site stay. Runs in progress stop first: their UnSpar jobs are cancelled and read once more, so what UnSpar finished is applied. The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done), by what really happens: the connection ended in UnSpar, the site removed from UnSpar\'s connected sites for a team key, or the connection only forgotten here.',
				examples: array(
					200 => array(
						'disconnected' => array(
							'summary' => 'Disconnected',
							'value'   => array(
								'action'  => 'disconnect_source',
								'dry_run' => false,
								'changed' => true,
								'note'    => null,
								'source'  => self::unspar_example(),
								'summary' => array( 'Ended the UnSpar connection in UnSpar and forgot it on this site. Translations already in the site stay.' ),
							),
						),
					),
				)
			),
			new Route(
				method: 'POST',
				path: '/sources/{id}/test',
				operation_id: 'testSource',
				summary: 'Check that a translation source works: for WordPress AI, the text-generation check and a tiny prompt.',
				tag: 'Sources',
				handler: self::handler( SourcesController::class, 'test' ),
				responses: array( 200 => 'SourceTested' ),
				scope: Scope::Manage,
				action: PolicyAction::ManageSources,
				path_params: $source_id,
				write: true,
				errors: array( 'sitechorus_source_not_found', 'sitechorus_unspar_unreachable', 'sitechorus_deepl_unreachable', 'sitechorus_source_failed', 'sitechorus_rate_limited' ),
				description: 'This is a real call to the provider, which may cost a little. It runs only when a person asks, and its result is stored as the source\'s readiness for later reads. For UnSpar it reads `whoami` and the site record (team, credits, free words and this month\'s usage), after registering the site again when its languages changed; it costs nothing. For DeepL it reads the plan\'s use and the languages DeepL translates, which uses no characters, and answers "DeepL accepted the key. 480,000 characters left on your DeepL plan."; a refused key turns the source to `key_refused`, and when DeepL does not answer it fails with 409 `sitechorus_deepl_unreachable` and changes nothing.'
			),
			new Route(
				method: 'POST',
				path: '/groups',
				operation_id: 'linkObjects',
				summary: 'Link existing posts or terms as translations of each other.',
				tag: 'Groups',
				handler: self::handler( GroupsController::class, 'link' ),
				responses: array(
					201 => 'LinkResult',
					200 => 'LinkResult',
				),
				scope: Scope::Write,
				action: PolicyAction::LinkObjects,
				body: 'LinkRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_edition_not_found', 'sitechorus_type_not_translatable', 'sitechorus_group_type_mismatch', 'sitechorus_groups_would_merge', 'sitechorus_edition_taken', 'sitechorus_object_linked', 'sitechorus_slug_taken', 'sitechorus_link_needs_two', 'sitechorus_duplicate_member', 'sitechorus_forbidden_objects' ),
				description: 'If one member is already in a group, the others join it. 201 when a new group was formed, 200 otherwise. A member that names an edition moves there first; when it would share its address with a post or term already there, the whole request is refused with `sitechorus_slug_taken`. A template, template part, synced pattern or navigation menu has no address and gets a free slug instead (`new_slug` in `assignments`).',
				replay_check: self::replay_check( GroupsController::class, 'recheck_link' )
			),
			new Route(
				method: 'DELETE',
				path: '/groups/{group}/members/{kind}/{id}',
				operation_id: 'unlinkObject',
				summary: 'Take a post or term out of its group. Its edition stays.',
				tag: 'Groups',
				handler: self::handler( GroupsController::class, 'unlink' ),
				responses: array( 200 => 'UnlinkResult' ),
				scope: Scope::Write,
				action: PolicyAction::UnlinkObject,
				path_params: array(
					'group' => array(
						'description' => 'Group ID.',
						'schema'      => array(
							'type'    => 'string',
							'pattern' => '^[0-9A-Za-z]{26}$',
						),
					),
				) + $object,
				write: true,
				errors: array( 'sitechorus_object_not_found', 'sitechorus_not_in_group', 'sitechorus_not_linked', 'sitechorus_forbidden_objects' ),
				description: 'The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done): the post or term left its translations and kept its language, and when no translations were left, the group ended.',
				replay_check: self::replay_check( GroupsController::class, 'recheck_unlink' )
			),
			new Route(
				method: 'GET',
				path: '/settings',
				operation_id: 'getSettings',
				summary: 'The SiteChorus settings.',
				tag: 'Settings',
				handler: self::handler( SettingsController::class, 'get' ),
				responses: array( 200 => 'Settings' ),
				scope: Scope::Read,
				action: PolicyAction::ReadSettings
			),
			new Route(
				method: 'PATCH',
				path: '/settings',
				operation_id: 'updateSettings',
				summary: 'Change settings.',
				description: '`bases` replaces the entry of each edition it names; earlier values of a changed base are kept in the read-only `bases_previous` and redirect. Every problem with the bases is listed in `details.errors` and nothing is saved.',
				tag: 'Settings',
				handler: self::handler( SettingsController::class, 'update' ),
				responses: array( 200 => 'SettingsChanged' ),
				scope: Scope::Manage,
				action: PolicyAction::ChangeSettings,
				body: 'SettingsChanges',
				write: true,
				errors: array( 'sitechorus_unknown_field', 'sitechorus_invalid_setting', 'sitechorus_type_not_translatable' )
			),
			new Route(
				method: 'GET',
				path: '/connections',
				operation_id: 'listConnections',
				summary: 'Your connected tools and personal access tokens, newest first; with `user=all`, everyone\'s.',
				tag: 'Connected tools',
				handler: self::handler( ConnectionsController::class, 'list' ),
				responses: array( 200 => 'ConnectionList' ),
				scope: Scope::Read,
				action: PolicyAction::OwnConnections,
				query: array(
					'user' => array(
						'description' => '`all` lists every user\'s connections; needs `sitechorus_manage`.',
						'schema'      => array(
							'type' => 'string',
							'enum' => array( 'all' ),
						),
					),
				) + $page,
				errors: array( 'sitechorus_invalid_cursor' ),
				description: 'Never contains tokens.'
			),
			new Route(
				method: 'DELETE',
				path: '/connections/{id}',
				operation_id: 'endConnection',
				summary: 'Disconnect a tool or revoke a personal access token. Its tokens stop working at once.',
				tag: 'Connected tools',
				handler: self::handler( ConnectionsController::class, 'end' ),
				responses: array( 200 => 'ConnectionEnded' ),
				action: PolicyAction::OwnConnections,
				path_params: array(
					'id' => array(
						'description' => 'Connection ID.',
						'schema'      => array(
							'type'    => 'string',
							'pattern' => '^[0-9A-Za-z]{26}$',
						),
					),
				),
				write: true,
				errors: array( 'sitechorus_connection_not_found' ),
				description: 'The scope depends on whose connection it is: your own need the `write` scope, another user\'s the `manage` scope and `sitechorus_manage`. To everyone else other people\'s connections do not exist (404). The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done).',
				replay_check: self::replay_check( ConnectionsController::class, 'recheck_end' )
			),
			new Route(
				method: 'POST',
				path: '/tokens',
				operation_id: 'createPersonalAccessToken',
				summary: 'Create a personal access token for yourself, for CI and scripts.',
				tag: 'Connected tools',
				handler: self::handler( ConnectionsController::class, 'create_token' ),
				responses: array( 201 => 'PersonalAccessTokenCreated' ),
				scope: Scope::Manage,
				action: PolicyAction::ConnectTools,
				body: 'PersonalAccessTokenRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_invalid_token_name', 'sitechorus_invalid_scope', 'sitechorus_invalid_expiry' ),
				description: 'Needs a WordPress login or a token with the `manage` scope. The token is in this response only; it is never stored, so keep it now. Its scopes never exceed your own capabilities or the scopes of the token you call with. Takes neither `dry_run` nor `Idempotency-Key`.',
				issues_secret: true
			),
			new Route(
				method: 'GET',
				path: '/oauth/clients',
				operation_id: 'listClients',
				summary: 'The built-in clients and the tools that registered themselves.',
				tag: 'Connected tools',
				handler: self::handler( ConnectionsController::class, 'clients' ),
				responses: array( 200 => 'ClientList' ),
				scope: Scope::Manage,
				action: PolicyAction::AllConnections,
				query: $page,
				errors: array( 'sitechorus_invalid_cursor' )
			),
			new Route(
				method: 'DELETE',
				path: '/oauth/clients/{id}',
				operation_id: 'removeClient',
				summary: 'Remove a registered client and end all its connections.',
				tag: 'Connected tools',
				handler: self::handler( ConnectionsController::class, 'remove_client' ),
				responses: array( 200 => 'ClientRemoved' ),
				scope: Scope::Manage,
				action: PolicyAction::AllConnections,
				path_params: array(
					'id' => array(
						'description' => 'Client ID.',
						'schema'      => array(
							'type'    => 'string',
							'pattern' => '^[A-Za-z0-9._-]{1,64}$',
						),
					),
				),
				write: true,
				errors: array( 'sitechorus_client_not_found', 'sitechorus_builtin_client' ),
				description: 'The built-in clients `sitechorus-cli` and `sitechorus-mcp` cannot be removed. The answer\'s `summary` says what was done, on the real call too (on a dry run, what would be done): the tool removed and how many connections ended.'
			),
			new Route(
				method: 'GET',
				path: '/oauth/metadata',
				operation_id: 'getOAuthMetadata',
				summary: 'OAuth authorization server metadata (RFC 8414).',
				tag: 'OAuth',
				handler: self::protocol( 'metadata' ),
				responses: array( 200 => 'OAuthMetadata' ),
				login: false,
				protocol: true,
				description: 'Also served at `/.well-known/oauth-authorization-server` when pretty permalinks work.'
			),
			new Route(
				method: 'POST',
				path: '/oauth/register',
				operation_id: 'registerClient',
				summary: 'Register a public client (RFC 7591).',
				tag: 'OAuth',
				handler: self::protocol( 'register' ),
				responses: array( 201 => 'ClientRegistration' ),
				login: false,
				body: 'ClientRegistrationRequest',
				protocol: true,
				oauth_errors: array(
					400 => array( 'invalid_request', 'invalid_redirect_uri', 'invalid_client_metadata' ),
					429 => array( 'temporarily_unavailable' ),
				),
				description: 'Public clients only: `token_endpoint_auth_method` is `none`. Redirect URIs use `https`, or `http` on `127.0.0.1` or `[::1]` with any port. Rate limited per IP address. A registration that never completes a login is removed after a day.'
			),
			new Route(
				method: 'POST',
				path: '/oauth/device',
				operation_id: 'startDeviceAuthorization',
				summary: 'Start a device login (RFC 8628) for the CLI and agents.',
				tag: 'OAuth',
				handler: self::protocol( 'device' ),
				responses: array( 200 => 'DeviceAuthorization' ),
				login: false,
				body: 'DeviceAuthorizationRequest',
				protocol: true,
				body_types: array( 'application/x-www-form-urlencoded', 'application/json' ),
				oauth_errors: array(
					400 => array( 'invalid_request', 'invalid_scope', 'unauthorized_client' ),
					401 => array( 'invalid_client' ),
					429 => array( 'temporarily_unavailable' ),
				),
				description: 'Show `user_code` and send the person to `verification_uri_complete`. Then poll `POST /oauth/token` every `interval` seconds. Without `scope`, every scope is requested; the person may narrow them. Rate limited per IP address and client.'
			),
			new Route(
				method: 'POST',
				path: '/oauth/token',
				operation_id: 'requestToken',
				summary: 'Get tokens with a device code, an authorization code with PKCE, or a refresh token.',
				tag: 'OAuth',
				handler: self::protocol( 'token' ),
				responses: array( 200 => 'TokenResponse' ),
				login: false,
				body: 'TokenRequest',
				protocol: true,
				body_types: array( 'application/x-www-form-urlencoded' ),
				oauth_errors: array(
					400 => array( 'invalid_request', 'invalid_grant', 'invalid_scope', 'unauthorized_client', 'unsupported_grant_type', 'authorization_pending', 'slow_down', 'access_denied', 'expired_token' ),
					401 => array( 'invalid_client' ),
					429 => array( 'temporarily_unavailable' ),
				),
				description: 'Access tokens live one hour. Refresh tokens rotate on every refresh and expire after 30 days unused or 90 days after the login. Repeating a refresh within 30 seconds returns another new pair in the same login; using an exchanged refresh token later ends the whole login. Rate limited per IP address and client.'
			),
			new Route(
				method: 'POST',
				path: '/oauth/revoke',
				operation_id: 'revokeToken',
				summary: 'Revoke a token (RFC 7009) and end its connection.',
				tag: 'OAuth',
				handler: self::protocol( 'revoke' ),
				responses: array( 200 => 'Empty' ),
				login: false,
				body: 'RevokeRequest',
				protocol: true,
				body_types: array( 'application/x-www-form-urlencoded' ),
				oauth_errors: array(
					400 => array( 'invalid_request' ),
					401 => array( 'invalid_client' ),
					429 => array( 'temporarily_unavailable' ),
				),
				description: 'Answers 200 for unknown tokens too. `client_id` is required, except when revoking a personal access token.'
			),
			new Route(
				method: 'GET',
				path: '/seo/check',
				operation_id: 'getSeoCheck',
				summary: 'What search engines may get wrong about the site\'s languages: the last finished SEO check, each finding with one next step, and the one that is queued or running.',
				tag: 'Search engines',
				handler: self::handler( SeoController::class, 'check' ),
				responses: array( 200 => 'SeoCheck' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				description: 'Answers the stored result, so it is cheap to poll. `status` is `never`, `queued`, `running`, `done` or `failed`, and `sentence` says the same in words; a poll ends at `done` or `failed`. While a new check runs, and after one failed, `findings` and `checked_at` stay the last finished result\'s; before the first check `findings` is null. A check fails when a step throws, when the site\'s background tasks give up on it, when it goes half an hour without a step while none of its actions waits or runs, and, for one WP-CLI works through, when a step comes more than two minutes after the one before. A check whose action is only late stays `queued` or `running`, however long the site\'s scheduled tasks take. `failed` is final: the check is stored as failed, an action of it that runs late changes nothing, `next_step` says what to do, and the next check that starts takes its place. Reading a queued or running check also schedules its next step again when it was lost, and starts it (a request from the site to itself, at most one every two seconds), so a check finishes on a site whose scheduled tasks are off as long as someone follows it. Pages that are no longer published are left out of the findings\' `items`. A check reads what SiteChorus, WordPress and the active SEO plugin store: it renders no page, crawls nothing and changes nothing. Redirects kept in an SEO plugin\'s own redirect table are not read. Besides `POST /seo/check`, a check runs once a day while the site has a second language.',
				examples: self::seo_check_examples( 'read' )
			),
			new Route(
				method: 'POST',
				path: '/seo/check',
				operation_id: 'startSeoCheck',
				summary: 'Check what search engines may get wrong about the site\'s languages, in the background.',
				tag: 'Search engines',
				handler: self::handler( SeoController::class, 'start_check' ),
				responses: array(
					202 => 'SeoCheckStarted',
					200 => 'SeoCheckStarted',
				),
				scope: Scope::Translate,
				action: PolicyAction::CheckSeo,
				write: true,
				errors: array( 'sitechorus_seo_check_unavailable' ),
				description: 'Queues a check and answers 202 with the fields of `GET /seo/check`; follow it there until `status` is `done` or `failed`. While one is queued or running, it answers 200 with `changed: false` and that one. A check that failed is replaced by the new one. While the site\'s background tasks (Action Scheduler) are not ready, nothing would run a check, so it, and its dry run, answer 409 `sitechorus_seo_check_unavailable` and start nothing; `wp sitechorus seo check --again` checks in the server\'s own process. It costs nothing, asks no translation source and changes no content or setting.',
				examples: self::seo_check_examples( 'start' )
			),
			new Route(
				method: 'GET',
				path: '/seo/alternates',
				operation_id: 'getSeoAlternates',
				summary: 'What a front-end page tells search engines: whether it may be indexed, its canonical address and its hreflang links.',
				tag: 'Search engines',
				handler: self::handler( SeoController::class, 'alternates' ),
				responses: array( 200 => 'SeoAlternates' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				query: array(
					'url'       => array(
						'description' => 'A front-end address of this site, in any edition, with its page number and arguments.',
						'schema'      => array(
							'type'   => 'string',
							'format' => 'uri',
						),
						'required'    => true,
					),
					'as_public' => array(
						'description' => 'On a site that asks search engines not to index it ("Discourage search engines", reason `blog_not_public`), report the hreflang links, `x-default`, canonical and robots answer the page would have if the site were public. Writes nothing.',
						'schema'      => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				errors: array( 'sitechorus_url_not_found' ),
				description: 'The site serves the address inside this request, without an HTTP request, and reports what the page\'s head prints. The two answers stay apart: `indexable` and `reason` say whether search engines may index the page; `hreflang` and `hreflang_reason` whether it prints hreflang links. Date and search pages and page 2 and later never print them, without being called non-indexable; an author\'s archive prints them on its first page when the author has published posts of their own in another language. Hidden editions are served only to callers who may see them, and are never indexable. An address of another site, one that does not answer 200 (a 404 or a redirect, named in `details.redirect`), and addresses without a page (feeds, sitemaps, the admin, REST) are 404 `sitechorus_url_not_found`.',
				examples: self::seo_examples()
			),
			new Route(
				method: 'GET',
				path: '/seo/links',
				operation_id: 'getSeoLinks',
				summary: 'Where the links in one language\'s pages and posts lead: to its own pages, to another language\'s pages that visitors get in this language, or elsewhere.',
				tag: 'Search engines',
				handler: self::handler( SeoController::class, 'links' ),
				responses: array( 200 => 'SeoLinks' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				query: array(
					'edition' => array(
						'description' => 'The edition whose published pages and posts are counted.',
						'schema'      => array( 'type' => 'string' ),
						'required'    => true,
					),
				),
				errors: array( 'sitechorus_edition_not_found' ),
				description: 'Counts, from the link index, the links to this site in the edition\'s published pages and posts: their content, excerpts and translated custom fields. A link to another edition\'s post, page or term archive that has a published version in this edition is `mapped`: when the page is served, its address leads to that version, while the stored text keeps the address as written. Addresses the background index has not resolved yet, or that answered 404 when last tried, are `not_checked`. `index` says whether the link index is complete: while it is being built (after an installation or an update), the counts are too low, and the sentence says so first. Hidden editions are counted too, for callers who may translate.',
				examples: array(
					200 => array(
						'afterLaunch'  => array(
							'summary' => 'English pages whose stored links point to German pages with English versions.',
							'value'   => array(
								'edition'         => 'en',
								'links'           => 130,
								'own_language'    => 0,
								'mapped'          => 123,
								'other_language'  => 5,
								'other_addresses' => 0,
								'not_checked'     => 2,
								'index'           => array(
									'state' => 'done',
									'left'  => 0,
								),
								'sentence'        => 'English pages and posts hold 130 links to pages of this site. 123 point to pages in German that have a version in English, and visitors get the versions in English. 5 lead to pages in German without a version in English. 2 are not checked yet, or led to no page when they were last checked.',
							),
						),
						'afterInstall' => array(
							'summary' => 'Right after the installation: SiteChorus has not listed the pages whose links it reads yet, so nothing can be counted.',
							'value'   => array(
								'edition'         => 'de',
								'links'           => 0,
								'own_language'    => 0,
								'mapped'          => 0,
								'other_language'  => 0,
								'other_addresses' => 0,
								'not_checked'     => 0,
								'index'           => array(
									'state' => 'building',
									'left'  => null,
								),
								'sentence'        => 'SiteChorus has not read the links of your pages yet, so these counts are not complete.',
							),
						),
					),
				)
			),
			new Route(
				method: 'GET',
				path: '/seo/images',
				operation_id: 'getSeoImages',
				summary: 'Which images on one edition\'s pages and posts have no alt text in it, and which have an image version in another edition but not in this one.',
				tag: 'Search engines',
				handler: self::handler( SeoController::class, 'images' ),
				responses: array( 200 => 'SeoImages' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				query: array(
					'edition' => array(
						'description' => 'The edition whose own published pages and posts are counted.',
						'schema'      => array( 'type' => 'string' ),
						'required'    => true,
					),
				) + $page,
				errors: array( 'sitechorus_edition_not_found', 'sitechorus_invalid_cursor' ),
				description: 'Counts the images the edition\'s own published pages and posts show (translations and posts written in the edition), from the image lists stored with the posts: featured images, `[gallery]` images and images in content whose alt text is not written in the content (such an alt text is a part of the post and is translated with it). No page is rendered and no source is asked. `alt` is `translated` (the image has an alt text in the edition), `main_language` (only the main edition\'s shows) or `none`; `version` is the image version the edition\'s pages show instead; `version_missing` is true when the image has a version in another edition but not in this one, since SiteChorus cannot see words inside an image. The counts cover every image; `items` lists only the images with something missing, in ID order, with `limit` and `cursor`. Hidden editions are answered only for callers who may see them. A post the background count has not reached yet adds its images once it has; `index` says how many still wait, and while some do, the sentence says so first.',
				examples: array(
					200 => array(
						'englishPages' => array(
							'summary' => 'English pages with an image that shows only the German alt text, and one whose French version has no English counterpart.',
							'value'   => array(
								'edition'         => 'en',
								'images'          => 3,
								'alt_missing'     => 1,
								'version_missing' => 1,
								'index'           => array(
									'state' => 'done',
									'left'  => 0,
								),
								'sentence'        => '1 of 3 images on English pages has no English alt text. 1 image has a version in French but not in English.',
								'items'           => array(
									array(
										'id'              => 57,
										'title'           => 'Blutzuckermessgerät',
										'alt'             => 'main_language',
										'version'         => null,
										'version_missing' => false,
									),
									array(
										'id'              => 88,
										'title'           => 'Infografik Insulin',
										'alt'             => 'translated',
										'version'         => null,
										'version_missing' => true,
									),
								),
								'next_cursor'     => null,
							),
						),
					),
				)
			),
			new Route(
				method: 'GET',
				path: '/seo/titles',
				operation_id: 'getSeoTitles',
				summary: 'Which titles more than one of one edition\'s published pages and posts use, and whether the pages come from originals with different titles.',
				tag: 'Search engines',
				handler: self::handler( SeoController::class, 'titles' ),
				responses: array( 200 => 'SeoTitles' ),
				scope: Scope::Read,
				action: PolicyAction::ReadContent,
				query: array(
					'edition' => array(
						'description' => 'The edition whose own published pages and posts are compared.',
						'schema'      => array( 'type' => 'string' ),
						'required'    => true,
					),
				) + $page,
				errors: array( 'sitechorus_edition_not_found', 'sitechorus_invalid_cursor' ),
				description: 'Groups the edition\'s own published pages and posts (for the main edition its originals, for the others their translations and the posts written in them; posts without an edition count as the main edition\'s) by their trimmed title, as the database compares it: on WordPress\'s usual collations, titles that differ only in case are one title. Search engines may take such pages for duplicates. Site parts and empty titles are left out, and no page is rendered. Each page names its translation group\'s `original`, whose `title` is null when the caller may not read it; `originals_differ` is true when at least two of a title\'s pages come from published originals whose titles differ, so a translation lost a difference. The counts cover every shared title; `items` lists them in title order, each with its pages in ID order, with `limit` and `cursor`. The cursor holds the last title of the page. Hidden editions are answered only for callers who may see them.',
				examples: array(
					200 => array(
						'englishPages' => array(
							'summary' => 'English translations that share titles: one title whose German originals share it too, and one whose German originals have different titles.',
							'value'   => array(
								'edition'     => 'en',
								'titles'      => 2,
								'pages'       => 5,
								'sentence'    => '2 titles are each used by more than one published English page (5 pages). For 1 of them, the pages come from German originals with different titles.',
								'items'       => array(
									array(
										'title'            => 'Type 1 and type 2 diabetes: the differences',
										'originals_differ' => false,
										'pages'            => array(
											array(
												'id'       => 4231,
												'type'     => 'post',
												'title'    => 'Type 1 and type 2 diabetes: the differences',
												'url'      => 'https://www.example.com/en/topic/type-1-type-2/',
												'original' => array(
													'id' => 3120,
													'title' => 'Typ 1 und Typ 2 Unterschiede',
												),
											),
											array(
												'id'       => 4240,
												'type'     => 'post',
												'title'    => 'Type 1 and type 2 diabetes: the differences',
												'url'      => 'https://www.example.com/en/basics/type-1-type-2/',
												'original' => array(
													'id' => 3188,
													'title' => 'Typ 1 und Typ 2 Unterschiede',
												),
											),
										),
									),
									array(
										'title'            => 'What to do about low blood sugar',
										'originals_differ' => true,
										'pages'            => array(
											array(
												'id'       => 4302,
												'type'     => 'post',
												'title'    => 'What to do about low blood sugar',
												'url'      => 'https://www.example.com/en/topic/low-blood-sugar/',
												'original' => array(
													'id' => 3305,
													'title' => 'Unterzuckerung: was tun?',
												),
											),
											array(
												'id'       => 4317,
												'type'     => 'post',
												'title'    => 'What to do about low blood sugar',
												'url'      => 'https://www.example.com/en/topic/hypoglycemia/',
												'original' => array(
													'id' => 3311,
													'title' => 'Hypoglykämie: Erste Hilfe',
												),
											),
											array(
												'id'       => 4320,
												'type'     => 'page',
												'title'    => 'What to do about low blood sugar',
												'url'      => 'https://www.example.com/en/low-blood-sugar/',
												'original' => null,
											),
										),
									),
								),
								'next_cursor' => null,
							),
						),
					),
				)
			),
			new Route(
				method: 'GET',
				path: '/switcher/placements',
				operation_id: 'listSwitcherPlacements',
				summary: 'Where the language switcher is on the site, and where the setup would add it.',
				tag: 'Switcher',
				handler: self::handler( SwitcherController::class, 'placements' ),
				responses: array( 200 => 'SwitcherPlacements' ),
				scope: Scope::Read,
				action: PolicyAction::ReadSettings,
				description: '`sentences` say in words which languages\' pages show the switcher and through which header, template or menu, and which do not, for every language, hidden ones included. `found` lists every switcher: the block in templates and template parts (each saved copy with its `id` and the language that owns it, and the active theme\'s files with their `file`) and in published posts, the menu item in any menu, and the shortcode in published posts. A saved copy\'s `edition` is not a language the switcher offers: a language without its own copy shows the main language\'s copy, else the theme\'s file, and a language without its own version of a menu shows the main menu. `seen` is the last front-end page that asked for the switcher from PHP (`sitechorus_switcher()`, `pll_the_languages()` through the Polylang layer, or the shortcode or the block printed from code), counted also while the switcher shows that visitor nothing because only one language is visible to them; it counts while its theme is active and for 30 days, and `found` never lists it. `placed` is true when anything was found, or a page asked within the last 30 days. `suggested` is what `POST` would do without a body other than the placement: `header` on a block theme, `menu` with the menu at the theme\'s first menu location on a classic theme, else `none`.',
				examples: self::switcher_examples( 'list' )
			),
			new Route(
				method: 'POST',
				path: '/switcher/placements',
				operation_id: 'placeSwitcher',
				summary: 'Add the language switcher to the header (block themes) or a menu (classic themes), in every language.',
				tag: 'Switcher',
				handler: self::handler( SwitcherController::class, 'place' ),
				responses: array( 200 => 'SwitcherPlacementReport' ),
				scope: Scope::Manage,
				action: PolicyAction::PlaceSwitcher,
				body: 'SwitcherPlacementRequest',
				validate_body: true,
				write: true,
				errors: array( 'sitechorus_placement_unavailable', 'sitechorus_placement_failed', 'sitechorus_menu_not_found', 'sitechorus_invalid_parameter' ),
				description: 'Needs `sitechorus_manage` and WordPress\'s `edit_theme_options`, because it changes the header and menus. `header` inserts the block at the end of the header template part, or right after its navigation block, in every edition\'s version of the part; a part that is still the theme\'s file is saved as the site\'s customised part, as the Site Editor would (`created: true`). `menu` adds the switcher item at the end of the menu (`menu_id`, default the suggested menu) and of its versions in other editions. A placement that is already there answers 200 with `changed: false` and no `changes`. `header` on a classic theme is 409 `sitechorus_placement_unavailable`, with the ways to place it yourself as `next_step`.',
				examples: self::switcher_examples( 'place' )
			),
			new Route(
				method: 'GET',
				path: '/activity',
				operation_id: 'listActivity',
				summary: 'The activity log, newest first.',
				description: 'Each entry has the sentence the service stored when it wrote it, the actor (`user_id`, `channel`, `client`, `connection`) and `kind`, the group its action belongs to: `languages`, `translations`, `runs`, `settings`, `tools`, `search_engines` (what SiteChorus told search engines through IndexNow, and what IndexNow refused), or `other` for actions a later release added. Filters combine; send the same filters again with `cursor`.',
				tag: 'Activity',
				handler: self::handler( ActivityController::class, 'list' ),
				responses: array( 200 => 'ActivityList' ),
				scope: Scope::Read,
				action: PolicyAction::ReadActivity,
				query: $page + array(
					'kind'       => array(
						'description' => 'Only entries of this kind.',
						'schema'      => array(
							'type' => 'string',
							'enum' => array_keys( ActivityLog::KINDS ),
						),
					),
					'user'       => array(
						'description' => 'Only entries by this user ID.',
						'schema'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'connection' => array(
						'description' => 'Only entries by this connected tool (connection ID).',
						'schema'      => array( 'type' => 'string' ),
					),
					'edition'    => array(
						'description' => 'Only entries about this edition, including runs over several editions.',
						'schema'      => array( 'type' => 'string' ),
					),
					'object'     => array(
						'description' => 'Only entries about this object, as its kind and ID.',
						'schema'      => array(
							'type'     => 'string',
							'pattern'  => '^(post|term):[1-9][0-9]*$',
							'examples' => array( 'post:41' ),
						),
					),
					'after'      => array(
						'description' => 'Only entries at or after this ISO 8601 date (midnight UTC) or time.',
						'schema'      => array(
							'type'     => 'string',
							'examples' => array( '2026-11-01' ),
						),
					),
					'before'     => array(
						'description' => 'Only entries before this ISO 8601 date (midnight UTC) or time.',
						'schema'      => array(
							'type'     => 'string',
							'examples' => array( '2026-11-10T12:00:00Z' ),
						),
					),
				),
				errors: array( 'sitechorus_invalid_cursor', 'sitechorus_invalid_parameter' )
			),
		);
	}

	/**
	 * Examples of applying parts: one part stale, and a structure-only update.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function apply_examples(): array {
		$translation = array(
			'id'      => 88,
			'kind'    => 'post',
			'edition' => 'en',
		);

		return array(
			'request' => array(
				'partial'        => array(
					'summary' => 'Three parts, sent with the batch they were fetched in.',
					'value'   => array(
						'batch_id'           => '01JD4Q9M2X7T5V8K3N6P1R4S0W',
						'source_fingerprint' => 'sha256:7c1e…',
						'status'             => 'publish',
						'segments'           => array(
							array(
								'key'  => 'title',
								'hash' => 'sha256:11aa…',
								'text' => 'Watering tomatoes properly',
							),
							array(
								'key'  => 'blocks/3/p',
								'hash' => 'sha256:22bb…',
								'text' => 'An <1>important</1> step.',
							),
							array(
								'key'  => 'blocks/7/p',
								'hash' => 'sha256:33cc…',
								'text' => 'Water in the morning.',
							),
						),
					),
				),
				'structure_only' => array(
					'summary' => 'Only removed and moved parts or changes outside the texts: no text needed, the current source_fingerprint is enough.',
					'value'   => array(
						'batch_id'           => '01JD4R2B8C1D5F7G9H3J6K8M0N',
						'source_fingerprint' => 'sha256:9f02…',
						'status'             => 'publish',
						'segments'           => array(),
					),
				),
			),
			200       => array(
				'partial'        => array(
					'summary' => 'Two parts applied, one rejected because its original changed.',
					'value'   => array(
						'action'            => 'apply_segments',
						'dry_run'           => false,
						'changed'           => true,
						'source_id'         => 41,
						'edition'           => 'en',
						'created'           => false,
						'applied'           => array( 'title', 'blocks/3/p' ),
						'skipped'           => array(),
						'rejected'          => array(
							array(
								'key'          => 'blocks/7/p',
								'code'         => 'sitechorus_source_changed',
								'message'      => 'The original part "blocks/7/p" changed since it was fetched. Fetch it again and translate the new text.',
								'current_hash' => 'sha256:44dd…',
								'next_step'    => NextStep::for_code(
									'sitechorus_source_changed',
									array(
										'kind'    => 'post',
										'id'      => 41,
										'edition' => 'en',
									)
								),
							),
						),
						'structure'         => 'applied',
						'structure_changes' => array(
							'removed' => 0,
							'moved'   => 0,
							'markup'  => 0,
						),
						'html_removed'      => null,
						'status'            => 'outdated',
						'needs_update'      => true,
						'translation'       => $translation,
						'summary'           => array( 'Applied 2 parts.', 'Rejected 1 part; see rejected for why.' ),
						'next_step'         => null,
					),
				),
				'structure_only' => array(
					'summary' => 'One removed and two moved parts applied without text.',
					'value'   => array(
						'action'            => 'apply_segments',
						'dry_run'           => false,
						'changed'           => true,
						'source_id'         => 41,
						'edition'           => 'en',
						'created'           => false,
						'applied'           => array(),
						'skipped'           => array(),
						'rejected'          => array(),
						'structure'         => 'applied',
						'structure_changes' => array(
							'removed' => 1,
							'moved'   => 2,
							'markup'  => 0,
						),
						'html_removed'      => null,
						'status'            => 'up_to_date',
						'needs_update'      => false,
						'translation'       => $translation,
						'summary'           => array( 'Removed 1 part the original no longer has.', 'Moved 2 parts to where the original now has them.' ),
						'next_step'         => null,
					),
				),
			),
		);
	}

	/**
	 * Examples of starting a run with a confirmed estimate.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function job_examples(): array {
		return array(
			'request' => array(
				'confirmedStart' => array(
					'summary' => 'Translate everything missing in English with WordPress AI, confirming the estimate of a dry run.',
					'value'   => array(
						'selection'        => array(
							'filter' => array(
								'edition' => 'en',
								'status'  => 'missing',
							),
						),
						'editions'         => array( 'en' ),
						'source'           => 'wordpress-ai',
						'status'           => 'publish',
						'confirm_estimate' => '01JD5A7K3Q8R2M4N6P8S0T2V4W',
					),
				),
			),
			202       => array(
				'queued' => array(
					'summary' => 'The confirmed estimate became the queued run; its words are reserved against the monthly cap.',
					'value'   => array(
						'action'   => 'start_run',
						'dry_run'  => false,
						'changed'  => true,
						'job'      => array(
							'id'       => '01JD5A7K3Q8R2M4N6P8S0T2V4W',
							'status'   => 'queued',
							'progress' => array(
								'done'  => 0,
								'total' => 12,
							),
						),
						'estimate' => array(
							'id'       => '01JD5A7K3Q8R2M4N6P8S0T2V4W',
							'words'    => 9800,
							'segments' => 310,
							'cost'     => null,
							'unit'     => 'words',
							'paid'     => true,
						),
						'reserved' => 9800,
						'cost'     => null,
					),
				),
			),
		);
	}

	/**
	 * Examples of menu routes.
	 *
	 * @param string $route `list`, `translate` or `texts`.
	 * @return array<int|string,mixed>
	 */
	private static function menu_examples( string $route ): array {
		if ( 'list' === $route ) {
			return array(
				200 => array(
					'withVersion' => array(
						'summary' => 'The main menu at the primary location with a German version; French has none yet.',
						'value'   => array(
							'menus' => array(
								array(
									'id'           => 12,
									'name'         => 'Main menu',
									'items'        => 10,
									'locations'    => array( 'primary' ),
									'edition'      => 'en',
									'of'           => null,
									'versions'     => array(
										'de' => 57,
										'fr' => null,
									),
									'untranslated' => null,
								),
								array(
									'id'           => 57,
									'name'         => 'Main menu (Deutsch)',
									'items'        => 9,
									'locations'    => array(),
									'edition'      => 'de',
									'of'           => 12,
									'versions'     => null,
									'untranslated' => array(
										array(
											'item'  => 812,
											'field' => 'title',
											'text'  => 'Book a visit',
										),
										array(
											'item'  => 815,
											'field' => 'description',
											'text'  => 'Answers to the questions we hear most',
										),
									),
								),
							),
						),
					),
				),
			);
		}//end if

		if ( 'texts' === $route ) {
			return array(
				'request' => array(
					'labels' => array(
						'summary' => 'Set the German label of item 812 and the description of item 815 of menu 12\'s German version.',
						'value'   => array(
							'items' => array(
								array(
									'item'  => 812,
									'title' => 'Besuch buchen',
								),
								array(
									'item'        => 815,
									'description' => 'Antworten auf die Fragen, die wir am häufigsten hören',
								),
							),
						),
					),
				),
				200       => array(
					'changed' => array(
						'summary' => 'Both texts changed; nothing of the main menu is left in the version.',
						'value'   => array(
							'action'  => 'update_menu_texts',
							'dry_run' => false,
							'changed' => true,
							'menu'    => array(
								'id'           => 57,
								'name'         => 'Main menu (Deutsch)',
								'items'        => 9,
								'locations'    => array(),
								'edition'      => 'de',
								'of'           => 12,
								'versions'     => null,
								'untranslated' => array(),
							),
							'summary' => array( 'Changed 2 texts of the German version of "Main menu".' ),
						),
					),
				),
			);
		}//end if

		return array(
			'request' => array(
				'german' => array(
					'summary' => 'Make the German version of menu 12.',
					'value'   => array( 'edition' => 'de' ),
				),
			),
			201       => array(
				'leftOff' => array(
					'summary' => 'One page has no German version yet: its item is left off and its child moves up.',
					'value'   => array(
						'action'    => 'translate_menu',
						'dry_run'   => false,
						'changed'   => true,
						'menu'      => array(
							'id'      => 57,
							'name'    => 'Main menu (Deutsch)',
							'edition' => 'de',
							'of'      => 12,
						),
						'items'     => array(
							'copied'       => 9,
							'mapped'       => 7,
							'custom'       => 2,
							'left_off'     => array(
								array(
									'item'           => 160,
									'object'         => array(
										'kind' => 'post',
										'id'   => 88,
									),
									'title'          => 'Pricing',
									'children_moved' => 1,
								),
							),
							'untranslated' => array(
								array(
									'item'  => 812,
									'field' => 'title',
									'text'  => 'Book a visit',
								),
								array(
									'item'  => 815,
									'field' => 'description',
									'text'  => 'Answers to the questions we hear most',
								),
							),
						),
						'next_step' => array(
							'text' => '2 texts of "Main menu (Deutsch)" are still the same as in "Main menu". Change them under Appearance → Menus if they need a version in German, or with the command (one --set per text), replacing <text> with the German text.',
							'cli'  => 'sitechorus menus texts set 12 --edition de --set 812.title=<text>',
							'api'  => array(
								'method' => 'PUT',
								'path'   => '/menus/12/texts/de',
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Examples of what pages tell search engines.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function seo_examples(): array {
		return array(
			200 => array(
				'translatedPost' => array(
					'summary' => 'A German post with an English version: both are listed, x-default points to English.',
					'value'   => array(
						'url'             => 'https://example.test/de/tomaten/',
						'edition'         => 'de',
						'request'         => 'singular',
						'page'            => 1,
						'indexable'       => true,
						'reason'          => null,
						'hreflang'        => true,
						'hreflang_reason' => null,
						'canonical'       => 'https://example.test/de/tomaten/',
						'alternates'      => array(
							array(
								'edition'  => 'en',
								'hreflang' => 'en',
								'url'      => 'https://example.test/tomatoes/',
							),
							array(
								'edition'  => 'de',
								'hreflang' => 'de',
								'url'      => 'https://example.test/de/tomaten/',
							),
						),
						'x_default'       => 'https://example.test/tomatoes/',
					),
				),
				'laterPage'      => array(
					'summary' => 'Page 2 of the German posts page: indexable with its own canonical address, without hreflang.',
					'value'   => array(
						'url'             => 'https://example.test/de/blog/page/2/',
						'edition'         => 'de',
						'request'         => 'posts_page',
						'page'            => 2,
						'indexable'       => true,
						'reason'          => null,
						'hreflang'        => false,
						'hreflang_reason' => 'paginated',
						'canonical'       => 'https://example.test/de/blog/page/2/',
						'alternates'      => array(),
						'x_default'       => null,
					),
				),
			),
		);
	}

	/**
	 * Examples of the SEO check's routes: a German site with English live
	 * and French hidden.
	 *
	 * @param string $route `read` or `start`.
	 * @return array<int|string,mixed>
	 */
	private static function seo_check_examples( string $route ): array {
		$docs    = 'https://www.sitechorus.com/docs/seo-check/#';
		$result  = array(
			'counts'   => array(
				'error'   => 1,
				'warning' => 1,
				'notice'  => 1,
			),
			'findings' => array(
				array(
					'code'      => 'canonical_conflict',
					'severity'  => 'error',
					'edition'   => 'en',
					'source'    => 'seo_plugin',
					'message'   => '2 English pages name another address as their canonical address in Yoast SEO, often their German original, so search engines treat them as copies and ignore their language links.',
					'count'     => 2,
					'items'     => array(
						array(
							'kind'  => 'post',
							'id'    => 4231,
							'type'  => 'page',
							'title' => 'Insulin pens',
							'url'   => 'https://www.example.com/en/insulin-pens/',
						),
						array(
							'kind'  => 'post',
							'id'    => 4240,
							'type'  => 'post',
							'title' => 'Type 1 and type 2 diabetes: the differences',
							'url'   => 'https://www.example.com/en/basics/type-1-type-2/',
						),
					),
					'next_step' => array(
						'text' => 'Remove the canonical address in each page\'s Yoast SEO settings.',
						'docs' => $docs . 'canonical_conflict',
						'link' => array(
							'label' => 'Edit the first page',
							'url'   => 'https://www.example.com/wp-admin/post.php?post=4231&action=edit',
						),
					),
				),
				array(
					'code'      => 'links_other_language',
					'severity'  => 'warning',
					'edition'   => 'en',
					'source'    => 'link_index',
					'message'   => '5 of 130 links on English pages lead to pages without a version in English.',
					'count'     => 1,
					'items'     => array(
						array(
							'kind'  => 'post',
							'id'    => 4302,
							'type'  => 'post',
							'title' => 'What to do about low blood sugar',
							'url'   => 'https://www.example.com/en/topic/low-blood-sugar/',
						),
					),
					'next_step' => array(
						'text'   => 'Translate the pages they lead to, or change the links.',
						'cli'    => 'sitechorus seo links --edition en',
						'wp_cli' => 'wp sitechorus seo links --edition=en',
						'api'    => array(
							'method' => 'GET',
							'path'   => '/seo/links?edition=en',
						),
						'docs'   => $docs . 'links_other_language',
					),
				),
				array(
					'code'      => 'edition_hidden',
					'severity'  => 'notice',
					'edition'   => 'fr',
					'source'    => 'languages',
					'message'   => 'French is hidden, so search engines see none of its pages yet.',
					'count'     => 0,
					'items'     => array(),
					'next_step' => array(
						'text'   => 'Go live when French is ready.',
						'cli'    => 'sitechorus editions launch fr',
						'wp_cli' => 'wp sitechorus editions launch fr',
						'api'    => array(
							'method' => 'POST',
							'path'   => '/editions/fr/launch',
						),
						'docs'   => $docs . 'edition_hidden',
						'link'   => array(
							'label' => 'Go live',
							'url'   => 'https://www.example.com/wp-admin/admin.php?page=sitechorus-languages&view=launch&edition=fr',
						),
					),
				),
			),
		);
		$result += array( 'next_step' => null );
		$none    = array(
			'counts'    => array(
				'error'   => 0,
				'warning' => 0,
				'notice'  => 0,
			),
			'findings'  => null,
			'next_step' => null,
		);
		$queued  = array(
			'status'     => 'queued',
			'checked_at' => null,
			'started_at' => '2026-12-20T09:10:31Z',
			'progress'   => null,
			'sentence'   => 'Checking your pages…',
		) + $none;

		if ( 'read' === $route ) {
			return array(
				200 => array(
					'done'    => array(
						'summary' => 'A finished check of a German site with English live and French hidden.',
						'value'   => array(
							'status'     => 'done',
							'checked_at' => '2026-12-20T09:12:04Z',
							'started_at' => null,
							'progress'   => null,
							'sentence'   => 'Checked today at 09:12: 1 problem, 1 to look at.',
						) + $result,
					),
					'running' => array(
						'summary' => 'The first check is running: there are no findings yet.',
						'value'   => array(
							'status'     => 'running',
							'checked_at' => null,
							'started_at' => '2026-12-20T09:10:31Z',
							'progress'   => array(
								'done'  => 120,
								'total' => 930,
							),
							'sentence'   => 'Checking your pages… 120 of 930.',
						) + $none,
					),
					'never'   => array(
						'summary' => 'Before the first check.',
						'value'   => array(
							'status'     => 'never',
							'checked_at' => null,
							'started_at' => null,
							'progress'   => null,
							'sentence'   => 'SiteChorus has not checked this site yet.',
						) + $none,
					),
					'failed'  => array(
						'summary' => 'The last check stopped before it was done; the findings are from the check before.',
						'value'   => array(
							'status'     => 'failed',
							'checked_at' => '2026-12-19T09:12:04Z',
							'started_at' => '2026-12-20T09:10:31Z',
							'progress'   => null,
							'sentence'   => 'The last check stopped before it was done. These findings are from the check before, yesterday at 09:12.',
							'next_step'  => array(
								'text'   => 'Check again. If it stops again, look in the site\'s error log.',
								'wp_cli' => 'wp sitechorus seo check --again',
								'api'    => array(
									'method' => 'POST',
									'path'   => '/seo/check',
								),
								'docs'   => $docs . 'failed',
								'link'   => array(
									'label' => 'Open the check',
									'url'   => 'https://www.example.com/wp-admin/admin.php?page=sitechorus&view=seo-check',
								),
							),
						) + $result,
					),
				),
			);
		}//end if

		return array(
			202 => array(
				'queued' => array(
					'summary' => 'A new check was queued.',
					'value'   => array(
						'action'  => 'check_seo',
						'dry_run' => false,
						'changed' => true,
					) + $queued,
				),
			),
			200 => array(
				'alreadyRunning' => array(
					'summary' => 'One is queued already and goes on.',
					'value'   => array(
						'action'  => 'check_seo',
						'dry_run' => false,
						'changed' => false,
					) + $queued,
				),
			),
		);
	}

	/**
	 * Examples of the switcher routes.
	 *
	 * @param string $route `list` or `place`.
	 * @return array<int|string,mixed>
	 */
	private static function switcher_examples( string $route ): array {
		if ( 'list' === $route ) {
			return array(
				200 => array(
					'blockTheme'     => array(
						'summary' => 'A block theme: English and German have their own copy of the header with the switcher, French has none and shows the English header.',
						'value'   => array(
							'found'     => array(
								array(
									'kind'          => 'block',
									'template_part' => 'header',
									'id'            => 210,
									'file'          => null,
									'edition'       => 'en',
								),
								array(
									'kind'          => 'block',
									'template_part' => 'header',
									'id'            => 233,
									'file'          => null,
									'edition'       => 'de',
								),
							),
							'seen'      => null,
							'sentences' => array(
								'English and German pages show the switcher in their own copy of the header.',
								'French pages have no header of their own, so they show the English header, with the switcher.',
							),
							'placed'    => true,
							'suggested' => array(
								'placement' => 'header',
								'menu_id'   => null,
							),
							'theme'     => array( 'kind' => 'block' ),
						),
					),
					'classicTheme'   => array(
						'summary' => 'A classic theme: the switcher is in the main menu, its German version and a post; French has no version of the menu; the setup suggests the main menu.',
						'value'   => array(
							'found'     => array(
								array(
									'kind' => 'menu_item',
									'menu' => 12,
									'item' => 160,
								),
								array(
									'kind' => 'menu_item',
									'menu' => 31,
									'item' => 171,
								),
								array(
									'kind' => 'shortcode',
									'post' => 41,
								),
							),
							'seen'      => null,
							'sentences' => array(
								'English pages show the switcher in the menu "Main menu", and German pages in its German version, "Hauptmenü".',
								'French pages have no version of "Main menu", so they show it, with the switcher.',
								'The switcher is also in the content of "Contact", so it shows on that page.',
							),
							'placed'    => true,
							'suggested' => array(
								'placement' => 'menu',
								'menu_id'   => 12,
							),
							'theme'     => array( 'kind' => 'classic' ),
						),
					),
					'printedByTheme' => array(
						'summary' => 'A classic theme that prints the switcher with sitechorus_switcher() in its header: nothing is stored, and the last page that asked for it counts as placing it.',
						'value'   => array(
							'found'     => array(),
							'seen'      => array(
								'how' => 'template_function',
								'url' => 'https://example.com/en/',
								'at'  => '2026-11-23T16:20:00Z',
							),
							'sentences' => array(
								'Your theme or a plugin shows the switcher. SiteChorus last saw it on example.com/en/ on 23 November 2026.',
							),
							'placed'    => true,
							'suggested' => array(
								'placement' => 'menu',
								'menu_id'   => 12,
							),
							'theme'     => array( 'kind' => 'classic' ),
						),
					),
				),
			);
		}//end if

		return array(
			'request' => array(
				'header' => array(
					'summary' => 'Add the switcher to the header of a block theme.',
					'value'   => array( 'placement' => 'header' ),
				),
			),
			200       => array(
				'header' => array(
					'summary' => 'The English header was still the theme\'s file and is saved for the first time; the German header already existed.',
					'value'   => array(
						'action'    => 'place_switcher',
						'dry_run'   => false,
						'changed'   => true,
						'placement' => 'header',
						'changes'   => array(
							array(
								'kind'    => 'template_part',
								'id'      => 210,
								'slug'    => 'header',
								'edition' => 'en',
								'created' => true,
							),
							array(
								'kind'    => 'template_part',
								'id'      => 233,
								'slug'    => 'header',
								'edition' => 'de',
								'created' => false,
							),
						),
						'message'   => 'Added the switcher to your header. Open the Site Editor to move or style it.',
						'links'     => array( 'site_editor' => 'https://example.test/wp-admin/site-editor.php?postType=wp_template_part&postId=twentytwentyfive%2F%2Fheader&canvas=edit' ),
					),
				),
			),
		);
	}

	/**
	 * Examples of site text routes.
	 *
	 * @param string $route `get` or `update`.
	 * @return array<int|string,mixed>
	 */
	private static function site_text_examples( string $route ): array {
		$texts = array(
			array(
				'key'      => 'blogname',
				'label'    => 'Site title',
				'main'     => 'Birch Garden',
				'editions' => array( 'de' => null ),
			),
			array(
				'key'      => 'blogdescription',
				'label'    => 'Tagline',
				'main'     => 'Vegetables from our garden',
				'editions' => array( 'de' => 'Gemüse aus unserem Garten' ),
			),
		);

		if ( 'get' === $route ) {
			return array(
				200 => array(
					'germanTagline' => array(
						'summary' => 'German has its own tagline and shows the English site title.',
						'value'   => array(
							'main_edition' => 'en',
							'texts'        => $texts,
						),
					),
				),
			);
		}

		return array(
			'request' => array(
				'tagline' => array(
					'summary' => 'Set the German tagline and remove the German site title, so the English one shows.',
					'value'   => array(
						'texts' => array(
							'blogdescription' => 'Gemüse aus unserem Garten',
							'blogname'        => null,
						),
					),
				),
			),
			200       => array(
				'changed' => array(
					'summary' => 'The texts after the change.',
					'value'   => array(
						'action'  => 'update_site_texts',
						'dry_run' => false,
						'changed' => true,
						'texts'   => $texts,
					),
				),
			),
		);
	}

	/**
	 * Examples of the strings routes.
	 *
	 * @param string $route `list` or `update`.
	 * @return array<int|string,array<string,array{summary:string,value:mixed}>>
	 */
	private static function string_examples( string $route ): array {
		$text  = array(
			'id'            => 412,
			'domain'        => 'birkenhof',
			'context'       => 'button',
			'text'          => 'Read more',
			'plural'        => null,
			'source'        => array(
				'kind' => 'theme',
				'slug' => 'birkenhof',
				'name' => 'Birkenhof',
			),
			'placeholders'  => array(),
			'forms'         => 1,
			'seen'          => true,
			'edition'       => 'de',
			'status'        => 'translated',
			'translated_by' => 'person',
			'language_pack' => array( 'text' => 'Mehr lesen' ),
			'translation'   => array(
				'text'       => 'Weiterlesen',
				'origin'     => 'person',
				'updated_by' => 3,
				'updated_at' => '2026-11-09T10:12:00Z',
			),
		);
		$files = array(
			'writable'  => true,
			'pending'   => false,
			'directory' => 'wp-content/languages/sitechorus',
			'next_step' => null,
		);

		if ( 'list' === $route ) {
			return array(
				200 => array(
					'germanTexts' => array(
						'summary' => 'A German translation that wins over the language pack.',
						'value'   => array(
							'items'       => array( $text ),
							'next_cursor' => null,
							'edition'     => 'de',
							'counts'      => array(
								'untranslated' => 212,
								'translated'   => 40,
								'all'          => 252,
							),
							'files'       => $files,
						),
					),
				),
			);
		}

		return array(
			'request' => array(
				'text'   => array(
					'summary' => 'Translate a text without plural forms.',
					'value'   => array( 'text' => 'Weiterlesen' ),
				),
				'plural' => array(
					'summary' => 'Translate a text with plural forms: one text per plural form of the language.',
					'value'   => array( 'plural' => array( '%d Kommentar', '%d Kommentare' ) ),
				),
			),
			200       => array(
				'translated' => array(
					'summary' => 'The text with its new translation.',
					'value'   => array(
						'action'  => 'translate_string',
						'dry_run' => false,
						'changed' => true,
						'string'  => $text,
						'files'   => $files,
						'summary' => array( 'Saved "Weiterlesen" as the German text of "Read more".', 'Visitors of German see it wherever the theme or plugin shows this text.' ),
					),
				),
			),
		);
	}

	/**
	 * A replay check that builds the controller when it runs.
	 *
	 * @param class-string<ContentController|GroupsController|EditionsController|ConnectionsController|SyncController|MediaController|MenusController|SiteTextsController> $controller Controller class.
	 * @param string                                                                                                                                                       $method     Controller method.
	 * @return \Closure(WP_REST_Request<array<string,mixed>>, Caller, mixed): void
	 */
	private static function replay_check( string $controller, string $method ): \Closure {
		return static function ( WP_REST_Request $request, Caller $caller, mixed $stored ) use ( $controller, $method ): void {
			$callback = array( new $controller(), $method );
			assert( is_callable( $callback ) );

			$callback( $request, $caller, $stored );
		};
	}

	/**
	 * Examples of `POST /imports/polylang`.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function import_examples(): array {
		return array(
			'request' => array(
				'preview'           => array(
					'summary' => 'Preview the import',
					'value'   => array( 'dry_run' => true ),
				),
				'start'             => array(
					'summary' => 'Start the import',
					'value'   => array( 'dry_run' => false ),
				),
				'show_the_original' => array(
					'summary' => 'Start the import, German lists showing the original where a German page is missing',
					'value'   => array(
						'dry_run'          => false,
						'content_policies' => array( 'de' => 'fallback' ),
					),
				),
			),
		);
	}

	/**
	 * A small export: two languages, one translated page and one translated
	 * image.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function export_examples(): array {
		$edition = static fn ( array $fields ): array => $fields + array(
			'fallback_locale'    => null,
			'direction'          => 'ltr',
			'fallback_edition'   => null,
			'state'              => 'live',
			'market'             => null,
			'content_policy'     => 'hide',
			'update_rule'        => 'publish',
			'previous_addresses' => array(),
		);

		return array(
			200 => array(
				'small_site' => array(
					'summary' => 'A site with a German page and its English draft',
					'value'   => array(
						'format'            => Exporter::FORMAT,
						'exported_at'       => '2026-12-20T09:12:04Z',
						'site'              => 'https://example.com/',
						'plugin_version'    => '0.1.0',
						'editions'          => array(
							$edition(
								array(
									'id'          => 'de',
									'main'        => true,
									'language'    => 'de',
									'locale'      => 'de_DE',
									'name'        => 'German',
									'native_name' => 'Deutsch',
									'address'     => array( 'mode' => 'root' ),
									'flag'        => 'de',
									'order'       => 0,
								)
							),
							$edition(
								array(
									'id'          => 'en',
									'main'        => false,
									'language'    => 'en',
									'locale'      => 'en_US',
									'name'        => 'English',
									'native_name' => 'English',
									'address'     => array(
										'mode'   => 'prefix',
										'prefix' => 'en',
									),
									'flag'        => 'us',
									'order'       => 1,
								)
							),
						),
						'groups'            => array(
							array(
								'id'      => '01KDXB2Q7M4Z9T6R8V0W3Y5A1C',
								'members' => array(
									array(
										'kind'    => 'post',
										'id'      => 12,
										'edition' => 'de',
										'role'    => 'original',
										'type'    => 'page',
										'guid'    => 'https://example.com/?page_id=12',
										'path'    => 'ueber-uns/team',
										'status'  => 'publish',
									),
									array(
										'kind'    => 'post',
										'id'      => 31,
										'edition' => 'en',
										'role'    => 'translation',
										'type'    => 'page',
										'guid'    => 'https://example.com/?page_id=31',
										'path'    => 'about-us/team',
										'status'  => 'draft',
									),
								),
							),
						),
						'provenance'        => array(
							array(
								'kind'      => 'post',
								'id'        => 31,
								'source_id' => 12,
								'origin'    => 'machine:deepl',
							),
						),
						'left_untranslated' => array(
							array(
								'kind'     => 'post',
								'id'       => 40,
								'type'     => 'page',
								'guid'     => 'https://example.com/?page_id=40',
								'path'     => 'impressum',
								'status'   => 'publish',
								'editions' => array( 'en' ),
							),
						),
						'not_in_market'     => array(),
						'market_only'       => array(),
						'equivalents'       => array(
							array(
								'kind'        => 'post',
								'id'          => 44,
								'type'        => 'page',
								'guid'        => 'https://example.com/?page_id=44',
								'path'        => 'laden-bremen',
								'status'      => 'publish',
								'equivalents' => array(
									'en' => array(
										'id'     => 55,
										'type'   => 'page',
										'guid'   => 'https://example.com/?page_id=55',
										'path'   => 'shop-leeds',
										'status' => 'publish',
									),
								),
							),
						),
						'menus'             => array(
							array(
								'id'       => 3,
								'slug'     => 'hauptmenue',
								'name'     => 'Hauptmenü',
								'versions' => array(
									'en' => array(
										'id'   => 9,
										'slug' => 'hauptmenue-english',
										'name' => 'Hauptmenü (English)',
									),
								),
							),
						),
						'media'             => array(
							array(
								'id'       => 101,
								'guid'     => 'https://example.com/wp-content/uploads/2026/11/team.jpg',
								'file'     => '2026/11/team.jpg',
								'texts'    => array( 'en' => array( 'alt' => 'Our team in the garden' ) ),
								'versions' => array(
									'en' => array(
										'id'   => 102,
										'guid' => 'https://example.com/wp-content/uploads/2026/11/team-en.jpg',
										'file' => '2026/11/team-en.jpg',
									),
								),
							),
						),
						'strings'           => array(
							array(
								'domain'       => 'birkenhof',
								'context'      => null,
								'original'     => 'Weiterlesen',
								'plural'       => null,
								'source_kind'  => 'theme',
								'source_slug'  => 'birkenhof',
								'translations' => array(
									'en' => array(
										'text'       => 'Read more',
										'origin'     => 'person',
										'updated_at' => '2026-12-01T10:00:00Z',
									),
								),
							),
						),
						'site_texts'        => array(
							'en' => array(
								'blogdescription' => 'Gardens for every season',
								'blogname'        => 'Birkenhof Gardens',
							),
						),
						'settings'          => array(
							'translatable_post_types'  => null,
							'translatable_taxonomies'  => null,
							'untranslated_post_types'  => array(),
							'untranslated_taxonomies'  => array(),
							'translatable_meta_keys'   => array(),
							'copied_meta_keys'         => array(),
							'ignored_meta_keys'        => array(),
							'glossary'                 => array(
								array(
									'term'         => 'Birkenhof',
									'translations' => array( 'en' => 'Birkenhof' ),
									'note'         => 'The name of the farm stays.',
								),
							),
							'translation_notes'        => array(
								'en' => array(
									'form_of_address' => 'informal',
									'instructions'    => 'Friendly and short.',
									'measurements'    => 'original_first',
									'local_facts'     => 'explain',
								),
							),
							'bases'                    => array( 'en' => array( 'taxonomies' => array( 'category' => 'topics' ) ) ),
							'bases_previous'           => new \stdClass(),
							'x_default'                => null,
							'suggestion'               => array(
								'enabled'           => false,
								'position'          => 'bottom',
								'home_when_missing' => false,
								'texts'             => new \stdClass(),
							),
							'setup'                    => array(
								'translate_by_hand' => false,
								'switcher_placed'   => true,
							),
							'roles'                    => null,
							'run_paid_jobs_without_confirmation' => false,
							'keep_activity'            => '1_year',
							'keep_old_change_records'  => '1_year',
							'delete_data_on_uninstall' => false,
							'indexnow'                 => false,
							'market_page_post_types'   => array(),
							'market_page_taxonomies'   => array(),
						),
					),
				),
			),
		);
	}

	/**
	 * UnSpar as `GET /sources` lists it after a disconnect, for examples.
	 *
	 * @return array<string,mixed>
	 */
	private static function unspar_example(): array {
		return array(
			'id'               => 'unspar',
			'label'            => 'UnSpar',
			'ready'            => false,
			'reason'           => 'not_connected',
			'next_step'        => 'Connect UnSpar in Translation sources.',
			'checked_at'       => null,
			'paid'             => true,
			'unit'             => 'credits',
			'runnable'         => false,
			'capabilities'     => array(
				'languages'      => array( 'en', 'de', 'es', 'fr', 'it', 'nl', 'pt', 'pl' ),
				'formats'        => null,
				'async'          => true,
				'glossary'       => true,
				'max_batch'      => 500,
				'max_characters' => 100000,
				'runnable'       => false,
				'paid'           => true,
				'unit'           => 'credits',
				'strings'        => true,
			),
			'auto_update'      => array(
				'on'    => false,
				'by'    => null,
				'since' => null,
			),
			'usage'            => array(
				'month'     => '2026-11',
				'spent'     => 0,
				'reserved'  => 0,
				'cap'       => null,
				'remaining' => null,
			),
			'team'             => null,
			'credits'          => null,
			'allowance_words'  => null,
			'allowance_state'  => null,
			'usage_this_month' => null,
			'quality'          => 'economy',
			'connection'       => null,
		);
	}

	/**
	 * A handler that builds the controller when the route runs.
	 *
	 * @param class-string<SiteController|EditionsController|ContentController|GroupsController|SettingsController|ActivityController|ConnectionsController|SyncController|CoverageController|JobsController|SourcesController|MediaController|MenusController|SiteTextsController|SeoController|SwitcherController|StatusController|StringsController|ImportsController|ExportController> $controller Controller class.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                       $method     Controller method.
	 * @return \Closure(WP_REST_Request<array<string,mixed>>, Caller, bool): WP_REST_Response
	 */
	private static function handler( string $controller, string $method ): \Closure {
		return static function ( WP_REST_Request $request, Caller $caller, bool $dry_run ) use ( $controller, $method ): WP_REST_Response {
			$callback = array( new $controller(), $method );
			assert( is_callable( $callback ) );

			return $callback( $request, $caller, $dry_run );
		};
	}

	/**
	 * A handler for an OAuth protocol endpoint.
	 *
	 * @param string $endpoint `metadata`, `register`, `device`, `token` or `revoke`.
	 * @return \Closure(WP_REST_Request<array<string,mixed>>, Caller, bool): WP_REST_Response
	 */
	private static function protocol( string $endpoint ): \Closure {
		return static function ( WP_REST_Request $request ) use ( $endpoint ): WP_REST_Response {
			$server = new OAuthServer();

			return match ( $endpoint ) {
				'metadata' => $server->metadata(),
				'register' => $server->register( $request ),
				'device' => $server->device( $request ),
				'token' => $server->token( $request ),
				default => $server->revoke( $request ),
			};
		};
	}
}
