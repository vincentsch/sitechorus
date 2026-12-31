<?php
/**
 * JSON schemas of search engine output.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Seo\Hreflang;
use SiteChorus\Seo\ImageReport;
use SiteChorus\Seo\IndexabilityVerdict;
use SiteChorus\Seo\LinkReport;
use SiteChorus\Seo\RequestType;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckFacts;
use SiteChorus\Seo\SeoCheckFindings;
use SiteChorus\Seo\SeoCheckState;

/**
 * The schemas of the SEO check and its findings, of what a front-end page
 * tells search engines, of where a language's links lead and of what its
 * images miss, as JSON Schema 2020-12 for OpenAPI 3.1. Part of
 * `Schemas::components()`.
 */
final class SeoSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$url = array(
			'type'   => 'string',
			'format' => 'uri',
		);

		return array(
			'SeoCheck'        => array(
				'type'        => 'object',
				'description' => 'The SEO check: whether one is queued or running, and the last finished result. While a new check runs, `checked_at`, `counts` and `findings` are still the last finished result\'s.',
				'required'    => array_keys( self::check_fields() ),
				'properties'  => self::check_fields(),
			),
			'SeoCheckStarted' => array(
				'type'        => 'object',
				'description' => 'What `POST /seo/check` did, with the fields of `GET /seo/check`.',
				'required'    => array_merge( array( 'action', 'dry_run', 'changed' ), array_keys( self::check_fields() ) ),
				'properties'  => array(
					'action'  => array(
						'type' => 'string',
						'enum' => array( SeoCheck::ACTION ),
					),
					'dry_run' => array( 'type' => 'boolean' ),
					'changed' => array(
						'type'        => 'boolean',
						'description' => 'True when a new check was queued (on a dry run: would be). False when one was already queued or running and goes on.',
					),
				) + self::check_fields(),
			),
			'SeoFinding'      => self::finding(),
			'SeoAlternates'   => array(
				'type'       => 'object',
				'required'   => array( 'url', 'edition', 'request', 'page', 'indexable', 'reason', 'hreflang', 'hreflang_reason', 'canonical', 'alternates', 'x_default' ),
				'properties' => array(
					'url'             => $url + array( 'description' => 'The address asked for.' ),
					'edition'         => array(
						'type'        => 'string',
						'description' => 'The edition the page is served in.',
					),
					'request'         => array(
						'type'        => 'string',
						'enum'        => array_values( array_diff( RequestType::ALL, array( RequestType::NOT_FOUND ) ) ),
						'description' => 'What kind of page it is. `front_page` is an edition\'s home (a static front page or the latest posts); `route` is a page the site serves from its own rewrite rules and describes through the filter `sitechorus_own_routes`, such as a product catalog; `other` covers pages without search engine output of their own.',
					),
					'page'            => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Page number: the page of an archive, or the part of a post split with `<!--nextpage-->`.',
					),
					'indexable'       => array(
						'type'        => 'boolean',
						'description' => 'Whether search engines may index the page.',
					),
					'reason'          => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array_merge( IndexabilityVerdict::REASONS, array( null ) ),
						'description' => 'Why the page may not be indexed, null when it may: `blog_not_public` ("Discourage search engines" is on), `not_published`, `hidden_edition`, `stand_in` (another edition\'s front page or posts page shown in place), `no_own_content` (an archive without posts of its own edition), `search`, `password_protected` (the page asks for a password: no version names it, it names none, and IndexNow hears nothing of it; its head has no `noindex` and keeps the canonical address), `seo_plugin`, `shared_content` (content that is not translated, in another edition than the main one: search engines list it at its address in the main edition, which is its canonical address; its head has no `noindex`).',
					),
					'hreflang'        => array(
						'type'        => 'boolean',
						'description' => 'Whether the head prints hreflang links. A separate question from `indexable`: date and search pages and later pages never print them, whatever their robots answer.',
					),
					'hreflang_reason' => array(
						'type'        => array( 'string', 'null' ),
						'enum'        => array( RequestType::EXCLUDED_TYPE, RequestType::EXCLUDED_PAGE, Hreflang::NOT_INDEXABLE, Hreflang::NO_COUNTERPARTS, null ),
						'description' => 'Why the head prints no hreflang, null when it does: `request_type` (date and search pages and other pages never do), `paginated` (page 2 and later), `not_indexable`, `no_counterparts` (no other edition has an indexable version).',
					),
					'canonical'       => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'uri',
						'description' => 'The page\'s canonical address with its own page number, null for pages search engines may not index, except a page with a password, which keeps it, and content that is not translated, whose canonical address is the one in the main edition. It is the address the page\'s canonical tag names; who prints the tag differs: WordPress on single posts and pages, the active SEO plugin where it prints one, and SiteChorus itself on indexable archives (homes listing posts, posts pages, term, post type, author and date archives) and on pages of type `route` only while at least two languages are live. On a site with one live language, whatever it has hidden, archives carry the canonical tags they would carry without SiteChorus.',
					),
					'alternates'      => array(
						'type'        => 'array',
						'description' => 'The hreflang links the head prints: the page and every indexable version in another edition, in edition order. Empty when `hreflang` is false.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'edition', 'hreflang', 'url' ),
							'properties' => array(
								'edition'  => array( 'type' => 'string' ),
								'hreflang' => array(
									'type'        => 'string',
									'description' => 'The edition\'s language tag.',
								),
								'url'      => $url,
							),
						),
					),
					'x_default'       => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'uri',
						'description' => 'Where `x-default` points: the version in the edition the `x_default` setting names, when it is in the hreflang links; null otherwise.',
					),
				),
			),
			'SeoLinks'        => array(
				'type'        => 'object',
				'description' => 'The links to this site in one edition\'s published pages and posts (content, excerpts and translated custom fields), counted from the link index, one per address and post. `links` is the sum of the other counts.',
				'required'    => array( 'edition', 'links', 'own_language', 'mapped', 'other_language', 'other_addresses', 'not_checked', 'index', 'sentence' ),
				'properties'  => array(
					'edition'         => array(
						'type'        => 'string',
						'description' => 'The edition whose pages and posts are counted.',
					),
					'links'           => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Every link to an address of this site.',
					),
					'own_language'    => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Links to posts, pages and term archives of this edition.',
					),
					'mapped'          => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Links to another edition\'s post, page or term archive that has a published version in this edition: visitors get the version\'s address instead. The stored text keeps the address as written.',
					),
					'other_language'  => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Links to another edition\'s post, page or term archive without a published version in this edition, which stay as they are.',
					),
					'other_addresses' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Links to addresses of this site that show no post, page or term archive: the home when it lists posts, other archives, files.',
					),
					'not_checked'     => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Links whose address the background index has not resolved yet, or that answered 404 when it was last tried (it is tried again whenever a post is published).',
					),
					'index'           => self::index( 'Whether the link index behind the counts is complete. While it is being built, the counts are too low, also when they are 0.', array( 'integer', 'null' ), 'Posts whose links are still to be read. Null while SiteChorus has not listed the posts that existed before yet, so it cannot say how many; 0 once `state` is `done`.' ),
					'sentence'        => array(
						'type'        => 'string',
						'description' => 'The counts in words, in the site\'s language: one sentence per count that is not 0. While `index.state` is `building`, the first sentence says so, and it never says that the pages hold no links.',
					),
				),
			),
			'SeoImages'       => array(
				'type'        => 'object',
				'description' => 'The images one edition\'s own published pages and posts show (translations and posts written in it), counted from the lists stored with the posts: featured images, `[gallery]` images and images in content whose alt text is not written in the content. No page is rendered. `items` lists only the images with something missing, by the API\'s list rule.',
				'required'    => array( 'edition', 'images', 'alt_missing', 'version_missing', 'index', 'sentence', 'items', 'next_cursor' ),
				'properties'  => array(
					'edition'         => array(
						'type'        => 'string',
						'description' => 'The edition whose pages and posts are counted.',
					),
					'images'          => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Every image the pages show, each once.',
					),
					'alt_missing'     => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Images without an alt text in this edition: `alt` is `main_language` or `none`.',
					),
					'version_missing' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Images with an image version in another edition but not in this one. SiteChorus cannot see words inside an image, so this is the gap it can name. Always 0 for the main edition, whose pages show the images themselves.',
					),
					'index'           => self::index( 'Whether the images of every post are listed. While they are being listed, the counts are too low, also when they are 0.', 'integer', 'Posts whose images are still to be listed, in every edition; 0 once `state` is `done`.' ),
					'sentence'        => array(
						'type'        => 'string',
						'description' => 'The counts in words, in the site\'s language. While `index.state` is `building`, the first sentence says so, and it never says that the pages show no images.',
					),
					'items'           => array(
						'type'        => 'array',
						'description' => 'The images with something missing, in ID order.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'id', 'title', 'alt', 'version', 'version_missing' ),
							'properties' => array(
								'id'              => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'title'           => array( 'type' => 'string' ),
								'alt'             => array(
									'type'        => 'string',
									'enum'        => array( ImageReport::TRANSLATED, ImageReport::MAIN_LANGUAGE, ImageReport::NONE ),
									'description' => '`translated`: the image has an alt text in this edition (for the main edition, its own). `main_language`: only the main edition\'s alt text shows. `none`: it has none at all.',
								),
								'version'         => array(
									'type'        => array( 'integer', 'null' ),
									'description' => 'Attachment ID of the image version this edition\'s pages show instead, or null.',
								),
								'version_missing' => array(
									'type'        => 'boolean',
									'description' => 'True when the image has a version in another edition but not in this one.',
								),
							),
						),
					),
					'next_cursor'     => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Cursor of the next page of `items`, null on the last.',
					),
				),
			),
			'SeoTitles'       => array(
				'type'        => 'object',
				'description' => 'The titles that more than one of one edition\'s own published pages and posts use (for the main edition its originals, for the others their translations and the posts written in them), as the database compares them: trimmed, and on WordPress\'s usual collations without regard to case. Site parts and empty titles are left out. No page is rendered. `items` lists the titles in title order, by the API\'s list rule.',
				'required'    => array( 'edition', 'titles', 'pages', 'sentence', 'items', 'next_cursor' ),
				'properties'  => array(
					'edition'     => array(
						'type'        => 'string',
						'description' => 'The edition whose pages and posts are compared.',
					),
					'titles'      => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Titles that more than one page uses.',
					),
					'pages'       => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'The pages that use those titles.',
					),
					'sentence'    => array(
						'type'        => 'string',
						'description' => 'The counts in words, in the site\'s language. For an edition other than the main one, it also says for how many of the titles the pages come from published originals with different titles.',
					),
					'items'       => array(
						'type'        => 'array',
						'description' => 'The shared titles, in title order.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'title', 'originals_differ', 'pages' ),
							'properties' => array(
								'title'            => array(
									'type'        => 'string',
									'description' => 'The title as its first page has it, as plain text.',
								),
								'originals_differ' => array(
									'type'        => 'boolean',
									'description' => 'True when at least two of the pages come from published originals whose titles differ (compared the same way), so a translation lost a difference. False when the originals share the title too, or fewer than two pages have a published original. The same for every caller.',
								),
								'pages'            => array(
									'type'        => 'array',
									'description' => 'The pages that use the title, in ID order.',
									'items'       => array(
										'type'       => 'object',
										'required'   => array( 'id', 'type', 'title', 'url', 'original' ),
										'properties' => array(
											'id'       => array(
												'type'    => 'integer',
												'minimum' => 1,
											),
											'type'     => array(
												'type' => 'string',
												'description' => 'Post type.',
											),
											'title'    => array(
												'type' => 'string',
												'description' => 'The page\'s title as plain text.',
											),
											'url'      => array(
												'type'   => 'string',
												'format' => 'uri',
												'description' => 'The page\'s address.',
											),
											'original' => array(
												'type'     => array( 'object', 'null' ),
												'description' => 'The original of the page\'s translation group, or null for a page that is an original itself or has none (the main edition\'s own posts, and posts written in the edition).',
												'required' => array( 'id', 'title' ),
												'properties' => array(
													'id' => array(
														'type'    => 'integer',
														'minimum' => 1,
													),
													'title' => array(
														'type'        => array( 'string', 'null' ),
														'description' => 'The original\'s title as plain text; null when the caller may not read it, such as a draft or private original of someone else.',
													),
												),
											),
										),
									),
								),
							),
						),
					),
					'next_cursor' => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'Cursor of the next page of `items`, null on the last. It holds the last title of the page.',
					),
				),
			),
		);
	}

	/**
	 * Whether the index a report reads is complete.
	 *
	 * @param string          $description What it means for the report.
	 * @param string|string[] $type        Type of `left`.
	 * @phpstan-param string|list<string> $type
	 * @param string          $left        What `left` counts.
	 * @return array<string,mixed>
	 */
	private static function index( string $description, string|array $type, string $left ): array {
		return array(
			'type'        => 'object',
			'description' => $description,
			'required'    => array( 'state', 'left' ),
			'properties'  => array(
				'state' => array(
					'type' => 'string',
					'enum' => array( LinkReport::BUILDING, LinkReport::DONE ),
				),
				'left'  => array(
					'type'        => $type,
					'minimum'     => 0,
					'description' => $left,
				),
			),
		);
	}

	/**
	 * The fields of the SEO check.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function check_fields(): array {
		$count = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$time  = array(
			'type'   => array( 'string', 'null' ),
			'format' => 'date-time',
		);

		return array(
			'status'     => array(
				'type'        => 'string',
				'enum'        => array( SeoCheck::NEVER, SeoCheckState::QUEUED, SeoCheckState::RUNNING, SeoCheck::DONE, SeoCheckState::FAILED ),
				'description' => '`never` before the first check, `queued` or `running` while one is, `failed` when the last one stopped before it was done (until the next one starts), `done` otherwise. A poll ends at `done` or `failed`.',
			),
			'checked_at' => $time + array( 'description' => 'When the result in `findings` was finished; null before the first check.' ),
			'started_at' => $time + array( 'description' => 'When the queued, running or failed check was started; null when there is none.' ),
			'progress'   => array(
				'type'        => array( 'object', 'null' ),
				'description' => 'How many pages, posts, categories and tags the running check has looked at, and how many it will look at; one it looks at for two reasons counts twice. Null before its first step and when none runs.',
				'required'    => array( 'done', 'total' ),
				'properties'  => array(
					'done'  => $count,
					'total' => $count,
				),
			),
			'sentence'   => array(
				'type'        => 'string',
				'description' => 'The state in words: "SiteChorus has not checked this site yet.", "Checking your pages… 120 of 930.", "Checked today at 09:12: 2 problems, 3 to look at.", "No problems found. Checked today at 09:12." or "The last check stopped before it was done. These findings are from the check before, today at 09:12.". Notices are not counted there.',
			),
			'counts'     => array(
				'type'        => 'object',
				'description' => 'The findings by severity.',
				'required'    => SeoCheckFindings::SEVERITIES,
				'properties'  => array_fill_keys( SeoCheckFindings::SEVERITIES, $count ),
			),
			'findings'   => array(
				'type'        => array( 'array', 'null' ),
				'description' => 'The findings of the last finished check: errors first, then warnings, then notices; within each the whole site before its editions in their order, then by code. Null before the first check, an empty list when it found nothing. Pages that are no longer published, and terms and images that no longer exist, are left out of their `items` when the result is read; `count`, `message` and `counts` stay as the check counted them.',
				'items'       => array( '$ref' => '#/components/schemas/SeoFinding' ),
			),
			'next_step'  => array(
				'description' => 'Set when the last check stopped before it was done (`status` `failed`): check again, and look in the site\'s error log if it stops again. `api` starts a check in the background, `wp_cli` checks in the server\'s own process and `link` opens the Search engines screen. Null otherwise.',
				'anyOf'       => array(
					array( '$ref' => '#/components/schemas/NextStep' ),
					array( 'type' => 'null' ),
				),
			),
		);
	}

	/**
	 * One finding of the SEO check.
	 *
	 * @return array<string,mixed>
	 */
	private static function finding(): array {
		return array(
			'type'        => 'object',
			'description' => 'One thing search engines get wrong, or may get wrong, about the site\'s languages, with one next step. One finding per `code` and `edition`; only `index_building` comes once per index, told apart by `source`.',
			'required'    => array( 'code', 'severity', 'edition', 'source', 'message', 'count', 'items', 'next_step' ),
			'properties'  => array(
				'code'      => array(
					'type'        => 'string',
					'description' => 'What was found; later versions may add codes. ' . implode(
						' ',
						array(
							'`alternate_redirects`: the SEO plugin redirects a version other pages list as theirs.',
							'`canonical_conflict`: a version names another address as its canonical address in the SEO plugin.',
							'`version_noindex`: the SEO plugin keeps a version out of search engines while its original is in them.',
							'`site_not_public`: WordPress asks search engines not to index the site.',
							'`x_default_missing`: the setting `x_default` is `none`.',
							'`x_default_hidden`: `x_default` names a hidden edition.',
							'`edition_hidden`: an edition is hidden.',
							'`shared_content`: kinds of content that are not translated, which search engines list once, at the main edition\'s addresses.',
							'`hidden_language_linked`: published pages link to pages of a hidden edition.',
							'`seo_text_untranslated`: translations whose SEO title or description is still the original\'s.',
							'`adapted_seo_text_untranslated`: adapted versions whose SEO title or description is still that of the page they were adapted from, in another language; they are edited, not translated again.',
							'`links_other_language`: links that lead to pages without a version in the edition.',
							'`images_alt_missing`: images without an alt text in the edition.',
							'`images_version_missing`: images with a version in another edition only.',
							'`titles_shared`: titles more than one page of the edition uses.',
							'`index_building`: an index the check reads is still being built, so its findings are not complete.',
							'`scheduled_tasks_off`: WordPress\'s scheduled tasks do not run.',
							'`market_currency_unusual`, `market_pages_no_kinds` and `market_pages_no_source`: the market gaps, each once, with the sentence and action of the warning of that kind in `GET /status`, hidden editions included; `market_pages_no_kinds` names one `edition` only when one edition shows market pages.',
						)
					),
				),
				'severity'  => array(
					'type'        => 'string',
					'enum'        => SeoCheckFindings::SEVERITIES,
					'description' => '`error`: search engines get something wrong now. `warning`: they likely do, or a part of the site is left out. `notice`: worth knowing, often on purpose.',
				),
				'edition'   => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'The edition it is about, null for the whole site. For `hidden_language_linked` the hidden edition the links lead to.',
				),
				'source'    => array(
					'type'        => 'string',
					'description' => 'Where the fact comes from; later versions may add sources. `wordpress` (WordPress\'s settings), `settings` (SiteChorus\'s settings), `languages`, `seo_plugin` (the message names it), `link_index`, `image_lists`, `titles` or `scheduled_tasks`.',
				),
				'message'   => array(
					'type'        => 'string',
					'description' => 'One sentence for people, in the site\'s language.',
				),
				'count'     => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'How many pages, images or titles it is about. 0 for findings about the whole site or a whole edition (`site_not_public`, `x_default_missing`, `x_default_hidden`, `edition_hidden`, `shared_content`, `index_building`, `scheduled_tasks_off` and the market gaps).',
				),
				'items'     => array(
					'type'        => 'array',
					'maxItems'    => SeoCheckFacts::ITEMS,
					'description' => 'The first of them, at most 20; empty when `count` is 0. For `links_other_language` and `hidden_language_linked` the pages that hold the links; for `titles_shared` the pages of the first titles.',
					'items'       => array(
						'type'       => 'object',
						'required'   => array( 'kind', 'id', 'type', 'title', 'url' ),
						'properties' => array(
							'kind'  => array(
								'type'        => 'string',
								'description' => '`post`, `term` or `media` (an image of the media library).',
							),
							'id'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'type'  => array(
								'type'        => 'string',
								'description' => 'Post type or taxonomy.',
							),
							'title' => array(
								'type'        => 'string',
								'description' => 'Title or name as plain text.',
							),
							'url'   => array(
								'type'        => array( 'string', 'null' ),
								'format'      => 'uri',
								'description' => 'Its address, for an image its file\'s; null when there is none.',
							),
						),
					),
				),
				'next_step' => array(
					'$ref'        => '#/components/schemas/NextStep',
					'description' => 'What to do about it. `text` and `docs` always; `cli`, `wp_cli` and `api` where a command or route helps, and `link` where a person fixes it.',
				),
			),
		);
	}
}
