<?php
/**
 * JSON schema of `GET /status`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

/**
 * The schema of the site status, as JSON Schema 2020-12 for OpenAPI 3.1.
 * Part of `Schemas::components()`.
 */
final class StatusSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$action   = array(
			'type'        => 'object',
			'required'    => array( 'label', 'url', 'api' ),
			'description' => 'One next step: the button\'s label, the admin screen where it lives, and the API route that does the same (null when there is none, such as installing WordPress\'s language files).',
			'properties'  => array(
				'label' => array( 'type' => 'string' ),
				'url'   => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'api'   => array( 'type' => array( 'string', 'null' ) ),
			),
		);
		$nullable = array(
			'anyOf' => array(
				array( '$ref' => '#/components/schemas/StatusAction' ),
				array( 'type' => 'null' ),
			),
		);
		$ref      = array( '$ref' => '#/components/schemas/StatusAction' );
		$object   = array(
			'anyOf' => array(
				array( '$ref' => '#/components/schemas/ObjectRef' ),
				array( 'type' => 'null' ),
			),
		);
		$edition  = array( 'type' => array( 'string', 'null' ) );

		return array(
			'StatusAction' => $action,
			'SiteStatus'   => array(
				'type'       => 'object',
				'required'   => array( 'setup', 'attention', 'running_jobs', 'warnings', 'site', 'stats' ),
				'properties' => array(
					'setup'        => array(
						'type'        => array( 'object', 'null' ),
						'description' => 'The setup checklist; null for callers without `sitechorus_manage`, while SiteChorus waits for the import from Polylang (warning `waiting_for_import`), and once a language besides the main one is live: from then on a hidden language\'s progress is its `GET /coverage` row. Step `translate` is done when nothing counted as content is missing or a draft in the language being set up (items left untranslated on purpose are settled), and its text shows the progress ("1 of 38 items is translated into English."); `setup.translate_by_hand` only changes its text and action. Step `switcher` is done when `GET /switcher/placements` answers `placed: true` (a switcher stored on the site, or asked for by a front-end page within the last 30 days) or `setup.switcher_placed` is set; a switcher that was only seen on a page gives the text "On your site." and no action, because nothing stored could be changed. `done` is true when every language is live and steps `translate` and `switcher` are done; adding a language opens it again with `add_language` and `switcher` done. The `current` step is the first that is not done; `available` says whether a step\'s action can be used now: the current step, and `switcher` and `go_live` from the first page or post published in the language, so a partly translated language can go live on purpose.',
						'required'    => array( 'done', 'steps' ),
						'properties'  => array(
							'done'  => array( 'type' => 'boolean' ),
							'steps' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'required'   => array( 'id', 'done', 'current', 'available', 'title', 'text', 'action', 'secondary', 'link' ),
									'properties' => array(
										'id'        => array(
											'type' => 'string',
											'enum' => array( 'add_language', 'translate', 'switcher', 'go_live' ),
										),
										'done'      => array( 'type' => 'boolean' ),
										'current'   => array( 'type' => 'boolean' ),
										'available' => array( 'type' => 'boolean' ),
										'title'     => array( 'type' => 'string' ),
										'text'      => array( 'type' => 'string' ),
										'action'    => $nullable,
										'secondary' => $nullable,
										'link'      => $nullable,
									),
								),
							),
						),
					),
					'attention'    => array(
						'type'        => 'array',
						'maxItems'    => 8,
						'description' => 'At most eight things that need a person, real problems first, in this order: WordPress\'s scheduled tasks off with background work overdue (`scheduled_tasks_off`, only for callers with `sitechorus_manage`, when `site.scheduled_tasks.stalled` is true; it comes first because it explains other rows, such as an update that waits or a run that does not move; its `action` "How to add a server cron job" links to the documentation, `api` null, and it has no `secondary`), automatic updates that stopped in the last seven days (`auto_update_stopped`: the person they ran for may no longer start runs, so they were turned off) or could not run (`auto_update_blocked`, per source and edition, naming and counting only pages you may read, until each of those translations is up to date: the source was not ready, credits were missing or the run would have gone over the monthly cap, with the next step as `action` and "Update them" ("Update it" for one page, "Update the first 500" for more than one run takes), which opens the Translate dialog with those pages, as `secondary`; or with "Update them" as the only action when the source does not answer and SiteChorus tries again by itself, from the second failed try on, when it did not answer for a day and nothing tries again, or when what stopped them then no longer holds), then automatic translations of new pages and posts that stopped in the last seven days (`auto_translate_stopped`, per edition: the person it ran for may no longer start runs, so the edition\'s `auto_translate_new` turned itself off; its `action` "Edit English" is the language\'s page, `PATCH /editions/{id}`) or could not run (`auto_translate_blocked`, per source and edition, for the same causes and with the same actions as `auto_update_blocked`, here "Translate them" ("Translate it" for one, "Translate the first 500" for more than one run takes), until each of those new pages and posts has a version in the edition, is left untranslated there or is gone), runs of the last seven days that stopped or have failed items that are not settled (`run_stopped`, `run_failed_items`; at most ten, newest first; a failed item is settled once a later run translated it or its page and language are in order now, such as a translation marked as up to date, so a run\'s row goes once its items are in order; its `secondary` "Dismiss", `POST /jobs/{id}/dismiss`, removes the row for everyone, while the run and Retry stay), open decisions per translation (`decision`, at most eight), running runs that are paused because their source is down (`run_paused`, one per source, the source with the newest paused run first, for callers who may translate. With one run: "A run into English is paused: UnSpar cannot translate right now. It goes on by itself when UnSpar works again.", whose `action` "Open the run" is `GET /jobs/{id}`, whose `paused` says when it tries again. With several: "3 runs are paused: UnSpar cannot translate right now. They go on by themselves when UnSpar works again.", whose `action` "Open Jobs" is `GET /jobs?status=running`; `edition` is the language when all the runs go into one, null otherwise. It has no `secondary`, and the row goes once the runs go on, end or are stopped), outdated translations per edition (`outdated`), languages whose translation notes, glossary entries or market details changed since their pages were translated (`notes_changed`, per edition, the main one included, for callers who may translate, recorded when a saved change of `translation_notes` or `glossary` changes the lines or glossary entries the edition\'s sources get for a pair of languages, or a change of a language\'s market details changes the lines its sources get (the main language only when pages were translated into it, as for its notes), and the edition has translations with a baseline; its sentence opens with what changed and on which day, such as "The glossary for German changed on 23 December." (a later change before the offer is taken adds its own and the day moves: "The translation notes and the glossary for German changed on 24 December."; an offer recorded before SiteChorus kept what changed says "What SiteChorus tells German\'s translation sources changed on 23 December: its translation notes, glossary or market details."), counts the translations with a baseline whose originals are published and in a language whose pair changed, and ends with the words of the run "Translate again" starts and, once UnSpar reported a rate, the credits that rate gives, all read locally: "About 1,200 words.", or "Up to about 1,200 words." when some of those translations have parts edited by hand, which translating again keeps (one request counts words for about two seconds; while some originals are not counted yet, the words are an estimate, which always says "About" and names no credits); its `action` "Translate again" opens the Translate dialog with `{ filter: { edition, status: "any", source_edition } }` and `again: true`, `POST /jobs`, or above the 500 items one run takes the Translations screen with the same filter, `GET /content` (the main edition, which has no column there, always opens the dialog); its `secondary` "Not now", `POST /editions/{id}/dismiss-offer`, removes the row for everyone; the row also goes once a run that translates the edition again starts, or when the edition is deleted), a hidden edition with everything published (`ready_to_launch`: no draft, nothing missing; the Overview shows it as the hidden language\'s card instead), one row for missing language files (`language_files`, only for callers who may install languages), and last page and post translations not checked yet, one row per edition (`not_checked`; Not checked yet only ever holds page and post translations, since a term translation is `up_to_date` once it exists: "136 German translations came from Polylang and are not checked yet." after an import from Polylang; its `action` "Check them" lists them, its `secondary` "Mark all as up to date" marks them through `POST /content/{kind}/{id}/mark-up-to-date`, also `wp sitechorus mark-up-to-date --all-not-checked --edition=<id>`; the Overview shows them as one row for every language). The list is cut to eight rows only once it is in this order, so a `not_checked` row never pushes a real problem out.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'kind', 'sentence', 'object', 'edition', 'action' ),
							'properties' => array(
								'kind'      => array(
									'type' => 'string',
									'enum' => array( 'scheduled_tasks_off', 'decision', 'outdated', 'not_checked', 'run_stopped', 'run_failed_items', 'run_paused', 'auto_update_blocked', 'auto_update_stopped', 'auto_translate_blocked', 'auto_translate_stopped', 'notes_changed', 'ready_to_launch', 'language_files' ),
								),
								'sentence'  => array( 'type' => 'string' ),
								'object'    => $object,
								'edition'   => $edition,
								'action'    => $ref,
								'secondary' => $nullable,
							),
						),
					),
					'running_jobs' => array(
						'type'        => 'array',
						'description' => 'Runs that are running or queued, as `GET /jobs` shows them (at most five).',
						'items'       => array( '$ref' => '#/components/schemas/Job' ),
					),
					'warnings'     => array(
						'type'        => 'array',
						'description' => 'At most one of each kind, the market gaps aside. `plain_permalinks`: languages cannot have readable addresses. `not_public`: WordPress asks search engines not to index the site ("Discourage search engines"), so no page prints language links (hreflang) or `x-default`; `GET /seo/alternates?as_public=true` shows the links a page would carry. `language_files`: names every edition whose WordPress language files are missing in `editions` (display order); its `edition` is that edition when it is the only one, else null, and `action` is null when the caller may not install languages. `waiting_for_import`: Polylang is active and no import from Polylang has finished, so SiteChorus changes nothing visitors receive until the import starts; it is then the only warning, `setup` is null and `attention` is empty, and its `action` (null for callers who may not manage SiteChorus) is the import, `POST /imports/polylang`. The market gaps follow, for callers with `sitechorus_manage` only and for the editions they may see; each `action` leads to the place that settles it, with that route as `api`. `market_currency_unusual`: one per edition with market details whose currency in use, its own or the one it takes from an edition further down its fallback chain (as visitors get the chain once it is live; a hidden edition in between lends nothing), is not the usual currency of its country; the sentence names the currency, where it comes from and the country\'s usual one ("German (Switzerland) uses German\'s currency, Euro, but Switzerland usually uses Swiss Franc."). Taking other details along the chain is no gap, and an edition that uses no currency, or whose country has no usual currency SiteChorus knows, gets none. Giving the edition the usual currency settles it (`PUT /editions/{id}/market`). `market_pages_no_kinds`: once, when editions show market pages (`content_policy: "market_pages"`) but `market_page_post_types` and `market_page_taxonomies` in `GET /settings` are both empty, so they show none; `editions` names them and `edition` is that edition when it is the only one, else null (`PATCH /settings`). `market_pages_no_source`: one per edition that shows market pages but has no other edition of its base language in its fallback chain, so it shows none; the sentence is its `content_policy_text` (`PATCH /editions/{id}` with another `fallback_edition`).',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'kind', 'sentence', 'edition', 'action' ),
							'properties' => array(
								'kind'     => array(
									'type' => 'string',
									'enum' => array( 'plain_permalinks', 'not_public', 'language_files', 'waiting_for_import', 'market_currency_unusual', 'market_pages_no_kinds', 'market_pages_no_source' ),
								),
								'sentence' => array( 'type' => 'string' ),
								'edition'  => $edition,
								'editions' => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								'action'   => $nullable,
							),
						),
					),
					'site'         => array(
						'type'        => 'object',
						'description' => 'Facts about the site, read from its settings without contacting anything. `main_edition`, `content`, `addresses`, `counting` and `scheduled_tasks` are the facts of the Overview\'s "Your site" card. `content` counts the originals and unlinked objects of every edition, site parts left out; `counting.done` is false while SiteChorus still assigns existing content to the main edition after activation, and `counting.assigned` is the number of objects assigned so far. `scheduled_tasks` says whether WordPress\'s scheduled tasks run, which automatic updates, automatic translations of new pages and posts, large runs and cleanups need: `wp_cron` is false when `DISABLE_WP_CRON` is set; `stalled` is true only when WP-Cron is off and the oldest WP-Cron event is more than an hour overdue (nothing runs the scheduled tasks, so add a server cron job); `overdue_since` is that event\'s due time while `stalled`, else null. `auto_translate_new` says for each edition besides the main one whether new pages and posts are translated into it by themselves, as `auto_translate_new` in `GET /editions` does. Reported for every caller, also while SiteChorus waits for the import from Polylang.',
						'required'    => array( 'main_edition', 'content', 'addresses', 'counting', 'scheduled_tasks', 'auto_translate_new' ),
						'properties'  => array(
							'main_edition'       => array(
								'type'       => 'object',
								'required'   => array( 'id', 'name', 'language_files' ),
								'properties' => array(
									'id'             => array( 'type' => 'string' ),
									'name'           => array( 'type' => 'string' ),
									'language_files' => array(
										'type' => 'string',
										'enum' => array( 'installed', 'missing', 'built_in' ),
									),
								),
							),
							'content'            => array(
								'type'       => 'object',
								'required'   => array( 'posts', 'terms', 'words', 'sentence' ),
								'properties' => array(
									'posts'    => array( 'type' => 'integer' ),
									'terms'    => array( 'type' => 'integer' ),
									'words'    => array( 'type' => 'integer' ),
									'sentence' => array( 'type' => 'string' ),
								),
							),
							'addresses'          => array(
								'type'       => 'object',
								'required'   => array( 'readable', 'sentence' ),
								'properties' => array(
									'readable' => array( 'type' => 'boolean' ),
									'sentence' => array( 'type' => 'string' ),
								),
							),
							'counting'           => array(
								'type'       => 'object',
								'required'   => array( 'done', 'assigned' ),
								'properties' => array(
									'done'     => array( 'type' => 'boolean' ),
									'assigned' => array( 'type' => 'integer' ),
								),
							),
							'scheduled_tasks'    => array(
								'type'       => 'object',
								'required'   => array( 'wp_cron', 'stalled', 'overdue_since', 'sentence' ),
								'properties' => array(
									'wp_cron'       => array( 'type' => 'boolean' ),
									'stalled'       => array( 'type' => 'boolean' ),
									'overdue_since' => array(
										'type'   => array( 'string', 'null' ),
										'format' => 'date-time',
									),
									'sentence'      => array( 'type' => 'string' ),
								),
							),
							'auto_translate_new' => array(
								'type'        => 'array',
								'description' => 'One entry per edition besides the main one, in display order (hidden editions only for callers who may see them): whether new pages and posts of the main language are translated into it by themselves a few minutes after they are published (`on`), with which source (`source`, null when off), and the same `sentence` as `auto_translate_new.sentence` in `GET /editions`, such as "New pages and posts in German are translated into English with UnSpar a few minutes after they are published." When it is on, publishing a page or post of the main language starts such a run a few minutes later; `GET /jobs` lists it with `by.automatic: "new"`.',
								'items'       => array(
									'type'       => 'object',
									'required'   => array( 'edition', 'on', 'source', 'sentence' ),
									'properties' => array(
										'edition'  => array( 'type' => 'string' ),
										'on'       => array( 'type' => 'boolean' ),
										'source'   => array( 'type' => array( 'string', 'null' ) ),
										'sentence' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'stats'        => array(
						'type'        => 'object',
						'description' => '`words_this_month`: words translation runs translated this calendar month (UTC), counted as a run\'s Activity line counts them: the words of its items that are done, kept for a decision (written, with a part left to a person) or pending updates (translated, waiting to be applied), by when each item last changed. Failed, skipped and stopped items count nothing. `runs_this_week`: runs started in the last seven days. `editions_live` of `editions_total`.',
						'required'    => array( 'words_this_month', 'runs_this_week', 'editions_live', 'editions_total' ),
						'properties'  => array(
							'words_this_month' => array( 'type' => 'integer' ),
							'runs_this_week'   => array( 'type' => 'integer' ),
							'editions_live'    => array( 'type' => 'integer' ),
							'editions_total'   => array( 'type' => 'integer' ),
						),
					),
				),
			),
		);
	}
}
