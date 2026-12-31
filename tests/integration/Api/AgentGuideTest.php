<?php
/**
 * What the site tells agents about itself: the guide, discovery's links,
 * one source, and answers that say what a change means for later.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Admin\Labels;
use SiteChorus\Api\Guide;
use SiteChorus\Api\RestApi;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\JobsTestCase;
use WP_REST_Request;
use WP_REST_Response;

final class AgentGuideTest extends JobsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'fr', 'French', false, array( 'native_name' => 'Français' ) );
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => Edition::UPDATE_DRAFT ) );
		delete_transient( Guide::CACHE_PREFIX . 'public' );
		delete_transient( Guide::CACHE_PREFIX . 'member' );
	}

	public function test_the_guide_explains_the_site_to_anonymous_callers_without_hidden_languages_or_secrets(): void {
		$token = $this->data(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Deploy script',
					'scopes' => array( 'read' ),
				)
			)
		)['token'];
		$admin = wp_get_current_user();

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );

		$response = $this->api( 'GET', '/guide' );
		$guide    = $this->markdown( $response );
		$site     = untrailingslashit( (string) get_option( 'home' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'text/markdown; charset=utf-8', $response->get_headers()['Content-Type'] );

		// The site, its languages and the login command with its address.
		$this->assertStringContainsString( '# SiteChorus on ' . get_bloginfo( 'name' ), $guide );
		$this->assertStringContainsString( 'The main language is English (`en`).', $guide );
		$homes = array_column( $this->data( $this->api( 'GET', '/' ) )['editions'], 'url', 'id' );
		$this->assertStringContainsString( '| `de` | German | live | ' . $homes['de'] . ' |', $guide );
		$this->assertStringContainsString( '    sitechorus login ' . $site, $guide );
		$this->assertStringContainsString( rest_url( 'sitechorus/v1' ), $guide );

		// The sources and whether they are ready.
		$this->assertStringContainsString( '| `agent` | Coding agent | yes | no |', $guide );
		$this->assertStringContainsString( '| `wordpress-ai` | WordPress AI | not checked yet (`not_checked`) | yes |', $guide );

		// The words agents meet, and what the API's states mean.
		foreach ( array( '**Language** (`edition`', '**Original**', '**Part** (`segment`)', '**Up to date** (`up_to_date`)', '**Outdated** (`outdated`)', '**Draft** (`draft`)', '**Missing** (`missing`)', '**Not checked yet** (`unknown_baseline`)', '**Translated** means published' ) as $word ) {
			$this->assertStringContainsString( $word, $guide );
		}

		// What agents guessed before: update rules, waiting updates, locks and marking as up to date.
		$this->assertStringNotContainsString( 'never changes a translation by itself', $guide );
		$this->assertStringContainsString( 'by themselves when their source has automatic updates on', $guide );
		$this->assertStringContainsString( 'Log in and read `GET /sources` (`auto_update.on`) to see which do.', $guide, 'Anonymous callers do not see the sources\' settings.' );
		foreach ( Edition::UPDATE_RULES as $rule ) {
			$this->assertStringContainsString( '`' . $rule . '`, "' . Labels::update_rule( $rule ) . '": ' . Labels::update_rule_text( $rule ), $guide );
		}
		$this->assertStringContainsString( '`pending_update: null` means that no update is waiting right now. It does not mean that no run ever translated the page', $guide );
		$this->assertStringContainsString( 'The part stays locked, so the next change of the original raises a new decision.', $guide );
		$this->assertStringContainsString( 'when the original changes later, the translation shows as outdated again', $guide );
		$this->assertStringContainsString( 'Decisions belong to the person.', $guide );
		$this->assertStringContainsString( '`GET /content?search=<words>`', $guide );
		$this->assertStringContainsString( '`DELETE /connections/{id}` disconnects a tool or revokes a token', $guide );

		// The three workflows with this site's language IDs filled in.
		$this->assertStringContainsString( '## 1. Translate it yourself', $guide );
		$this->assertStringContainsString( '## 2. Run a translation source', $guide );
		$this->assertStringContainsString( '## 3. Keep the site up to date', $guide );
		$this->assertStringContainsString( '`sitechorus segments get <id> --edition de --json`', $guide );
		$this->assertStringContainsString( '`sitechorus translate --edition de --status missing --source wordpress-ai --dry-run --json`', $guide );

		// Nothing an anonymous caller may not see.
		$this->assertStringNotContainsString( 'French', $guide );
		$this->assertStringNotContainsString( '`fr`', $guide );
		$this->assertStringNotContainsString( 'edition=fr', $guide );
		$this->assertStringNotContainsString( 'Update rule (`update_rule`)', $guide, 'The languages\' settings are for logged-in callers.' );
		$this->assertStringNotContainsString( $token, $guide );
		$this->assertStringNotContainsString( 'sc_pat_', $guide );
		$this->assertStringNotContainsString( 'Deploy script', $guide );
		$this->assertStringNotContainsString( $admin->user_login, $guide );
		$this->assertStringNotContainsString( $admin->user_email, $guide );
		$this->assertSame( array(), HttpRecorder::urls(), 'The guide never contacts a provider.' );
	}

	public function test_both_guides_define_what_agents_meet_the_same_way(): void {
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );
		$site   = untrailingslashit( (string) get_option( 'home' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			$expected = array(
				// What a baseline records, and that a missing one compares nothing.
				'**Baseline** (`baseline` in `GET /content/post/{id}/sync`)',
				'when it was made from it, updated, or marked as up to date',
				'`created_at` (when), `source` (what wrote it), `by.user` (who) and `by.channel` (from where: `admin`, `cli`, `api`, `system` or `automatic`)',
				'`source` is `manual` for a copy, a person\'s own text saved in wp-admin, "Mark as up to date", or a decision settled with `keep` or `text`; `agent` for any other parts sent through the segments routes; or the ID of the source whose run wrote it, such as `wordpress-ai` or `unspar`.',
				'It does not say who first made the translation: that is `origin` in `GET /content/{kind}/{id}` (`human`, `agent`, `machine:<source>` or `imported`).',
				'**`baseline: null`** means that SiteChorus has no such record. Then `change_set` is empty and `diff` is null because there is nothing to compare against, not because the texts match.',
				'(no **Baseline**, so `baseline` is null and nothing is compared)',
				// What the counts count.
				'What the counts count: `GET /coverage` counts the published originals of the post types and taxonomies in its `counted`',
				'(`kind: "post"`) and for categories and tags (`kind: "term"`)',
				'the launch facts give pages and posts (`posts`) and categories and tags (`terms`) apart',
				'an item left untranslated on purpose as `left_untranslated`, and a page a market language shows as a market page as `market_pages`, none of them as translated or missing',
				'`GET /content` lists them, so its counts can be larger',
				'Adding the rows of one language together loses the split',
				// What a mark leaves in the original's language, shown before the mark.
				'Both answers, the dry run\'s too, count in `same_as_original` the parts that still have the original\'s text, with up to 20 of them: show them to the person before the mark.',
				// The copy of everything, which an agent saves instead of reading it whole.
				'- A full copy of what SiteChorus knows, as one JSON document: `GET /export` (`sitechorus export --out <file>`; it needs `manage`).',
				'and no keys, tokens or people. It changes nothing. Save it to a file and search there',
				// The login, as the CLI's skill file has it.
				'    sitechorus login ' . $site . ' --no-browser',
				'Give the person both, ask them to open the link, check that the code matches and approve the login in wp-admin, and keep the command running until it finishes.',
				'ask the person to run `sitechorus login ' . $site . '` in their own terminal instead',
				'The login asks for the scopes `read`, `write` and `translate`. A task that needs `manage` logs in with `sitechorus login ' . $site . ' --no-browser --scope read,write,translate,manage` from the start. Never ask for a password or a token.',
				'A login never does more than the person\'s WordPress role allows.',
				// Costs and caps.
				'**Costs money** means that the source spends money when it translates.',
				'**UnSpar** charges credits to the team\'s account and states the cost in its estimate',
				'The provider bills that account at its own prices, outside SiteChorus, so SiteChorus does not know the price: estimates and runs count words, and `cost` is null. Tell the person the words and that their provider bills them, and do not estimate a price.',
				'`cap` is the monthly cap a person set, or null when none is set, so no cap limits the runs; `remaining` is null then as well.',
				// Launching and hiding.
				'**Launching a language** (`POST /editions/{id}/launch`) makes it visible at its address, in the language links and the sitemap, and in the language switcher wherever the site shows one',
				'**Hiding a language** (`POST /editions/{id}/hide`) gives visitors a 404 on its pages',
				'search engines drop its pages over time',
				'Hiding is not a harmless undo of launching.',
				'**Telling search engines.** While `indexnow.enabled` is true in `GET /settings`, SiteChorus tells the search engines that use IndexNow',
				// Theme and plugin texts.
				'## Theme and plugin texts',
				'Scan first: `POST /strings/scan` (`sitechorus strings scan`; it needs `manage`).',
				'`GET /strings/scan` answers its `status` (`never`, `queued`, `running` or `done`) until it is `done`',
				'`shown_to_visitors`: whether visitors see the text on the site\'s pages, as the last scan decided.',
				'`PUT /strings/{id}/translations/de`',
				'after showing the person the texts',
				// The new parts of answers.
				'Some successful answers carry a `next_step` too, with the same fields but no `docs`: parts that leave a new translation as a draft, a copy that is not published, an empty list of theme and plugin texts, and a new menu version whose texts are still the main menu\'s. Tell the person before you follow it.',
				'(`members`, `assignments`) carry `type` and `title`, a move that leaves its translations names the member that stays in its group (`group_member`), and an estimate\'s `left_out` carries `title`',
				'Sending parts, linking, launching, hiding, decisions, marking as up to date, changing settings, saving a theme or plugin text and every delete (a language, a link, a menu\'s version, a connection or a tool) answer a `summary` on the real call too',
				'the answer\'s `next_step` says so, and sending the same parts again with that status publishes a draft.',
			);

			foreach ( $expected as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}

			foreach ( \SiteChorus\Api\Scope::cases() as $scope ) {
				$this->assertStringContainsString( '- `' . $scope->value . '` ' . lcfirst( $scope->description() ), $guide, $variant . ': one sentence per scope, as the OpenAPI document has it.' );
			}

			$this->assertStringNotContainsString( 'Ask the person to run this in their own terminal', $guide, $variant );
			$this->assertStringNotContainsString( 'what the translation was made from', $guide, $variant );
		}

		// The new parts are the same on every site and hide nothing more than before.
		$this->assertStringNotContainsString( '`fr`', $public );
		$this->assertStringNotContainsString( 'French', $public );
		$this->assertStringContainsString( '`fr`', $member );
	}

	public function test_both_guides_say_what_agents_still_guessed(): void {
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			$expected = array(
				// Decisions against parts edited by hand.
				'`conflicts` counts only these decisions, so `conflicts: 0` means that no decision is open, not that nothing was edited by hand: `locked: true` in the parts of `GET …/segments` marks every part edited by hand.',
				// How a decision is settled, in the rules and in the update workflow alike.
				'**Decisions belong to the person.** Settle a decision only as the person decides (`POST /content/post/{id}/conflicts`, dry run first). When their own words already decide it, such as "I rewrote that paragraph by hand; keep it", settle it that way after the dry run and tell them what was done. Ask when their words decide nothing, such as "update every outdated page", and never judge the hand edit yourself. The choices:',
				'4. Settle each decision as "Decisions belong to the person" says: when the person\'s own words already decide it, settle it that way after the dry run and tell them what was done; otherwise show it to them and ask (`sitechorus conflicts resolve <id> --edition de --part <key> --keep`, dry run first).',
				// Which sources can take a part.
				'Only a translation source that translates the text itself can take a part: WordPress AI, DeepL or UnSpar, and only while it is ready (`ready` in `GET /sources`). By hand and the coding agent cannot. Name the source with `source` when a person or an agent wrote the translation last. The dry run says whether the take can run, with which source and at what cost, so run it before you tell the person that this choice is not possible.',
				// The switcher only where one is placed, and categories and tags at launch.
				'and in the language switcher wherever the site shows one (`switcher_placed` in the launch facts).',
				'The launch\'s answer says what visitors can see, also of categories and tags without a version (`facts` and `summary`, on the dry run and afterwards).',
				// Every status value.
				'`status` takes `missing`, `outdated`, `draft`, `unknown_baseline` (Not checked yet), `up_to_date`, `left_untranslated`, `market_page` and `any`. `any` lists every original not written in that language, whatever the status of its version there, and the unlinked items written in the language itself. In a language that shows market pages, `market_page` lists the pages shown there as market pages, each with its market address in `url`,',
				// What an estimate counts against coverage.
				'An estimate counts what its selection takes, not what coverage counts. `all` (`sitechorus translate --all`) takes site parts and unpublished originals too, and a filter (such as `--status missing`) leaves both out unless it names a site part type or `include_unpublished`. The estimate\'s `outside_coverage` says how many site parts and unpublished originals it includes and how many of its words they hold. Both count words the same way, so for the same items an estimate\'s `words` and coverage\'s `words_to_translate` match.',
				// The new fields of answers.
				'4. Read the answer: `applied`, `skipped` (locked parts), `rejected` (each with a `code` and a next step) and `summary`, which says what was done, or on a dry run what would be done.',
				'`GET /content/{kind}/{id}` names each language\'s version in `members` by `title`',
				'Name items by their title, never by their address or slug.',
				'- Sending parts, linking, launching, hiding, decisions, marking as up to date, changing settings, saving a theme or plugin text and every delete (a language, a link, a menu\'s version, a connection or a tool) answer a `summary` on the real call too, saying what was done.',
			);

			foreach ( $expected as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}

			// What made agents guess is gone.
			foreach ( array( 'Show them the choice and settle it only as they decide', 'Show the person each decision and settle it as they choose', 'visible at its address, in the language switcher, the language links', '`runnable`' ) as $old ) {
				$this->assertStringNotContainsString( $old, $guide, $variant );
			}
		}

		$this->assertStringNotContainsString( '`fr`', $public, 'The public guide still shows no hidden language.' );
		$this->assertStringNotContainsString( 'French', $public );
		$this->assertStringNotContainsString( 'Update rule (`update_rule`)', $public );
	}

	public function test_both_guides_name_the_context_filter_the_publication_status_of_versions_what_groups_do_and_what_marking_leads_to(): void {
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			foreach ( array(
				// Theme and plugin texts by their context.
				'To find button texts, filter by `context=button`.',
				// Whether each version is published.
				'gives its WordPress status in `post_status` (`publish`, `draft`, `pending`, `private` or `future`; null for terms). Call a version published only when its `post_status` is `publish`.',
				// What deleting a language made of what it moved.
				'Each item of `moved` also says what it is afterwards: its `post_status`, its `role` in its group and the `original` it is now a translation of; the delete\'s `summary` says what visitors of the target language see.',
				// What a translation group does for visitors and search engines.
				'In a group, the language switcher leads from each member to the others where they are published and their language is live, and the language links for search engines (hreflang) do the same for the pages they may index.',
				// What marking a Not checked yet translation leads to, and what a change of the original does before then.
				'Check it side by side, then mark it as up to date: it then counts as up to date, and later runs update it when the original changes. Until then, a change of the original does not mark it as outdated. Marking does not put it into a run that left it out.',
			) as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}
		}
	}

	public function test_both_guides_explain_reused_texts_paused_runs_and_translating_afresh(): void {
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			foreach ( array(
				'To translate a page afresh, move its version to the trash, then translate the page.',
				'the old version is unlinked and stays in the trash.',
				'- **Translations made from another translation** follow that translation (`source_id` names it), not the original',
				'- **Texts of an earlier run** (`reused` in an estimate)',
				'After a change of the notes or the glossary they are translated anew, and UnSpar\'s Economy texts never fill a Standard run (Standard texts may fill an Economy run); `reused: null` means that nothing is reused.',
				'- **Paused runs** (`paused` in `GET /jobs/{id}`)',
				'Its `status` stays `running`, nothing that waits is charged, and `paused` says since when (`since`), when SiteChorus tries again (`next_try_at`) and why in its `sentence`.',
				'`attention` lists paused runs as `run_paused` until they go on, one row per source.',
				'On the site, `wp sitechorus translate --wait` stops waiting at a pause and exits 1; `wp sitechorus jobs show <run>` follows the run.',
				'A run whose `paused` is set waits for its source and goes on by itself.',
				'The answer of `PATCH /settings` already names these languages in its own `notes_changed`, also on a dry run, the main language too when pages were translated into it',
				'The offer\'s "Translate again" selects only those pages, with the filter `source_edition` (the languages of their originals)',
			) as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}
		}
	}

	public function test_both_guides_explain_the_seo_check_and_reports_whose_index_is_still_being_built(): void {
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			foreach ( array(
				'**The SEO check** (`GET /seo/check`, `sitechorus seo check`) says what search engines may get wrong',
				'before the first check `status` is `never` and `findings` is null, which does not mean that nothing is wrong.',
				'send `POST /seo/check`, then read `GET /seo/check` every few seconds until `status` is `done` or `failed`',
				'A `failed` check stopped before it was done; its findings are the check\'s before, and its `next_step` says what to do.',
				'`POST /seo/check` is refused with `sitechorus_seo_check_unavailable`; then only `wp sitechorus seo check --again` on the server checks.',
				'Tell the person about every `error` first, because search engines get that wrong now',
				'a `notice` is good to know and often on purpose',
				'ask before one that launches a language, changes a setting or starts a run',
				'While `index.state` is `building`, there and in `GET /seo/images`, SiteChorus is still reading the pages',
				'Each finding of `GET /seo/check` has one too, with `docs`.',
			) as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}
		}
	}

	public function test_the_guide_follows_the_lines_and_says_how_to_translate_again(): void {
		delete_transient( Guide::CACHE_PREFIX . 'member' );
		$guide = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'and follow `glossary` and `notes.lines`: the English lines every translation source gets for this language',
			'- **Translating again.** A run with `again: true` in `POST /jobs` translates the versions that exist again, every part anew',
			'Check that the answer\'s `operation` is `again`: a site without this field starts a normal run.',
			'`PUT …/segments` writes into an up-to-date part that is not locked.',
			'No run and no agent overwrites them, unless a person translates them again with those parts included (`again: true` with `include_edited: true`, below)',
			'Runs leave it out, and translating it again (`again: true`) skips it with a note',
			'A failed item of a run that translated again (`operation: "again"`) was in order before the run, so only a later run that translates it again settles it.',
			'- **Notes changed** (`notes_changed` in `attention`)',
			'"Not now" (`POST /editions/{id}/dismiss-offer`) removes it for everyone',
		) as $text ) {
			$this->assertStringContainsString( $text, $guide );
		}
	}

	public function test_both_guides_define_decision_results_placements_the_form_of_address_and_content_policies(): void {
		( new EditionService() )->update( Actor::system(), 'de', array( 'content_policy' => 'fallback' ) );
		delete_transient( Guide::CACHE_PREFIX . 'member' );
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		delete_transient( Guide::CACHE_PREFIX . 'public' );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			$expected = array(
				// Where a decision leaves the translation.
				'  - The answer says what happens next (`part_state`, `locked` and `next_change`) and where the translation then stands (`status`, `needs_update` and `conflicts`; for a dry run, as they would be), and its `summary` says both in words.',
				// What the switcher placements list.
				'(`switcher_placed` in the launch facts). `GET /switcher/placements` says where: its `sentences` say which languages\' pages show the switcher. Its `found` lists each saved copy of a template, part or menu that holds the switcher, under the language that owns the copy, not the languages the switcher offers. A language without its own copy shows the main language\'s.',
				'What a live language shows where a page has no version follows its content policy (see Languages).',
				// The form of address.
				'`notes.form_of_address` is the language\'s form of address: `formal` or `informal` as the site asks, or `default` when the site has chosen none (`notes.form_of_address_text` says it in a sentence). With `default`, use the form the language\'s published pages already use, or the usual one for the kind of text when there are none, and keep it the same throughout. Tell the person that you chose it: it is not the site\'s setting. Settings → General, Translation notes, sets one.',
				// The content policies, with what visitors see.
				'Where a page has no version in a language, the language\'s content policy decides what its visitors see (`content_policy`, with its sentence in `content_policy_text` of `GET /editions`):',
				'- `hide`, "Leave it out": the language\'s lists and menus show only its own pages, posts, categories and tags, and its home shows its own latest posts when the home page has no version. A live language with nothing published shows its visitors empty lists.',
				'- `fallback`, "Show the original, hidden from search engines": where its own version is missing, the language\'s lists of pages and posts show the version in its fallback language (`fallback_edition`), or else in the main language, and its menus link to that version, also for categories and tags. Its lists of categories and tags leave out those without a version. A home page or posts page without a version is shown in place, with a notice. Search engines are asked not to index the language\'s pages that show only content of other languages.',
				'- `market_pages`, "Show the original as a market page" (only for a language with market details, `market` in `GET /editions`): where its own version is missing, the language shows the chosen kinds of pages (`market_page_post_types` in `GET /settings`) of the nearest language of its fallback chain that shares its base language, at its own address and with its own details: market pages, which search engines index there. So are the archives of the chosen categories, tags and other terms (`market_page_taxonomies`), as long as they list something there. Other pages, posts and archives stay at their own address; `market_reason` in `GET /content` says why one is not shown.',
				'- Under every policy, the switcher links the language\'s home from a page that has no version in it, unless the switcher\'s `missing` option says to grey the entry out or leave it out. The language\'s address of a page that exists only in another language leads to that page.',
				// Every delete says what it did.
				'- Sending parts, linking, launching, hiding, decisions, marking as up to date, changing settings, saving a theme or plugin text and every delete (a language, a link, a menu\'s version, a connection or a tool) answer a `summary` on the real call too, saying what was done.',
			);

			foreach ( $expected as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}

			$this->assertStringNotContainsString( '`GET /switcher/placements` says where)', $guide, $variant );
			$this->assertStringNotContainsString( 'and follow `glossary` and `notes`.' . "\n", $guide, $variant );
		}

		// Each language's policy only for callers who may see the settings.
		$homes = array_column( $this->data( $this->api( 'GET', '/' ) )['editions'], 'url', 'id' );
		$this->assertStringContainsString( '| ID | Language | State | Home | Update rule (`update_rule`) | Where a page has no version (`content_policy`) |', $member );
		$this->assertStringContainsString( '| `de` | German | live | ' . $homes['de'] . ' | Save updates as drafts (`draft`) | Show the original, hidden from search engines (`fallback`) |', $member );
		$this->assertStringContainsString( '| (main language) | (main language) |', $member );
		$this->assertStringContainsString( '| Publish updates (`publish`) | Leave it out (`hide`) |', $member, 'Hidden French with the default policy.' );
		$this->assertStringContainsString( '| `de` | German | live | ' . $homes['de'] . " |\n", $public );
		$this->assertStringNotContainsString( 'Where a page has no version (`content_policy`)', $public );
		$this->assertStringNotContainsString( '(`fallback`) |', $public, 'The public guide shows no language\'s content policy.' );
		$this->assertStringNotContainsString( '`fr`', $public );
		$this->assertStringNotContainsString( 'Update rule (`update_rule`)', $public );
	}

	public function test_both_guides_explain_the_words_in_addresses_and_what_each_translates(): void {
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			foreach ( array(
				'`front`, the fixed words at the start of the permalink structure (`thema` of `/thema/%postname%/`, several segments allowed)',
				'`bases_main` in `GET /settings` lists the main language\'s words that each key translates, in the shape of `bases_previous`',
				'pages and search never carry it. A changed word moves every address with it, and old addresses answer one 301, so run the change as a dry run first and tell the person.',
			) as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}
		}
	}

	public function test_both_guides_explain_menus_and_their_texts_next_to_the_theme_and_plugin_texts(): void {
		$member = $this->markdown( $this->api( 'GET', '/guide' ) );

		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( array(
			'member' => $member,
			'public' => $public,
		) as $variant => $guide ) {
			$this->assertMatchesRegularExpression( '/\n## Menus\n\n(- [^\n]+\n){4}\n## Theme and plugin texts\n/', $guide, $variant . ': a short section right before the theme and plugin texts.' );

			foreach ( array(
				// The menus and their versions.
				'- `GET /menus` (`sitechorus menus list --json`) lists the classic menus: each main menu with its version in every other language (`versions`), and each version with its language (`edition`) and its main menu (`of`).',
				'- `POST /menus/{id}/translations` with `{ "edition": "de" }` makes a main menu\'s version (`sitechorus menus translate <id> --edition de --dry-run --json` first).',
				// The texts still the same as in the main menu.
				'- `untranslated` in `GET /menus` lists a version\'s texts that are still the same as in the main menu: labels (`title`), descriptions (`description`) and title attributes (`attr_title`), each with its `item`. A text that is the same in both languages, such as "FAQ", stays listed.',
				'Making a version lists them in `items.untranslated` (on a dry run with the main menu\'s item IDs), and its `next_step` says so.',
				// Setting them, through the API or the command.
				'- Set them with `PUT /menus/{id}/texts/de` and `{ "items": [ { "item": 812, "title": "…" } ] }`, or with `sitechorus menus texts set <id> --edition de --set 812.title=<text>` (one `--set` per text, `<text>` replaced by the text), at most 200 items at a time, dry run first, after showing the person the texts.',
				'A field you leave out stays as it is, and an empty `title` makes the item of a page show the page\'s title.',
			) as $text ) {
				$this->assertStringContainsString( $text, $guide, $variant );
			}
		}

		$this->assertStringNotContainsString( '`fr`', $public, 'The public guide still shows no hidden language.' );
	}

	public function test_logged_in_callers_who_may_see_hidden_languages_get_them_with_each_update_rule(): void {
		$guide = $this->markdown( $this->api( 'GET', '/guide' ) );
		$homes = array_column( $this->data( $this->api( 'GET', '/' ) )['editions'], 'url', 'id' );

		$this->assertStringContainsString( 'lists hidden languages too', $guide );
		$this->assertStringContainsString( '| `fr` | French (Français) | hidden | ' . $homes['fr'] . ' | Publish updates (`publish`) |', $guide );
		$this->assertStringContainsString( '| `de` | German | live | ' . $homes['de'] . ' | Save updates as drafts (`draft`) |', $guide );
		$this->assertStringContainsString( '| `en` | English | live, main | ' . $homes['en'] . ' | (main language) |', $guide );
		$this->assertStringContainsString( 'segments get <id> --edition de --json', $guide, 'Examples use a live language first.' );

		// A subscriber with a login sees what anonymous callers see.
		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertStringNotContainsString( '`fr`', $this->markdown( $this->api( 'GET', '/guide' ) ) );

		// A person who translates sees them.
		$this->login_with_application_password( $this->translator() );
		$this->assertStringContainsString( '`fr`', $this->markdown( $this->api( 'GET', '/guide' ) ) );
	}

	public function test_the_guide_says_per_source_whether_it_updates_translations_by_itself(): void {
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) )->get_status() );

		$guide = $this->markdown( $this->api( 'GET', '/guide' ) );

		$this->assertStringContainsString( 'UnSpar (`unspar`) updates the translations it made by itself a few minutes after an original changes', $guide );
		$this->assertStringContainsString( 'WordPress AI (`wordpress-ai`) does not update translations by itself.', $guide );
		$this->assertStringContainsString( 'By hand and the coding agent never update a translation by themselves.', $guide );
		$this->assertStringNotContainsString( 'never changes a translation by itself', $guide );
		$this->assertStringContainsString( 'An update that needs no new text costs nothing and needs none. Automatic updates and automatic translations of new pages and posts need none either: turning them on approved them', $guide );
		$this->assertStringContainsString( 'shows the stored estimate (`status: "estimated"`, only to you) with the request to send in `confirm.body`', $guide );
	}

	public function test_the_guide_is_cached_for_a_minute_per_visibility(): void {
		$first = $this->markdown( $this->api( 'GET', '/guide' ) );
		$this->assertSame( $first, get_transient( Guide::CACHE_PREFIX . 'member' ) );
		$this->assertFalse( get_transient( Guide::CACHE_PREFIX . 'public' ) );
		$this->assertEqualsWithDelta( time() + Guide::CACHE_SECONDS, (int) get_option( '_transient_timeout_' . Guide::CACHE_PREFIX . 'member' ), 2 );

		// A change within the minute shows after it.
		( new EditionService() )->update( Actor::system(), 'fr', array( 'name' => 'Francais' ) );
		$this->assertSame( $first, $this->markdown( $this->api( 'GET', '/guide' ) ) );
		delete_transient( Guide::CACHE_PREFIX . 'member' );
		$this->assertStringContainsString( '| `fr` | Francais (Français) |', $this->markdown( $this->api( 'GET', '/guide' ) ) );

		// The anonymous variant is its own.
		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$public = $this->markdown( $this->api( 'GET', '/guide' ) );
		$this->assertStringNotContainsString( '`fr`', $public );
		$this->assertSame( $public, get_transient( Guide::CACHE_PREFIX . 'public' ) );
	}

	public function test_the_guide_is_sent_as_markdown_text(): void {
		$response = new WP_REST_Response( "# Guide\n", 200, array( 'Content-Type' => 'text/markdown; charset=utf-8' ) );

		ob_start();
		$served = RestApi::serve_text( false, $response, new WP_REST_Request( 'GET', '/sitechorus/v1/guide' ) );
		$this->assertTrue( $served );
		$this->assertSame( "# Guide\n", ob_get_clean() );

		// JSON answers, errors and other namespaces are left to WordPress.
		$this->assertFalse( RestApi::serve_text( false, new WP_REST_Response( array( 'name' => 'x' ) ), new WP_REST_Request( 'GET', '/sitechorus/v1/' ) ) );
		$this->assertFalse( RestApi::serve_text( false, new WP_REST_Response( 'x', 404, array( 'Content-Type' => 'text/markdown' ) ), new WP_REST_Request( 'GET', '/sitechorus/v1/guide' ) ) );
		$this->assertFalse( RestApi::serve_text( false, $response, new WP_REST_Request( 'GET', '/wp/v2/posts' ) ) );

		ob_start();
		$this->assertTrue( RestApi::serve_text( false, $response, new WP_REST_Request( 'HEAD', '/sitechorus/v1/guide' ) ) );
		$this->assertSame( '', ob_get_clean(), 'HEAD sends no body.' );
	}

	public function test_discovery_links_the_guide_and_the_docs_and_names_the_login_command(): void {
		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );

		$discovery = $this->data( $this->api( 'GET', '/' ) );

		$this->assertSame( rest_url( 'sitechorus/v1/guide' ), $discovery['api']['guide'] );
		$this->assertSame( 'https://www.sitechorus.com/docs/api/', $discovery['api']['docs'] );
		$this->assertSame( 'sitechorus login ' . $discovery['url'], $discovery['authentication']['login_hint'] );
		$this->assertSame( untrailingslashit( (string) get_option( 'home' ) ), $discovery['url'] );
		$this->assertArrayNotHasKey( 'update_rule', $discovery['editions'][0], 'The guide explains update rules; discovery does not carry them.' );
	}

	public function test_one_source_reads_as_in_the_list_without_contacting_a_provider(): void {
		$items = $this->data( $this->api( 'GET', '/sources' ) )['items'];

		$this->assertSame( array( 'manual', 'agent', 'wordpress-ai', 'deepl', 'unspar' ), array_column( $items, 'id' ) );
		foreach ( $items as $item ) {
			$this->assertSame( $item, $this->data( $this->api( 'GET', '/sources/' . $item['id'] ) ) );
		}

		$error = $this->assert_error( $this->api( 'GET', '/sources/babelfish' ), 404, 'sitechorus_source_not_found' );
		$this->assertSame( array( 'manual', 'agent', 'wordpress-ai', 'deepl', 'unspar' ), $error['data']['details']['available'] );
		$this->assertSame( 'sitechorus sources list', $error['data']['next_step']['cli'] );

		$this->assertSame( 0, $this->ai->checks, 'Reading a source never runs the provider check.' );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( array(), HttpRecorder::urls() );

		// Scope and capability as for the list.
		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_error( $this->api( 'GET', '/sources/wordpress-ai' ), 403, 'sitechorus_forbidden' );
		$this->login_with_application_password( $this->translator() );
		$this->assertSame( 'wordpress-ai', $this->data( $this->api( 'GET', '/sources/wordpress-ai' ) )['id'] );
		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$this->assert_error( $this->api( 'GET', '/sources/wordpress-ai' ), 401, 'sitechorus_authentication_required' );
	}

	public function test_editions_say_what_their_update_rule_does(): void {
		$list  = array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], null, 'id' );
		$scope = 'This rule is only for translation sources. Parts you send yourself, such as with sitechorus segments apply, and edits by hand are saved right away.';

		$this->assertSame( $scope, Labels::update_rule_scope() );
		$this->assertSame( Labels::update_rule_text( Edition::UPDATE_PUBLISH ) . ' ' . $scope, $list['en']['update_rule_text'] );
		$this->assertSame( Labels::update_rule_text( Edition::UPDATE_DRAFT ) . ' ' . $scope, $list['de']['update_rule_text'] );
		$this->assertSame( Labels::update_rule_text( Edition::UPDATE_DRAFT ) . ' ' . $scope, $this->data( $this->api( 'GET', '/editions/de' ) )['update_rule_text'] );

		$changed = $this->data( $this->api( 'PATCH', '/editions/fr', array(), array( 'update_rule' => Edition::UPDATE_FLAG_ONLY ) ) );
		$this->assertSame( Labels::update_rule_text( Edition::UPDATE_FLAG_ONLY ) . ' ' . $scope, $changed['edition']['update_rule_text'] );
		$this->assertSame( Labels::update_rule_text( Edition::UPDATE_PUBLISH ) . ' ' . $scope, $changed['before']['update_rule_text'] );
		$this->assertStringStartsWith( 'Translation sources do not update pages in this language.', $changed['edition']['update_rule_text'] );

		// The rule's own sentences, the guide's list of rules and the Languages screen do not repeat it: the guide says it in its own line.
		$guide = $this->markdown( $this->api( 'GET', '/guide' ) );

		foreach ( Edition::UPDATE_RULES as $rule ) {
			$this->assertStringNotContainsString( $scope, Labels::update_rule_text( $rule ) );
		}

		$this->assertStringNotContainsString( $scope, $guide );

		$this->assert_error( $this->api( 'PATCH', '/editions/fr', array(), array( 'update_rule_text' => 'x' ) ), 400, 'sitechorus_unknown_field' );
	}

	public function test_settling_a_decision_says_whether_the_part_stays_locked_and_what_the_next_change_does(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit_parts(
			$target,
			array(
				'blocks/2/0/li' => 'Eine Gießkanne mit langem Hals',
				'blocks/2/2/li' => 'Viel Geduld',
				'blocks/4/1/p'  => 'Deine Tomaten danken es dir.',
			)
		);
		$this->edit(
			$source,
			array(
				'A watering can with a long spout' => 'A watering can with a very long spout',
				'Patience'                         => 'Lots of patience',
				"\n\n<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->" => '',
			)
		);
		$this->assertSame( array( 'blocks/2/0/li', 'blocks/2/2/li', 'removed/blocks/4/1/p' ), array_column( $this->sync_report( $source )['conflicts'], 'key' ) );

		$locked = 'The part stays locked as edited by hand, so no update replaces it. When the original changes this part again, it needs a decision again.';
		$settle = fn ( string $key, string $resolution, array $more = array(), bool $dry_run = false ): WP_REST_Response => $this->api(
			'POST',
			"/content/post/{$source}/conflicts",
			$dry_run ? array( 'dry_run' => true ) : array(),
			$more + array(
				'edition'    => 'de',
				'key'        => $key,
				'resolution' => $resolution,
			)
		);

		// Keep: dry run first, then for real.
		$dry = $this->data( $settle( 'blocks/2/0/li', 'keep', array(), true ) );
		$this->assertSame( 'unchanged', $dry['part_state'] );
		$this->assertTrue( $dry['locked'] );
		$this->assertSame( $locked, $dry['next_change'] );
		$this->assertSame( 'The German translation of "Watering tomatoes" then stays outdated, because 2 more decisions are open.', $dry['summary'][1], 'Where the translation then stands comes before what the next change does.' );
		$this->assertSame( $locked, $dry['summary'][2] );
		$this->assertSame( 'outdated', $dry['status'] );
		$this->assertCount( 2, $dry['conflicts'] );

		$kept = $this->data( $settle( 'blocks/2/0/li', 'keep' ) );
		$this->assertFalse( $kept['dry_run'] );
		$this->assertSame( 'unchanged', $kept['part_state'] );
		$this->assertTrue( $kept['locked'] );
		$this->assertSame( $locked, $kept['next_change'] );
		$this->assertSame( array( "Kept the text of this part in the German translation of \"Watering tomatoes\" as it is and accepted the original's new version.", 'The German translation of "Watering tomatoes" is still outdated, because 2 more decisions are open.', $locked ), $kept['summary'], 'The translation is named by its language and title, not by IDs.' );

		// Text: the new text is the person's own and stays locked too.
		$written = $this->data( $settle( 'blocks/2/2/li', 'text', array( 'text' => 'Sehr viel Geduld' ) ) );
		$this->assertSame( 'unchanged', $written['part_state'] );
		$this->assertTrue( $written['locked'] );
		$this->assertSame( $locked, $written['next_change'] );
		$this->assertStringStartsWith( 'Saved the text sent for this part in the German translation of "Watering tomatoes"', $written['summary'][0] );
		$this->assertSame( 'The German translation of "Watering tomatoes" is still outdated, because 1 more decision is open.', $written['summary'][1] );

		// The next change of the original raises a new decision, as next_change said.
		$this->edit( $source, array( 'A watering can with a very long spout' => 'A watering can with a very long, thin spout' ) );
		$this->assertContains( 'blocks/2/0/li', array_column( $this->sync_report( $source )['conflicts'], 'key' ) );

		// Take, as a dry run, answers with the run as before.
		$this->edit( $source, array( 'Lots of patience' => 'Lots and lots of patience' ) );
		$take = $this->data( $settle( 'blocks/2/2/li', 'take', array( 'source' => 'wordpress-ai' ), true ) );
		$this->assertTrue( $take['dry_run'] );
		$this->assertSame( 1, $take['estimate']['segments'] );
		$this->assertArrayNotHasKey( 'next_change', $take );
		$this->assertArrayNotHasKey( 'locked', $take );
		$this->assertArrayNotHasKey( 'conflicts', $take, 'A take that starts a run answers its estimate, not the translation\'s state.' );

		// A part the original no longer has: kept, it leaves the tracking.
		$gone = $this->data( $settle( 'removed/blocks/4/1/p', 'keep', array(), true ) );
		$this->assertNull( $gone['part_state'] );
		$this->assertFalse( $gone['locked'] );
		$this->assertStringStartsWith( 'The part stays in the translation as its own text and is no longer compared with the original', $gone['next_change'] );
		$this->assertStringContainsString( 'then stays outdated, because', $gone['summary'][1] );

		$removed = $this->data( $settle( 'removed/blocks/4/1/p', 'take' ) );
		$this->assertNull( $removed['part_state'] );
		$this->assertFalse( $removed['locked'] );
		$this->assertStringStartsWith( 'The part is removed from the translation', $removed['next_change'] );
		$this->assertStringStartsWith( 'Removed this part from the German translation of "Watering tomatoes"', $removed['summary'][0] );
		$this->assertStringContainsString( 'is still outdated, because', $removed['summary'][1] );
		$this->assertSame( $removed['next_change'], $removed['summary'][2] );
	}

	public function test_marking_as_up_to_date_says_what_was_recorded_and_that_later_changes_show_again(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$this->translate_over_api( $source );
		$this->edit( $source, array( 'Patience' => 'Lots of patience' ) );

		$next = 'This does not stop the tracking: when the original changes later, the translation shows as outdated again, with the parts that changed.';
		$post = get_post( $source );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$revisions = wp_get_post_revisions( $source, array( 'fields' => 'ids' ) );

		$dry = $this->data( $this->api( 'POST', "/content/post/{$source}/mark-up-to-date", array( 'dry_run' => true ), array( 'edition' => 'de' ) ) );
		$this->assertNull( $dry['recorded']['baseline'] );
		$this->assertSame( $next, $dry['next_change'] );
		$this->assertSame( $next, $dry['summary'][1] );

		$marked = $this->data( $this->api( 'POST', "/content/post/{$source}/mark-up-to-date", array(), array( 'edition' => 'de' ) ) );
		$report = $this->sync_report( $source );

		$this->assertSame( 'up_to_date', $marked['status'] );
		$this->assertSame( $report['baseline']['id'], $marked['recorded']['baseline'] );
		$this->assertSame( $this->fetch_all( $source, 'de', array( 'limit' => 200 ) )['pages'][0]['source_fingerprint'], $marked['recorded']['source_fingerprint'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $post->post_modified_gmt . ' UTC' ) ), $marked['recorded']['original_modified_at'] );
		$this->assertSame( array() === $revisions ? null : (int) reset( $revisions ), $marked['recorded']['original_revision'] );
		$this->assertSame( $next, $marked['next_change'] );
		$this->assertSame( $next, $marked['summary'][1] );

		// As it says: a later change shows the translation as outdated again.
		$this->edit( $source, array( 'Lots of patience' => 'Plenty of patience' ) );
		$this->assertSame( 'outdated', $this->sync_report( $source )['status'] );
	}

	/**
	 * The Markdown of a guide answer.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return string
	 */
	private function markdown( WP_REST_Response $response ): string {
		$this->assertSame( 200, $response->get_status() );
		$this->assertIsString( $response->get_data() );

		return (string) $response->get_data();
	}
}
