# SiteChorus API errors

Generated from `src/Api/ErrorCatalogue.php` by `composer run openapi`. Do not edit by hand.

Every error of a SiteChorus resource route has WordPress's error shape with a
stable code for programs and a plain sentence for people:

```json
{ "code": "sitechorus_edition_not_found", "message": "There is no language with the ID \"fr\".", "data": { "status": 404, "details": { "edition": "fr" } } }
```

Codes never change meaning. Messages may change and are translated.

Every error also carries `data.request_id` (the same ULID as the
`X-SiteChorus-Request-Id` header) and `data.next_step`: `text` and `docs`
(always), and where they apply `cli` (a command of the `sitechorus`
command-line tool, which WP-CLI does not have under that name), `wp_cli`
(the same command of WP-CLI, `wp sitechorus …`, where WP-CLI has it) and
`api` (`method` and `path` of the route to call next), filled with the IDs
of the request. The templates are listed below; `{id}`, `{edition}`,
`{key}` and the other placeholders are replaced with the request's values.

Validation problems of SiteChorus's own checks are listed in
`data.details.errors` (`field`, `code`, `message`). A parameter or body that
does not match the route's schema is refused by WordPress first, with
`sitechorus_invalid_parameter` and each problem in `data.details.params`
(parameter name => sentence).

```json
{ "code": "sitechorus_segment_locked", "message": "…", "data": { "status": 409, "request_id": "01JD…", "details": {},
  "next_step": { "text": "This part was edited by hand. Resolve it instead of overwriting it.",
    "cli": "sitechorus conflicts resolve 41 --edition en --part blocks/3/p --keep",
    "wp_cli": "wp sitechorus conflicts resolve 41 --edition=en --part=blocks/3/p --keep",
    "api": { "method": "POST", "path": "/content/post/41/conflicts" },
    "docs": "https://www.sitechorus.com/docs/api/errors/#sitechorus_segment_locked" } } }
```

## Requests and logins

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_authentication_required"></a>`sitechorus_authentication_required` | 401 | The route needs a login and the request had none. | Log in first. `sitechorus login {site}` |
| <a id="sitechorus_authentication_failed"></a>`sitechorus_authentication_failed` | 401 | WordPress did not accept the login, for example a wrong application password. | Check the user name and the application password, or log in with a token instead. `sitechorus login {site}` |
| <a id="sitechorus_invalid_token"></a>`sitechorus_invalid_token` | 401 | The bearer token is unknown, expired or disconnected. Refresh it or log in again. Comes with `WWW-Authenticate: Bearer error="invalid_token"`. | Refresh the token, or log in again. `sitechorus login {site}` |
| <a id="sitechorus_https_required"></a>`sitechorus_https_required` | 403 | Tokens only work over HTTPS, except on development hosts (`localhost`, `127.0.0.1`, `::1`, `*.localhost`, `*.test`, `*.local`). | Call the site over HTTPS. |
| <a id="sitechorus_invalid_nonce"></a>`sitechorus_invalid_nonce` | 403 | A cookie login sent an expired or wrong REST nonce. | Reload the page to get a new security token, then try again. |
| <a id="sitechorus_insufficient_scope"></a>`sitechorus_insufficient_scope` | 403 | The login does not hold the scope the route needs. `details.scope` names it; `WWW-Authenticate` says `error="insufficient_scope"`. | Log in again and allow the {scope} permission. `sitechorus login {site} --scope read,write,translate,manage` |
| <a id="sitechorus_forbidden"></a>`sitechorus_forbidden` | 403 | The user lacks the SiteChorus capability for this action. | Ask an administrator to let your account translate on this site. |
| <a id="sitechorus_forbidden_objects"></a>`sitechorus_forbidden_objects` | 403 | The user may not change some of the posts or terms involved. `details.objects` lists them, those the user may not see only as `{"hidden": true}`; nothing was changed. | Ask an editor to make this change, or leave out the objects listed in details.objects. |
| <a id="sitechorus_invalid_parameter"></a>`sitechorus_invalid_parameter` | 400 | A parameter is missing or has the wrong type or value. `details.params` or `details.errors` names each problem. | Fix the parameters named in details and send the request again. |
| <a id="sitechorus_invalid_json"></a>`sitechorus_invalid_json` | 400 | The request body is not valid JSON. | Send the body as valid JSON with Content-Type: application/json. |
| <a id="sitechorus_invalid_cursor"></a>`sitechorus_invalid_cursor` | 400 | The cursor does not belong to this list. Start again without one. | Start the list again without a cursor. |
| <a id="sitechorus_route_not_found"></a>`sitechorus_route_not_found` | 404 | No route matches the address and method. | Check the method and address against the OpenAPI document. `GET /openapi.json` |
| <a id="sitechorus_request_failed"></a>`sitechorus_request_failed` | 400, 500 | WordPress refused the request for another reason. `details.wordpress_code` has its code. | Check details.wordpress_code, then try again. |
| <a id="sitechorus_confirmation_required"></a>`sitechorus_confirmation_required` | 400 | WordPress abilities only: `sitechorus/launch-edition`, `sitechorus/mark-up-to-date` and `sitechorus/resolve-conflict` change the site only with `confirm: true`. The ability was called without it and without `dry_run`; nothing was changed. The REST API asks for no confirmation. | Run it with dry_run: true, show the summary to the person, and run it again with confirm: true if they agree. |

## Idempotency

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_invalid_idempotency_key"></a>`sitechorus_invalid_idempotency_key` | 400 | The `Idempotency-Key` header must be 1 to 255 visible ASCII characters. | Send an Idempotency-Key of 1 to 255 visible ASCII characters. |
| <a id="sitechorus_idempotency_conflict"></a>`sitechorus_idempotency_conflict` | 409 | The key was used before with a different method, route or parameters. | Use a new Idempotency-Key for a different request. |
| <a id="sitechorus_idempotency_in_progress"></a>`sitechorus_idempotency_in_progress` | 409 | A request with this key is still running. Retry after the seconds in `Retry-After`. | Wait for the seconds in Retry-After, then send the same request again. |

