<?php
/**
 * Every error code of the API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

/**
 * The error catalogue: each stable `sitechorus_*` code, the HTTP statuses it
 * comes with, what it means and its next step. The OpenAPI document and
 * `docs/developer/api-errors.md` are generated from this list, and tests
 * check that every code the services raise is in it with a next step.
 *
 * A next step is a template (`Api\NextStep` fills it): `text`, one sentence
 * in the imperative that never depends on the request; optionally `cli`, a
 * command of the `sitechorus` command-line tool, `wp_cli`, the same command
 * of WP-CLI (`wp sitechorus …`) where WP-CLI has it, or a WP-CLI command
 * alone where only a command in the server's own process helps, and `api`,
 * the route to call next, all with placeholders such as `{id}`,
 * `{edition}`, `{key}` or `{source}` that are filled with the request's
 * real values. A `text` with placeholders has a `fallback` for when they
 * cannot be filled.
 *
 * @phpstan-type Step array{text:string,fallback?:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}
 * @phpstan-type Entry array{statuses:list<int>,description:string,next_step:Step}
 */
final class ErrorCatalogue {

	/**
	 * The WP-CLI command of each `sitechorus` command that WP-CLI has too.
	 * `sitechorus login`, `content list` and `--json` exist only in the
	 * `sitechorus` tool; WP-CLI prints JSON by default.
	 */
	public const WP_CLI = array(
		'sitechorus api get /switcher/placements'    => 'wp sitechorus switcher list',
		'sitechorus api put /content/term/{id}/translations/{edition}/segments --body @done.json' => 'wp sitechorus segments apply {id} --kind=term --edition={edition} --file=done.json',
		'sitechorus conflicts list {id} --edition {edition}' => 'wp sitechorus conflicts list {id} --edition={edition}',
		'sitechorus conflicts resolve {id} --edition {edition} --part {key} --keep' => 'wp sitechorus conflicts resolve {id} --edition={edition} --part={key} --keep',
		'sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>' => 'wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>',
		'sitechorus editions delete <edition> --reassign-to=<id>' => 'wp sitechorus editions delete <edition> --reassign-to=<id>',
		'sitechorus editions delete {id} --reassign-to {main} --dry-run' => 'wp sitechorus editions delete {id} --reassign-to={main}',
		'sitechorus editions list'                   => 'wp sitechorus editions list',
		'sitechorus jobs list'                       => 'wp sitechorus jobs list',
		'sitechorus mark-up-to-date {id} --edition {edition}' => 'wp sitechorus mark-up-to-date {id} --edition={edition}',
		'sitechorus segments get {id} --edition {edition} --json' => 'wp sitechorus segments get {id} --edition={edition}',
		'sitechorus segments get {id} --edition {edition} --only changed --json' => 'wp sitechorus segments get {id} --edition={edition} --only=changed',
		'sitechorus segments get {source} --edition {edition} --json' => 'wp sitechorus segments get {source} --edition={edition}',
		'sitechorus sources list'                    => 'wp sitechorus sources list',
		'sitechorus diff {id} --edition {edition}'   => 'wp sitechorus sync {id} --edition={edition}',
		'sitechorus translate {id} --edition {edition} --source {source} --dry-run' => 'wp sitechorus translate {id} --edition={edition} --source={source} --dry-run',
		'sitechorus translations unlink {kind} {id}' => 'wp sitechorus unlink {kind} {id} --apply',
	);

