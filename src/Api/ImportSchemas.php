<?php
/**
 * JSON schemas of imports.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Import\Polylang\ImportRecords;

/**
 * The schemas of `/imports`, as JSON Schema 2020-12 for OpenAPI 3.1. Part
 * of `Schemas::components()`.
 */
final class ImportSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$count     = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$sentences = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
		$ref       = array(
			'type'       => 'object',
			'required'   => array( 'kind', 'id' ),
			'properties' => array(
				'kind' => array(
					'type' => 'string',
					'enum' => array( 'post', 'term' ),
				),
				'id'   => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
		$next      = array(
			'type'       => 'object',
			'required'   => array( 'text' ),
			'properties' => array( 'text' => array( 'type' => 'string' ) ),
		);
		$skipped   = array(
			'type'        => 'object',
			'description' => 'An object left as SiteChorus has it, because a person made it differently there. `reason`: `language_differs` (a person put it in another language), `linked_differently` (SiteChorus links it to other pages), `types_differ`, `type_not_registered`, or the code of the refusal.',
			'required'    => array( 'object', 'reason', 'polylang', 'sitechorus', 'message' ),
			'properties'  => array(
				'object'     => $ref,
				'reason'     => array( 'type' => 'string' ),
				'polylang'   => array(
					'type'       => 'object',
					'properties' => array( 'edition' => array( 'type' => 'string' ) ),
				),
				'sitechorus' => array(
					'type'       => 'object',
					'properties' => array(
						'edition' => array( 'type' => 'string' ),
						'linked'  => array(
							'type'  => 'array',
							'items' => $ref,
						),
					),
				),
				'message'    => array( 'type' => 'string' ),
			),
		);
		$blocking  = array(
			'type'       => 'object',
			'required'   => array( 'code', 'message', 'next_step' ),
			'properties' => array(
				'code'      => array( 'type' => 'string' ),
				'message'   => array( 'type' => 'string' ),
				'next_step' => $next,
			),
		);

		return array(
			'PolylangImportRequest' => array(
				'type'       => 'object',
				'properties' => array(
					'dry_run'          => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => '`true` returns the report and writes nothing; `false` starts the import. Same as the `dry_run` query parameter.',
					),
					'content_policies' => array(
						'type'                 => 'object',
						'description'          => 'What each language other than Polylang\'s default one lists where its own version is missing, by Polylang\'s language code. `hide` ("Leave it out", the default for every language): its lists show only its own pages, and where a page has no version in it, the switcher links its home. `fallback` ("Show the original"): its lists show the main language\'s page where its own is missing, and search engines are asked not to index its pages that show only the main language\'s content. A language SiteChorus already has keeps its own policy unless named here. Feeds list only items in their language under both. The import keeps the choice for every batch; the report shows it in `languages[].edition.content_policy`. 400 `sitechorus_invalid_content_policy` for another value or a code Polylang does not have.',
						'additionalProperties' => array(
							'type' => 'string',
							'enum' => array( 'hide', 'fallback' ),
						),
					),
				),
			),
			'ImportReport'          => array(
				'type'        => 'object',
				'description' => 'What the import does. Computed fresh for every preview from one read of Polylang\'s data; an import keeps the report it started with.',
				'required'    => array( 'source', 'polylang_active', 'nothing_to_import', 'languages', 'content', 'menus', 'strings', 'media', 'stays_the_same', 'changes', 'outside_changes', 'not_taken_over', 'skipped', 'blocking', 'going_back' ),
				'properties'  => array(
					'source'            => array(
						'type' => 'string',
						'enum' => array( 'polylang' ),
					),
					'polylang_active'   => array(
						'type'        => 'boolean',
						'description' => 'Whether Polylang is active now; the import switches it off first.',
					),
					'nothing_to_import' => array(
						'type'        => 'boolean',
						'description' => 'Everything already matches: a new import changes nothing.',
					),
					'languages'         => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'required'   => array( 'code', 'name', 'locale', 'address', 'main', 'action', 'state', 'edition' ),
							'properties' => array(
								'code'    => array(
									'type'        => 'string',
									'description' => 'Polylang\'s code, which becomes the edition ID unchanged.',
								),
								'name'    => array( 'type' => 'string' ),
								'locale'  => array( 'type' => 'string' ),
								'address' => array(
									'type'        => 'string',
									'description' => 'Where Polylang shows the language now: `/`, `/de/`, `/language/de/`, `?lang=de` or a host name.',
								),
								'main'    => array( 'type' => 'boolean' ),
								'action'  => array(
									'type' => 'string',
									'enum' => array( 'create', 'reuse' ),
								),
								'state'   => array(
									'type' => 'string',
									'enum' => array( 'live', 'hidden' ),
								),
								'edition' => array(
									'type'       => 'object',
									'required'   => array( 'id', 'language', 'name', 'address', 'address_text', 'state', 'content_policy' ),
									'properties' => array(
										'id'             => array( 'type' => 'string' ),
										'language'       => array( 'type' => 'string' ),
										'name'           => array( 'type' => 'string' ),
										'address'        => array( 'type' => 'object' ),
										'address_text'   => array( 'type' => 'string' ),
										'state'          => array( 'type' => 'string' ),
										'content_policy' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'content'           => array(
						'type'        => 'object',
						'description' => 'Per post type and taxonomy and per language: items, published items and drafts (drafts are never counted as translated), Polylang\'s groups, linked pairs whose translation is published, pairs whose translation is a draft, and items without a language.',
						'required'    => array( 'types', 'totals' ),
						'properties'  => array(
							'types'  => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'required'   => array( 'kind', 'type', 'label', 'languages', 'groups', 'linked_pairs', 'draft_pairs', 'without_language' ),
									'properties' => array(
										'kind'             => array( 'type' => 'string' ),
										'type'             => array( 'type' => 'string' ),
										'label'            => array( 'type' => 'string' ),
										'languages'        => array(
											'type' => 'object',
											'additionalProperties' => array(
												'type'     => 'object',
												'required' => array( 'items', 'published', 'drafts' ),
												'properties' => array(
													'items'     => $count,
													'published' => $count,
													'drafts'    => $count,
												),
											),
										),
										'groups'           => $count,
										'linked_pairs'     => $count,
										'draft_pairs'      => $count,
										'without_language' => $count,
									),
								),
							),
							'totals' => array(
								'type'                 => 'object',
								'additionalProperties' => $count,
							),
						),
					),
					'menus'             => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'required'   => array( 'location', 'location_name', 'menu', 'set_location', 'versions', 'switcher_items', 'problem' ),
							'properties' => array(
								'location'       => array( 'type' => 'string' ),
								'location_name'  => array( 'type' => 'string' ),
								'menu'           => $count,
								'menu_name'      => array( 'type' => 'string' ),
								'set_location'   => array(
									'type'        => 'boolean',
									'description' => 'Whether the main language\'s menu is placed at the location (another menu is there now).',
								),
								'versions'       => array(
									'type'  => 'array',
									'items' => array(
										'type'       => 'object',
										'required'   => array( 'edition', 'menu', 'action' ),
										'properties' => array(
											'edition'   => array( 'type' => 'string' ),
											'menu'      => $count,
											'menu_name' => array( 'type' => 'string' ),
											'action'    => array(
												'type' => 'string',
												'enum' => array( 'link', 'unchanged', 'version_differs', 'menu_is_version', 'menu_missing' ),
											),
										),
									),
								),
								'switcher_items' => $count,
								'problem'        => array(
									'type' => 'string',
									'enum' => array( '', 'no_main_menu', 'main_menu_is_version' ),
								),
							),
						),
					),
					'strings'           => array(
						'type'       => 'object',
						'required'   => array( 'site_texts', 'catalogue', 'site_texts_kept', 'catalogue_kept' ),
						'properties' => array(
							'site_texts'      => $count,
							'catalogue'       => $count,
							'site_texts_kept' => $count,
							'catalogue_kept'  => $count,
						),
					),
					'media'             => array(
						'type'       => 'object',
						'required'   => array( 'texts', 'files', 'extra_files' ),
						'properties' => array(
							'texts'       => $count,
							'files'       => $count,
							'extra_files' => $count,
						),
					),
					'stays_the_same'    => $sentences,
					'changes'           => $sentences + array( 'description' => 'Every difference, addresses that change included ("Addresses that change: …").' ),
					'outside_changes'   => $sentences + array( 'description' => 'The writes outside SiteChorus\'s own data: Polylang switched off, a menu placed at a theme location, the address rules refreshed.' ),
					'not_taken_over'    => $sentences,
					'skipped'           => array(
						'type'  => 'array',
						'items' => $skipped,
					),
					'blocking'          => array(
						'type'        => 'array',
						'description' => 'Reasons the import cannot start, each with its next step. A start answers 409 `sitechorus_import_blocked` while there are any.',
						'items'       => $blocking,
					),
					'going_back'        => array( 'type' => 'string' ),
				),
			),
			'PolylangImportPreview' => array(
				'type'       => 'object',
				'required'   => array( 'dry_run', 'report' ),
				'properties' => array(
					'dry_run' => array( 'type' => 'boolean' ),
					'report'  => array( '$ref' => '#/components/schemas/ImportReport' ),
				),
			),
			'Import'                => array(
				'type'       => 'object',
				'required'   => array( 'id', 'source', 'status', 'step', 'started_at', 'finished_at', 'started_by', 'progress', 'counts', 'report', 'skipped', 'verification', 'error', 'next_step' ),
				'properties' => array(
					'id'           => array(
						'type'    => 'string',
						'pattern' => '^[0-9A-HJKMNP-TV-Z]{26}$',
					),
					'source'       => array(
						'type' => 'string',
						'enum' => array( 'polylang' ),
					),
					'status'       => array(
						'type'        => 'string',
						'enum'        => ImportRecords::STATUSES,
						'description' => '`queued`, `running` and `verifying` while it works; the final statuses are `done` (verification passed), `done_with_problems` (finished; `verification.problems` lists each mismatch with its next step) and `failed` (`error` names the step and the reason; never retried automatically). A tool that waits stops on any of the three final ones.',
					),
					'step'         => array(
						'type'        => 'string',
						'description' => 'The step it works on or stopped at: `prepare`, `content`, `menus`, `strings`, `media`, `verify` or `finish`.',
					),
					'started_at'   => array(
						'type'   => 'string',
						'format' => 'date-time',
					),
					'finished_at'  => array(
						'type'   => array( 'string', 'null' ),
						'format' => 'date-time',
					),
					'started_by'   => array(
						'type'       => 'object',
						'required'   => array( 'user_id', 'channel' ),
						'properties' => array(
							'user_id'    => $count,
							'channel'    => array(
								'type' => 'string',
								'enum' => array( 'admin', 'cli', 'api', 'system' ),
							),
							'client'     => array( 'type' => 'string' ),
							'connection' => array( 'type' => 'string' ),
						),
					),
					'progress'     => array(
						'type'       => 'object',
						'required'   => array( 'done', 'total' ),
						'properties' => array(
							'done'  => $count,
							'total' => $count,
						),
					),
					'counts'       => array(
						'type'                 => 'object',
						'description'          => 'What the import did: editions created and updated, objects placed in their language, groups linked, objects already right, objects skipped, menu versions linked, menu locations set, site texts and catalogue texts stored or kept, media texts.',
						'additionalProperties' => $count,
					),
					'report'       => array( '$ref' => '#/components/schemas/ImportReport' ),
					'skipped'      => array(
						'type'  => 'array',
						'items' => $skipped,
					),
					'verification' => array(
						'type'       => 'object',
						'required'   => array( 'passed', 'problems', 'problem_count' ),
						'properties' => array(
							'passed'        => array(
								'type'        => array( 'boolean', 'null' ),
								'description' => 'Null until the import verified itself.',
							),
							'problems'      => array(
								'type'        => 'array',
								'description' => 'Every mismatch with Polylang (at most 100), each with a sentence and its next step. `code`: `sitechorus_polylang_language_missing`, `sitechorus_polylang_language_differs`, `sitechorus_polylang_group_differs`, `sitechorus_polylang_two_languages` (an object has more than one language, listed in `editions`), `sitechorus_polylang_menu_differs`, `sitechorus_polylang_site_text_missing` or `sitechorus_polylang_text_missing`.',
								'items'       => array(
									'type'       => 'object',
									'required'   => array( 'code', 'message', 'next_step' ),
									'properties' => array(
										'code'      => array( 'type' => 'string' ),
										'message'   => array( 'type' => 'string' ),
										'objects'   => array(
											'type'  => 'array',
											'items' => $ref,
										),
										'editions'  => array(
											'type'  => 'array',
											'items' => array( 'type' => 'string' ),
										),
										'next_step' => $next,
									),
								),
							),
							'problem_count' => $count,
						),
					),
					'error'        => array(
						'description' => 'Why a `failed` import stopped: the step, a code and a sentence; null otherwise.',
						'anyOf'       => array(
							array(
								'type'       => 'object',
								'required'   => array( 'step', 'code', 'message' ),
								'properties' => array(
									'step'    => array( 'type' => 'string' ),
									'code'    => array( 'type' => 'string' ),
									'message' => array( 'type' => 'string' ),
								),
							),
							array( 'type' => 'null' ),
						),
					),
					'next_step'    => $next,
				),
			),
		);
	}
}