## Editions

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_edition_not_found"></a>`sitechorus_edition_not_found` | 404 | No edition has the ID. | List the languages and use one of their IDs. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_edition_exists"></a>`sitechorus_edition_exists` | 409 | An edition with the ID already exists. | Choose another ID, or change the existing language. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_new_edition_hidden"></a>`sitechorus_new_edition_hidden` | 409 | New editions start hidden; launch them afterwards. | Add the language hidden, then launch it when it is ready. |
| <a id="sitechorus_main_edition_change_refused"></a>`sitechorus_main_edition_change_refused` | 409 | Choosing a different main edition is not possible yet. | Keep the current main language. |
| <a id="sitechorus_main_edition_delete_refused"></a>`sitechorus_main_edition_delete_refused` | 409 | The main edition cannot be deleted. | Keep the main language, and delete another one if needed. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_main_edition_must_be_live"></a>`sitechorus_main_edition_must_be_live` | 400 | The main edition cannot be hidden. | Keep the main language live. |
| <a id="sitechorus_main_edition_missing"></a>`sitechorus_main_edition_missing` | 400 | The editions would have no main edition. | Keep exactly one main language. |
| <a id="sitechorus_edition_is_fallback"></a>`sitechorus_edition_is_fallback` | 409 | Another edition falls back to this one. `details.fallbacks` lists them. | Point the languages in details.fallbacks to another fallback first, then delete this one. |
| <a id="sitechorus_edition_has_content"></a>`sitechorus_edition_has_content` | 409 | The edition still has posts or terms. Pass `reassign_to` or `delete_content=true`. | Preview what moves, then pass reassign_to or delete_content. `sitechorus editions delete {id} --reassign-to {main} --dry-run` `wp sitechorus editions delete {id} --reassign-to={main}` `DELETE /editions/{id}?reassign_to={main}&dry_run=true` |
| <a id="sitechorus_trash_refused"></a>`sitechorus_trash_refused` | 409 | With `delete_content=true`: WordPress would not move the posts to the trash, because the site has none (`EMPTY_TRASH_DAYS` is 0, so it would delete them for good) or because another plugin keeps `details.post` out of it. The language and its translations stay; posts that went to the trash before `details.post` can be restored there. | Move the content to another language with reassign_to instead. `sitechorus editions delete {id} --reassign-to {main} --dry-run` `wp sitechorus editions delete {id} --reassign-to={main}` `DELETE /editions/{id}?reassign_to={main}&dry_run=true` |
| <a id="sitechorus_delete_options_conflict"></a>`sitechorus_delete_options_conflict` | 400 | `reassign_to` and `delete_content` were both given. | Pass either reassign_to or delete_content, not both. |
| <a id="sitechorus_reassign_to_same"></a>`sitechorus_reassign_to_same` | 400 | `reassign_to` names the edition being deleted. | Name another language in reassign_to. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_language_not_chosen"></a>`sitechorus_language_not_chosen` | 400 | Admin only: "Add a language" was sent without a language from the list, or with a language the site has already and no region. The API names the language in the body of `POST /editions` instead. | Choose a language from the list. `sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>` `wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>` `POST /editions` |
| <a id="sitechorus_removal_not_confirmed"></a>`sitechorus_removal_not_confirmed` | 400 | Admin only: "Remove this language" was sent without ticking the confirmation. The API asks for no confirmation; run the delete as a dry run first. | Tick the box that confirms the language disappears, then remove it again. `sitechorus editions delete <edition> --reassign-to=<id>` `wp sitechorus editions delete <edition> --reassign-to=<id>` `DELETE /editions/{edition}` |
| <a id="sitechorus_invalid_order"></a>`sitechorus_invalid_order` | 400 | A reorder must list every edition ID exactly once, or `order` is not a whole number. | List every language ID exactly once. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_invalid_edition_id"></a>`sitechorus_invalid_edition_id` | 400 | The edition ID is not lowercase letters and digits with at least one letter, optionally joined by single hyphens, at most 20 characters, or it is reserved (`all`, `none`, `default`). | Use lowercase letters and digits with at least one letter for the ID, optionally joined by hyphens, such as de or de-at. |
| <a id="sitechorus_edition_id_immutable"></a>`sitechorus_edition_id_immutable` | 400 | An edition ID never changes. | Leave the ID out of the change. |
| <a id="sitechorus_invalid_language"></a>`sitechorus_invalid_language` | 400 | The language tag is not a valid BCP 47 tag. | Use a language tag such as de or de-AT. |
| <a id="sitechorus_invalid_locale"></a>`sitechorus_invalid_locale` | 400 | The WordPress locale or fallback locale is not valid. | Use a WordPress locale such as de_DE. |
| <a id="sitechorus_invalid_name"></a>`sitechorus_invalid_name` | 400 | The name or native name is empty or too long. | Fix every field listed in details.errors and send the request again. |
| <a id="sitechorus_invalid_address"></a>`sitechorus_invalid_address` | 400 | The address is not `root`, `prefix` or `domain` with its value. | Fix every field listed in details.errors and send the request again. |
| <a id="sitechorus_invalid_prefix"></a>`sitechorus_invalid_prefix` | 400 | The prefix is not valid or is reserved. | Choose another prefix of lowercase letters, digits and dashes. |
| <a id="sitechorus_invalid_domain"></a>`sitechorus_invalid_domain` | 400 | The domain is not a plain host name. | Use a plain host name such as example.de, without a path. |
| <a id="sitechorus_invalid_direction"></a>`sitechorus_invalid_direction` | 400 | `direction` is not `ltr` or `rtl`. | Use ltr or rtl. |
| <a id="sitechorus_invalid_state"></a>`sitechorus_invalid_state` | 400 | `state` is not `hidden` or `live`. | Use hidden or live. |
| <a id="sitechorus_invalid_content_policy"></a>`sitechorus_invalid_content_policy` | 400 | `content_policy` is not one of the allowed values. | Fix every field listed in details.errors and send the request again. |
| <a id="sitechorus_invalid_update_rule"></a>`sitechorus_invalid_update_rule` | 400 | `update_rule` is not one of the allowed values. | Fix every field listed in details.errors and send the request again. |
| <a id="sitechorus_invalid_flag"></a>`sitechorus_invalid_flag` | 400 | The flag code is not valid. | Fix every field listed in details.errors and send the request again. |
| <a id="sitechorus_invalid_market"></a>`sitechorus_invalid_market` | 400 | The market data is not valid. | Fix every field listed in details.errors and send the request again. |
| <a id="sitechorus_market_required"></a>`sitechorus_market_required` | 409 | Market pages need market details: an edition without them cannot show market pages (`content_policy: "market_pages"`), and an edition that shows market pages cannot lose them. | Choose another content_policy for the language first, or give it market details. `PATCH /editions/{id}` |
| <a id="sitechorus_fallback_edition_not_found"></a>`sitechorus_fallback_edition_not_found` | 400 | The fallback edition does not exist. | List the languages and use one of their IDs. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_fallback_cycle"></a>`sitechorus_fallback_cycle` | 400 | The fallback editions would form a cycle. | Choose a fallback language that does not fall back to this one. |
| <a id="sitechorus_root_address_not_main"></a>`sitechorus_root_address_not_main` | 400 | Only the main edition may use the root address. | Give the language a prefix or a domain. |
| <a id="sitechorus_duplicate_prefix"></a>`sitechorus_duplicate_prefix` | 400 | Another edition uses the prefix. | Choose a prefix no other language uses. |
| <a id="sitechorus_duplicate_domain"></a>`sitechorus_duplicate_domain` | 400 | Another edition uses the domain. | Choose a domain no other language uses. |
| <a id="sitechorus_duplicate_language"></a>`sitechorus_duplicate_language` | 400 | Another edition uses the language tag. | Use the existing language, or give this one a regional tag such as de-AT. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |

## Content and groups

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_object_not_found"></a>`sitechorus_object_not_found` | 404 | No post or term has the ID; for `/media` routes, no media file (attachment) has it. | List the content and use one of its IDs. `sitechorus content list` `GET /content` |
| <a id="sitechorus_type_not_translatable"></a>`sitechorus_type_not_translatable` | 400, 409 | The post type or taxonomy is not translated (409), or can never be (400, settings). | Add the type under Settings → Content first. `GET /settings` |
| <a id="sitechorus_invalid_filter"></a>`sitechorus_invalid_filter` | 400 | A content filter is not valid, for example `status` without `edition`. | Fix the filter named in details.filter. |
| <a id="sitechorus_filter_unsupported"></a>`sitechorus_filter_unsupported` | 400 | Two content filters cannot be combined, for example `modified_after` with terms. | Leave out one of the filters named in details.filters. |
| <a id="sitechorus_group_type_mismatch"></a>`sitechorus_group_type_mismatch` | 409 | Only posts of one post type, or terms of one taxonomy, can be linked. | Link only posts of one post type, or terms of one taxonomy. |
| <a id="sitechorus_groups_would_merge"></a>`sitechorus_groups_would_merge` | 409 | The objects belong to different groups; groups are never merged. | Unlink one of the objects from its group first, then link them. |
| <a id="sitechorus_edition_taken"></a>`sitechorus_edition_taken` | 409 | The group already has a member in the edition. | Open the existing translation in that language instead. `GET /content/{kind}/{id}` |
| <a id="sitechorus_not_an_original"></a>`sitechorus_not_an_original` | 409 | The object is a translation, and only an original (or an object without translations) can be left untranslated in a language or left out of a market language. | Read the object to find its original, and make the change on the original instead. `GET /content/{kind}/{id}` |
| <a id="sitechorus_object_linked"></a>`sitechorus_object_linked` | 409 | The object is linked, so its edition cannot change. Unlink it first. | Unlink the object first, then change its language. `sitechorus translations unlink {kind} {id}` `wp sitechorus unlink {kind} {id} --apply` `DELETE /groups/{group}/members/{kind}/{id}` |
| <a id="sitechorus_slug_taken"></a>`sitechorus_slug_taken` | 409 | Moving content to another edition would give it the same address as a post or term already there: a post of the same type and parent with the same slug, or a term of the same taxonomy and parent with the same slug or name. Or a post cannot be shown as a market page in a language, because another published post already answers at the address it would get there. `details.conflicts` lists every conflict (`object`, `slug`, `edition`, `conflicts_with`); nothing changed, and published slugs are never renamed. Dry runs report the same. A template, template part, synced pattern or navigation menu has no address and is never refused: it gets a free slug instead. | Change the address of one of them, then try again. |
| <a id="sitechorus_not_a_market"></a>`sitechorus_not_a_market` | 409 | The language shows no market pages of the post: it has no market details, or the post is written in it. | Name a language with market details other than the post's own. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_posts_only"></a>`sitechorus_posts_only` | 409 | Only pages, posts and other post types have adapted versions, are kept only in their own language and have equivalents. Categories, tags and other terms do not. | Name a post instead of a term. |
| <a id="sitechorus_has_versions"></a>`sitechorus_has_versions` | 409 | The post has versions in other languages, so it cannot be kept only in its own. | Unlink its versions first, or leave the post out of single languages instead. `sitechorus translations unlink {kind} {id}` `wp sitechorus unlink {kind} {id} --apply` `DELETE /groups/{group}/members/{kind}/{id}` |
| <a id="sitechorus_not_linked"></a>`sitechorus_not_linked` | 409 | The object is not in a group. | Link the object to its translations first. |
| <a id="sitechorus_not_in_group"></a>`sitechorus_not_in_group` | 404 | The object is not a member of the group in the address. | Read the object to find its group, then use that group's ID. `GET /content/{kind}/{id}` |
| <a id="sitechorus_link_needs_two"></a>`sitechorus_link_needs_two` | 400 | Linking needs at least two objects. | Name at least two objects. |
| <a id="sitechorus_duplicate_member"></a>`sitechorus_duplicate_member` | 400 | An object is named twice. | Name each object once. |
| <a id="sitechorus_invalid_status"></a>`sitechorus_invalid_status` | 400 | A copy is saved as `draft` or `publish`. | Use draft or publish. |
| <a id="sitechorus_copy_failed"></a>`sitechorus_copy_failed` | 409 | WordPress could not save the copy; nothing changed. `details.reason` has its error code; for a term, `term_exists` means a term with the same name is already at that level in the edition; for a menu version, WordPress refused the menu or one of its items. | Try again; if it fails again, check the post or term in WordPress. |