	/**
	 * Codes by group, with their statuses and meaning.
	 *
	 * @return array<string,array<string,Entry>>
	 */
	public static function groups(): array {
		$login     = self::next( 'Log in first.', 'sitechorus login {site}' );
		$editions  = self::next( 'List the languages and use one of their IDs.', 'sitechorus editions list', 'GET /editions' );
		$fields    = self::next( 'Fix every field listed in details.errors and send the request again.' );
		$segments  = 'sitechorus segments get {id} --edition {edition} --json';
		$fetch     = 'GET /content/{kind}/{id}/segments?edition={edition}';
		$sync      = 'GET /content/{kind}/{id}/sync?edition={edition}';
		$try_again = self::next( 'Wait a moment, then send the same request again.' );

		return array(
			'Requests and logins' => array(
				'sitechorus_authentication_required' => self::entry( array( 401 ), 'The route needs a login and the request had none.', $login ),
				'sitechorus_authentication_failed'   => self::entry( array( 401 ), 'WordPress did not accept the login, for example a wrong application password.', self::next( 'Check the user name and the application password, or log in with a token instead.', 'sitechorus login {site}' ) ),
				'sitechorus_invalid_token'           => self::entry( array( 401 ), 'The bearer token is unknown, expired or disconnected. Refresh it or log in again. Comes with `WWW-Authenticate: Bearer error="invalid_token"`.', self::next( 'Refresh the token, or log in again.', 'sitechorus login {site}' ) ),
				'sitechorus_https_required'          => self::entry( array( 403 ), 'Tokens only work over HTTPS, except on development hosts (`localhost`, `127.0.0.1`, `::1`, `*.localhost`, `*.test`, `*.local`).', self::next( 'Call the site over HTTPS.' ) ),
				'sitechorus_invalid_nonce'           => self::entry( array( 403 ), 'A cookie login sent an expired or wrong REST nonce.', self::next( 'Reload the page to get a new security token, then try again.' ) ),
				'sitechorus_insufficient_scope'      => self::entry( array( 403 ), 'The login does not hold the scope the route needs. `details.scope` names it; `WWW-Authenticate` says `error="insufficient_scope"`.', self::next( 'Log in again and allow the {scope} permission.', 'sitechorus login {site} --scope read,write,translate,manage', null, 'Log in again and allow the permission this request needs.' ) ),
				'sitechorus_forbidden'               => self::entry( array( 403 ), 'The user lacks the SiteChorus capability for this action.', self::next( 'Ask an administrator to let your account translate on this site.' ) ),
				'sitechorus_forbidden_objects'       => self::entry( array( 403 ), 'The user may not change some of the posts or terms involved. `details.objects` lists them, those the user may not see only as `{"hidden": true}`; nothing was changed.', self::next( 'Ask an editor to make this change, or leave out the objects listed in details.objects.' ) ),
				'sitechorus_invalid_parameter'       => self::entry( array( 400 ), 'A parameter is missing or has the wrong type or value. `details.params` or `details.errors` names each problem.', self::next( 'Fix the parameters named in details and send the request again.' ) ),
				'sitechorus_invalid_json'            => self::entry( array( 400 ), 'The request body is not valid JSON.', self::next( 'Send the body as valid JSON with Content-Type: application/json.' ) ),
				'sitechorus_invalid_cursor'          => self::entry( array( 400 ), 'The cursor does not belong to this list. Start again without one.', self::next( 'Start the list again without a cursor.' ) ),
				'sitechorus_route_not_found'         => self::entry( array( 404 ), 'No route matches the address and method.', self::next( 'Check the method and address against the OpenAPI document.', null, 'GET /openapi.json' ) ),
				'sitechorus_request_failed'          => self::entry( array( 400, 500 ), 'WordPress refused the request for another reason. `details.wordpress_code` has its code.', self::next( 'Check details.wordpress_code, then try again.' ) ),
				'sitechorus_confirmation_required'   => self::entry( array( 400 ), 'WordPress abilities only: `sitechorus/launch-edition`, `sitechorus/mark-up-to-date` and `sitechorus/resolve-conflict` change the site only with `confirm: true`. The ability was called without it and without `dry_run`; nothing was changed. The REST API asks for no confirmation.', self::next( 'Run it with dry_run: true, show the summary to the person, and run it again with confirm: true if they agree.' ) ),
			),
			'Idempotency'         => array(
				'sitechorus_invalid_idempotency_key' => self::entry( array( 400 ), 'The `Idempotency-Key` header must be 1 to 255 visible ASCII characters.', self::next( 'Send an Idempotency-Key of 1 to 255 visible ASCII characters.' ) ),
				'sitechorus_idempotency_conflict'    => self::entry( array( 409 ), 'The key was used before with a different method, route or parameters.', self::next( 'Use a new Idempotency-Key for a different request.' ) ),
				'sitechorus_idempotency_in_progress' => self::entry( array( 409 ), 'A request with this key is still running. Retry after the seconds in `Retry-After`.', self::next( 'Wait for the seconds in Retry-After, then send the same request again.' ) ),
			),
			'Editions'            => array(
				'sitechorus_edition_not_found'           => self::entry( array( 404 ), 'No edition has the ID.', $editions ),
				'sitechorus_edition_exists'              => self::entry( array( 409 ), 'An edition with the ID already exists.', self::next( 'Choose another ID, or change the existing language.', 'sitechorus editions list', 'GET /editions' ) ),
				'sitechorus_new_edition_hidden'          => self::entry( array( 409 ), 'New editions start hidden; launch them afterwards.', self::next( 'Add the language hidden, then launch it when it is ready.' ) ),
				'sitechorus_main_edition_change_refused' => self::entry( array( 409 ), 'Choosing a different main edition is not possible yet.', self::next( 'Keep the current main language.' ) ),
				'sitechorus_main_edition_delete_refused' => self::entry( array( 409 ), 'The main edition cannot be deleted.', self::next( 'Keep the main language, and delete another one if needed.', 'sitechorus editions list', 'GET /editions' ) ),
				'sitechorus_main_edition_must_be_live'   => self::entry( array( 400 ), 'The main edition cannot be hidden.', self::next( 'Keep the main language live.' ) ),
				'sitechorus_main_edition_missing'        => self::entry( array( 400 ), 'The editions would have no main edition.', self::next( 'Keep exactly one main language.' ) ),
				'sitechorus_edition_is_fallback'         => self::entry( array( 409 ), 'Another edition falls back to this one. `details.fallbacks` lists them.', self::next( 'Point the languages in details.fallbacks to another fallback first, then delete this one.' ) ),
				'sitechorus_edition_has_content'         => self::entry( array( 409 ), 'The edition still has posts or terms. Pass `reassign_to` or `delete_content=true`.', self::next( 'Preview what moves, then pass reassign_to or delete_content.', 'sitechorus editions delete {id} --reassign-to {main} --dry-run', 'DELETE /editions/{id}?reassign_to={main}&dry_run=true' ) ),
				'sitechorus_trash_refused'               => self::entry( array( 409 ), 'With `delete_content=true`: WordPress would not move the posts to the trash, because the site has none (`EMPTY_TRASH_DAYS` is 0, so it would delete them for good) or because another plugin keeps `details.post` out of it. The language and its translations stay; posts that went to the trash before `details.post` can be restored there.', self::next( 'Move the content to another language with reassign_to instead.', 'sitechorus editions delete {id} --reassign-to {main} --dry-run', 'DELETE /editions/{id}?reassign_to={main}&dry_run=true' ) ),
				'sitechorus_delete_options_conflict'     => self::entry( array( 400 ), '`reassign_to` and `delete_content` were both given.', self::next( 'Pass either reassign_to or delete_content, not both.' ) ),
				'sitechorus_reassign_to_same'            => self::entry( array( 400 ), '`reassign_to` names the edition being deleted.', self::next( 'Name another language in reassign_to.', 'sitechorus editions list', 'GET /editions' ) ),
				'sitechorus_language_not_chosen'         => self::entry( array( 400 ), 'Admin only: "Add a language" was sent without a language from the list, or with a language the site has already and no region. The API names the language in the body of `POST /editions` instead.', self::next( 'Choose a language from the list.', 'sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>', 'POST /editions' ) ),
				'sitechorus_removal_not_confirmed'       => self::entry( array( 400 ), 'Admin only: "Remove this language" was sent without ticking the confirmation. The API asks for no confirmation; run the delete as a dry run first.', self::next( 'Tick the box that confirms the language disappears, then remove it again.', 'sitechorus editions delete <edition> --reassign-to=<id>', 'DELETE /editions/{edition}' ) ),
				'sitechorus_invalid_order'               => self::entry( array( 400 ), 'A reorder must list every edition ID exactly once, or `order` is not a whole number.', self::next( 'List every language ID exactly once.', 'sitechorus editions list', 'GET /editions' ) ),
				'sitechorus_invalid_edition_id'          => self::entry( array( 400 ), 'The edition ID is not lowercase letters and digits with at least one letter, optionally joined by single hyphens, at most 20 characters, or it is reserved (`all`, `none`, `default`).', self::next( 'Use lowercase letters and digits with at least one letter for the ID, optionally joined by hyphens, such as de or de-at.' ) ),
				'sitechorus_edition_id_immutable'        => self::entry( array( 400 ), 'An edition ID never changes.', self::next( 'Leave the ID out of the change.' ) ),
				'sitechorus_invalid_language'            => self::entry( array( 400 ), 'The language tag is not a valid BCP 47 tag.', self::next( 'Use a language tag such as de or de-AT.' ) ),
				'sitechorus_invalid_locale'              => self::entry( array( 400 ), 'The WordPress locale or fallback locale is not valid.', self::next( 'Use a WordPress locale such as de_DE.' ) ),
				'sitechorus_invalid_name'                => self::entry( array( 400 ), 'The name or native name is empty or too long.', $fields ),
				'sitechorus_invalid_address'             => self::entry( array( 400 ), 'The address is not `root`, `prefix` or `domain` with its value.', $fields ),
				'sitechorus_invalid_prefix'              => self::entry( array( 400 ), 'The prefix is not valid or is reserved.', self::next( 'Choose another prefix of lowercase letters, digits and dashes.' ) ),
				'sitechorus_invalid_domain'              => self::entry( array( 400 ), 'The domain is not a plain host name.', self::next( 'Use a plain host name such as example.de, without a path.' ) ),
				'sitechorus_invalid_direction'           => self::entry( array( 400 ), '`direction` is not `ltr` or `rtl`.', self::next( 'Use ltr or rtl.' ) ),
				'sitechorus_invalid_state'               => self::entry( array( 400 ), '`state` is not `hidden` or `live`.', self::next( 'Use hidden or live.' ) ),
				'sitechorus_invalid_content_policy'      => self::entry( array( 400 ), '`content_policy` is not one of the allowed values.', $fields ),
				'sitechorus_invalid_update_rule'         => self::entry( array( 400 ), '`update_rule` is not one of the allowed values.', $fields ),
				'sitechorus_invalid_flag'                => self::entry( array( 400 ), 'The flag code is not valid.', $fields ),
				'sitechorus_invalid_market'              => self::entry( array( 400 ), 'The market data is not valid.', $fields ),
				'sitechorus_market_required'             => self::entry( array( 409 ), 'Market pages need market details: an edition without them cannot show market pages (`content_policy: "market_pages"`), and an edition that shows market pages cannot lose them.', self::next( 'Choose another content_policy for the language first, or give it market details.', null, 'PATCH /editions/{id}' ) ),
				'sitechorus_fallback_edition_not_found'  => self::entry( array( 400 ), 'The fallback edition does not exist.', $editions ),
				'sitechorus_fallback_cycle'              => self::entry( array( 400 ), 'The fallback editions would form a cycle.', self::next( 'Choose a fallback language that does not fall back to this one.' ) ),
				'sitechorus_root_address_not_main'       => self::entry( array( 400 ), 'Only the main edition may use the root address.', self::next( 'Give the language a prefix or a domain.' ) ),
				'sitechorus_duplicate_prefix'            => self::entry( array( 400 ), 'Another edition uses the prefix.', self::next( 'Choose a prefix no other language uses.' ) ),
				'sitechorus_duplicate_domain'            => self::entry( array( 400 ), 'Another edition uses the domain.', self::next( 'Choose a domain no other language uses.' ) ),
				'sitechorus_duplicate_language'          => self::entry( array( 400 ), 'Another edition uses the language tag.', self::next( 'Use the existing language, or give this one a regional tag such as de-AT.', 'sitechorus editions list', 'GET /editions' ) ),
			),
			'Content and groups'  => array(
				'sitechorus_object_not_found'      => self::entry( array( 404 ), 'No post or term has the ID; for `/media` routes, no media file (attachment) has it.', self::next( 'List the content and use one of its IDs.', 'sitechorus content list', 'GET /content' ) ),
				'sitechorus_type_not_translatable' => self::entry( array( 400, 409 ), 'The post type or taxonomy is not translated (409), or can never be (400, settings).', self::next( 'Add the type under Settings → Content first.', null, 'GET /settings' ) ),
				'sitechorus_invalid_filter'        => self::entry( array( 400 ), 'A content filter is not valid, for example `status` without `edition`.', self::next( 'Fix the filter named in details.filter.' ) ),
				'sitechorus_filter_unsupported'    => self::entry( array( 400 ), 'Two content filters cannot be combined, for example `modified_after` with terms.', self::next( 'Leave out one of the filters named in details.filters.' ) ),
				'sitechorus_group_type_mismatch'   => self::entry( array( 409 ), 'Only posts of one post type, or terms of one taxonomy, can be linked.', self::next( 'Link only posts of one post type, or terms of one taxonomy.' ) ),
				'sitechorus_groups_would_merge'    => self::entry( array( 409 ), 'The objects belong to different groups; groups are never merged.', self::next( 'Unlink one of the objects from its group first, then link them.' ) ),
				'sitechorus_edition_taken'         => self::entry( array( 409 ), 'The group already has a member in the edition.', self::next( 'Open the existing translation in that language instead.', null, 'GET /content/{kind}/{id}' ) ),
				'sitechorus_not_an_original'       => self::entry( array( 409 ), 'The object is a translation, and only an original (or an object without translations) can be left untranslated in a language or left out of a market language.', self::next( 'Read the object to find its original, and make the change on the original instead.', null, 'GET /content/{kind}/{id}' ) ),
				'sitechorus_object_linked'         => self::entry( array( 409 ), 'The object is linked, so its edition cannot change. Unlink it first.', self::next( 'Unlink the object first, then change its language.', 'sitechorus translations unlink {kind} {id}', 'DELETE /groups/{group}/members/{kind}/{id}' ) ),
				'sitechorus_slug_taken'            => self::entry( array( 409 ), 'Moving content to another edition would give it the same address as a post or term already there: a post of the same type and parent with the same slug, or a term of the same taxonomy and parent with the same slug or name. Or a post cannot be shown as a market page in a language, because another published post already answers at the address it would get there. `details.conflicts` lists every conflict (`object`, `slug`, `edition`, `conflicts_with`); nothing changed, and published slugs are never renamed. Dry runs report the same. A template, template part, synced pattern or navigation menu has no address and is never refused: it gets a free slug instead.', self::next( 'Change the address of one of them, then try again.' ) ),
				'sitechorus_not_a_market'          => self::entry( array( 409 ), 'The language shows no market pages of the post: it has no market details, or the post is written in it.', self::next( 'Name a language with market details other than the post\'s own.', 'sitechorus editions list', 'GET /editions' ) ),
				'sitechorus_posts_only'            => self::entry( array( 409 ), 'Only pages, posts and other post types have adapted versions, are kept only in their own language and have equivalents. Categories, tags and other terms do not.', self::next( 'Name a post instead of a term.' ) ),
				'sitechorus_has_versions'          => self::entry( array( 409 ), 'The post has versions in other languages, so it cannot be kept only in its own.', self::next( 'Unlink its versions first, or leave the post out of single languages instead.', 'sitechorus translations unlink {kind} {id}', 'DELETE /groups/{group}/members/{kind}/{id}' ) ),
				'sitechorus_not_linked'            => self::entry( array( 409 ), 'The object is not in a group.', self::next( 'Link the object to its translations first.' ) ),
				'sitechorus_not_in_group'          => self::entry( array( 404 ), 'The object is not a member of the group in the address.', self::next( 'Read the object to find its group, then use that group\'s ID.', null, 'GET /content/{kind}/{id}' ) ),
				'sitechorus_link_needs_two'        => self::entry( array( 400 ), 'Linking needs at least two objects.', self::next( 'Name at least two objects.' ) ),
				'sitechorus_duplicate_member'      => self::entry( array( 400 ), 'An object is named twice.', self::next( 'Name each object once.' ) ),
				'sitechorus_invalid_status'        => self::entry( array( 400 ), 'A copy is saved as `draft` or `publish`.', self::next( 'Use draft or publish.' ) ),
				'sitechorus_copy_failed'           => self::entry( array( 409 ), 'WordPress could not save the copy; nothing changed. `details.reason` has its error code; for a term, `term_exists` means a term with the same name is already at that level in the edition; for a menu version, WordPress refused the menu or one of its items.', self::next( 'Try again; if it fails again, check the post or term in WordPress.' ) ),
			),
			'Runs and sources'    => array(
				'sitechorus_source_not_found'           => self::entry( array( 404 ), 'No translation source has the ID. `details.available` lists the sources of the site.', self::next( 'List the translation sources and use one of their IDs.', 'sitechorus sources list', 'GET /sources' ) ),
				'sitechorus_source_not_runnable'        => self::entry( array( 409 ), 'The source cannot run in the background. The coding agent (`agent`) is the translator itself: it translates through the segments routes.', self::next( 'Translate the parts yourself: fetch them, translate them and send them back.', $segments, $fetch ) ),
				'sitechorus_source_unavailable'         => self::entry( array( 409 ), 'The source is not ready: `details.reason` says why (`needs_wordpress_7`, `ai_unavailable`, `ai_disabled`, `no_ai_provider` for WordPress AI; `no_key`, `key_unreadable` and `key_refused` for DeepL; `not_connected`, `connection_ended` with `details.why` `expired`, `revoked` or `secrets_unreadable`, and `other_site` for UnSpar) and the next step what to do. Per item: the source stopped being available. Nothing was sent.', self::next( 'Set up the source or choose another one.', 'sitechorus sources list', 'GET /sources' ) ),
				'sitechorus_unspar_unreachable'         => self::entry( array( 409 ), 'UnSpar did not answer while connecting, testing or disconnecting (no connection, or a timeout). Nothing changed, except that a disconnect still forgets the connection on this site.', self::next( 'Wait a minute, then try again.' ) ),
				'sitechorus_unspar_https_required'      => self::entry( array( 409 ), 'The one-click connection to UnSpar needs the site\'s admin on HTTPS. Sites without HTTPS connect with a team API key.', self::next( 'Send a team API key as api_key instead.', null, 'PATCH /sources/unspar' ) ),
				'sitechorus_unspar_address_mismatch'    => self::entry( array( 409 ), 'The one-click connection to UnSpar needs the site address (`home`) and the WordPress address (`siteurl`), where the admin and the callback are, on the same host and port. UnSpar binds an approval to the host it was given and refuses to register any other. `details.site` and `details.admin` name the two hosts. Such sites connect with a team API key.', self::next( 'Send a team API key as api_key instead.', null, 'PATCH /sources/unspar' ) ),
				'sitechorus_deepl_unreachable'          => self::entry( array( 409 ), 'DeepL did not answer while a key was saved or tested (no connection, a timeout, a rate limit or a server error). Nothing changed.', self::next( 'Wait a minute, then try again.' ) ),
				'sitechorus_deepl_key_invalid'          => self::entry( array( 400 ), 'DeepL did not accept the API key (`details.errors` names the field `api_key`), or the key was not sent as DeepL shows it. Nothing was stored.', self::next( 'Copy the key again from your DeepL account, under API keys, and send it as api_key.', null, 'PATCH /sources/deepl' ) ),
				'sitechorus_unspar_key_invalid'         => self::entry( array( 400 ), 'UnSpar did not accept the team API key, or the key may not register sites. Nothing was stored.', self::next( 'Create a key with the "Translations (SiteChorus)" preset in UnSpar and send it as api_key.', null, 'PATCH /sources/unspar' ) ),
				'sitechorus_unspar_approval_other_site' => self::entry( array( 409 ), 'UnSpar answered `409 conflict` while registering the site: UnSpar refuses a registration whose host differs from the one the approval was given for, or whose approval is already bound to another site. The new tokens were forgotten.', self::next( 'Connect UnSpar again from this site\'s Translation sources tab.', null, 'POST /sources/unspar/connect' ) ),
				'sitechorus_source_required'            => self::entry( array( 400 ), 'A person or an agent updated the translation last, so there is no source to default to. Name one with `source`. An update that needs no new text needs none.', self::next( 'Name the translation source to use with "source".', 'sitechorus sources list', 'GET /sources' ) ),
				'sitechorus_invalid_selection'          => self::entry( array( 400 ), 'The selection is not one of `{ ids }`, `{ filter }`, `{ all: true }` or `{ job_items_failed_of }`, or one of its values is wrong.', self::next( 'Send the selection as ids, filter, all or job_items_failed_of.' ) ),
				'sitechorus_selection_too_large'        => self::entry( array( 400 ), 'One run takes at most 500 pairs of a post and a language. `details.limit` is the most.', self::next( 'Narrow the selection, or start several runs.' ) ),
				'sitechorus_estimate_required'          => self::entry( array( 409 ), 'The source spends money (WordPress AI uses the site\'s key), so a run needs `confirm_estimate` with the ID of an estimate made for this request, unless the site runs paid jobs without confirmation or the run sends nothing to the source.', self::next( 'Get an estimate and pass its id as confirm_estimate.', 'sitechorus translate {id} --edition {edition} --source {source} --dry-run', 'POST /jobs/estimate' ) ),
				'sitechorus_estimate_not_found'         => self::entry( array( 404 ), 'No estimate has the ID. Estimates are removed a day after they expired.', self::next( 'Get a new estimate; it is valid for an hour.', null, 'POST /jobs/estimate' ) ),
				'sitechorus_estimate_expired'           => self::entry( array( 409 ), 'The estimate is older than an hour.', self::next( 'Get a new estimate; it is valid for an hour.', 'sitechorus translate {id} --edition {edition} --source {source} --dry-run', 'POST /jobs/estimate' ) ),
				'sitechorus_estimate_mismatch'          => self::entry( array( 409 ), 'The estimate was made for another request. `details.mismatched` names what differs: `caller` (another user or connection), `source`, `editions`, `operation` (another part for a `take`) or `creation_status`.', self::next( 'Get an estimate for this exact request and confirm that one.', null, 'POST /jobs/estimate' ) ),
				'sitechorus_estimate_changed'           => self::entry( array( 409 ), 'The content or the notes changed since the estimate: an item\'s original changed, the selection resolves to other items, or texts of an earlier run that the estimate reused no longer fit the notes or the glossary. `details.new_estimate` is a new estimate for the request as it is now; when its `items.create` and `items.update` are both 0, the work was done in the meantime. Per item: its original grew after the run started, so it needs more than its share of the estimate; or (UnSpar) UnSpar refused the stored estimate (`estimate_expired`, `estimate_mismatch`, `estimate_exceeded`) and a fresh one for these items costs more than their share of the confirmed estimate. Nothing was sent or reserved for them.', self::next( 'Check details.new_estimate and confirm its id to start the run; for failed items, retry them to see the new price.' ) ),
				'sitechorus_estimate_used'              => self::entry( array( 409 ), 'The estimate already started a run (its ID is now the run\'s); one estimate starts one run.', self::next( 'Follow the run that estimate started, or get a new estimate for another run.', null, 'GET /jobs' ) ),
				'sitechorus_spending_cap_reached'       => self::entry( array( 409 ), 'The run would pass the source\'s monthly cap. `details` has the `cap`, what is `spent` and `reserved` this month (calendar month, UTC) and what the run `needed`. Nothing was started.', self::next( 'Raise the monthly cap, narrow the run, or wait for next month.', null, 'PATCH /sources/{source}' ) ),
				'sitechorus_run_busy'                   => self::entry( array( 409 ), 'Another run of the source is starting at the same moment. Nothing was started.', $try_again ),
				'sitechorus_job_not_found'              => self::entry( array( 404 ), 'No run has the ID.', self::next( 'List the runs and use one of their IDs.', 'sitechorus jobs list', 'GET /jobs' ) ),
				'sitechorus_job_finished'               => self::entry( array( 409 ), 'The run already ended, so there is nothing to stop.', self::next( 'Retry its failed items as a new run if needed.', null, 'POST /jobs' ) ),
				'sitechorus_outcome_unclear'            => self::entry( array( 409 ), 'Per item: a call to the source may have been processed (it timed out, the connection broke after sending, or the run was interrupted while it waited). It counts as spent and is never sent again automatically. The one exception is a request to UnSpar found unsent after a crash or a lost answer: it is sent again once with the identical body and `Idempotency-Key`, which UnSpar answers with the original job; when UnSpar refuses that resend (`idempotency_conflict`), the replay window of a day has passed, or UnSpar no longer knows the job (`404`), the items fail with this code.', self::next( 'Check the translation, then retry the item as a new run if it is still needed.', 'sitechorus diff {id} --edition {edition}', $sync ) ),
				'sitechorus_rate_limited'               => self::entry( array( 409 ), 'Per item: the source asked to slow down three times. Nothing was charged.', self::next( 'Wait a few minutes before you retry the failed items.' ) ),
				'sitechorus_source_failed'              => self::entry( array( 409 ), 'Per item: the source refused the request (`details.reason` is `refused`; for DeepL, a key it no longer accepts, after which DeepL is `key_refused` until the key is replaced or DeepL accepts it again at the next check), did not answer (`no_answer`), its server did not accept a request that large (`too_large`, HTTP 413 to a whole request at submission or in a running run\'s fresh estimate; `details.status` is 413), or the site\'s DeepL plan has no characters left (`quota_exceeded`, DeepL\'s 456). Nothing was charged. A refusal\'s and a used-up plan\'s next step link to the source\'s settings (`next_step.link`); the others say to retry, and a retry is estimated anew, where a request still too large is split and a page too large alone is left out with a note.', self::next( 'Retry the failed items; when details.reason is refused or quota_exceeded, check the source under SiteChorus → Settings → Translation sources first.' ) ),
				'sitechorus_invalid_answer'             => self::entry( array( 409 ), 'Per item: the source answered, but not in a form SiteChorus can use (not JSON, cut off, or without a part). The call counts as spent.', self::next( 'Retry the failed items; parts already applied are not sent again.' ) ),
				'sitechorus_parts_not_applied'          => self::entry( array( 409 ), 'Per item: the source answered, but some translated parts did not fit the translation as it is now, so they were not applied (`details.parts`). Their texts are kept with the item and the call counts as spent.', self::next( 'Retry the failed items; kept texts are applied without translating them again.' ) ),
				'sitechorus_run_interrupted'            => self::entry( array( 409 ), 'Per item: the run was interrupted while working on it three times, so it stopped before anything was sent twice.', self::next( 'Retry the failed items as a new run.' ) ),
				'sitechorus_unsupported_language'       => self::entry( array( 409 ), 'The source does not translate into a language of the selection (UnSpar: English, German, Spanish, French, Italian, Dutch, Portuguese and Polish, with any region; DeepL: the target languages DeepL listed at the last key check). `details.editions` names them and `details.languages` the ones it takes. Refused before any call to the provider; UnSpar\'s own `422 unsupported_language` maps to it too.', self::next( 'Choose another source for these languages, or leave them out.', 'sitechorus sources list', 'GET /sources' ) ),
				'sitechorus_part_too_long'              => self::entry( array( 409 ), 'Per item: a part is longer than the source accepts (UnSpar: 20,000 characters of text), so it was never sent; the item\'s other parts were translated. `details.parts` names it.', self::next( 'Split the part in the editor, or translate it by hand side by side.' ) ),
				'sitechorus_insufficient_credits'       => self::entry( array( 409 ), 'Per item: the source had not enough credits when the item\'s turn came (UnSpar `402 insufficient_credits`); this item and every later one of the run failed and nothing was charged for them. `details.purchase_url` is UnSpar\'s purchase page when one is known.', self::next( 'Buy credits, then retry the failed items.' ) ),
				'sitechorus_source_connection_ended'    => self::entry( array( 409 ), 'Per item: the source\'s connection ended during the run (UnSpar: the refresh failed, or the site was disconnected in UnSpar), so the item was not sent. Requests UnSpar already works on are read again once the site is connected again.', self::next( 'Connect the source again under Translation sources, then retry the failed items.', null, 'POST /sources/unspar/connect' ) ),
				'sitechorus_term_not_updated'           => self::entry( array( 409 ), 'Runs create term translations and never update them: the term already has a translation in the edition (`details.term`), so the item was skipped. Terms are translated once and then edited directly.', self::next( 'Edit the translated term directly, or send new texts for its parts.', 'sitechorus api put /content/term/{id}/translations/{edition}/segments --body @done.json', 'PUT /content/{kind}/{id}/translations/{edition}/segments' ) ),
			),
			'Connected tools'     => array(
				'sitechorus_connection_not_found'         => self::entry( array( 404 ), 'No connection with the ID exists, or it belongs to another user and you may not manage connections.', self::next( 'List your connections and use one of their IDs.', null, 'GET /connections' ) ),
				'sitechorus_client_not_found'             => self::entry( array( 404 ), 'No registered client has the ID.', self::next( 'List the clients and use one of their IDs.', null, 'GET /oauth/clients' ) ),
				'sitechorus_builtin_client'               => self::entry( array( 409 ), 'The built-in clients cannot be removed.', self::next( 'End single connections of the client instead.', null, 'GET /connections?user=all' ) ),
				'sitechorus_invalid_token_name'           => self::entry( array( 400 ), 'A personal access token needs a name of 1 to 100 characters.', self::next( 'Name the token with 1 to 100 characters.' ) ),
				'sitechorus_invalid_scope'                => self::entry( array( 400 ), 'No scope was chosen, or a scope you may not grant. `details.allowed` lists the ones you may.', self::next( 'Choose scopes from details.allowed.' ) ),
				'sitechorus_invalid_expiry'               => self::entry( array( 400 ), 'A personal access token lasts 1 to 365 days.', self::next( 'Choose 1 to 365 days.' ) ),
				'sitechorus_connection_request_not_found' => self::entry( array( 404 ), 'Approval screen: no device login with the code is waiting for a decision.', self::next( 'Start the login again in the tool.', 'sitechorus login {site}' ) ),
				'sitechorus_unknown_client'               => self::entry( array( 400 ), 'Consent screen: the `client_id` is not a known client.', self::next( 'Use a built-in client, or register the tool first.', null, 'POST /oauth/register' ) ),
				'sitechorus_invalid_redirect'             => self::entry( array( 400 ), 'Consent screen: the redirect URI is not registered for the client.', self::next( 'Use a redirect URI registered for the client.' ) ),
			),
			'Settings'            => array(
				'sitechorus_unknown_field'   => self::entry( array( 400 ), 'The settings have no field with the name.', self::next( 'Read the settings to see the field names.', null, 'GET /settings' ) ),
				'sitechorus_invalid_setting' => self::entry( array( 400 ), 'A setting or site text has a value that is not valid, or names a site text that does not exist. `details.errors` lists every problem with its field, such as `glossary[2].term` or `texts.blogname`.', self::next( 'Fix every field listed in details.errors and send the change again.' ) ),
			),
			'Media'               => array(
				'sitechorus_main_edition_media_texts'    => self::entry( array( 409 ), 'The main edition\'s texts of a media file are its own alt text, caption, title and description, so they are not set here. `details.edit_url` is the file\'s screen in the WordPress media library.', self::next( 'Change the main language\'s texts of the file in the WordPress media library.' ) ),
				'sitechorus_main_edition_media_versions' => self::entry( array( 409 ), 'The main edition\'s pages always show the image itself, so it has no image version. `details.edit_url` is the image\'s screen in the WordPress media library.', self::next( 'Give the image version to a language other than the main one.', null, 'GET /media/{id}/versions' ) ),
				'sitechorus_invalid_media_version'       => self::entry( array( 400, 409 ), 'The image version breaks a rule; `details.reason` says which. 400 `not_image`: the image or the version is not an image. 400 `same_image`: the version is the image itself, or the same file. 409 `chained`: one level only, so a version has no versions of its own and an image with versions is nobody\'s version. 409 `taken`: the version already stands in for another image in this edition, named in `details.image`.', self::next( 'Choose another image from the media library as the version.', null, 'GET /media/{id}/versions' ) ),
				'sitechorus_media_versions_full'         => self::entry( array( 409 ), 'The image versions of every edition together would be larger than 32 KB (`details.max_bytes`), about 500 images with versions.', self::next( 'Remove image versions that are no longer needed, then set this one again.' ) ),
			),
			'Menus'               => array(
				'sitechorus_menu_not_found'         => self::entry( array( 404 ), 'No classic menu has the ID.', self::next( 'List the menus and use one of their IDs.', null, 'GET /menus' ) ),
				'sitechorus_main_edition_menu'      => self::entry( array( 409 ), 'Menus are made in the main edition; versions are for the other editions.', self::next( 'Name another language for the version.', null, 'GET /editions' ) ),
				'sitechorus_menu_is_version'        => self::entry( array( 409 ), 'The menu is itself a version of another menu (`details.of`). Versions are made of the main menu.', self::next( 'Make the version from the main menu named in details.of.', null, 'GET /menus' ) ),
				'sitechorus_menu_version_exists'    => self::entry( array( 409 ), 'The menu already has a version in the edition (`details.menu`). Edit it, or unlink it first to make a new one.', self::next( 'Edit the existing version under Appearance → Menus, or unlink it to make a new one.', null, 'DELETE /menus/{id}/translations/{edition}' ) ),
				'sitechorus_menu_version_not_found' => self::entry( array( 404 ), 'The menu has no version in the edition, so there is nothing to unlink and no texts to change.', self::next( 'List the menus to see their versions.', null, 'GET /menus' ) ),
			),
			'Switcher'            => array(
				'sitechorus_placement_unavailable' => self::entry( array( 409 ), 'The switcher cannot be added there in one step: `header` needs a block theme with a header template part, `menu` a menu (`menu_id`, or a menu at the theme\'s first menu location). `details.placement` names the placement.', self::next( 'Place the switcher yourself: the "Language switcher" block in the Site Editor, the "Language switcher" item under Appearance → Menus, the shortcode [sitechorus_switcher] or the template function sitechorus_switcher().', 'sitechorus api get /switcher/placements', 'GET /switcher/placements' ) ),
				'sitechorus_placement_failed'      => self::entry( array( 409 ), 'WordPress refused to save the header or the menu item (`details.reason`). Changes made before stay.', self::next( 'Add the switcher in the Site Editor or under Appearance → Menus instead.' ) ),
			),
			'Site texts'          => array(
				'sitechorus_main_edition_site_texts' => self::entry( array( 409 ), 'The main edition\'s site texts are the site\'s own options, so they are not set here. `details.edit_url` is Settings → General.', self::next( 'Change the main language\'s site title and tagline under Settings → General.' ) ),
				'sitechorus_site_texts_too_large'    => self::entry( array( 409 ), 'All site texts of all editions together would be larger than 32 KB. Nothing was saved.', self::next( 'Shorten or remove some site texts, then send the change again.', null, 'GET /site-texts' ) ),
			),
			'Strings'             => array(
				'sitechorus_string_not_found'            => self::entry( array( 404 ), 'No text of the string catalogue has the ID. Texts come from scans of the active theme and plugins.', self::next( 'List the texts and use one of their IDs.', null, 'GET /strings' ) ),
				'sitechorus_string_placeholder_mismatch' => self::entry( array( 400, 409 ), 'A translation of a theme or plugin text dropped or added a placeholder such as `%s` or `%1$d`, which WordPress fills in. `details.placeholder` names it, `details.problem` says `missing` or `extra`, and `details.form` the plural form.', self::next( 'Keep every placeholder of the original in the translation, and add none.' ) ),
				'sitechorus_strings_unsupported'         => self::entry( array( 409 ), 'The source does not translate theme and plugin texts (its `capabilities.strings` is false). `details.sources` lists the sources that do; nothing was started.', self::next( 'Choose a source that translates theme and plugin texts.', null, 'GET /sources' ) ),
				'sitechorus_media_unsupported'           => self::entry( array( 409 ), 'The source does not translate the texts of images (its `capabilities.media` is false), so a `media` selection, or `objects` that name images, cannot use it. `details.sources` lists the sources that do; nothing was started. A run of posts with such a source simply leaves their images out.', self::next( 'Choose a source that translates the texts of images.', null, 'GET /sources' ) ),
				'sitechorus_again_unsupported'           => self::entry( array( 409 ), 'Translate again (`again: true`) needs a source that translates in runs, and By hand (`manual`) only copies pages, so it was refused before anything was planned. `details.sources` lists the sources that can; nothing was started.', self::next( 'Choose a source that translates, such as WordPress AI or UnSpar.', null, 'GET /sources' ) ),
			),
			'Imports'             => array(
				'sitechorus_polylang_not_found'         => self::entry( array( 404 ), 'The site has no Polylang data: Polylang\'s `language` taxonomy has no terms.', self::next( 'Add languages with POST /editions instead.', 'sitechorus editions list', 'GET /editions' ) ),
				'sitechorus_import_blocked'             => self::entry( array( 409 ), 'Something blocks the import. `details.blocking` lists each reason with its `code`, `message` and `next_step`; nothing was changed. The preview (`dry_run: true`) lists the same reasons.', self::next( 'Do what each reason in details.blocking says, then preview the import again.', null, 'POST /imports/polylang' ) ),
				'sitechorus_import_running'             => self::entry( array( 409 ), 'An import is still working. `details.import` is its ID.', self::next( 'Follow the running import until it ends.', null, 'GET /imports/{import}' ) ),
				'sitechorus_import_not_found'           => self::entry( array( 404 ), 'No import has the ID.', self::next( 'Start an import, or use the ID its answer gave.', null, 'POST /imports/polylang' ) ),
				'sitechorus_import_failed'              => self::entry( array( 409 ), 'An import stopped because of an unexpected problem on the site (`error` of the import, with its step). It is never retried automatically.', self::next( 'Check the site\'s error log, then start the import again; it continues where everything still matches.', null, 'POST /imports/polylang' ) ),
				'sitechorus_polylang_invalid_code'      => self::entry( array( 409 ), 'Blocking reason: a Polylang language code cannot be an edition ID (it has an underscore, has no letter, is longer than 20 characters, or is `all`, `none` or `default`).', self::next( 'Rename the language\'s code in Polylang, then preview the import again.' ) ),
				'sitechorus_polylang_network_active'    => self::entry( array( 409 ), 'Blocking reason: Polylang is active for the whole network, so switching it off for this site would switch it off for every site.', self::next( 'Activate Polylang on each site instead of for the whole network, then preview the import again.' ) ),
				'sitechorus_polylang_language_missing'  => self::entry( array( 409 ), 'Verification problem: a Polylang language has no edition.', self::next( 'Fix what the preview names for this language, then start the import again.', null, 'POST /imports/polylang' ) ),
				'sitechorus_polylang_language_differs'  => self::entry( array( 409 ), 'Verification problem: a post or term is not in the edition of its Polylang language, usually because it was skipped (a person put it elsewhere).', self::next( 'Set the language of the object named, then start the import again.', null, 'PATCH /content/{kind}/{id}' ) ),
				'sitechorus_polylang_two_languages'     => self::entry( array( 409 ), 'Verification problem: a post or term has more than one language (`editions`), because two requests gave it one each at the same moment, and the import could not leave it one. Visitors see the first in alphabetical order.', self::next( 'Give the object one language (a linked object keeps the one visitors see unless it is unlinked first, and a trashed post is restored first), or translate its type again and start the import again. The problem\'s `next_step.text` names the step for the object.', null, 'PATCH /content/{kind}/{id}' ) ),
				'sitechorus_polylang_group_differs'     => self::entry( array( 409 ), 'Verification problem: a Polylang translation group is not one SiteChorus group with the same members, usually because a person linked them differently.', self::next( 'Link or unlink the objects named, then start the import again.', null, 'POST /groups' ) ),
				'sitechorus_polylang_menu_differs'      => self::entry( array( 409 ), 'Verification problem: a theme location does not show the main menu with its versions as Polylang did.', self::next( 'Check the menus and their versions under Appearance → Menus.', null, 'GET /menus' ) ),
				'sitechorus_polylang_site_text_missing' => self::entry( array( 409 ), 'Verification problem: a translated site title or tagline did not arrive as a site text.', self::next( 'Set the site text of that language.', null, 'PATCH /site-texts/{edition}' ) ),
				'sitechorus_polylang_text_missing'      => self::entry( array( 409 ), 'Verification problem: texts Polylang translated did not arrive in the string catalogue (text domain `polylang`).', self::next( 'Translate the texts of the text domain polylang.', null, 'GET /strings?domain=polylang' ) ),
			),
			'Export'              => array(
				'sitechorus_export_failed' => self::entry( array( 500 ), 'The database did not answer in full, or a stored text could not be written as JSON, so no export was made: never one that misses a part. Nothing was changed.', self::next( 'Try again; if it fails again, check the site\'s error log.', null, 'GET /export' ) ),
			),
			'Search engines'      => array(
				'sitechorus_url_not_found'         => self::entry( array( 404 ), 'The address is not a page of this site that answers 200: another site\'s address, a 404, a redirect (`details.redirect` names its target), or an address without a page such as a feed, a sitemap, the admin or REST.', self::next( 'Use the address of a page of this site that answers without a redirect, such as one from its sitemap.' ) ),
				'sitechorus_seo_check_unavailable' => self::entry( array( 409 ), 'WordPress\'s background tasks (Action Scheduler) are not ready on this site, so nothing would run a check: `POST /seo/check`, also as a dry run, started nothing. WP-CLI checks in its own process without them.', self::next( 'Check from the server\'s command line, which needs no background tasks.', null, null, null, 'wp sitechorus seo check --again' ) ),
			),
			'Segments'            => array(
				'sitechorus_segments_unsupported' => self::entry( array( 409 ), 'Terms are translated once and then edited directly, so they have no sync state, decisions or updates: `…/sync`, `…/conflicts` and `…/mark-up-to-date` do not apply to them.', self::next( 'Edit the translated term directly; terms are translated once and not kept in step with their original.', null, 'GET /content/{kind}/{id}' ) ),
				'sitechorus_format_unavailable'   => self::entry( array( 409 ), 'The post is written in a format whose plugin is not active (Markdown without Githuber MD), so it cannot be segmented.', self::next( 'Activate Githuber MD, then try again.' ) ),
				'sitechorus_too_many_segments'    => self::entry( array( 400 ), 'A request sent more than 200 parts. `details.limit` is the most one request takes.', self::next( 'Send at most 200 parts per request, and the rest in another request with the same batch_id.' ) ),
				'sitechorus_segments_rejected'    => self::entry( array( 409 ), 'Parts were sent and none of them, and no structural change, could be applied. `details` has the same `applied` (empty), `skipped`, `rejected` and `structure` as a successful answer; each rejected part has its own code.', self::next( 'Fix the parts in details.rejected, or fetch the changed parts again.', 'sitechorus segments get {id} --edition {edition} --only changed --json', $fetch . '&only=changed' ) ),
				'sitechorus_unknown_segment'      => self::entry( array( 409 ), 'Per part: the original has no part with the key. Keys are valid for one version of the original; fetch the parts again.', self::next( 'Fetch the parts again and use their keys.', $segments, $fetch ) ),
				'sitechorus_source_changed'       => self::entry( array( 409 ), 'The original changed since its parts were fetched: per part, the `hash` sent no longer matches (`current_hash` is the current one); for a page of parts, the original changed since the first page.', self::next( 'Fetch the changed parts again and apply them with their new hashes.', 'sitechorus segments get {id} --edition {edition} --only changed --json', $fetch . '&only=changed' ) ),
				'sitechorus_placeholder_mismatch' => self::entry( array( 400, 409 ), 'A translated text lost, added, renumbered or crossed placeholders such as `<1>…</1>` or `<2/>`. `problems` lists each one.', self::next( 'Keep every <n>…</n> marker from the original in the translation.' ) ),
				'sitechorus_text_too_long'        => self::entry( array( 400, 409 ), 'A translated text is longer than the part allows (`context.max_length`, 200 characters for an address), or a media text or site text is longer than 1,000 characters (`details.errors` names the field), or a translation of a theme or plugin text is longer than 5,000 characters. Per part of a run, a source\'s text for a plain part or a block setting that is more than eight times as long as the original and more than 16 KB longer is refused before it is read: the part keeps its old text and the failed item has `details.reason` `answer_size`, so retry it to ask the source again; a failed item without that reason has a text longer than its part allows, which a person has to shorten.', self::next( 'Shorten the text to the part\'s max_length, a media or site text to 1,000 characters, or a theme or plugin text to 5,000.' ) ),
				'sitechorus_part_not_kept'        => self::entry( array( 409 ), 'Per part: the text was written, but the translation does not read it back as one part (a blank line added to a part of a classic text splits it in two, for example), so it still counts as never delivered and is not written again where it is.', self::next( 'Send the part without the added blank line, or fix the translation by hand and mark it as up to date.', 'sitechorus diff {id} --edition {edition}', $sync ) ),
				'sitechorus_html_removed'         => self::entry( array( 409 ), 'Per part of a new translation: WordPress removed HTML from the part (`details.tags`: elements, such as `input`) when it saved the new translation, because the person it was saved for may not post unfiltered HTML (on a network only super admins may, and `DISALLOW_UNFILTERED_HTML` takes the right from everyone; `details.filtered` is false when something else removed it). `details.removed` is the number of parts this happened to, 0 when the page lost something outside its parts, such as an `<iframe>` between two paragraphs (the failed item of a run then names no part for it, and an answer has it in `html_removed`), and `details.locale` the language the item\'s note is written in (such as `de_DE`), in which an erasure of the person\'s data writes the note again. The part was not written and the new translation stays a draft. A run keeps the text it received for the part, so a retry by someone who may post any HTML writes it without translating it again and rebuilds the part from the original, HTML included. That retry, and every other update by such a person, also puts back what the page lost outside its parts. For an update of a translation, `details.nothing_written` is true: WordPress filters the whole page whenever it saves it for that person, so it would have removed HTML the page has or gets, and nothing was changed. `details.tags` then also names attributes that would go or get another value (`img srcset`), a style of which it would remove a part (`p style`), addresses in angle brackets (`https://…`), comments (`!-- … --`) and, as `…`, words it takes for a tag (`5 < 6 and 7 > 6`). Texts a run received stay with the item, so a retry by someone who may post any HTML pays nothing again.', self::next( 'Have someone who may publish any HTML do it: retry the failed items, send the parts again, or make the update.', 'sitechorus diff {id} --edition {edition}', $sync ) ),
				'sitechorus_unsafe_text'          => self::entry( array( 409 ), 'Per part of a run: a source\'s text for a plain part (a custom field, an SEO field, a theme or plugin text, an image\'s alt text or title) or a block setting could run as code where a theme prints it into a link or an attribute: it starts with an executable scheme (`javascript:`, `vbscript:`, or `data:` with a media type a browser runs or shows as a page, such as `text/html` or `image/svg+xml`) that the original does not start with, or it would end an attribute (a `"` or `\'` followed by an attribute that runs code or loads something, such as `onmouseover` or `style`, and `=`) where the original has no such quotation mark, or it is so long that PHP gives up on a pattern for it. The part was not written, so it keeps its old text, and a new translation stays a draft. Markup a source adds is not refused but removed: a source\'s text keeps only the markup the original\'s part renders, and comments only where the original has one.', self::next( 'Retry the failed items to ask for that part again, or translate it by hand.', 'sitechorus diff {id} --edition {edition}', $sync ) ),
				'sitechorus_save_failed'          => self::entry( array( 409 ), 'WordPress refused to save the post. `details.reason` has its error code; nothing was changed.', self::next( 'Try again; if it fails again, check the post in WordPress.' ) ),
			),
			'Sync'                => array(
				'sitechorus_not_a_translation'        => self::entry( array( 409 ), 'The post is not a translation of another post.', self::next( 'Read the post to see its group, and address the translation through the post it was made from.', null, 'GET /content/{kind}/{id}' ) ),
				'sitechorus_tracks_other_source'      => self::entry( array( 409 ), 'The translation in that edition was made from another post. `details.source` names the post it tracks; address it through that post.', self::next( 'Address the translation through post {source}, the post it was made from.', 'sitechorus segments get {source} --edition {edition} --json', 'GET /content/post/{source}/segments?edition={edition}', 'Address the translation through the post in details.source.' ) ),
				'sitechorus_translation_missing'      => self::entry( array( 409 ), 'There is no translation in that edition yet, so there is nothing to mark, settle or apply.', self::next( 'Translate the post first: fetch its parts and send them back.', $segments, $fetch ) ),
				'sitechorus_baseline_unknown'         => self::entry( array( 409 ), 'The translation is Not checked yet: SiteChorus does not know which version of the original it answers, so a machine update is refused. Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes. Marking does not put it into the run that left it out.', self::next( 'Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes.', 'sitechorus mark-up-to-date {id} --edition {edition}', 'POST /content/{kind}/{id}/mark-up-to-date' ) ),
				'sitechorus_original_not_public'      => self::entry( array( 409 ), 'The translation is more public than its original, so no new text is written into it, also not a person\'s own: `details.reason` is `not_published` when the original is a draft, pending, private or scheduled and the translation is more public (its status comes later in that order, or it lacks the original\'s password), and `password` when the published original has a password that the scheduled or published translation lacks. `details.post` is the translation and `details.source` the original. Nothing was changed: the translation keeps its text and stays outdated. A run skips the item with this code instead. The password itself never appears.', self::next( 'Publish the original, or give the translation the original\'s password, then update the translation again.' ) ),
				'sitechorus_adapted_version_in_trash' => self::entry( array( 409 ), 'The language\'s version of the post is an adapted version in the trash. It keeps its language, so parts sent for it neither make a translation in its place nor are written into it. `details.post` names it. Nothing was changed.', self::next( 'Ask the person: restoring the adapted version brings it back as it was, and deleting it permanently makes the language free to translate into.', null, 'GET /content/{kind}/{id}' ) ),
				'sitechorus_translation_changed'      => self::entry( array( 409 ), 'The translation changed after the update was planned (an editor saved it, or another update got there first). Nothing was changed; plan again.', self::next( 'Read the translation\'s state again, then send the request again.', 'sitechorus diff {id} --edition {edition}', $sync ) ),
				'sitechorus_target_changed'           => self::entry( array( 409 ), 'Per part: the translation of the part changed since it was fetched; the `target_hash` sent no longer matches. `current_hash` is the current one.', self::next( 'Fetch the part again; its translation changed since you fetched it.', $segments, $fetch ) ),
				'sitechorus_segment_locked'           => self::entry( array( 409 ), 'Per part: the translation of the part was edited by hand, so it is kept. Settle it as a decision, or send it as edited by hand.', self::next( 'This part was edited by hand. Resolve it instead of overwriting it.', 'sitechorus conflicts resolve {id} --edition {edition} --part {key} --keep', 'POST /content/{kind}/{id}/conflicts' ) ),
				'sitechorus_translation_busy'         => self::entry( array( 409 ), 'Another update of the translation holds its lock. Nothing was changed; try again in a moment.', $try_again ),
				'sitechorus_update_failed'            => self::entry( array( 409 ), 'The update could not be fitted into the translation. Nothing was changed.', self::next( 'Check the translation side by side, then try again.', 'sitechorus diff {id} --edition {edition}', $sync ) ),
				'sitechorus_no_pending_update'        => self::entry( array( 404 ), 'The translation has no update waiting under "Save updates as drafts".', self::next( 'Read the sync state to see what is outstanding.', 'sitechorus diff {id} --edition {edition}', $sync ) ),
				'sitechorus_conflict_not_found'       => self::entry( array( 404 ), 'No decision has the key. Fetch the decisions again.', self::next( 'Fetch the decisions again and use one of their keys.', 'sitechorus conflicts list {id} --edition {edition}', $fetch . '&only=conflicts' ) ),
				'sitechorus_invalid_resolution'       => self::entry( array( 400 ), 'A decision is settled with `keep`, `text` or `take`.', self::next( 'Use keep, text or take.' ) ),
				'sitechorus_resolution_unavailable'   => self::entry( array( 409 ), 'The resolution does not apply to this decision, for example `text` for a part removed from the original.', self::next( 'Keep the part, or remove it with take.' ) ),
			),
		);
	}

