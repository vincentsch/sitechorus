<?php
/**
 * JSON schemas of the string catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\StringsService;
use SiteChorus\Strings\StringTranslation;

/**
 * The schemas of `/strings`, as JSON Schema 2020-12 for OpenAPI 3.1. Part
 * of `Schemas::components()`.
 */
final class StringSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$dry_run = array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Report what would happen without changing anything. Same as the `dry_run` query parameter.',
		);
		$forms   = array(
			'type'        => 'object',
			'description' => '`text`, or `plural` with one text per plural form of the language.',
			'properties'  => array(
				'text'   => array( 'type' => 'string' ),
				'plural' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
		);
		$summary = array(
			'type'        => 'array',
			'description' => 'Dry runs only: what would happen, in sentences.',
			'items'       => array( 'type' => 'string' ),
		);
		$count   = array(
			'type'    => 'integer',
			'minimum' => 0,
		);

		return array(
			'String'                   => array(
				'type'       => 'object',
				'required'   => array( 'id', 'domain', 'context', 'text', 'plural', 'source', 'placeholders', 'forms', 'seen', 'shown_to_visitors', 'edition', 'status', 'translated_by', 'language_pack', 'translation' ),
				'properties' => array(
					'id'                => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'domain'            => array(
						'type'        => 'string',
						'description' => 'Text domain, such as the theme\'s slug, or `sitechorus-site` for texts the site added.',
					),
					'context'           => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Gettext context, such as "button".',
					),
					'text'              => array(
						'type'        => 'string',
						'description' => 'The original (the singular of a text with plural forms).',
					),
					'plural'            => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'The plural original, null for a text without plural forms.',
					),
					'source'            => array(
						'type'       => 'object',
						'required'   => array( 'kind', 'slug', 'name' ),
						'properties' => array(
							'kind' => array(
								'type' => 'string',
								'enum' => CatalogueString::SOURCE_KINDS,
							),
							'slug' => array( 'type' => 'string' ),
							'name' => array(
								'type'        => 'string',
								'description' => 'The theme\'s or plugin\'s name, "Texts you added", or the slug of one that is no longer active.',
							),
						),
					),
					'placeholders'      => array(
						'type'        => 'array',
						'description' => 'Placeholders such as `%s` or `%1$d`, which WordPress fills in; every translation keeps them.',
						'items'       => array( 'type' => 'string' ),
					),
					'forms'             => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Texts a translation has: 1, or the language\'s number of plural forms.',
					),
					'seen'              => array(
						'type'        => 'boolean',
						'description' => 'Whether the last scan found it. Texts no longer found keep their translations.',
					),
					'shown_to_visitors' => array(
						'type'        => 'boolean',
						'description' => 'Whether visitors see it on the site\'s pages, as the last scan decided. False for theme.json labels (palette, gradient, font size and style variation names), pattern titles and descriptions, and the text of patterns no template or template part uses; those show only in the editors. A pattern inserted into a post is translated as the post\'s content. Texts from before this was recorded count as shown until the next scan.',
					),
					'edition'           => array( 'type' => 'string' ),
					'status'            => array(
						'type' => 'string',
						'enum' => array( 'translated', 'untranslated' ),
					),
					'translated_by'     => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array_merge( StringTranslation::ORIGINS, array( 'language_pack', null ) ),
						'description' => 'Whose translation the site shows: a person\'s, a run\'s, an import\'s, or the language pack\'s.',
					),
					'language_pack'     => array(
						'description' => 'The installed language pack\'s translation in the edition\'s locale, or null. Never stored by SiteChorus.',
						'anyOf'       => array( $forms, array( 'type' => 'null' ) ),
					),
					'translation'       => array(
						'description' => 'The edition\'s own translation, which wins over the language pack, or null.',
						'anyOf'       => array(
							array(
								'type'       => 'object',
								'required'   => array( 'origin', 'updated_by', 'updated_at' ),
								'properties' => $forms['properties'] + array(
									'origin'     => array(
										'type' => 'string',
										'enum' => StringTranslation::ORIGINS,
									),
									'updated_by' => array( 'type' => array( 'integer', 'null' ) ),
									'updated_at' => array( 'type' => array( 'string', 'null' ) ),
								),
							),
							array( 'type' => 'null' ),
						),
					),
				),
			),
			'StringFiles'              => array(
				'type'        => 'object',
				'description' => 'The compiled translation files WordPress loads before the language packs.',
				'required'    => array( 'writable', 'pending', 'directory', 'next_step' ),
				'properties'  => array(
					'writable'  => array( 'type' => 'boolean' ),
					'pending'   => array(
						'type'        => 'boolean',
						'description' => 'Translations wait for the folder to become writable; they are saved and written with the next change, scan or list.',
					),
					'directory' => array(
						'type'        => 'string',
						'description' => 'The folder to make writable, relative to the site\'s root: `wp-content/languages/sitechorus`. Each site keeps its files in a folder of its own inside it, named after its table prefix, so sites that share a code base or a network never change each other\'s files.',
					),
					'next_step' => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'A plain sentence about the folder for the compiled files when it cannot be written; null when it can. Unlike the list\'s own `next_step`, this is text only.',
					),
				),
			),
			'StringList'               => array(
				'type'       => 'object',
				'required'   => array( 'items', 'next_cursor', 'edition', 'counts', 'files', 'next_step' ),
				'properties' => array(
					'items'       => array(
						'type'  => 'array',
						'items' => array( '$ref' => '#/components/schemas/String' ),
					),
					'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
					'edition'     => array(
						'type'        => 'string',
						'description' => 'The edition listed.',
					),
					'counts'      => array(
						'type'        => 'object',
						'description' => 'Texts per status for the same domain, search, context and `shown`.',
						'required'    => array( 'untranslated', 'translated', 'all' ),
						'properties'  => array(
							'untranslated' => $count,
							'translated'   => $count,
							'all'          => $count,
						),
					),
					'files'       => array( '$ref' => '#/components/schemas/StringFiles' ),
					'next_step'   => array(
						'description' => 'Set while the list cannot show the theme\'s and plugins\' texts yet. Before the first scan, with nothing stored: scan first with `POST /strings/scan` (it needs the `manage` scope; without it the scan answers `sitechorus_insufficient_scope`, whose next step says how to log in with it). While a scan is queued or running: the list may be incomplete, so wait until `GET /strings/scan` answers `status: "done"`. Null otherwise, also for a list that its filters leave empty.',
						'anyOf'       => array(
							array( '$ref' => '#/components/schemas/SuccessNextStep' ),
							array( 'type' => 'null' ),
						),
					),
				),
			),
			'StringTranslationRequest' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'description'          => 'Exactly one of `text` and `plural`. An empty text (or only empty forms) removes the translation.',
				'properties'           => array(
					'text'    => array(
						'type'      => 'string',
						'maxLength' => StringsService::MAX_LENGTH,
					),
					'plural'  => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => 6,
						'items'    => array( 'type' => 'string' ),
					),
					'dry_run' => $dry_run,
				),
			),
			'StringTranslated'         => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'string', 'files', 'summary' ),
				'properties' => array(
					'action'  => array(
						'type' => 'string',
						'enum' => array( StringsService::ACTION_TRANSLATE ),
					),
					'dry_run' => array( 'type' => 'boolean' ),
					'changed' => array( 'type' => 'boolean' ),
					'string'  => array( '$ref' => '#/components/schemas/String' ),
					'files'   => array( '$ref' => '#/components/schemas/StringFiles' ),
					'summary' => array( 'description' => 'On the dry run and the real call, in sentences. The dry run says what would happen ("Translate "Search" into German."). The real call says what happened ("Saved "Suchen" as the German text of "Search".", or that the translation was removed, or "Nothing changed.") and, after a saved text, whether visitors see it: not at all for a text that shows only in the admin, not yet while SiteChorus cannot write its language files (`files.next_step` says what to do), once a hidden language goes live, or wherever the theme or plugin shows the text.' ) + $summary,
				),
			),
			'StringScan'               => array(
				'type'       => 'object',
				'required'   => array( 'status', 'sentence', 'progress', 'found', 'from_packs', 'started_at', 'finished_at' ),
				'properties' => array(
					'status'      => array(
						'type' => 'string',
						'enum' => array( Scanner::NEVER, Scanner::QUEUED, Scanner::RUNNING, Scanner::DONE ),
					),
					'sentence'    => array(
						'type'        => 'string',
						'description' => 'The progress or the result for people.',
					),
					'progress'    => array(
						'type'       => 'object',
						'required'   => array( 'done', 'total' ),
						'properties' => array(
							'done'  => $count,
							'total' => $count,
						),
					),
					'found'       => $count + array( 'description' => 'Texts the scan found.' ),
					'from_packs'  => $count + array( 'description' => 'Of those, texts a language pack translates in at least one language.' ),
					'started_at'  => array( 'type' => array( 'string', 'null' ) ),
					'finished_at' => array( 'type' => array( 'string', 'null' ) ),
				),
			),
			'StringScanStarted'        => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'scan' ),
				'properties' => array(
					'action'  => array(
						'type' => 'string',
						'enum' => array( StringsService::ACTION_SCAN ),
					),
					'dry_run' => array( 'type' => 'boolean' ),
					'changed' => array(
						'type'        => 'boolean',
						'description' => 'False when a scan was already queued or running and keeps going.',
					),
					'scan'    => array( '$ref' => '#/components/schemas/StringScan' ),
					'summary' => $summary,
				),
			),
		);
	}
}