## Runs and sources

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_source_not_found"></a>`sitechorus_source_not_found` | 404 | No translation source has the ID. `details.available` lists the sources of the site. | List the translation sources and use one of their IDs. `sitechorus sources list` `wp sitechorus sources list` `GET /sources` |
| <a id="sitechorus_source_not_runnable"></a>`sitechorus_source_not_runnable` | 409 | The source cannot run in the background. The coding agent (`agent`) is the translator itself: it translates through the segments routes. | Translate the parts yourself: fetch them, translate them and send them back. `sitechorus segments get {id} --edition {edition} --json` `wp sitechorus segments get {id} --edition={edition}` `GET /content/{kind}/{id}/segments?edition={edition}` |
| <a id="sitechorus_source_unavailable"></a>`sitechorus_source_unavailable` | 409 | The source is not ready: `details.reason` says why (`needs_wordpress_7`, `ai_unavailable`, `ai_disabled`, `no_ai_provider` for WordPress AI; `no_key`, `key_unreadable` and `key_refused` for DeepL; `not_connected`, `connection_ended` with `details.why` `expired`, `revoked` or `secrets_unreadable`, and `other_site` for UnSpar) and the next step what to do. Per item: the source stopped being available. Nothing was sent. | Set up the source or choose another one. `sitechorus sources list` `wp sitechorus sources list` `GET /sources` |
| <a id="sitechorus_unspar_unreachable"></a>`sitechorus_unspar_unreachable` | 409 | UnSpar did not answer while connecting, testing or disconnecting (no connection, or a timeout). Nothing changed, except that a disconnect still forgets the connection on this site. | Wait a minute, then try again. |
| <a id="sitechorus_unspar_https_required"></a>`sitechorus_unspar_https_required` | 409 | The one-click connection to UnSpar needs the site's admin on HTTPS. Sites without HTTPS connect with a team API key. | Send a team API key as api_key instead. `PATCH /sources/unspar` |
| <a id="sitechorus_unspar_address_mismatch"></a>`sitechorus_unspar_address_mismatch` | 409 | The one-click connection to UnSpar needs the site address (`home`) and the WordPress address (`siteurl`), where the admin and the callback are, on the same host and port. UnSpar binds an approval to the host it was given and refuses to register any other. `details.site` and `details.admin` name the two hosts. Such sites connect with a team API key. | Send a team API key as api_key instead. `PATCH /sources/unspar` |
| <a id="sitechorus_deepl_unreachable"></a>`sitechorus_deepl_unreachable` | 409 | DeepL did not answer while a key was saved or tested (no connection, a timeout, a rate limit or a server error). Nothing changed. | Wait a minute, then try again. |
| <a id="sitechorus_deepl_key_invalid"></a>`sitechorus_deepl_key_invalid` | 400 | DeepL did not accept the API key (`details.errors` names the field `api_key`), or the key was not sent as DeepL shows it. Nothing was stored. | Copy the key again from your DeepL account, under API keys, and send it as api_key. `PATCH /sources/deepl` |
| <a id="sitechorus_unspar_key_invalid"></a>`sitechorus_unspar_key_invalid` | 400 | UnSpar did not accept the team API key, or the key may not register sites. Nothing was stored. | Create a key with the "Translations (SiteChorus)" preset in UnSpar and send it as api_key. `PATCH /sources/unspar` |
| <a id="sitechorus_unspar_approval_other_site"></a>`sitechorus_unspar_approval_other_site` | 409 | UnSpar answered `409 conflict` while registering the site: UnSpar refuses a registration whose host differs from the one the approval was given for, or whose approval is already bound to another site. The new tokens were forgotten. | Connect UnSpar again from this site's Translation sources tab. `POST /sources/unspar/connect` |
| <a id="sitechorus_source_required"></a>`sitechorus_source_required` | 400 | A person or an agent updated the translation last, so there is no source to default to. Name one with `source`. An update that needs no new text needs none. | Name the translation source to use with "source". `sitechorus sources list` `wp sitechorus sources list` `GET /sources` |
| <a id="sitechorus_invalid_selection"></a>`sitechorus_invalid_selection` | 400 | The selection is not one of `{ ids }`, `{ filter }`, `{ all: true }` or `{ job_items_failed_of }`, or one of its values is wrong. | Send the selection as ids, filter, all or job_items_failed_of. |
| <a id="sitechorus_selection_too_large"></a>`sitechorus_selection_too_large` | 400 | One run takes at most 500 pairs of a post and a language. `details.limit` is the most. | Narrow the selection, or start several runs. |
| <a id="sitechorus_estimate_required"></a>`sitechorus_estimate_required` | 409 | The source spends money (WordPress AI uses the site's key), so a run needs `confirm_estimate` with the ID of an estimate made for this request, unless the site runs paid jobs without confirmation or the run sends nothing to the source. | Get an estimate and pass its id as confirm_estimate. `sitechorus translate {id} --edition {edition} --source {source} --dry-run` `wp sitechorus translate {id} --edition={edition} --source={source} --dry-run` `POST /jobs/estimate` |
| <a id="sitechorus_estimate_not_found"></a>`sitechorus_estimate_not_found` | 404 | No estimate has the ID. Estimates are removed a day after they expired. | Get a new estimate; it is valid for an hour. `POST /jobs/estimate` |
| <a id="sitechorus_estimate_expired"></a>`sitechorus_estimate_expired` | 409 | The estimate is older than an hour. | Get a new estimate; it is valid for an hour. `sitechorus translate {id} --edition {edition} --source {source} --dry-run` `wp sitechorus translate {id} --edition={edition} --source={source} --dry-run` `POST /jobs/estimate` |
| <a id="sitechorus_estimate_mismatch"></a>`sitechorus_estimate_mismatch` | 409 | The estimate was made for another request. `details.mismatched` names what differs: `caller` (another user or connection), `source`, `editions`, `operation` (another part for a `take`) or `creation_status`. | Get an estimate for this exact request and confirm that one. `POST /jobs/estimate` |
| <a id="sitechorus_estimate_changed"></a>`sitechorus_estimate_changed` | 409 | The content or the notes changed since the estimate: an item's original changed, the selection resolves to other items, or texts of an earlier run that the estimate reused no longer fit the notes or the glossary. `details.new_estimate` is a new estimate for the request as it is now; when its `items.create` and `items.update` are both 0, the work was done in the meantime. Per item: its original grew after the run started, so it needs more than its share of the estimate; or (UnSpar) UnSpar refused the stored estimate (`estimate_expired`, `estimate_mismatch`, `estimate_exceeded`) and a fresh one for these items costs more than their share of the confirmed estimate. Nothing was sent or reserved for them. | Check details.new_estimate and confirm its id to start the run; for failed items, retry them to see the new price. |
| <a id="sitechorus_estimate_used"></a>`sitechorus_estimate_used` | 409 | The estimate already started a run (its ID is now the run's); one estimate starts one run. | Follow the run that estimate started, or get a new estimate for another run. `GET /jobs` |
| <a id="sitechorus_spending_cap_reached"></a>`sitechorus_spending_cap_reached` | 409 | The run would pass the source's monthly cap. `details` has the `cap`, what is `spent` and `reserved` this month (calendar month, UTC) and what the run `needed`. Nothing was started. | Raise the monthly cap, narrow the run, or wait for next month. `PATCH /sources/{source}` |
| <a id="sitechorus_run_busy"></a>`sitechorus_run_busy` | 409 | Another run of the source is starting at the same moment. Nothing was started. | Wait a moment, then send the same request again. |
| <a id="sitechorus_job_not_found"></a>`sitechorus_job_not_found` | 404 | No run has the ID. | List the runs and use one of their IDs. `sitechorus jobs list` `wp sitechorus jobs list` `GET /jobs` |
| <a id="sitechorus_job_finished"></a>`sitechorus_job_finished` | 409 | The run already ended, so there is nothing to stop. | Retry its failed items as a new run if needed. `POST /jobs` |
| <a id="sitechorus_outcome_unclear"></a>`sitechorus_outcome_unclear` | 409 | Per item: a call to the source may have been processed (it timed out, the connection broke after sending, or the run was interrupted while it waited). It counts as spent and is never sent again automatically. The one exception is a request to UnSpar found unsent after a crash or a lost answer: it is sent again once with the identical body and `Idempotency-Key`, which UnSpar answers with the original job; when UnSpar refuses that resend (`idempotency_conflict`), the replay window of a day has passed, or UnSpar no longer knows the job (`404`), the items fail with this code. | Check the translation, then retry the item as a new run if it is still needed. `sitechorus diff {id} --edition {edition}` `wp sitechorus sync {id} --edition={edition}` `GET /content/{kind}/{id}/sync?edition={edition}` |
| <a id="sitechorus_rate_limited"></a>`sitechorus_rate_limited` | 409 | Per item: the source asked to slow down three times. Nothing was charged. | Wait a few minutes before you retry the failed items. |
| <a id="sitechorus_source_failed"></a>`sitechorus_source_failed` | 409 | Per item: the source refused the request (`details.reason` is `refused`; for DeepL, a key it no longer accepts, after which DeepL is `key_refused` until the key is replaced or DeepL accepts it again at the next check), did not answer (`no_answer`), its server did not accept a request that large (`too_large`, HTTP 413 to a whole request at submission or in a running run's fresh estimate; `details.status` is 413), or the site's DeepL plan has no characters left (`quota_exceeded`, DeepL's 456). Nothing was charged. A refusal's and a used-up plan's next step link to the source's settings (`next_step.link`); the others say to retry, and a retry is estimated anew, where a request still too large is split and a page too large alone is left out with a note. | Retry the failed items; when details.reason is refused or quota_exceeded, check the source under SiteChorus → Settings → Translation sources first. |
| <a id="sitechorus_invalid_answer"></a>`sitechorus_invalid_answer` | 409 | Per item: the source answered, but not in a form SiteChorus can use (not JSON, cut off, or without a part). The call counts as spent. | Retry the failed items; parts already applied are not sent again. |
| <a id="sitechorus_parts_not_applied"></a>`sitechorus_parts_not_applied` | 409 | Per item: the source answered, but some translated parts did not fit the translation as it is now, so they were not applied (`details.parts`). Their texts are kept with the item and the call counts as spent. | Retry the failed items; kept texts are applied without translating them again. |
| <a id="sitechorus_run_interrupted"></a>`sitechorus_run_interrupted` | 409 | Per item: the run was interrupted while working on it three times, so it stopped before anything was sent twice. | Retry the failed items as a new run. |
| <a id="sitechorus_unsupported_language"></a>`sitechorus_unsupported_language` | 409 | The source does not translate into a language of the selection (UnSpar: English, German, Spanish, French, Italian, Dutch, Portuguese and Polish, with any region; DeepL: the target languages DeepL listed at the last key check). `details.editions` names them and `details.languages` the ones it takes. Refused before any call to the provider; UnSpar's own `422 unsupported_language` maps to it too. | Choose another source for these languages, or leave them out. `sitechorus sources list` `wp sitechorus sources list` `GET /sources` |
| <a id="sitechorus_part_too_long"></a>`sitechorus_part_too_long` | 409 | Per item: a part is longer than the source accepts (UnSpar: 20,000 characters of text), so it was never sent; the item's other parts were translated. `details.parts` names it. | Split the part in the editor, or translate it by hand side by side. |
| <a id="sitechorus_insufficient_credits"></a>`sitechorus_insufficient_credits` | 409 | Per item: the source had not enough credits when the item's turn came (UnSpar `402 insufficient_credits`); this item and every later one of the run failed and nothing was charged for them. `details.purchase_url` is UnSpar's purchase page when one is known. | Buy credits, then retry the failed items. |
| <a id="sitechorus_source_connection_ended"></a>`sitechorus_source_connection_ended` | 409 | Per item: the source's connection ended during the run (UnSpar: the refresh failed, or the site was disconnected in UnSpar), so the item was not sent. Requests UnSpar already works on are read again once the site is connected again. | Connect the source again under Translation sources, then retry the failed items. `POST /sources/unspar/connect` |
| <a id="sitechorus_term_not_updated"></a>`sitechorus_term_not_updated` | 409 | Runs create term translations and never update them: the term already has a translation in the edition (`details.term`), so the item was skipped. Terms are translated once and then edited directly. | Edit the translated term directly, or send new texts for its parts. `sitechorus api put /content/term/{id}/translations/{edition}/segments --body @done.json` `wp sitechorus segments apply {id} --kind=term --edition={edition} --file=done.json` `PUT /content/{kind}/{id}/translations/{edition}/segments` |

## Connected tools

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_connection_not_found"></a>`sitechorus_connection_not_found` | 404 | No connection with the ID exists, or it belongs to another user and you may not manage connections. | List your connections and use one of their IDs. `GET /connections` |
| <a id="sitechorus_client_not_found"></a>`sitechorus_client_not_found` | 404 | No registered client has the ID. | List the clients and use one of their IDs. `GET /oauth/clients` |
| <a id="sitechorus_builtin_client"></a>`sitechorus_builtin_client` | 409 | The built-in clients cannot be removed. | End single connections of the client instead. `GET /connections?user=all` |
| <a id="sitechorus_invalid_token_name"></a>`sitechorus_invalid_token_name` | 400 | A personal access token needs a name of 1 to 100 characters. | Name the token with 1 to 100 characters. |
| <a id="sitechorus_invalid_scope"></a>`sitechorus_invalid_scope` | 400 | No scope was chosen, or a scope you may not grant. `details.allowed` lists the ones you may. | Choose scopes from details.allowed. |
| <a id="sitechorus_invalid_expiry"></a>`sitechorus_invalid_expiry` | 400 | A personal access token lasts 1 to 365 days. | Choose 1 to 365 days. |
| <a id="sitechorus_connection_request_not_found"></a>`sitechorus_connection_request_not_found` | 404 | Approval screen: no device login with the code is waiting for a decision. | Start the login again in the tool. `sitechorus login {site}` |
| <a id="sitechorus_unknown_client"></a>`sitechorus_unknown_client` | 400 | Consent screen: the `client_id` is not a known client. | Use a built-in client, or register the tool first. `POST /oauth/register` |
| <a id="sitechorus_invalid_redirect"></a>`sitechorus_invalid_redirect` | 400 | Consent screen: the redirect URI is not registered for the client. | Use a redirect URI registered for the client. |

## Settings

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_unknown_field"></a>`sitechorus_unknown_field` | 400 | The settings have no field with the name. | Read the settings to see the field names. `GET /settings` |
| <a id="sitechorus_invalid_setting"></a>`sitechorus_invalid_setting` | 400 | A setting or site text has a value that is not valid, or names a site text that does not exist. `details.errors` lists every problem with its field, such as `glossary[2].term` or `texts.blogname`. | Fix every field listed in details.errors and send the change again. |

## Media

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_main_edition_media_texts"></a>`sitechorus_main_edition_media_texts` | 409 | The main edition's texts of a media file are its own alt text, caption, title and description, so they are not set here. `details.edit_url` is the file's screen in the WordPress media library. | Change the main language's texts of the file in the WordPress media library. |
| <a id="sitechorus_main_edition_media_versions"></a>`sitechorus_main_edition_media_versions` | 409 | The main edition's pages always show the image itself, so it has no image version. `details.edit_url` is the image's screen in the WordPress media library. | Give the image version to a language other than the main one. `GET /media/{id}/versions` |
| <a id="sitechorus_invalid_media_version"></a>`sitechorus_invalid_media_version` | 400, 409 | The image version breaks a rule; `details.reason` says which. 400 `not_image`: the image or the version is not an image. 400 `same_image`: the version is the image itself, or the same file. 409 `chained`: one level only, so a version has no versions of its own and an image with versions is nobody's version. 409 `taken`: the version already stands in for another image in this edition, named in `details.image`. | Choose another image from the media library as the version. `GET /media/{id}/versions` |
| <a id="sitechorus_media_versions_full"></a>`sitechorus_media_versions_full` | 409 | The image versions of every edition together would be larger than 32 KB (`details.max_bytes`), about 500 images with versions. | Remove image versions that are no longer needed, then set this one again. |

## Menus

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_menu_not_found"></a>`sitechorus_menu_not_found` | 404 | No classic menu has the ID. | List the menus and use one of their IDs. `GET /menus` |
| <a id="sitechorus_main_edition_menu"></a>`sitechorus_main_edition_menu` | 409 | Menus are made in the main edition; versions are for the other editions. | Name another language for the version. `GET /editions` |
| <a id="sitechorus_menu_is_version"></a>`sitechorus_menu_is_version` | 409 | The menu is itself a version of another menu (`details.of`). Versions are made of the main menu. | Make the version from the main menu named in details.of. `GET /menus` |
| <a id="sitechorus_menu_version_exists"></a>`sitechorus_menu_version_exists` | 409 | The menu already has a version in the edition (`details.menu`). Edit it, or unlink it first to make a new one. | Edit the existing version under Appearance → Menus, or unlink it to make a new one. `DELETE /menus/{id}/translations/{edition}` |
| <a id="sitechorus_menu_version_not_found"></a>`sitechorus_menu_version_not_found` | 404 | The menu has no version in the edition, so there is nothing to unlink and no texts to change. | List the menus to see their versions. `GET /menus` |

## Switcher

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_placement_unavailable"></a>`sitechorus_placement_unavailable` | 409 | The switcher cannot be added there in one step: `header` needs a block theme with a header template part, `menu` a menu (`menu_id`, or a menu at the theme's first menu location). `details.placement` names the placement. | Place the switcher yourself: the "Language switcher" block in the Site Editor, the "Language switcher" item under Appearance → Menus, the shortcode [sitechorus_switcher] or the template function sitechorus_switcher(). `sitechorus api get /switcher/placements` `wp sitechorus switcher list` `GET /switcher/placements` |
| <a id="sitechorus_placement_failed"></a>`sitechorus_placement_failed` | 409 | WordPress refused to save the header or the menu item (`details.reason`). Changes made before stay. | Add the switcher in the Site Editor or under Appearance → Menus instead. |

## Site texts

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_main_edition_site_texts"></a>`sitechorus_main_edition_site_texts` | 409 | The main edition's site texts are the site's own options, so they are not set here. `details.edit_url` is Settings → General. | Change the main language's site title and tagline under Settings → General. |
| <a id="sitechorus_site_texts_too_large"></a>`sitechorus_site_texts_too_large` | 409 | All site texts of all editions together would be larger than 32 KB. Nothing was saved. | Shorten or remove some site texts, then send the change again. `GET /site-texts` |

## Strings

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_string_not_found"></a>`sitechorus_string_not_found` | 404 | No text of the string catalogue has the ID. Texts come from scans of the active theme and plugins. | List the texts and use one of their IDs. `GET /strings` |
| <a id="sitechorus_string_placeholder_mismatch"></a>`sitechorus_string_placeholder_mismatch` | 400, 409 | A translation of a theme or plugin text dropped or added a placeholder such as `%s` or `%1$d`, which WordPress fills in. `details.placeholder` names it, `details.problem` says `missing` or `extra`, and `details.form` the plural form. | Keep every placeholder of the original in the translation, and add none. |
| <a id="sitechorus_strings_unsupported"></a>`sitechorus_strings_unsupported` | 409 | The source does not translate theme and plugin texts (its `capabilities.strings` is false). `details.sources` lists the sources that do; nothing was started. | Choose a source that translates theme and plugin texts. `GET /sources` |
| <a id="sitechorus_media_unsupported"></a>`sitechorus_media_unsupported` | 409 | The source does not translate the texts of images (its `capabilities.media` is false), so a `media` selection, or `objects` that name images, cannot use it. `details.sources` lists the sources that do; nothing was started. A run of posts with such a source simply leaves their images out. | Choose a source that translates the texts of images. `GET /sources` |
| <a id="sitechorus_again_unsupported"></a>`sitechorus_again_unsupported` | 409 | Translate again (`again: true`) needs a source that translates in runs, and By hand (`manual`) only copies pages, so it was refused before anything was planned. `details.sources` lists the sources that can; nothing was started. | Choose a source that translates, such as WordPress AI or UnSpar. `GET /sources` |

## Imports

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_polylang_not_found"></a>`sitechorus_polylang_not_found` | 404 | The site has no Polylang data: Polylang's `language` taxonomy has no terms. | Add languages with POST /editions instead. `sitechorus editions list` `wp sitechorus editions list` `GET /editions` |
| <a id="sitechorus_import_blocked"></a>`sitechorus_import_blocked` | 409 | Something blocks the import. `details.blocking` lists each reason with its `code`, `message` and `next_step`; nothing was changed. The preview (`dry_run: true`) lists the same reasons. | Do what each reason in details.blocking says, then preview the import again. `POST /imports/polylang` |
| <a id="sitechorus_import_running"></a>`sitechorus_import_running` | 409 | An import is still working. `details.import` is its ID. | Follow the running import until it ends. `GET /imports/{import}` |
| <a id="sitechorus_import_not_found"></a>`sitechorus_import_not_found` | 404 | No import has the ID. | Start an import, or use the ID its answer gave. `POST /imports/polylang` |
| <a id="sitechorus_import_failed"></a>`sitechorus_import_failed` | 409 | An import stopped because of an unexpected problem on the site (`error` of the import, with its step). It is never retried automatically. | Check the site's error log, then start the import again; it continues where everything still matches. `POST /imports/polylang` |
| <a id="sitechorus_polylang_invalid_code"></a>`sitechorus_polylang_invalid_code` | 409 | Blocking reason: a Polylang language code cannot be an edition ID (it has an underscore, has no letter, is longer than 20 characters, or is `all`, `none` or `default`). | Rename the language's code in Polylang, then preview the import again. |
| <a id="sitechorus_polylang_network_active"></a>`sitechorus_polylang_network_active` | 409 | Blocking reason: Polylang is active for the whole network, so switching it off for this site would switch it off for every site. | Activate Polylang on each site instead of for the whole network, then preview the import again. |
| <a id="sitechorus_polylang_language_missing"></a>`sitechorus_polylang_language_missing` | 409 | Verification problem: a Polylang language has no edition. | Fix what the preview names for this language, then start the import again. `POST /imports/polylang` |
| <a id="sitechorus_polylang_language_differs"></a>`sitechorus_polylang_language_differs` | 409 | Verification problem: a post or term is not in the edition of its Polylang language, usually because it was skipped (a person put it elsewhere). | Set the language of the object named, then start the import again. `PATCH /content/{kind}/{id}` |
| <a id="sitechorus_polylang_two_languages"></a>`sitechorus_polylang_two_languages` | 409 | Verification problem: a post or term has more than one language (`editions`), because two requests gave it one each at the same moment, and the import could not leave it one. Visitors see the first in alphabetical order. | Give the object one language (a linked object keeps the one visitors see unless it is unlinked first, and a trashed post is restored first), or translate its type again and start the import again. The problem's `next_step.text` names the step for the object. `PATCH /content/{kind}/{id}` |
| <a id="sitechorus_polylang_group_differs"></a>`sitechorus_polylang_group_differs` | 409 | Verification problem: a Polylang translation group is not one SiteChorus group with the same members, usually because a person linked them differently. | Link or unlink the objects named, then start the import again. `POST /groups` |
| <a id="sitechorus_polylang_menu_differs"></a>`sitechorus_polylang_menu_differs` | 409 | Verification problem: a theme location does not show the main menu with its versions as Polylang did. | Check the menus and their versions under Appearance → Menus. `GET /menus` |
| <a id="sitechorus_polylang_site_text_missing"></a>`sitechorus_polylang_site_text_missing` | 409 | Verification problem: a translated site title or tagline did not arrive as a site text. | Set the site text of that language. `PATCH /site-texts/{edition}` |
| <a id="sitechorus_polylang_text_missing"></a>`sitechorus_polylang_text_missing` | 409 | Verification problem: texts Polylang translated did not arrive in the string catalogue (text domain `polylang`). | Translate the texts of the text domain polylang. `GET /strings?domain=polylang` |

## Export

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_export_failed"></a>`sitechorus_export_failed` | 500 | The database did not answer in full, or a stored text could not be written as JSON, so no export was made: never one that misses a part. Nothing was changed. | Try again; if it fails again, check the site's error log. `GET /export` |

## Search engines

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_url_not_found"></a>`sitechorus_url_not_found` | 404 | The address is not a page of this site that answers 200: another site's address, a 404, a redirect (`details.redirect` names its target), or an address without a page such as a feed, a sitemap, the admin or REST. | Use the address of a page of this site that answers without a redirect, such as one from its sitemap. |
| <a id="sitechorus_seo_check_unavailable"></a>`sitechorus_seo_check_unavailable` | 409 | WordPress's background tasks (Action Scheduler) are not ready on this site, so nothing would run a check: `POST /seo/check`, also as a dry run, started nothing. WP-CLI checks in its own process without them. | Check from the server's command line, which needs no background tasks. `wp sitechorus seo check --again` |

## Segments

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_segments_unsupported"></a>`sitechorus_segments_unsupported` | 409 | Terms are translated once and then edited directly, so they have no sync state, decisions or updates: `…/sync`, `…/conflicts` and `…/mark-up-to-date` do not apply to them. | Edit the translated term directly; terms are translated once and not kept in step with their original. `GET /content/{kind}/{id}` |
| <a id="sitechorus_format_unavailable"></a>`sitechorus_format_unavailable` | 409 | The post is written in a format whose plugin is not active (Markdown without Githuber MD), so it cannot be segmented. | Activate Githuber MD, then try again. |
| <a id="sitechorus_too_many_segments"></a>`sitechorus_too_many_segments` | 400 | A request sent more than 200 parts. `details.limit` is the most one request takes. | Send at most 200 parts per request, and the rest in another request with the same batch_id. |
| <a id="sitechorus_segments_rejected"></a>`sitechorus_segments_rejected` | 409 | Parts were sent and none of them, and no structural change, could be applied. `details` has the same `applied` (empty), `skipped`, `rejected` and `structure` as a successful answer; each rejected part has its own code. | Fix the parts in details.rejected, or fetch the changed parts again. `sitechorus segments get {id} --edition {edition} --only changed --json` `wp sitechorus segments get {id} --edition={edition} --only=changed` `GET /content/{kind}/{id}/segments?edition={edition}&only=changed` |
| <a id="sitechorus_unknown_segment"></a>`sitechorus_unknown_segment` | 409 | Per part: the original has no part with the key. Keys are valid for one version of the original; fetch the parts again. | Fetch the parts again and use their keys. `sitechorus segments get {id} --edition {edition} --json` `wp sitechorus segments get {id} --edition={edition}` `GET /content/{kind}/{id}/segments?edition={edition}` |
| <a id="sitechorus_source_changed"></a>`sitechorus_source_changed` | 409 | The original changed since its parts were fetched: per part, the `hash` sent no longer matches (`current_hash` is the current one); for a page of parts, the original changed since the first page. | Fetch the changed parts again and apply them with their new hashes. `sitechorus segments get {id} --edition {edition} --only changed --json` `wp sitechorus segments get {id} --edition={edition} --only=changed` `GET /content/{kind}/{id}/segments?edition={edition}&only=changed` |
| <a id="sitechorus_placeholder_mismatch"></a>`sitechorus_placeholder_mismatch` | 400, 409 | A translated text lost, added, renumbered or crossed placeholders such as `<1>…</1>` or `<2/>`. `problems` lists each one. | Keep every <n>…</n> marker from the original in the translation. |
| <a id="sitechorus_text_too_long"></a>`sitechorus_text_too_long` | 400, 409 | A translated text is longer than the part allows (`context.max_length`, 200 characters for an address), or a media text or site text is longer than 1,000 characters (`details.errors` names the field), or a translation of a theme or plugin text is longer than 5,000 characters. Per part of a run, a source's text for a plain part or a block setting that is more than eight times as long as the original and more than 16 KB longer is refused before it is read: the part keeps its old text and the failed item has `details.reason` `answer_size`, so retry it to ask the source again; a failed item without that reason has a text longer than its part allows, which a person has to shorten. | Shorten the text to the part's max_length, a media or site text to 1,000 characters, or a theme or plugin text to 5,000. |
| <a id="sitechorus_part_not_kept"></a>`sitechorus_part_not_kept` | 409 | Per part: the text was written, but the translation does not read it back as one part (a blank line added to a part of a classic text splits it in two, for example), so it still counts as never delivered and is not written again where it is. | Send the part without the added blank line, or fix the translation by hand and mark it as up to date. `sitechorus diff {id} --edition {edition}` `wp sitechorus sync {id} --edition={edition}` `GET /content/{kind}/{id}/sync?edition={edition}` |
| <a id="sitechorus_html_removed"></a>`sitechorus_html_removed` | 409 | Per part of a new translation: WordPress removed HTML from the part (`details.tags`: elements, such as `input`) when it saved the new translation, because the person it was saved for may not post unfiltered HTML (on a network only super admins may, and `DISALLOW_UNFILTERED_HTML` takes the right from everyone; `details.filtered` is false when something else removed it). `details.removed` is the number of parts this happened to, 0 when the page lost something outside its parts, such as an `<iframe>` between two paragraphs (the failed item of a run then names no part for it, and an answer has it in `html_removed`), and `details.locale` the language the item's note is written in (such as `de_DE`), in which an erasure of the person's data writes the note again. The part was not written and the new translation stays a draft. A run keeps the text it received for the part, so a retry by someone who may post any HTML writes it without translating it again and rebuilds the part from the original, HTML included. That retry, and every other update by such a person, also puts back what the page lost outside its parts. For an update of a translation, `details.nothing_written` is true: WordPress filters the whole page whenever it saves it for that person, so it would have removed HTML the page has or gets, and nothing was changed. `details.tags` then also names attributes that would go or get another value (`img srcset`), a style of which it would remove a part (`p style`), addresses in angle brackets (`https://…`), comments (`!-- … --`) and, as `…`, words it takes for a tag (`5 < 6 and 7 > 6`). Texts a run received stay with the item, so a retry by someone who may post any HTML pays nothing again. | Have someone who may publish any HTML do it: retry the failed items, send the parts again, or make the update. `sitechorus diff {id} --edition {edition}` `wp sitechorus sync {id} --edition={edition}` `GET /content/{kind}/{id}/sync?edition={edition}` |
| <a id="sitechorus_unsafe_text"></a>`sitechorus_unsafe_text` | 409 | Per part of a run: a source's text for a plain part (a custom field, an SEO field, a theme or plugin text, an image's alt text or title) or a block setting could run as code where a theme prints it into a link or an attribute: it starts with an executable scheme (`javascript:`, `vbscript:`, or `data:` with a media type a browser runs or shows as a page, such as `text/html` or `image/svg+xml`) that the original does not start with, or it would end an attribute (a `"` or `'` followed by an attribute that runs code or loads something, such as `onmouseover` or `style`, and `=`) where the original has no such quotation mark, or it is so long that PHP gives up on a pattern for it. The part was not written, so it keeps its old text, and a new translation stays a draft. Markup a source adds is not refused but removed: a source's text keeps only the markup the original's part renders, and comments only where the original has one. | Retry the failed items to ask for that part again, or translate it by hand. `sitechorus diff {id} --edition {edition}` `wp sitechorus sync {id} --edition={edition}` `GET /content/{kind}/{id}/sync?edition={edition}` |
| <a id="sitechorus_save_failed"></a>`sitechorus_save_failed` | 409 | WordPress refused to save the post. `details.reason` has its error code; nothing was changed. | Try again; if it fails again, check the post in WordPress. |

## Sync

| Code | Status | Meaning | Next step |
| --- | --- | --- | --- |
| <a id="sitechorus_not_a_translation"></a>`sitechorus_not_a_translation` | 409 | The post is not a translation of another post. | Read the post to see its group, and address the translation through the post it was made from. `GET /content/{kind}/{id}` |
| <a id="sitechorus_tracks_other_source"></a>`sitechorus_tracks_other_source` | 409 | The translation in that edition was made from another post. `details.source` names the post it tracks; address it through that post. | Address the translation through post {source}, the post it was made from. `sitechorus segments get {source} --edition {edition} --json` `wp sitechorus segments get {source} --edition={edition}` `GET /content/post/{source}/segments?edition={edition}` |
| <a id="sitechorus_translation_missing"></a>`sitechorus_translation_missing` | 409 | There is no translation in that edition yet, so there is nothing to mark, settle or apply. | Translate the post first: fetch its parts and send them back. `sitechorus segments get {id} --edition {edition} --json` `wp sitechorus segments get {id} --edition={edition}` `GET /content/{kind}/{id}/segments?edition={edition}` |
| <a id="sitechorus_baseline_unknown"></a>`sitechorus_baseline_unknown` | 409 | The translation is Not checked yet: SiteChorus does not know which version of the original it answers, so a machine update is refused. Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes. Marking does not put it into the run that left it out. | Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes. `sitechorus mark-up-to-date {id} --edition {edition}` `wp sitechorus mark-up-to-date {id} --edition={edition}` `POST /content/{kind}/{id}/mark-up-to-date` |
| <a id="sitechorus_original_not_public"></a>`sitechorus_original_not_public` | 409 | The translation is more public than its original, so no new text is written into it, also not a person's own: `details.reason` is `not_published` when the original is a draft, pending, private or scheduled and the translation is more public (its status comes later in that order, or it lacks the original's password), and `password` when the published original has a password that the scheduled or published translation lacks. `details.post` is the translation and `details.source` the original. Nothing was changed: the translation keeps its text and stays outdated. A run skips the item with this code instead. The password itself never appears. | Publish the original, or give the translation the original's password, then update the translation again. |
| <a id="sitechorus_adapted_version_in_trash"></a>`sitechorus_adapted_version_in_trash` | 409 | The language's version of the post is an adapted version in the trash. It keeps its language, so parts sent for it neither make a translation in its place nor are written into it. `details.post` names it. Nothing was changed. | Ask the person: restoring the adapted version brings it back as it was, and deleting it permanently makes the language free to translate into. `GET /content/{kind}/{id}` |
| <a id="sitechorus_translation_changed"></a>`sitechorus_translation_changed` | 409 | The translation changed after the update was planned (an editor saved it, or another update got there first). Nothing was changed; plan again. | Read the translation's state again, then send the request again. `sitechorus diff {id} --edition {edition}` `wp sitechorus sync {id} --edition={edition}` `GET /content/{kind}/{id}/sync?edition={edition}` |
| <a id="sitechorus_target_changed"></a>`sitechorus_target_changed` | 409 | Per part: the translation of the part changed since it was fetched; the `target_hash` sent no longer matches. `current_hash` is the current one. | Fetch the part again; its translation changed since you fetched it. `sitechorus segments get {id} --edition {edition} --json` `wp sitechorus segments get {id} --edition={edition}` `GET /content/{kind}/{id}/segments?edition={edition}` |
| <a id="sitechorus_segment_locked"></a>`sitechorus_segment_locked` | 409 | Per part: the translation of the part was edited by hand, so it is kept. Settle it as a decision, or send it as edited by hand. | This part was edited by hand. Resolve it instead of overwriting it. `sitechorus conflicts resolve {id} --edition {edition} --part {key} --keep` `wp sitechorus conflicts resolve {id} --edition={edition} --part={key} --keep` `POST /content/{kind}/{id}/conflicts` |
| <a id="sitechorus_translation_busy"></a>`sitechorus_translation_busy` | 409 | Another update of the translation holds its lock. Nothing was changed; try again in a moment. | Wait a moment, then send the same request again. |
| <a id="sitechorus_update_failed"></a>`sitechorus_update_failed` | 409 | The update could not be fitted into the translation. Nothing was changed. | Check the translation side by side, then try again. `sitechorus diff {id} --edition {edition}` `wp sitechorus sync {id} --edition={edition}` `GET /content/{kind}/{id}/sync?edition={edition}` |
| <a id="sitechorus_no_pending_update"></a>`sitechorus_no_pending_update` | 404 | The translation has no update waiting under "Save updates as drafts". | Read the sync state to see what is outstanding. `sitechorus diff {id} --edition {edition}` `wp sitechorus sync {id} --edition={edition}` `GET /content/{kind}/{id}/sync?edition={edition}` |
| <a id="sitechorus_conflict_not_found"></a>`sitechorus_conflict_not_found` | 404 | No decision has the key. Fetch the decisions again. | Fetch the decisions again and use one of their keys. `sitechorus conflicts list {id} --edition {edition}` `wp sitechorus conflicts list {id} --edition={edition}` `GET /content/{kind}/{id}/segments?edition={edition}&only=conflicts` |
| <a id="sitechorus_invalid_resolution"></a>`sitechorus_invalid_resolution` | 400 | A decision is settled with `keep`, `text` or `take`. | Use keep, text or take. |
| <a id="sitechorus_resolution_unavailable"></a>`sitechorus_resolution_unavailable` | 409 | The resolution does not apply to this decision, for example `text` for a part removed from the original. | Keep the part, or remove it with take. |

## OAuth protocol endpoints

The OAuth endpoints (`/oauth/register`, `/oauth/device`, `/oauth/token`,
`/oauth/revoke`) answer in their RFCs' format instead:
`{ "error": "authorization_pending", "error_description": "..." }`, with
HTTP 400 unless noted.

| Error | Meaning |
| --- | --- |
| `invalid_request` | A parameter is missing or wrong, the body has the wrong encoding, or the request did not use HTTPS. |
| `invalid_client` | The `client_id` is missing or unknown (HTTP 401). |
| `invalid_grant` | The code or refresh token is unknown, expired, already used, of another client, or the PKCE verifier or redirect URI does not match. A refresh token used again more than 30 seconds after its rotation also ends the login. |
| `invalid_scope` | A scope is unknown, or a refresh asked for more than the login holds. |
| `unauthorized_client` | The client is not registered for this grant type. |
| `unsupported_grant_type` | The grant type is not supported. |
| `authorization_pending` | Device flow: the person has not decided yet. Keep polling. |
| `slow_down` | Device flow: polling too fast. Add 5 seconds to the interval. |
| `access_denied` | Device flow: the person denied the request. |
| `expired_token` | Device flow: the device code expired. Start again. |
| `invalid_redirect_uri` | Registration: a redirect URI is not `https` or loopback. |
| `invalid_client_metadata` | Registration: other client metadata is wrong, for example a confidential client. |
| `temporarily_unavailable` | Rate limited (HTTP 429). Retry after the seconds in `Retry-After`. |