	/**
	 * Error codes of the OAuth protocol endpoints, in the RFC format
	 * `{ "error", "error_description" }`.
	 *
	 * @return array<string,string>
	 */
	public static function oauth_errors(): array {
		return array(
			'invalid_request'         => 'A parameter is missing or wrong, the body has the wrong encoding, or the request did not use HTTPS.',
			'invalid_client'          => 'The `client_id` is missing or unknown (HTTP 401).',
			'invalid_grant'           => 'The code or refresh token is unknown, expired, already used, of another client, or the PKCE verifier or redirect URI does not match. A refresh token used again more than 30 seconds after its rotation also ends the login.',
			'invalid_scope'           => 'A scope is unknown, or a refresh asked for more than the login holds.',
			'unauthorized_client'     => 'The client is not registered for this grant type.',
			'unsupported_grant_type'  => 'The grant type is not supported.',
			'authorization_pending'   => 'Device flow: the person has not decided yet. Keep polling.',
			'slow_down'               => 'Device flow: polling too fast. Add 5 seconds to the interval.',
			'access_denied'           => 'Device flow: the person denied the request.',
			'expired_token'           => 'Device flow: the device code expired. Start again.',
			'invalid_redirect_uri'    => 'Registration: a redirect URI is not `https` or loopback.',
			'invalid_client_metadata' => 'Registration: other client metadata is wrong, for example a confidential client.',
			'temporarily_unavailable' => 'Rate limited (HTTP 429). Retry after the seconds in `Retry-After`.',
		);
	}

