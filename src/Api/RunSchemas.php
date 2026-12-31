<?php
/**
 * JSON schemas of translation runs and sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\RunPause;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Jobs\Selection;
use SiteChorus\Sources\UnSpar\ReturnAddress;

/**
 * The schemas of runs, estimates and sources, as JSON Schema 2020-12 for
 * OpenAPI 3.1. Part of `Schemas::components()`.
 */
final class RunSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$count = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$text  = array( 'type' => 'string' );

		return array(
			'RunObject'             => array(
				'type'                 => 'object',
				'description'          => 'An object a run translates: a post, a term, or the texts of an image (`media`, by attachment ID).',
				'required'             => array( 'kind', 'id' ),
				'additionalProperties' => false,
				'properties'           => array(
					'kind' => array(
						'type' => 'string',
						'enum' => array( 'post', 'term', 'media' ),
					),
					'id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			),
			'RunRequest'            => self::run_request(),
			'Estimate'              => self::estimate(),
			'Job'                   => self::job(),
			'JobItem'               => self::job_item(),
			'JobList'               => self::object(
				array(
					'items'       => array(
						'type'  => 'array',
						'items' => self::ref( 'Job' ),
					),
					'next_cursor' => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Pass as `cursor` for the next page; null on the last page.',
					),
				)
			),
			'JobStarted'            => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'job', 'estimate', 'reserved', 'cost' ),
				'properties' => self::change_fields( JobService::ACTION ) + array(
					'job'      => array(
						'description' => 'The queued run; null for a dry run, or when there was nothing to do.',
						'anyOf'       => array(
							self::ref( 'Job' ),
							array( 'type' => 'null' ),
						),
					),
					'estimate' => self::ref( 'Estimate' ),
					'reserved' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Amount reserved against the source\'s monthly cap, in its unit (for a dry run: what would be reserved).',
					),
					'cost'     => array(
						'type'        => array( 'number', 'null' ),
						'description' => 'The final cost in the source\'s unit, once known; null when the source reports no price.',
					),
					'note'     => array(
						'type'        => 'string',
						'description' => 'Why nothing was started, on the dry run and on the real call: "Nothing matches the selection, so no run was started." when the selection gives no item, and for a one-post (or one-term) run with nothing to do, the reason of that post or term, such as "Already up to date.". The estimate\'s `note` says the same. Absent when a run starts, or on a dry run would start.',
					),
					'summary'  => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'On a dry run: what the run would do, in sentences, starting with the estimate\'s `sentence`. When nothing was started, on the dry run and on the real call: `note` as the only sentence. Absent from the answer of a real call that started a run.',
					),
				),
			),
			'JobCancelled'          => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'job' ),
				'properties' => self::change_fields( 'cancel_run' ) + array( 'job' => self::ref( 'Job' ) ),
			),
			'JobDismissed'          => array(
				'type'        => 'object',
				'description' => 'A run\'s row removed from Needs attention. `changed` is false, with the summary "Nothing to dismiss.", when the run has no row: its failed items are in order, it ended more than seven days ago, it is still working, or it was dismissed already.',
				'required'    => array( 'action', 'dry_run', 'changed', 'job', 'summary' ),
				'properties'  => self::change_fields( 'dismiss_run' ) + array(
					'job'     => self::ref( 'Job' ),
					'summary' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'What was, or for a dry run would be, changed, in sentences.',
					),
				),
			),
			'OfferDismissed'        => array(
				'type'        => 'object',
				'description' => 'An edition\'s offer to translate its pages again (attention kind `notes_changed`) removed from Needs attention. `changed` is false, with the summary "Nothing to dismiss.", when the edition has no offer: nobody changed its translation notes, glossary entries or market details since, a run that translates it again started, or the offer was dismissed already.',
				'required'    => array( 'action', 'dry_run', 'changed', 'edition', 'summary' ),
				'properties'  => self::change_fields( 'dismiss_offer' ) + array(
					'edition' => array(
						'type'        => 'string',
						'description' => 'The edition\'s ID.',
					),
					'summary' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'What was, or for a dry run would be, changed, in sentences.',
					),
				),
			),
			'Source'                => self::source(),
			'SourceList'            => self::object(
				array(
					'items' => array(
						'type'  => 'array',
						'items' => self::ref( 'Source' ),
					),
				)
			),
			'SourceChanges'         => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'monthly_cap' => array(
						'type'        => array( 'integer', 'null' ),
						'minimum'     => 0,
						'description' => 'Monthly cap in the source\'s unit (words for WordPress AI, characters for DeepL, credits for UnSpar); null for none. Only sources that spend money take one.',
					),
					'quality'     => array(
						'type'        => 'string',
						'enum'        => array( 'economy', 'standard' ),
						'description' => 'UnSpar only: `economy` (one pass) or `standard` (adds a review pass).',
					),
					'auto_update' => array(
						'type'        => 'boolean',
						'description' => 'Turn automatic updates on or off for a source that translates in runs (WordPress AI, DeepL, UnSpar; By hand and the coding agent refuse it with 400 `sitechorus_invalid_setting`). Turning them on needs a WordPress user who may start translation runs (403 `sitechorus_forbidden` otherwise; WP-CLI needs `--user`): the automatic runs are started for that person, and turning them on is the standing approval of their estimates.',
					),
					'api_key'     => array(
						'type'        => array( 'string', 'null' ),
						'minLength'   => 1,
						'maxLength'   => 512,
						'writeOnly'   => true,
						'description' => 'UnSpar and DeepL only. UnSpar: a team API key made with the "Translations (SiteChorus)" preset; null is refused with 400 (disconnect UnSpar instead). DeepL: the DeepL API key, Free (ending in `:fx`) or paid, saved or replacing the saved one; null removes it on this site without contacting DeepL, and the glossaries SiteChorus made in the DeepL account stay there. A key is checked with the provider first (DeepL refuses it with 400 `sitechorus_deepl_key_invalid`; no answer is 409 `sitechorus_deepl_unreachable`, and nothing is saved), stored sealed and never returned. A dry run contacts nobody.',
					),
					'dry_run'     => array(
						'type'        => 'boolean',
						'description' => 'Report what would happen without changing anything.',
					),
				),
			),
			'SourceChanged'         => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'fields', 'source', 'summary' ),
				'properties' => self::change_fields( 'update_source' ) + array(
					'fields'  => array(
						'type'        => 'array',
						'description' => 'The settings that changed, or on a dry run would change, by the names the request uses, in this order: `api_key`, `monthly_cap`, `quality`, `auto_update`. Empty when nothing changed. `PATCH /settings` answers `fields` with the same meaning.',
						'items'       => array(
							'type' => 'string',
							'enum' => array( 'api_key', 'monthly_cap', 'quality', 'auto_update' ),
						),
					),
					'source'  => self::ref( 'Source' ),
					'summary' => array(
						'type'        => 'array',
						'description' => 'On both calls, one sentence per changed setting in the order of `fields`: on the real call what was done, in the words Activity uses ("Saved the DeepL key ending in 3f9a.", "Removed the DeepL key.", "Connected UnSpar (Birkenhof) with a team key.", "Set the monthly cap of DeepL to 100,000 characters.", "Removed the monthly cap of DeepL.", "Set the quality of UnSpar to Standard.", "Turned on automatic updates with DeepL."), and on a dry run in the form `PATCH /settings` uses ("Would save the DeepL key ending in 3f9a.", "Would connect UnSpar with a team key.", "Would set the monthly cap of DeepL to 100,000 characters."). "Nothing changed." or "Nothing would change." when nothing does. A key is named by its last four characters at most.',
						'items'       => array( 'type' => 'string' ),
					),
				),
			),
			'SourceDisconnected'    => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'note', 'source', 'summary' ),
				'properties' => self::change_fields( 'disconnect_source' ) + array(
					'note'    => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Set when UnSpar did not answer, so the connection was only removed on this site.',
					),
					'source'  => self::ref( 'Source' ),
					'summary' => Schemas::summary_of_call(),
				),
			),
			'UnSparConnect'         => array(
				'type'                 => 'object',
				'required'             => array( 'return' ),
				'additionalProperties' => false,
				'properties'           => array(
					'return' => array(
						'type'                 => 'object',
						'description'          => 'Where the person comes back to after approving: the screen and what was selected there. SiteChorus builds the address itself.',
						'required'             => array( 'screen' ),
						'additionalProperties' => false,
						'properties'           => array(
							'screen'    => array(
								'type' => 'string',
								'enum' => ReturnAddress::SCREENS,
							),
							'selection' => array(
								'type'        => 'object',
								'description' => 'The selection of the Translate dialog, as `POST /jobs/estimate` takes it.',
							),
							'options'   => array(
								'type'        => 'object',
								'description' => 'The options chosen in the Translate dialog, such as the quality and the publish behaviour.',
							),
							'post_id'   => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'The post of the editor screen.',
							),
							'filter'    => array(
								'type'                 => 'object',
								'description'          => 'The filters of Translations, such as `{ "edition": "de", "status": "missing" }`.',
								'additionalProperties' => array( 'type' => array( 'string', 'integer' ) ),
							),
						),
					),
				),
			),
			'UnSparAuthorization'   => self::object(
				array(
					'authorization_url' => array(
						'type'        => 'string',
						'format'      => 'uri',
						'description' => 'UnSpar\'s approval page. Open it in the same browser tab; UnSpar sends the person back to SiteChorus\'s callback screen.',
					),
				)
			),
			'UnSparBalance'         => self::object(
				array(
					'credits'         => array(
						'type'        => array( 'integer', 'null' ),
						'description' => 'The team\'s credits that site translation can use now.',
					),
					'allowance_words' => array(
						'description' => 'The team\'s free words: `left` and `total`; null when UnSpar reports none.',
						'oneOf'       => array(
							array( 'type' => 'null' ),
							array(
								'type'       => 'object',
								'required'   => array( 'left', 'total' ),
								'properties' => array(
									'left'  => array( 'type' => 'integer' ),
									'total' => array( 'type' => 'integer' ),
								),
							),
						),
					),
					'allowance_state' => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( 'granted', 'under_review', 'none', null ),
						'description' => 'The state of the free start as UnSpar reports it: `granted`, `under_review` (UnSpar\'s sign-up check holds it; no free words yet, credits can be bought) or `none`; null when UnSpar does not report it, which reads as the words alone.',
					),
					'checked_at'      => array(
						'type'        => 'string',
						'description' => 'When UnSpar was read (UTC, ISO 8601).',
					),
				)
			),
			'SourceTested'          => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'ok', 'message', 'source' ),
				'properties' => self::change_fields( 'test_source' ) + array(
					'ok'      => array(
						'type'        => array( 'boolean', 'null' ),
						'description' => 'Whether the source works; null for a dry run.',
					),
					'message' => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'What the test found, in a sentence.',
					),
					'source'  => self::ref( 'Source' ),
				),
			),
			'CopyOrRunResult'       => array(
				'description' => 'A dry run: the copy report for `method: "copy"` (`TermCopyResult` for a term), the run\'s estimate for `method: "translate"`.',
				'anyOf'       => array( self::ref( 'CopyResult' ), self::ref( 'TermCopyResult' ), self::ref( 'JobStarted' ) ),
			),
			'ConflictResolvedOrRun' => array(
				'description' => 'The settled decision for `keep`, `text` and removing a part the original no longer has; for `take` with a source, the run (a dry run, or nothing to do).',
				'anyOf'       => array( self::ref( 'ConflictResolved' ), self::ref( 'JobStarted' ) ),
			),
			'PendingHandledOrRun'   => array(
				'description' => 'The pending update applied or discarded; without `pending`, the update run (a dry run, or nothing to do).',
				'anyOf'       => array( self::ref( 'PendingHandled' ), self::ref( 'JobStarted' ) ),
			),
			'RunItemCounts'         => self::object(
				array(
					'total'                    => $count,
					JobItem::ACTION_CREATE     => $count,
					JobItem::ACTION_UPDATE     => $count,
					JobItem::SKIPPED           => $count,
					JobItem::FAILED            => $count,
					JobItem::LEFT_OUTDATED     => $count,
					JobItem::KEPT_FOR_DECISION => $count,
				)
			),
			'RunActor'              => self::object(
				array(
					'user'       => array( 'type' => array( 'integer', 'null' ) ),
					'channel'    => array(
						'type'        => 'string',
						'description' => 'From where the run was started: `admin`, `cli`, `api`, `system`, or `automatic` for an automatic run SiteChorus started by itself for `user`, the person who turned the feature on (`automatic` says which).',
					),
					'client'     => array( 'type' => array( 'string', 'null' ) ),
					'connection' => array( 'type' => array( 'string', 'null' ) ),
					'automatic'  => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( RunRequest::AUTOMATIC_UPDATE, RunRequest::AUTOMATIC_NEW, null ),
						'description' => 'Which kind of automatic run this is, with `channel: "automatic"`: `update` for an automatic update, which brings the translations a source made up to date a few minutes after their original changed (the source\'s `auto_update.on` in `GET /sources`) and never creates one; `new` for an automatic translation of new pages and posts, which translates a page or post of the main language a few minutes after it was published into a language with `auto_translate_new.on` (`GET /editions`) and never changes an existing translation. Null for runs a person or a tool started. No request starts an automatic run.',
					),
				)
			),
		);
	}

	/**
	 * The body of `POST /jobs` and `POST /jobs/estimate`.
	 *
	 * @return array<string,mixed>
	 */
	private static function run_request(): array {
		$filters = array();

		foreach ( Selection::FILTERS as $filter ) {
			$filters[ $filter ] = array( 'type' => 'string' );
		}

		$filters[ Selection::INCLUDE_UNPUBLISHED ] = array(
			'type'        => 'boolean',
			'description' => 'Also take originals that are not published (drafts, pending, private and scheduled posts). Left out by default and counted in the estimate\'s `unpublished_left_out`; their translations are never more public than they are.',
		);

		return array(
			'type'                 => 'object',
			'required'             => array( 'selection' ),
			'additionalProperties' => false,
			'properties'           => array(
				'selection'         => array(
					'type'                 => 'object',
					'description'          => 'Exactly one of: `ids` (posts, each the source for every edition), `objects` (posts and terms by kind and ID; a post and a term may share an ID), `filter` (the filters of `GET /content`, such as `{ "edition": "de", "status": "missing" }`; originals and unlinked posts and terms are the sources, published posts only unless `include_unpublished` is true, `kind` narrows it to posts or terms; without `post_type` it leaves site parts out, the templates, template parts, synced patterns and navigation menus that are not counted as content, and `post_type` such as `wp_navigation` selects them), `all: true` (every post and term of translated types), `job_items_failed_of` (the failed items of an earlier run, with their kind, without those that are settled: a later run translated them, they are in order now, or their original is gone or in the trash, decided when the retry is planned, so an original restored from the trash is in the next retry again; takes no `editions`), `strings` (texts of the theme and plugins: `{ "ids": [...] }`, or `{ "filter": {...} }` with the filters of `GET /strings`; a filter without `edition` is applied to each edition; only sources whose `capabilities.strings` is true, else 409 `sitechorus_strings_unsupported`), or `media` (the texts of images: `{ "ids": [...] }` by attachment ID, or `{ "filter": { "edition": "de", "status": "missing" } }`, the images `GET /coverage` counts that miss a text in that language; a filter without `edition` is applied to each edition; only sources whose `capabilities.media` is true, else 409 `sitechorus_media_unsupported`). `objects` may name images too (`{ "kind": "media", "id": 123 }`). A run that translates posts (`ids`, `objects`, `filter` or `all`) with a source whose `capabilities.media` is true also takes the images of its posts: each image once per language, after the posts, only those with a text to fill in that language, and none another waiting or running item already translates; these images do not count toward the 500 items of a run, while images selected on their own do. Terms run first, parents before children, then posts and images.',
					'minProperties'        => 1,
					'maxProperties'        => 1,
					'additionalProperties' => false,
					'properties'           => array(
						Selection::IDS       => array(
							'type'     => 'array',
							'minItems' => 1,
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
						Selection::OBJECTS   => array(
							'type'     => 'array',
							'minItems' => 1,
							'items'    => self::ref( 'RunObject' ),
						),
						Selection::FILTER    => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => $filters,
						),
						Selection::ALL       => array( 'const' => true ),
						Selection::FAILED_OF => array(
							'type'        => 'string',
							'description' => 'The ID (a ULID string) of the run whose failed items to retry.',
							'examples'    => array( '01JD5A7K3Q8R2M4N6P8S0T2V4W' ),
						),
						Selection::STRINGS   => array(
							'type'                 => 'object',
							'minProperties'        => 1,
							'maxProperties'        => 1,
							'additionalProperties' => false,
							'properties'           => array(
								Selection::IDS    => array(
									'type'     => 'array',
									'minItems' => 1,
									'items'    => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
								),
								Selection::FILTER => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'properties'           => array_fill_keys( Selection::STRING_FILTERS, array( 'type' => 'string' ) ),
								),
							),
						),
						Selection::MEDIA     => array(
							'type'                 => 'object',
							'minProperties'        => 1,
							'maxProperties'        => 1,
							'additionalProperties' => false,
							'properties'           => array(
								Selection::IDS    => array(
									'type'        => 'array',
									'minItems'    => 1,
									'description' => 'Attachment IDs.',
									'items'       => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
								),
								Selection::FILTER => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'properties'           => array(
										'edition' => array( 'type' => 'string' ),
										'status'  => array(
											'type'        => 'string',
											'enum'        => Selection::MEDIA_STATUSES,
											'description' => '`missing`, the default: the images that miss a text the main language has.',
										),
									),
								),
							),
						),
					),
				),
				'editions'          => array(
					'type'        => 'array',
					'minItems'    => 1,
					'items'       => array( 'type' => 'string' ),
					'description' => 'Editions to translate into. Not with `job_items_failed_of`.',
				),
				'source'            => array(
					'type'        => 'string',
					'description' => 'Translation source: `manual` (by hand: copies drafts, sends nothing) or `wordpress-ai`. A retry keeps the earlier run\'s source when none is named. `agent` cannot run: the agent translates through the segments routes itself.',
				),
				'status'            => array(
					'type'        => 'string',
					'enum'        => RunRequest::STATUSES,
					'description' => 'Status of new translations; default `publish` (by hand: always drafts), never more public than the original, with the original\'s password. Existing translations keep theirs; one that is more public than its original is not updated (the item is `skipped` with `sitechorus_original_not_public`).',
				),
				'confirm_estimate'  => array(
					'type'        => 'string',
					'description' => 'The `id` of an estimate made for this exact request, from a dry run or `POST /jobs/estimate`. Needed for a paid source. Every source honours it, a free one such as By hand too: the run is then exactly the estimate\'s items, under the estimate\'s ID. An estimate whose items changed since (a page that the selection now matches too, or one that changed) is refused with 409 `sitechorus_estimate_changed`, whose `new_estimate` you can confirm instead, and one made for another request (another source, language or status) with 409 `sitechorus_estimate_mismatch`. Without it, a free source starts with whatever the selection gives at that moment. `GET /jobs/{id}` shows the stored estimate with the request to send in `confirm.body`.',
					'examples'    => array( '01JD5A7K3Q8R2M4N6P8S0T2V4W' ),
				),
				'source_options'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'quality' => array(
							'type'        => 'string',
							'enum'        => array( 'economy', 'standard' ),
							'description' => 'UnSpar only: `economy` (one pass) or `standard` (adds a review pass). Without it, the quality of the UnSpar card is used.',
						),
					),
					'description'          => 'Options of the source for this run. Part of the estimate\'s binding (`details.mismatched` names `source_options`). Sources that take no options refuse any with 400 `sitechorus_invalid_parameter`.',
				),
				'previous_estimate' => array(
					'type'        => 'string',
					'description' => '`POST /jobs/estimate` only: the estimate this one replaces (after an hour, or after a change). When the price differs, `price_change` says why where it can tell.',
				),
				'again'             => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Translate again: every part of the selected translations anew, with today\'s notes and glossary, as an update in which every part counts as changed (the run\'s `operation` is then `again`). Parts edited by hand stay unless `include_edited` is true, parts removed by hand never come back, addresses never change, and the language\'s update rule decides how the new texts are written, as for every update. No current translation is sent along, so the source translates afresh, and no text another run received is reused. Filters and `all` take only posts that have a version in the language (counted toward the 500 items while they are read); listed posts without a version, terms, and translations SiteChorus has not checked yet (`unknown_baseline`) are skipped with a note. Needs a source that translates in runs: By hand is refused with 409 `sitechorus_again_unsupported`. Refused with 400 `sitechorus_invalid_parameter` with a `strings` or `media` selection or images in `objects`. Ignored with `job_items_failed_of`: a retry takes the operation of the run it retries. Automatic runs never translate again. Sites older than this field ignore it and start a normal run, so check the estimate\'s or the job\'s `operation`.',
				),
				'include_edited'    => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'With `again` only (else 400 `sitechorus_invalid_parameter`): also translate again the parts edited by hand, which the run then unlocks, also when the update waits on What changed. The estimate\'s `edited_by_hand` says how many there are.',
				),
				'dry_run'           => array(
					'type'        => 'boolean',
					'description' => 'Report what would happen without changing anything. Also accepted in the query string.',
				),
			),
		);
	}

	/**
	 * An estimate.
	 *
	 * @return array<string,mixed>
	 */
	private static function estimate(): array {
		$schema = self::object(
			array(
				'id'                   => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'A ULID. Pass as `confirm_estimate` within an hour, and read the stored estimate with `GET /jobs/{id}` (only the user and connection that made it see it). Null when nothing was stored: in a free source\'s dry run of `POST /jobs`, in a dry run of `POST /jobs/estimate`, and in every answer of `POST /jobs` or a one-post run with nothing to do, on the dry run and on the real call, also for a paid source (`note` then says why). `POST /jobs/estimate` stores every estimate it answers, also one with nothing to do.',
					'examples'    => array( '01JD5A7K3Q8R2M4N6P8S0T2V4W' ),
				),
				'title'                => array(
					'type'        => 'string',
					'description' => 'The run this estimate would start, in a few words, as the run\'s `title` says it: "\"Contact\" into Dutch with WordPress AI" or "21 pages into German with UnSpar". It counts what the run works on, as `sentence` does, and names the images that come along ("3 posts and 2 images into German with UnSpar"). Print it as it is.',
				),
				'operation'            => array(
					'type'        => 'string',
					'enum'        => array( Job::OPERATION_RUN, Job::OPERATION_TAKE, Job::OPERATION_AGAIN ),
					'description' => 'What the run would do, as the run\'s `operation` says it: `again` for an estimate made with `again: true`. A tool that asked to translate again stops when it is not `again`: a site older than translate again ignores the field and estimates a normal run.',
				),
				'include_edited'       => array(
					'type'        => 'boolean',
					'description' => 'For `operation: "again"`: whether the parts edited by hand would be translated again too. Always false for other runs.',
				),
				'words'                => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Words that would be sent, as SiteChorus counts them for every source, the same way `GET /coverage` counts `words_to_translate`. A selection of `all`, or a filter that names a site part type or `include_unpublished`, also counts what `GET /coverage` leaves out; `outside_coverage` says how much. A source that counts on its own (UnSpar) reports its count in `source_words`.',
				),
				'segments'             => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Parts that would be sent.',
				),
				'cost'                 => array(
					'type'        => array( 'number', 'null' ),
					'description' => 'Cost in the source\'s unit; null when the source reports no price, which WordPress AI and DeepL never do: they run with the site\'s own key, and the provider bills that account at its own prices, outside SiteChorus, so the estimate counts words (WordPress AI) or characters (DeepL, `characters`). For UnSpar, the credits UnSpar priced for the whole run after free words and words translated before; that is what the run reserves.',
				),
				'unit'                 => array(
					'type'        => 'string',
					'description' => 'Unit of the cost and the monthly cap: `words`, `characters` (DeepL) or `credits` (UnSpar).',
				),
				'paid'                 => array(
					'type'        => 'boolean',
					'description' => 'Whether the source spends money; a paid run needs this estimate confirmed.',
				),
				'kept'                 => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Parts edited by hand whose decision is open (the original changed after the edit), which are kept and not counted, and those of items `kept_for_decision`.',
				),
				'edited_by_hand'       => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Parts locked as edited by hand in the selected translations. A run that translates again keeps them ("12 parts you edited by hand stay as they are."), or translates them again too with `include_edited`; its `sentence` says which instead of the sentence about `kept`. 0 in estimates stored before this field.',
				),
				'existing'             => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Pairs of a post and a language in the selection that have a version in that language already, whatever the run does with them. A run with `existing` above zero can translate them again (`again: true`). 0 in estimates stored before this field.',
				),
				'posts'                => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Posts in the selection.',
				),
				'terms'                => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Terms in the selection.',
				),
				'strings'              => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Theme and plugin texts in the selection.',
				),
				'media'                => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Images in the run: selected on their own, or brought by its posts. Their words are in `words` and in `outside_coverage`, because coverage counts images but not their words.',
				),
				'media_items'          => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Items that fill the texts of an image, one per image and language. `items.create` counts them too, but they make no translation: a run whose other items only update translations is an update, and the dialog says "Update 5 items".',
				),
				'post_types'           => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'description'          => 'Posts in the selection per post type, such as `{ "page": 3 }`; empty for estimates made before runs counted them.',
				),
				'taxonomies'           => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'description'          => 'Terms in the selection per taxonomy, such as `{ "category": 13 }`; empty for estimates made before runs counted them.',
				),
				'items'                => self::ref( 'RunItemCounts' ),
				'work_objects'         => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Posts, terms and texts the run works on (items to create or update), and images selected on their own, each counted once whatever the number of languages: the dialog\'s "Translate 60 posts into 3 languages". The images a run takes along with its posts are not counted here, because the person did not select them; `media` counts them.',
				),
				'work_editions'        => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Languages the run works on.',
				),
				'skipped_unsupported'  => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Kept for older clients: objects that matched and that runs do not translate. Terms are translated and not counted here.',
				),
				'unpublished_left_out' => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Originals a `filter` matched and left out because they are not published (drafts, pending, private, scheduled). Send `filter.include_unpublished: true` to take them; their translations then stay as unpublished as they are.',
				),
				'adapted_left_out'     => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Adapted versions the selection holds and the run would leave to a person (role `adaptation`): no run writes one. `left_out` lists them too, each with its note.',
				),
				'indirect_left_out'    => array(
					'type'        => array( 'object', 'null' ),
					'description' => 'Translations the run leaves out because they were made from another translation, not from the selected post: a French page made from the German translation of an English one follows the German page, so a run over the English page skips it, although `GET /coverage` counts it as outdated. Counted are those with something left to do: outdated or not checked yet, and every one for a run that translates again. Adapted versions are in `adapted_left_out`. To update one, run its `source` into its `edition`. Null when there are none, and for an estimate stored before this field existed. A run\'s `estimate` keeps it, so it says after the run too what was left out.',
					'required'    => array( 'count', 'selected', 'groups', 'items', 'more', 'sentence', 'link' ),
					'properties'  => array(
						'count'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'How many there are, also beyond those `items` lists. A translation counts once, also when the run names several versions of its page.',
						),
						'selected' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'For how many of the run\'s items they were left out: more than `count` when the run names several versions of a page.',
						),
						'groups'   => array(
							'type'        => 'array',
							'description' => 'How many there are per language and language they were made from; together they are `count`.',
							'items'       => self::object(
								array(
									'edition'        => array(
										'type'        => 'string',
										'description' => 'The language of the translations, such as `fr`.',
									),
									'source_edition' => array(
										'type'        => 'string',
										'description' => 'The language of the translations they were made from, such as `de`.',
									),
									'count'          => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
								)
							),
						),
						'items'    => array(
							'type'        => 'array',
							'description' => 'At most ' . JobService::LEFT_OUT_LIMIT . ' of them; `more` counts the others.',
							'items'       => self::object(
								array(
									'object'         => self::object(
										array(
											'kind' => array(
												'type' => 'string',
												'enum' => array( 'post' ),
											),
											'id'   => array(
												'type'    => array( 'integer', 'null' ),
												'minimum' => 1,
												'description' => 'Null when you may not read it.',
											),
										)
									),
									'title'          => array(
										'type'        => array( 'string', 'null' ),
										'description' => 'The selected post\'s title as plain text; null for a post you may not read or that is gone.',
									),
									'edition'        => array( 'type' => 'string' ),
									'translation'    => array(
										'type'        => array( 'integer', 'null' ),
										'description' => 'Post ID of the translation that is left out; null when you may not read it or it is gone.',
									),
									'source'         => array(
										'type'        => array( 'integer', 'null' ),
										'description' => 'Post ID of the translation it was made from, the post to run instead; null when you may not read it or it is gone.',
									),
									'source_edition' => array(
										'type'        => 'string',
										'description' => 'The language of `source`.',
									),
								)
							),
						),
						'more'     => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Translations beyond the ' . JobService::LEFT_OUT_LIMIT . ' that `items` lists.',
						),
						'sentence' => array(
							'type'        => 'string',
							'description' => 'How many, and what to do next, such as "3 French translations were made from German. Update them from their German pages." Print it as it is.',
						),
						'link'     => array(
							'description' => 'Where a person compares and updates the listed ones you may read, in wp-admin; null when you may read none of them.',
							'anyOf'       => array(
								self::object(
									array(
										'label' => array( 'type' => 'string' ),
										'url'   => array( 'type' => 'string' ),
									)
								),
								array( 'type' => 'null' ),
							),
						),
					),
				),
				'left_out'             => array(
					'type'        => 'array',
					'description' => 'The planned items the run would not work on, with why: those `items` counts as `failed`, `kept_for_decision`, `left_outdated` and `skipped`. At most ' . JobService::LEFT_OUT_LIMIT . ', failed ones first, then kept for a decision, left outdated and skipped, each group by object and language; `left_out_more` counts the others. A stored estimate keeps the list, so `GET /jobs/{estimate id}` shows it before any run exists. The items the run would translate are not listed: `GET /content` lists them, and a run lists its items once it starts. Empty for estimates made before the list existed.',
					'items'       => self::object(
						array(
							'object'  => self::object(
								array(
									'kind' => array(
										'type' => 'string',
										'enum' => array( 'post', 'term', 'string', 'media' ),
									),
									'id'   => array(
										'type'        => array( 'integer', 'null' ),
										'minimum'     => 1,
										'description' => 'Null when you may not read it.',
									),
								)
							),
							'title'   => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'The post\'s title or the term\'s name as plain text, as the other lists of objects in answers give it (no HTML entities), or the text itself for a theme or plugin text; null for an object you may not read or that is gone.',
							),
							'edition' => array( 'type' => 'string' ),
							'status'  => array(
								'type' => 'string',
								'enum' => JobService::LEFT_OUT_ORDER,
							),
							'note'    => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'Why, in one sentence, such as "Already up to date."; null when the error says it, and for an object you may not read.',
							),
							'error'   => array(
								'description' => 'For a failed or refused item: its catalogue `code` and sentence. The sentence says only that the item is about a page you may not see when it is, or when it would name one.',
								'anyOf'       => array(
									self::object(
										array(
											'code'    => array( 'type' => 'string' ),
											'message' => array( 'type' => 'string' ),
										)
									),
									array( 'type' => 'null' ),
								),
							),
						)
					),
				),
				'left_out_more'        => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Items left out beyond the ' . JobService::LEFT_OUT_LIMIT . ' that `left_out` lists.',
				),
				'outside_coverage'     => array(
					'type'        => array( 'object', 'null' ),
					'description' => 'What the estimate counts that `GET /coverage` leaves out: site parts (templates, template parts, synced patterns and navigation menus), originals that are not published, and the words of image texts (coverage counts the images that need texts, `media` of `GET /coverage`, but not their words). A selection of `all` takes the first two, and a filter leaves them out unless it names a site part type or `include_unpublished`. `words` is their share of the estimate\'s `words`. Null for an estimate stored before this field existed; `images` is missing from estimates stored before images were part of runs.',
					'required'    => array( 'site_parts', 'unpublished', 'words', 'sentence' ),
					'properties'  => array(
						'site_parts'  => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Site parts the run would work on, each counted once whatever the number of languages.',
						),
						'unpublished' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Originals that are not published (drafts, pending, private, scheduled) the run would work on, each counted once.',
						),
						'images'      => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Images whose texts the run would translate, each counted once whatever the number of languages.',
						),
						'words'       => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Their share of the estimate\'s `words`: the words these items would send in every language of the estimate, counted the same way.',
						),
						'sentence'    => array(
							'type'        => array( 'string', 'null' ),
							'description' => 'The same in words, in the site\'s language, such as "Of these, about 650 words are in 5 site parts and 1 unpublished original, which the coverage counts leave out." or "Of these, about 40 words are in the texts of 2 images, whose words the coverage counts leave out."; null when the estimate takes none of them.',
						),
					),
				),
				'reused'               => array(
					'type'        => array( 'object', 'null' ),
					'description' => 'Texts the same source sent for these parts in an earlier run that were never applied, which the run uses instead of sending the parts again, at no cost: only while the part is unchanged and the source would get the same translation notes and glossary entries today. `words` (of the estimate) leaves these parts out. Null when the estimate reuses nothing, and for an estimate stored before this field existed.',
					'required'    => array( 'parts', 'words', 'since', 'sentence' ),
					'properties'  => array(
						'parts'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Parts that use a text of an earlier run.',
						),
						'words'    => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Their words, counted as `words` counts them.',
						),
						'since'    => array(
							'type'        => 'string',
							'format'      => 'date',
							'description' => 'The day (UTC) the oldest of these texts arrived.',
						),
						'sentence' => array(
							'type'        => 'string',
							'description' => 'The same in words, in the site\'s language, such as "186 parts use texts UnSpar sent on 23 November for an earlier run. They cost nothing." It ends `sentence` too.',
						),
					),
				),
				'sentence'             => array(
					'type'        => 'string',
					'description' => 'The estimate in one sentence, as the Translate dialog says it, such as "3 pages, about 790 words." It counts what of the selection the run works on (`work_objects`), so it can name fewer than `posts` and `terms`, which count everything selected. Print it as it is, next to `title`.',
				),
				'note'                 => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'Why the run would translate nothing, in the sentence a start with nothing to do answers as its `note`: "Nothing matches the selection, so no run was started." when the selection gives no item (`items.total` 0), which `POST /jobs` answers for the same request; for an estimate of one post, term, text or image that it leaves out, that item\'s reason, as a run of that one post or term answers it ("Already up to date."); and the sentence of `indirect_left_out` when every item was made from another translation. Null when the run has work, and when it leaves out several items for other reasons, which `left_out` names. Show it instead of offering to start the run.',
					'examples'    => array( 'Nothing matches the selection, so no run was started.' ),
				),
				'expires_at'           => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'When the estimate can no longer confirm a run.',
				),
			)
		);

		// Fields of sources that count characters against a plan (DeepL): null for every other source.
		$schema['properties'] += array(
			'characters' => array(
				'type'        => array( 'integer', 'null' ),
				'minimum'     => 0,
				'description' => 'Characters that would be sent, for a source that counts characters against the site\'s plan (DeepL): what the run reserves, what counts against the monthly cap, and what `spent` counts afterwards, as SiteChorus counts them. Null for every other source.',
			),
			'allowance'  => array(
				'description' => 'DeepL: what is left on the site\'s DeepL plan, as the check of this estimate found it. Null when the plan has no character limit, DeepL did not answer the check (the estimate goes on), and for every other source. The run may start when it needs more than is left; DeepL stops translating when the plan runs out, and the sentence says so.',
				'oneOf'       => array(
					array( 'type' => 'null' ),
					array(
						'type'       => 'object',
						'required'   => array( 'used', 'limit', 'left', 'unit', 'checked_at' ),
						'properties' => array(
							'used'       => array( 'type' => 'integer' ),
							'limit'      => array( 'type' => 'integer' ),
							'left'       => array( 'type' => 'integer' ),
							'unit'       => array(
								'type' => 'string',
								'enum' => array( 'characters' ),
							),
							'checked_at' => array(
								'type'   => 'string',
								'format' => 'date-time',
							),
						),
					),
				),
			),
		);

		// Fields of sources that price at their provider (UnSpar): null for every other source, and absent from estimates stored before they existed.
		$schema['properties'] += array(
			'source_words'    => array(
				'type'        => array( 'integer', 'null' ),
				'description' => 'UnSpar: the words as UnSpar counts them, which its price is based on ("UnSpar counts 9,812 words: 4 credits."). `words` stays SiteChorus\'s own count.',
			),
			'available'       => array(
				'type'        => array( 'integer', 'null' ),
				'description' => 'UnSpar: the team\'s credits at the last check.',
			),
			'free_words'      => array(
				'type'        => array( 'integer', 'null' ),
				'description' => 'UnSpar: words of this run the team\'s free allowance covers.',
			),
			'memory_words'    => array(
				'type'        => array( 'integer', 'null' ),
				'description' => 'UnSpar: words translated before, which are free (source words minus billable words).',
			),
			'credits_missing' => array(
				'type'        => array( 'integer', 'null' ),
				'description' => 'UnSpar: credits the team lacks for this run; 0 when it has enough.',
			),
			'purchase_url'    => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'UnSpar: its purchase page for the missing credits, with `return_to` set to SiteChorus\'s callback screen (`purchase=1`). Open it in a new tab.',
			),
			'quality'         => array(
				'type'        => array( 'string', 'null' ),
				'enum'        => array( 'economy', 'standard', null ),
				'description' => 'UnSpar: the quality the run uses.',
			),
			'free_run'        => array(
				'description' => 'UnSpar: when the team cannot pay the whole run but its free words cover a part, that part: its newest posts while their words fit (terms and texts of themes and plugins never), with its own stored estimate to confirm. Null otherwise.',
				'oneOf'       => array(
					array( 'type' => 'null' ),
					array(
						'type'       => 'object',
						'required'   => array( 'items', 'words', 'total', 'selection', 'sentence', 'estimate' ),
						'properties' => array(
							'items'     => array(
								'type'        => 'integer',
								'description' => 'Posts in the free part.',
							),
							'words'     => array( 'type' => 'integer' ),
							'total'     => array(
								'type'        => 'integer',
								'description' => 'Posts in the whole run.',
							),
							'selection' => array(
								'type'        => 'object',
								'description' => 'The free part as `{ objects: [...] }`; start it with the same editions, source and options.',
							),
							'sentence'  => array( 'type' => 'string' ),
							'estimate'  => array(
								'type'        => 'object',
								'description' => 'The free part\'s own estimate (an Estimate); pass its `id` as `confirm_estimate`.',
							),
						),
					),
				),
			),
			'price_change'    => array(
				'description' => 'When `previous_estimate` was given and the price differs: why, in one sentence where it can tell. Null otherwise.',
				'oneOf'       => array(
					array( 'type' => 'null' ),
					array(
						'type'       => 'object',
						'required'   => array( 'reason', 'sentence' ),
						'properties' => array(
							'reason'   => array(
								'type' => 'string',
								'enum' => array( 'quality', 'glossary', 'content', 'rate', 'allowance', 'memory', 'unknown' ),
							),
							'sentence' => array( 'type' => 'string' ),
						),
					),
				),
			),
		);

		return $schema;
	}

	/**
	 * A run.
	 *
	 * @return array<string,mixed>
	 */
	private static function job(): array {
		$schema = self::object(
			array(
				'id'               => array(
					'type'        => 'string',
					'description' => 'A ULID. A confirmed estimate keeps its ID as the run\'s.',
					'examples'    => array( '01JD5A7K3Q8R2M4N6P8S0T2V4W' ),
				),
				'kind'             => array(
					'type' => 'string',
					'enum' => array( Job::KIND_TRANSLATE ),
				),
				'operation'        => array(
					'type'        => 'string',
					'enum'        => array( Job::OPERATION_RUN, Job::OPERATION_TAKE, Job::OPERATION_AGAIN ),
					'description' => '`run`, `take` (a new translation of one decided part), or `again` (a run that translates existing translations again, `again: true`; `include_edited` says whether the parts edited by hand were included). A tool that asked to translate again checks for `again`: a site older than translate again ignores the field and starts a normal run.',
				),
				'include_edited'   => array(
					'type'        => 'boolean',
					'description' => 'For `operation: "again"`: whether the parts edited by hand are translated again too (and unlocked). Always false for other runs.',
				),
				'key'              => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'The decision a `take` settles.',
				),
				'status'           => array(
					'type'        => 'string',
					'enum'        => Job::STATUSES,
					'description' => '`estimated` (a stored estimate, shown only to the user and connection that made it; confirm it with `POST /jobs` and `confirm_estimate`), `queued`, `running`, then one of the final statuses `done`, `cancelled` or `failed`, where a tool that waits stops. A run that finished with some failed items is `done`; `progress.failed`, `counts.failed` and `summary` say that items failed, and `GET /jobs?status=failed` lists it. A run is `failed` only when every item failed.',
				),
				'title'            => array(
					'type'        => 'string',
					'description' => 'The run in a few words, such as "12 posts into German with WordPress AI". A run of several counts what it works on, with the images that come along ("3 posts and 2 images into German with UnSpar"); what was selected and has nothing to translate is not counted.',
				),
				'summary'          => array(
					'type'        => 'string',
					'description' => 'How far the run got, as the dialog and the Jobs screen say it: "2 of 2 done." or "1 of 2 done, 1 failed." It counts the items the run works on: not those it left as they are from the start (`estimate.items.skipped`, `left_outdated` and `kept_for_decision`), which `progress` counts as done, and items stopped before they started are not done. For an estimate it is "Not started: this is an estimate. Confirm it to start the run." Print it as it is.',
				),
				'paused'           => array(
					'description' => 'Null, or the pause of a running run whose source is down and charged nothing: the items the source could not translate wait, and nothing is sent before `next_try_at`. The first try comes after 5 minutes, then after 15, 30 and 60, then every hour, and never earlier than the source asked for. The run keeps the status `running` and goes on by itself once the source translates again; after a day it gives up, and its waiting items fail with `sitechorus_source_failed`, ready for a retry. There is nothing to do: keep waiting, or stop the run. Null again once the run goes on, ends or was stopped.',
					'anyOf'       => array(
						self::object(
							array(
								'since'       => array(
									'type'        => 'string',
									'description' => 'When the run paused (UTC).',
								),
								'next_try_at' => array(
									'type'        => 'string',
									'description' => 'When it tries again (UTC); in the past while it is trying.',
								),
								'reason'      => array(
									'type'        => 'string',
									'enum'        => array( RunPause::REASON_SOURCE_UNAVAILABLE ),
									'description' => '`source_unavailable`: the source is down or cannot be reached.',
								),
								'source'      => array(
									'type'        => 'string',
									'description' => 'The source the run waits for.',
								),
								'sentence'    => array(
									'type'        => 'string',
									'description' => 'The pause for people, with the next try in the site\'s time zone: "Paused: UnSpar cannot translate right now. SiteChorus tries again at 14:20 and goes on by itself when UnSpar works again. Nothing waiting was charged." Print it as it is.',
								),
							)
						),
						array( 'type' => 'null' ),
					),
				),
				'source'           => array( 'type' => 'string' ),
				'editions'         => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'creation_status'  => array(
					'type' => 'string',
					'enum' => RunRequest::STATUSES,
				),
				'selection'        => array(
					'type'        => 'object',
					'description' => 'What the run was asked to translate, without the posts and images it names that you may not read.',
				),
				'progress'         => self::object(
					array(
						'done'   => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Items that ended, failed ones included.',
						),
						'total'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'failed' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Items that failed.',
						),
					)
				),
				'counts'           => array(
					'type'                 => 'object',
					'description'          => 'Items per status, leaving out statuses without items.',
					'additionalProperties' => array( 'type' => 'integer' ),
				),
				'estimate'         => self::ref( 'Estimate' ),
				'unit'             => array( 'type' => 'string' ),
				'paid'             => array( 'type' => 'boolean' ),
				'reserved'         => array(
					'type'        => 'integer',
					'description' => 'Reserved against the monthly cap when the run started.',
				),
				'spent'            => array(
					'type'        => 'integer',
					'description' => 'Spent on dispatched calls, unclear outcomes included. For UnSpar: the credits of each request while UnSpar works on it, then what UnSpar charged for it.',
				),
				'released'         => array(
					'type'        => 'integer',
					'description' => 'Reservation given back when the run ended.',
				),
				'cost'             => array( 'type' => array( 'number', 'null' ) ),
				'cancel_requested' => array( 'type' => 'boolean' ),
				'by'               => self::ref( 'RunActor' ),
				'error_code'       => array( 'type' => array( 'string', 'null' ) ),
				'created_at'       => array( 'type' => array( 'string', 'null' ) ),
				'started_at'       => array( 'type' => array( 'string', 'null' ) ),
				'finished_at'      => array( 'type' => array( 'string', 'null' ) ),
				'expires_at'       => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'For an estimate: when it can no longer confirm a run. Null for runs.',
				),
				'confirm'          => array(
					'description' => 'For an estimate: how to start the run it describes. Send `body` to `method` `path`; it is the request the estimate was made for, with `confirm_estimate` set. Null for runs.',
					'anyOf'       => array(
						self::object(
							array(
								'confirm_estimate' => array( 'type' => 'string' ),
								'method'           => array(
									'type' => 'string',
									'enum' => array( 'POST' ),
								),
								'path'             => array(
									'type'        => 'string',
									'description' => '`/jobs`, or for a new translation of one decided part `/content/post/{id}/conflicts`.',
								),
								'body'             => array(
									'type'        => 'object',
									'description' => 'A `RunRequest` (or, for `/conflicts`, a `ConflictResolution` with `resolution: "take"`).',
								),
							)
						),
						array( 'type' => 'null' ),
					),
				),
			)
		);

		$schema['properties']['cost_sentence'] = array(
			'type'        => array( 'string', 'null' ),
			'description' => '`GET /jobs/{id}` of a finished run: what its work came to, as its Activity line says it, such as "4,310 words, 3 credits." or "310 words, 0 credits (free start)." (words only for a source that reports no price in money). A run that reserved credits and was charged none (UnSpar waived the charge, or words it translated before covered everything) says so: "4,310 words. UnSpar did not charge this run.", never "0 credits" or "(free start)". A run with failed items that was charged credits says what for, as far as the source reported it: "1 credit charged for the post that worked. The failed post was not charged." when every failed item\'s `error.code` means the source charged nothing for it (`sitechorus_source_failed`, `sitechorus_rate_limited`, `sitechorus_insufficient_credits`, `sitechorus_source_connection_ended`, `sitechorus_unsupported_language`), else "3 credits charged for this run.". Null while it runs, for By hand, when nothing was done, and in lists.',
		);
		$schema['properties']['items']         = array(
			'type'        => 'array',
			'description' => '`GET /jobs/{id}` only. A stored estimate (`status: "estimated"`) has no run items yet, so this list is empty: read `estimate.left_out` for the items it leaves out and why.',
			'items'       => self::ref( 'JobItem' ),
		);

		return $schema;
	}

	/**
	 * An item of a run.
	 *
	 * @return array<string,mixed>
	 */
	private static function job_item(): array {
		$count = array(
			'type'    => 'integer',
			'minimum' => 0,
		);

		return self::object(
			array(
				'id'            => array(
					'type'        => 'string',
					'description' => 'A ULID, always a string: the receipt the baseline or pending update it writes carries; for a term it creates, the new term\'s meta `_sitechorus_job_item`.',
					'examples'    => array( '01JD5A9Q2B7C4D6E8F0G1H3J5K' ),
				),
				'object'        => self::object(
					array(
						'kind' => array(
							'type'        => 'string',
							'enum'        => array( 'post', 'term', 'string', 'media' ),
							'description' => '`post`, `term`, `string` for a theme or plugin text (its ID in `GET /strings`), or `media` for the texts of an image (its attachment ID): one item per image and language, which fills only texts the image has no version of in that language.',
						),
						'id'   => array(
							'type'        => array( 'integer', 'null' ),
							'minimum'     => 1,
							'description' => 'Null when you may not read it.',
						),
					)
				),
				'post'          => array(
					'type'        => array( 'integer', 'null' ),
					'description' => 'The post translated from; null for a term, text or image item (see `object`), and for a post you may not read.',
				),
				'title'         => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'The post\'s title, the term\'s name, the text itself or the image\'s title; null for objects you may not read.',
				),
				'edition'       => array( 'type' => 'string' ),
				'translation'   => array(
					'type'        => array( 'integer', 'null' ),
					'description' => 'The translation\'s ID, of the same kind as `object`; null while there is none, and when you may not read it.',
				),
				'action'        => array(
					'type' => 'string',
					'enum' => array( JobItem::ACTION_CREATE, JobItem::ACTION_UPDATE, JobItem::ACTION_NONE ),
				),
				'status'        => array(
					'type' => 'string',
					'enum' => JobItem::STATUSES,
				),
				'note'          => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'One sentence about the item, such as "3 parts updated, 1 kept for your decision."; null for objects you may not read.',
				),
				'error'         => array(
					'description' => 'Why it failed or was skipped: a catalogue `code`, a sentence, details and the next step. An error about a post you may not read, or that would name one, keeps its code; its sentence says only that, unless it is about a right you lack, and `details.hidden` is true.',
					'anyOf'       => array(
						array(
							'type'       => 'object',
							'required'   => array( 'code', 'message' ),
							'properties' => array(
								'code'      => array( 'type' => 'string' ),
								'message'   => array( 'type' => 'string' ),
								'details'   => array( 'type' => 'object' ),
								'next_step' => self::ref( 'NextStep' ),
							),
						),
						array( 'type' => 'null' ),
					),
				),
				'words'         => $count,
				'segments'      => $count,
				'kept'          => $count,
				'parts_updated' => $count,
				'parts_kept'    => $count,
				'reserved'      => $count,
				'spent'         => $count,
			)
		);
	}

	/**
	 * A translation source.
	 *
	 * @return array<string,mixed>
	 */
	private static function source(): array {
		$schema = self::object(
			array(
				'id'           => array( 'type' => 'string' ),
				'label'        => array( 'type' => 'string' ),
				'ready'        => array(
					'type'        => array( 'boolean', 'null' ),
					'description' => 'Null: not checked yet; it can still be chosen, and the check runs on a test, an estimate or a run.',
				),
				'reason'       => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'Why it is not ready: `needs_wordpress_7` (WordPress before 7.0), `ai_unavailable` (WordPress 7.0 or later without its AI client, so updating WordPress does not help), `ai_disabled`, `no_ai_provider` or `not_checked` for WordPress AI; `no_key`, `key_unreadable` (the saved key can no longer be read, for example after the site\'s security keys changed) or `key_refused` (DeepL refused the saved key in a call) for DeepL; `not_connected`, `connection_ended` or `other_site` (the connection was made for another site address) for UnSpar.',
				),
				'next_step'    => array( 'type' => array( 'string', 'null' ) ),
				'checked_at'   => array( 'type' => array( 'string', 'null' ) ),
				'paid'         => array( 'type' => 'boolean' ),
				'unit'         => array( 'type' => 'string' ),
				'runnable'     => array(
					'type'        => 'boolean',
					'description' => 'Whether a run can use it; the coding agent is its own runner.',
				),
				'capabilities' => array(
					'type'        => 'object',
					'description' => 'What the source can do: `languages`, `formats`, `async`, `glossary`, `max_batch`, `max_characters`, `runnable`, `paid`, `unit`, `strings`, whether runs over theme and plugin texts may use it (WordPress AI, DeepL and UnSpar do), and `media`, whether it translates the texts of images (alt text, caption, title and description; WordPress AI, DeepL and UnSpar do, By hand and the coding agent do not). DeepL\'s `languages` are the base languages of DeepL\'s target languages from the last key check (null before one); a run into another language is refused with 409 `sitechorus_unsupported_language` before anything is sent. A run that translates posts with a source that has `media` also fills the empty texts of their images; a `media` selection with any other source is refused with 409 `sitechorus_media_unsupported`.',
					'required'    => array( 'strings', 'media' ),
					'properties'  => array(
						'strings' => array( 'type' => 'boolean' ),
						'media'   => array( 'type' => 'boolean' ),
					),
				),
				'auto_update'  => self::object(
					array(
						'on'    => array(
							'type'        => 'boolean',
							'description' => 'Whether this source updates its translations by itself.',
						),
						'by'    => array(
							'description' => 'Who turned them on, the person the automatic runs are started for; null when off.',
							'anyOf'       => array(
								self::object(
									array(
										'id'   => array( 'type' => 'integer' ),
										'name' => array(
											'type'        => array( 'string', 'null' ),
											'description' => 'Display name; null when the user no longer exists.',
										),
									)
								),
								array( 'type' => 'null' ),
							),
						),
						'since' => array(
							'type'        => array( 'string', 'null' ),
							'format'      => 'date-time',
							'description' => 'When they were turned on; null when off.',
						),
					)
				) + array(
					'description' => 'Automatic updates, always an object, so `auto_update.on` is always true or false. For a source that translates in runs (WordPress AI, DeepL, UnSpar), when on, a changed published original updates the translations this source made a few minutes later, in one run started for the person who turned them on (`by`) and within the monthly cap: `{ "on": true, "by": { "id": 3, "name": "Lena Hartmann" }, "since": "2026-11-12T10:04:00Z" }`. When off, and always for By hand and the coding agent: `{ "on": false, "by": null, "since": null }`. Changed with `PATCH /sources/{id} { auto_update }`.',
				),
				'usage'        => array(
					'description' => 'This calendar month (UTC) of a paid source, in the source\'s `unit`: what was spent, what queued and running runs reserve, the cap and what remains; null for free sources. WordPress AI counts words: its provider bills the site\'s own account at its own prices, outside SiteChorus.',
					'anyOf'       => array(
						self::object(
							array(
								'month'     => array(
									'type'        => 'string',
									'description' => 'The month, such as `2026-11`.',
								),
								'spent'     => array(
									'type'        => 'integer',
									'description' => 'Spent this month by runs created this month, in the source\'s `unit`.',
								),
								'reserved'  => array(
									'type'        => 'integer',
									'description' => 'What queued and running runs still reserve.',
								),
								'cap'       => array(
									'type'        => array( 'integer', 'null' ),
									'description' => 'The monthly cap a person set (`PATCH /sources/{id}` `monthly_cap`); null when none is set, so no cap limits the runs.',
								),
								'remaining' => array(
									'type'        => array( 'integer', 'null' ),
									'description' => 'What the cap leaves this month; null when no cap is set.',
								),
							)
						),
						array( 'type' => 'null' ),
					),
				),
			)
		);

		$schema['properties'] += self::unspar_fields() + self::deepl_fields();

		return $schema;
	}

	/**
	 * What `GET /sources/deepl` adds, from stored facts only.
	 *
	 * @return array<string,mixed>
	 */
	private static function deepl_fields(): array {
		return array(
			'key'        => array(
				'type'        => 'object',
				'description' => 'DeepL: the saved key, never the key itself: `{ "saved": true, "ends_with": "3f9a", "plan": "free", "state": "ok", "saved_at": "…" }`. `plan` is `free` for a key that ends in `:fx`, else `paid`; `state` is `none`, `ok`, `refused` (DeepL refused it in a call after it was saved) or `unreadable`. Save, replace or remove it with `PATCH /sources/deepl { api_key }`.',
				'required'    => array( 'saved', 'ends_with', 'plan', 'state', 'saved_at' ),
				'properties'  => array(
					'saved'     => array( 'type' => 'boolean' ),
					'ends_with' => array( 'type' => array( 'string', 'null' ) ),
					'plan'      => array(
						'type' => array( 'string', 'null' ),
						'enum' => array( 'free', 'paid', null ),
					),
					'state'     => array(
						'type' => 'string',
						'enum' => array( 'none', 'ok', 'refused', 'unreadable' ),
					),
					'saved_at'  => array( 'type' => array( 'string', 'null' ) ),
				),
			),
			'plan_usage' => array(
				'description' => 'DeepL: the plan\'s use as DeepL counted it at the last check (saving the key, a test, an estimate or a run start), in characters: `used`, `limit` and `left` (both null for a plan without a character limit) and `checked_at`. Null before the first check. DeepL\'s plans may renew every month or be a one-time allowance, so this says what is left on the plan, not this month. A run\'s own `spent` counts the characters SiteChorus sent instead.',
				'oneOf'       => array(
					array( 'type' => 'null' ),
					array(
						'type'       => 'object',
						'required'   => array( 'used', 'limit', 'left', 'unit', 'checked_at' ),
						'properties' => array(
							'used'       => array( 'type' => 'integer' ),
							'limit'      => array( 'type' => array( 'integer', 'null' ) ),
							'left'       => array( 'type' => array( 'integer', 'null' ) ),
							'unit'       => array(
								'type' => 'string',
								'enum' => array( 'characters' ),
							),
							'checked_at' => array( 'type' => array( 'string', 'null' ) ),
						),
					),
				),
			),
			'notes'      => array(
				'type'                 => 'object',
				'description'          => 'DeepL: per language ID (every language but the main one), which of the translation notes DeepL follows, from the languages of the last key check: `followed` and `not_followed` list `glossary`, `form_of_address` and `instructions` (the other notes: readers, measurements, facts that hold in one country, numbers and dates, and the site\'s instructions), `sentence` says it for people ("For English, DeepL follows your glossary, the form of address and your other notes."), and `left_out` is true when part of the instructions does not fit DeepL\'s limits. Empty while no key is saved.',
				'additionalProperties' => array(
					'type'       => 'object',
					'required'   => array( 'followed', 'not_followed', 'sentence', 'left_out' ),
					'properties' => array(
						'followed'     => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => array( 'glossary', 'form_of_address', 'instructions' ),
							),
						),
						'not_followed' => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => array( 'glossary', 'form_of_address', 'instructions' ),
							),
						),
						'sentence'     => array( 'type' => 'string' ),
						'left_out'     => array( 'type' => 'boolean' ),
					),
				),
			),
		);
	}

	/**
	 * The fields UnSpar adds to its item, from stored facts only.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function unspar_fields(): array {
		$nullable_int = array( 'type' => array( 'integer', 'null' ) );
		$date         = array(
			'type'   => array( 'string', 'null' ),
			'format' => 'date-time',
		);

		return array(
			'team'             => array(
				'type'        => array( 'string', 'null' ),
				'description' => 'UnSpar only: the team that pays, from the last read.',
			),
			'credits'          => array(
				'type'        => array( 'integer', 'null' ),
				'description' => 'UnSpar only: the team\'s credits for site translation, from the last read.',
			),
			'allowance_words'  => array(
				'description' => 'UnSpar only: the team\'s free words, from the last read.',
				'anyOf'       => array(
					self::object(
						array(
							'left'  => $nullable_int,
							'total' => array( 'type' => 'integer' ),
						)
					),
					array( 'type' => 'null' ),
				),
			),
			'allowance_state'  => array(
				'type'        => array( 'string', 'null' ),
				'enum'        => array( 'granted', 'under_review', 'none', null ),
				'description' => 'UnSpar only: The state of the free start as UnSpar reports it: `granted`, `under_review` (UnSpar\'s sign-up check holds it; no free words yet, credits can be bought) or `none`; null when UnSpar does not report it, which reads as the words alone. From the last read.',
			),
			'usage_this_month' => array(
				'description' => 'UnSpar only: words translated and credits charged for this site this month, from the last read.',
				'anyOf'       => array(
					self::object(
						array(
							'words'   => array( 'type' => 'integer' ),
							'credits' => array( 'type' => 'integer' ),
						)
					),
					array( 'type' => 'null' ),
				),
			),
			'quality'          => array(
				'type'        => 'string',
				'enum'        => array( 'economy', 'standard' ),
				'description' => 'UnSpar only: the quality runs use.',
			),
			'connection'       => array(
				'description' => 'UnSpar only: the connection, null when it was never connected. `approved_by` is the WordPress user who connected it. `site_url` is the site address it was made for. `ended` says why it ended (`expired`, `revoked`, `secrets_unreadable`). Tokens and keys never appear.',
				'anyOf'       => array(
					self::object(
						array(
							'kind'        => array(
								'type' => 'string',
								'enum' => array( 'oauth', 'key' ),
							),
							'approved_by' => array(
								'anyOf' => array(
									self::object(
										array(
											'id'   => array( 'type' => 'integer' ),
											'name' => array( 'type' => array( 'string', 'null' ) ),
										)
									),
									array( 'type' => 'null' ),
								),
							),
							'approved_at' => $date,
							'expires_at'  => $date,
							'site_url'    => array( 'type' => array( 'string', 'null' ) ),
							'ended'       => array(
								'anyOf' => array(
									self::object(
										array(
											'why' => array(
												'type' => 'string',
												'enum' => array( 'expired', 'revoked', 'secrets_unreadable' ),
											),
											'at'  => $date,
										)
									),
									array( 'type' => 'null' ),
								),
							),
						)
					),
					array( 'type' => 'null' ),
				),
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
	 * A reference to a component schema.
	 *
	 * @param string $name Schema name.
	 * @return array<string,string>
	 */
	private static function ref( string $name ): array {
		return array( '$ref' => '#/components/schemas/' . $name );
	}
}