	/**
	 * Every code with its statuses, meaning and next step.
	 *
	 * @return array<string,Entry>
	 */
	public static function all(): array {
		return array_merge( ...array_values( self::groups() ) );
	}

	/**
	 * Codes that can come with a status.
	 *
	 * @param int $status HTTP status.
	 * @return list<string>
	 */
	public static function codes_for_status( int $status ): array {
		return array_keys( array_filter( self::all(), static fn ( array $entry ): bool => in_array( $status, $entry['statuses'], true ) ) );
	}

	/**
	 * The catalogue as Markdown, for `docs/developer/api-errors.md`.
	 *
	 * @return string
	 */
	public static function markdown(): string {
		$lines = array(
			'# SiteChorus API errors',
			'',
			'Generated from `src/Api/ErrorCatalogue.php` by `composer run openapi`. Do not edit by hand.',
			'',
			'Every error of a SiteChorus resource route has WordPress\'s error shape with a',
			'stable code for programs and a plain sentence for people:',
			'',
			'```json',
			'{ "code": "sitechorus_edition_not_found", "message": "There is no language with the ID \"fr\".", "data": { "status": 404, "details": { "edition": "fr" } } }',
			'```',
			'',
			'Codes never change meaning. Messages may change and are translated.',
			'',
			'Every error also carries `data.request_id` (the same ULID as the',
			'`X-SiteChorus-Request-Id` header) and `data.next_step`: `text` and `docs`',
			'(always), and where they apply `cli` (a command of the `sitechorus`',
			'command-line tool, which WP-CLI does not have under that name), `wp_cli`',
			'(the same command of WP-CLI, `wp sitechorus …`, where WP-CLI has it) and',
			'`api` (`method` and `path` of the route to call next), filled with the IDs',
			'of the request. The templates are listed below; `{id}`, `{edition}`,',
			'`{key}` and the other placeholders are replaced with the request\'s values.',
			'',
			'Validation problems of SiteChorus\'s own checks are listed in',
			'`data.details.errors` (`field`, `code`, `message`). A parameter or body that',
			'does not match the route\'s schema is refused by WordPress first, with',
			'`sitechorus_invalid_parameter` and each problem in `data.details.params`',
			'(parameter name => sentence).',
			'',
			'```json',
			'{ "code": "sitechorus_segment_locked", "message": "…", "data": { "status": 409, "request_id": "01JD…", "details": {},',
			'  "next_step": { "text": "This part was edited by hand. Resolve it instead of overwriting it.",',
			'    "cli": "sitechorus conflicts resolve 41 --edition en --part blocks/3/p --keep",',
			'    "wp_cli": "wp sitechorus conflicts resolve 41 --edition=en --part=blocks/3/p --keep",',
			'    "api": { "method": "POST", "path": "/content/post/41/conflicts" },',
			'    "docs": "https://www.sitechorus.com/docs/api/errors/#sitechorus_segment_locked" } } }',
			'```',
		);

		foreach ( self::groups() as $group => $codes ) {
			$lines[] = '';
			$lines[] = '## ' . $group;
			$lines[] = '';
			$lines[] = '| Code | Status | Meaning | Next step |';
			$lines[] = '| --- | --- | --- | --- |';

			foreach ( $codes as $code => $entry ) {
				// The anchor is where `next_step.docs` leads (`NextStep::DOCS`).
				$lines[] = sprintf( '| <a id="%1$s"></a>`%1$s` | %2$s | %3$s | %4$s |', $code, implode( ', ', $entry['statuses'] ), $entry['description'], self::step_cell( $entry['next_step'] ) );
			}
		}

		$lines[] = '';
		$lines[] = '## OAuth protocol endpoints';
		$lines[] = '';
		$lines[] = 'The OAuth endpoints (`/oauth/register`, `/oauth/device`, `/oauth/token`,';
		$lines[] = '`/oauth/revoke`) answer in their RFCs\' format instead:';
		$lines[] = '`{ "error": "authorization_pending", "error_description": "..." }`, with';
		$lines[] = 'HTTP 400 unless noted.';
		$lines[] = '';
		$lines[] = '| Error | Meaning |';
		$lines[] = '| --- | --- |';

		foreach ( self::oauth_errors() as $code => $description ) {
			$lines[] = sprintf( '| `%s` | %s |', $code, $description );
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * A next-step template as a Markdown table cell.
	 *
	 * @param array<string,mixed> $step Template.
	 * @phpstan-param Step $step
	 * @return string
	 */
	private static function step_cell( array $step ): string {
		$cell = str_replace( '|', '\\|', $step['text'] );

		if ( isset( $step['cli'] ) ) {
			$cell .= ' `' . $step['cli'] . '`';
		}

		if ( isset( $step['wp_cli'] ) ) {
			$cell .= ' `' . $step['wp_cli'] . '`';
		}

		if ( isset( $step['api'] ) ) {
			$cell .= ' `' . $step['api']['method'] . ' ' . $step['api']['path'] . '`';
		}

		return $cell;
	}

	/**
	 * Example messages and details for codes whose details have a fixed
	 * shape, used in the OpenAPI document instead of the generic example.
	 *
	 * @return array<string,array{message:string,details:array<string,mixed>}>
	 */
	public static function examples(): array {
		return array(
			'sitechorus_slug_taken' => array(
				'message' => 'Another English post already uses the address /tomatoes/.',
				'details' => array(
					'conflicts' => array(
						array(
							'object'         => array(
								'kind' => 'post',
								'id'   => 88,
							),
							'slug'           => 'tomatoes',
							'edition'        => 'en',
							'conflicts_with' => array(
								'kind' => 'post',
								'id'   => 12,
							),
						),
					),
				),
			),
		);
	}

	/**
	 * A catalogue entry.
	 *
	 * @param int[]  $statuses    HTTP statuses.
	 * @phpstan-param list<int> $statuses
	 * @param string $description Meaning.
	 * @param array  $next_step   Next-step template.
	 * @phpstan-param Step $next_step
	 * @return Entry
	 */
	private static function entry( array $statuses, string $description, array $next_step ): array {
		return array(
			'statuses'    => $statuses,
			'description' => $description,
			'next_step'   => $next_step,
		);
	}

	/**
	 * A next-step template.
	 *
	 * @param string      $text     One sentence in the imperative; may hold placeholders when a fallback is given.
	 * @param string|null $cli      `sitechorus` command template.
	 * @param string|null $api      Route to call next, `METHOD /path?query`.
	 * @param string|null $fallback Text when the placeholders in `text` cannot be filled.
	 * @param string|null $wp_cli   WP-CLI command template where only a command in the server's own process helps, without a `sitechorus` command.
	 * @return Step
	 */
	private static function next( string $text, ?string $cli = null, ?string $api = null, ?string $fallback = null, ?string $wp_cli = null ): array {
		$step = array( 'text' => $text );

		if ( null !== $fallback ) {
			$step['fallback'] = $fallback;
		}

		if ( null !== $cli ) {
			$step['cli'] = $cli;

			if ( isset( self::WP_CLI[ $cli ] ) ) {
				$step['wp_cli'] = self::WP_CLI[ $cli ];
			}
		} elseif ( null !== $wp_cli ) {
			$step['wp_cli'] = $wp_cli;
		}

		if ( null !== $api ) {
			list( $method, $path ) = explode( ' ', $api, 2 );
			$step['api']           = array(
				'method' => $method,
				'path'   => $path,
			);
		}

		return $step;
	}
}
