# The SiteChorus API

SiteChorus has its own REST API for languages, translation links, content
state and settings. The admin screens, WP-CLI and the API share the same
services and permission rules, so anything the admin can do, the API can do.
In the API a language is called an edition.

The full description is the OpenAPI 3.1 document. Every site serves it at
`/wp-json/sitechorus/v1/openapi.json`, and [openapi.json](openapi.json) is the
same document for tools that build without a running site. Error codes are
listed in [developer/api-errors.md](developer/api-errors.md). The export of
what SiteChorus knows about your content also has a JSON Schema of its own,
[export-schema.json](export-schema.json); see [Export](#export).

## Address

The API root is `https://example.com/wp-json/sitechorus/v1`. Without pretty
permalinks it is `https://example.com/?rest_route=/sitechorus/v1`, and paths
follow it: `?rest_route=/sitechorus/v1/editions`. `GET /` (the discovery
document) is open to everyone and reports the right root as `api.root`, the
permalink mode, the plugin version, the login methods and the languages:
the live ones for everyone, and the hidden ones too for callers with the
`read` scope who may see hidden languages (people who translate or manage
SiteChorus).

## The guide for agents

`GET /guide` is open to everyone and answers `text/markdown`: a short guide
the site writes about itself for coding agents and other tools. It names the
site's languages and the main one, which translation sources are ready and
what they cost (UnSpar charges credits; WordPress AI runs with the site's
own key, so its provider bills that account at its own prices and
estimates count words only; DeepL counts characters against the site's
DeepL plan, and `allowance` says what is left on it; what `usage.cap:
null` means), the login (an
agent starts `sitechorus login https://example.com --no-browser` itself and
hands the person the link and the code) with what each scope allows, the
words the answers use and what they mean to the person (language and
`edition`, original, part and `segment`, the baseline and what
`baseline: null` means, and the states up to date, outdated, draft,
missing and not checked yet), what coverage, status and the launch facts
count and what an estimate counts beyond them (`outside_coverage`, the
words of image texts included), what runs do with the texts of images,
that links in content lead to the page's own language when a page is
served and what `GET /seo/links` counts, when a run's row in Needs
attention goes away or may be dismissed, how to translate pages again and
the offer to do so after a language's translation notes, glossary entries
or market details changed, how to translate a page afresh, what an
estimate reuses from earlier runs, why a run pauses and that it goes on by
itself, every
value the `status` filter takes, the full copy of what SiteChorus knows
(`GET /export`), theme and plugin texts and their scan, and
the three workflows (translate it yourself, run a translation source, keep a
site up to date) with routes and `sitechorus` commands filled in with the
site's language IDs.

It also says what SiteChorus does after each action, so an agent never has
to guess: which translation sources update translations by themselves (for
callers who may see the languages' settings it says per source, such as
"UnSpar updates the translations it made by itself a few minutes after an
original changes" and "WordPress AI does not update translations by
itself"; anonymous callers read how to find out); what each
language's update rule does; that `pending_update: null` means no update is
waiting, not that no run ever happened; that a part edited by hand stays
locked after "keep" or "text" and the next change of the original asks for a
decision again, and that `conflicts` counts only those decisions while
`locked: true` marks every part edited by hand; how to settle a decision
(as the person's own words decide it, such as "I rewrote that paragraph by
hand; keep it", after the dry run, and by asking when their words decide
nothing, in its rules and in its update workflow alike); that only a
source that translates the text itself (WordPress AI, DeepL or UnSpar,
while ready) can take a part, and that a decision's answer says where the
translation then stands (on a dry run, as it would); that a translation
marked as up to date shows as outdated again when the original changes
later; what launching and hiding a language do (a live language shows in
the language switcher only where the site shows one, and
`GET /switcher/placements` says which languages' pages show it; hiding
gives visitors a 404 and makes search engines drop the pages over time, so
it is no harmless undo); what each content policy shows visitors where a
page has no version in a language; what the form of address in the parts'
`notes` asks, and that `default` means the site chose none, so the agent
chooses one and tells the person; and that every delete says what it did.

The guide is always in English. Anonymous callers get only what discovery
shows them; callers with the `read` scope who may see hidden languages also
get those and each language's update rule and content policy. It never contains user names,
tokens or other settings, and each version is reused for a minute.
Discovery links it as `api.guide`, next to `api.docs` (this documentation on
sitechorus.com) and `authentication.login_hint`, the login command.

## Logging in

Tools such as the `sitechorus` command-line tool log in with OAuth 2.1 and get
short-lived tokens tied to your WordPress account. You approve them in
wp-admin, choose what they may do, and can disconnect them at any time on
your profile page. Scripts can use a personal access token or a WordPress
application password.

Send tokens as `Authorization: Bearer ...`. Where the host strips the
`Authorization` header, send `X-SiteChorus-Authorization: Bearer ...` instead;
`GET /` reports in `authentication.authorization_header` whether the header
arrived. Tokens work only on `/wp-json/sitechorus/v1`; they are not a
WordPress login. They need HTTPS, except on development hosts (`localhost`,
`127.0.0.1`, `::1`, `*.localhost`, `*.test`, `*.local`).

### Device login (command-line tools and agents)

1. The tool asks for a code:

   ```sh
   curl -d client_id=sitechorus-cli -d 'scope=read write translate' \
     -d device_name=Laptop https://example.com/wp-json/sitechorus/v1/oauth/device
   ```

   Ask only for what the tool needs: the approval screen offers and ticks
   exactly the scopes in `scope` (every scope when `scope` is left out).
   Ask for `manage` only to change languages, settings or imports.

   The answer has a `user_code` such as `WDJB-MJHT`, the address of the
   approval screen (`verification_uri_complete`), `expires_in: 600` and
   `interval: 5`.
2. You open that address (logging in to WordPress if needed), check that the
   code matches, see the tool and its version, that it connects from the
   command line, the `device_name` it sent (nothing when it sent none) and
   when and from where it asked ("Asked 40 seconds ago from 203.0.113.7"),
   see the permissions ("Read", "Write", "Translate", "Manage", each with
   one line on what it allows), clear anything the tool should not do,
   and allow or deny. After "Allow" the screen names the account and the
   permissions the tool got. A wrong or used code is said under the code
   field.
3. The tool polls `POST /oauth/token` with
   `grant_type=urn:ietf:params:oauth:grant-type:device_code`, `device_code` and
   `client_id` every `interval` seconds. It hears `authorization_pending`,
   `slow_down` (wait five seconds longer), `access_denied`, `expired_token`,
   or gets its tokens:

   ```json
   { "access_token": "sc_at_...", "token_type": "Bearer", "expires_in": 3600,
     "refresh_token": "sc_rt_...", "scope": "read write translate manage",
     "site": { "url": "https://example.com/", "name": "My site", "api_root": "https://example.com/wp-json/sitechorus/v1/" } }
   ```

### Code login with PKCE (apps with a browser)

Send the person to
`/wp-admin/admin.php?page=sitechorus-authorize&response_type=code&client_id=...&redirect_uri=...&scope=...&state=...&code_challenge=...&code_challenge_method=S256`.
They see the same approval card as for a device login: the tool, that it
connects from the browser, where they return to, the permissions it asked
for (ticked, nothing more) and "Allow" and "Deny". After "Allow" they return
to `redirect_uri` with `code` and `state`.
Exchange the code within 60 seconds at `POST /oauth/token` with
`grant_type=authorization_code`, `code`, `redirect_uri`, `code_verifier` and
`client_id`. Only S256 is accepted, a code works once, loopback redirects
(`http://127.0.0.1:<any port>/...`, `http://[::1]:<any port>/...`) may use any
port, and other redirect addresses must match exactly.

### Clients

The built-in clients `sitechorus-cli` and `sitechorus-mcp` need no
registration. Other tools register themselves with `POST /oauth/register`
(JSON, RFC 7591): public clients only, redirect addresses `https` or loopback.
A registration that never completes a login is removed after a day.
Everything is described at `GET /oauth/metadata` (RFC 8414), and at
`/.well-known/oauth-authorization-server` when pretty permalinks work.

### Tokens

- Access tokens (`sc_at_`) live one hour. Refresh them at `POST /oauth/token`
  with `grant_type=refresh_token`, `refresh_token` and `client_id`. Every
  refresh returns a new refresh token (`sc_rt_`); keep the newest. Refresh
  tokens expire after 30 days unused and 90 days after the login.
- Repeating a refresh with the same refresh token within 30 seconds (for
  example two commands running at once) returns another new pair in the same
  login. Using an exchanged refresh token later ends the whole login: it
  looks like a stolen token. The activity log records it.
- `POST /oauth/revoke` with `token` and `client_id` (RFC 7009) signs a tool
  out and ends its login.
- A token request with `_locale=user` in the query, as the `sitechorus`
  CLI sends on every request together with `Accept: application/json`,
  gets answers in the language of the token's person: sentences, numbers
  and dates follow the language in their WordPress profile, or the site's
  when they chose none. Without `_locale=user`, answers use the site's
  language.
- OAuth errors use the RFC format, `{ "error": "invalid_grant",
  "error_description": "..." }`, and token answers are never cached
  (`Cache-Control: no-store`). The endpoints are rate limited (429 with
  `Retry-After`): the token endpoint 60 requests a minute per IP address and
  600 per client, the device endpoint 20 a minute per IP address and 200 per
  client, registration 10 an hour per IP address only. Revoking shares the
  token endpoint's limits.

### Personal access tokens (CI and scripts)

Create one on your profile page (Users → Profile → Connected tools) or with
`POST /tokens` (from a WordPress login, or a token with the `manage` scope):

```sh
curl -u "$LOGIN" -H 'Content-Type: application/json' \
  -d '{"name":"Deploy script","scopes":["read"],"expires_in_days":30}' "$API/tokens"
```

Give it a name, the permissions it needs (never more than your own) and an
expiry of up to one year. Tokens are only created over HTTPS (or on a
development host); otherwise the answer is 403 `sitechorus_https_required`. The token (`sc_pat_`) is shown once, in that
answer or on the profile page right after you create it, and never again.

### Scopes and permissions

| Scope | Allows |
| --- | --- |
| `read` | Reads everything SiteChorus shows (languages, content and its translation state, parts and what changed, coverage and status, runs and estimates, sources with this month's spending, theme and plugin texts and the scan's state, menus, site texts, media texts, the language switcher's placement, what a page tells search engines, the SEO check's findings, settings without secrets, imports, activity and your own connections) and changes nothing. |
| `write` | Changes translations without a translation source: sends parts, copies a page, links and unlinks, moves an unlinked page or term to another language, leaves an original untranslated, marks as up to date, settles a decision with `keep` or `text`, applies or discards a waiting update, translates menus, site texts, media texts and theme and plugin texts, and ends your own connections. It never starts a run and never spends money. |
| `translate` | Starts, estimates, cancels and retries runs with any source, including paid ones, still bound by an estimate the person approved and by the monthly cap, and reads the UnSpar team's balance. Translating one page with a source, updating it with a source and settling a decision with `take` are runs too. Also starts the SEO check, which is free and changes nothing on the site. |
| `manage` | Covers languages (add, change, launch, hide, reorder and delete), settings, translation sources (change, test, add, replace or remove the DeepL key, and connect and disconnect UnSpar), the strings scan, the switcher's placement, imports, the export of what SiteChorus knows about your content, personal access tokens and every connected tool. |

A login never does more than the person's WordPress role allows. The
`sitechorus` tool asks for `read`, `write` and `translate`; a task that
needs `manage` logs in with `--scope read,write,translate,manage`.

You can grant only what your own account may do: the `sitechorus_translate`
capability lets you grant `read`, `write` and `translate`; the
`sitechorus_manage` capability lets you grant `read` and `manage`; with both
(administrators have both) you may grant all four. A person who only manages
cannot grant `write` or `translate`. Your
capabilities are checked again on every request, so a token never does more
than you can, also after your role changes. Application passwords and the
login cookie hold every scope; your role decides.

Each route needs a scope and performs an action of the permission policy,
such as "Copy a post into another edition". Both are checked before anything
runs. The OpenAPI document lists them per route as `x-sitechorus-scope` and
`x-sitechorus-policy-action`. Refusals carry `WWW-Authenticate: Bearer` with
`error="invalid_token"` (401) or `error="insufficient_scope", scope="..."`
(403).

`GET /me` (or `GET /whoami`) shows who you are logged in as, which SiteChorus
capabilities you have, and for tokens the scopes, expiry, client and
connection.

### Application passwords

Use a WordPress application password (Users → Profile → Application
Passwords) with HTTP Basic authentication, or the WordPress login cookie with
a REST nonce in `X-WP-Nonce`, as admin screens do:

```sh
curl -u 'admin:abcd efgh ijkl mnop qrst uvwx' https://example.com/wp-json/sitechorus/v1/me
```

## Routes

| Route | Scope | What it does |
| --- | --- | --- |
| `GET /` | none | Discovery |
| `GET /guide` | none | The guide for agents, in Markdown |
| `GET /me`, `GET /whoami` | any login | The logged-in user |
| `GET /editions`, `GET /editions/{id}` | `read` | Languages, including hidden ones; each with `update_rule` and `update_rule_text`, the sentence that says what the rule does, `content_policy` and `content_policy_text`, the sentence that says what the language shows where a page has no version in it, and `translator_lines`, the English lines every translation source gets for it |
| `POST /editions` | `manage` | Add a language (starts hidden). Its `id` is lowercase letters and digits with at least one letter, optionally joined by hyphens, at most 20 characters, such as `de`, `de-at` or `es-419`; `all`, `none` and `default` are reserved. Another ID is refused with 400 `sitechorus_invalid_edition_id`, whose sentence names the rule |
| `PATCH /editions/{id}` | `manage` | Change a language; `{ "auto_translate_new": "unspar" }` turns on the automatic translation of new pages and posts into it, `null` turns it off |
| `POST /editions/{id}/launch`, `/hide` | `manage` | Make a language live or hide it. Both answer `facts` and `summary` in the dry run and afterwards. A launch's facts count pages and posts (`posts`) apart from categories and tags (`terms`), with `translated` (published, which visitors see), `draft`, `missing`, `left_untranslated` and `market_pages` (pages, and archives of categories and tags, that a market language shows as market pages, which visitors see too) adding up to `total`, and in `sentences` what visitors see of categories and tags without a version (by the content policy), for a market language how many pages and posts stay at the address of the languages it falls back to ("430 pages and posts stay at their German address.", left out when none does), and a warning when no page or post is published there yet. Hiding's facts are `url`, `public` (the pages and posts that start to answer 404) and the Hide dialog's sentences |
| `PUT /editions/{id}/market`, `DELETE /editions/{id}/market` | `manage` | Set a language's market details (`country`, `currency`, `units`, `data`) or remove them; see "Markets" |
| `POST /editions/reorder` | `manage` | `{ "editions": ["en", "de"] }` |
| `POST /editions/{id}/dismiss-offer` | `translate` | "Not now" for the offer to translate a language's pages again after its translation notes, glossary or market details changed (`notes_changed` in `GET /status`), for everyone. "Nothing to dismiss." (`changed: false`) when there is none |
| `DELETE /editions/{id}` | `manage` | With `reassign_to=<id>` or `delete_content=true` (the posts go to the trash; when WordPress does not move one there, the language stays and the answer is 409 `sitechorus_trash_refused`); `moved`, `trashed` and `deleted_terms` name each item with `type` and `title`, and a move that leaves its group names the member that stays there (`group_member`). Each item of `moved` also says what it is afterwards: `post_status`, its `role` in its group and the `original` it is now a translation of, and for a template, template part, synced pattern or navigation menu that could not keep its slug the `new_slug`. `summary` says what was done, also on the real call ("Deleted the language French.", "Moved 4 posts and terms to German.", "German visitors can see the 2 published pages and posts. 1 is not published."). Everything else kept for the language goes with it, so a new language with the same ID starts without it: its notes for translators, its texts for the language suggestion, its address words, its texts on images, its image versions, its offer to translate again, the pages left out of its market pages and its marks on items left untranslated on purpose; an `x_default` that names it becomes null (the main language). `summary` names what goes ("Its notes for translators and its texts on 12 images were deleted with it.", "Its mark on 1 item left untranslated on purpose was deleted with it.", "The default version for search engines went back to German, the main language."; on a dry run "are deleted" and "goes back") |
| `GET /content`, `GET /content/{kind}/{id}` | `read` | Posts and terms with their translation state; one object names each language's version by `title` and gives its `post_status` |
| `PATCH /content/{kind}/{id}` | `write` | `{ "edition": "de" }`: change the language of a post or term that is not linked to translations |
| `POST /content/post/{id}/translations` | `write` to copy, `translate` with `method: "translate"` | Copy a post into a language, or translate it with a source as a run. A copy that is not published carries a `next_step`: it still has the original's text, so translate its parts next. `unlinked_id` names the earlier version the copy replaces when that one is in the trash (see "Translating a page afresh"), else it is null. `html_removed` names what WordPress removed from the copy because you may not publish that HTML; such a copy is always a draft. With `"role": "adaptation"` the copy is an adapted version; see "Markets" |
| `POST /content/term/{id}/translations` | `write` to copy, `translate` with `method: "translate"` | Copy a term into a language with its name, slug and description, or translate it with a source as a run; the parent maps to its translation there, else the term is at the top level |
| `GET /content/post/{id}/segments?edition=` | `read` | The parts of a post to translate, page by page |
| `PUT /content/post/{id}/translations/{edition}/segments` | `write` | Send translated parts back; creates the translation when it is missing, as a draft unless you send `status: "publish"` (the answer's `next_step` says so). Sending the same parts again with `status: "publish"` publishes it; a `slug` part sent for a translation that exists is ignored. Its `summary` says what was done, also on the real call |
| `GET /content/post/{id}/sync` | `read` | Where its translations stand, with a text diff |
| `POST /content/post/{id}/mark-up-to-date` | `write` | `{ "edition": "de" }`; the answer says what was recorded (`recorded`), what later changes of the original do (`next_change`) and which parts still have the original's text (`same_as_original`). To mark every translation that is not checked yet, list them with `GET /content?edition=de&status=unknown_baseline&kind=post` (every page) and call this route for each, or run `wp sitechorus mark-up-to-date --all-not-checked --edition=de` |
| `POST /content/{kind}/{id}/leave-untranslated` | `write` | `{ "edition": "de", "left": true }`: the original stays in its own language in German on purpose, so it is not missing there; `"left": false` takes that back. Needs `edit_post` or `edit_term` on the original |
| `POST /content/post/{id}/market-page` | `write` | `{ "edition": "de-at", "shown": false }`: leave an original out of a market language, so its market address leads to its own address; `"shown": true` shows it there again. Needs `edit_post` on the original; see "Markets" |
| `POST /content/post/{id}/role` | `write` | `{ "role": "adaptation" }`: make a translation an adapted version, which no run updates; `"translation"` takes that back. For a post without versions `"market_only"` keeps it only in its own language, and `null` ends that. Needs `edit_post` on the post; see "Markets" |
| `PUT /content/post/{id}/equivalents` | `write` | `{ "de-at": 98 }`: name the page that stands for this one in a language without being its translation; `null` removes it. Needs `edit_post` on the post; see "Markets" |
| `POST /content/post/{id}/conflicts` | `write` for `keep` and `text`, `translate` for `take` | Settle a decision; `take` translates the part anew as a run. `keep` and `text` answer with `part_state`, `locked` and `next_change`, and with where the translation then stands (`status`, `needs_update` and `conflicts`; for a dry run, as they would be), which `summary` says in a sentence too |
| `POST /content/post/{id}/sync` | `write` with `pending`, `translate` without | `{ "edition": "de", "pending": "apply" }` or `"discard"`; without `pending`, update the translation now as a run |
| `GET /coverage` | `read` | How far each language is translated; `?by=type` per post type and taxonomy. The status counts of a row (`up_to_date`, `outdated`, `missing`, `draft`, `unknown_baseline`, `left_untranslated`, `market_pages`) add up to its `total`; a term with a translation counts as `up_to_date`. `counted` names the post types and taxonomies it counts, with a sentence about what it leaves out. `media` counts per language the images the content shows and how many of them miss a text there (`{ edition, images, missing }`), in a list of its own |
| `GET /status` | `read` | Where the site stands, as the Overview shows it: the setup checklist (`null` without `sitechorus_manage`, while SiteChorus waits for the import from Polylang, and once a language besides the main one is live; step `translate` is done when nothing is missing or a draft in the new language, and `go_live` is `available` from the first published page), at most eight things that need a person, real problems first, in this order: `scheduled_tasks_off` for people with `sitechorus_manage` when WordPress's scheduled tasks are off and background work is overdue, linking to [adding a server cron job](scheduled-tasks.md); automatic updates and then automatic translations that stopped or could not run; runs that stopped or have failed items; open decisions; `run_paused`: runs that wait because their source cannot translate, which go on by themselves, one row per source; outdated translations; `notes_changed`: a language whose translation notes, glossary entries or market details changed, with the offer to translate its pages again and "Not now", `POST /editions/{id}/dismiss-offer`; a hidden language ready to go live; missing language files; and last `not_checked`: page and post translations not checked yet, such as those an import took over, one row per language. The list is cut to eight only once it is in this order, so a row that only says pages are not checked yet never pushes a real problem out. Then running runs, warnings (`plain_permalinks`; `not_public` when search engines are asked not to index the site, so language links are off; one `language_files` warning names every language without WordPress's language files in `editions`; `waiting_for_import`, then the only one, while Polylang is active and no import finished; for callers with `sitechorus_manage`, the market gaps: `market_currency_unusual`, one per market language whose currency, its own or one it takes from a language further down its chain, is not the usual currency of its country, `market_pages_no_kinds` when languages show market pages but no kind of page is chosen, and `market_pages_no_source`, one per language that shows market pages but has no language of its base language in its chain, each with the action that settles it), site facts (`site.scheduled_tasks`: `wp_cron`, `stalled`, `overdue_since` and a `sentence` say whether WordPress's scheduled tasks run, which automatic updates and translations, large runs and cleanups need; `site.auto_translate_new`: per language besides the main one whether new pages and posts are translated into it by themselves, with its `sentence`) and stats |
| `GET /media/{id}/texts` | `read` | The alt text, caption, title and description of a media file in every language |
| `PUT /media/{id}/texts/{edition}` | `write` | Set or remove a media file's texts in a language other than the main one |
| `GET /media/{id}/versions` | `read` | The images each language's pages show instead of an image (image versions), and the images it stands in for |
| `PUT /media/{id}/versions/{edition}` | `write` | `{ "image": 58 }`: the image the language's pages show wherever this one appears, with this image's texts. `summary` says what was done, also on the real call |
| `DELETE /media/{id}/versions/{edition}` | `write` | Remove an image's version in a language, so its pages show the image itself again |
| `GET /menus` | `read` | Classic menus with their locations, language and versions in the other languages; a version lists its texts still the same as in the main menu (`untranslated`) |
| `POST /menus/{id}/translations` | `write` | `{ "edition": "de" }`: make a menu's version in a language; `items.untranslated` and `next_step` name the texts it copied as they are |
| `PUT /menus/{id}/texts/{edition}` | `write` | `{ "items": [ { "item": 812, "title": "…" } ] }`: set labels, descriptions and title attributes of a menu's version; every other field of an item stays. `summary` says what was done, also on the real call |
| `DELETE /menus/{id}/translations/{edition}` | `write` | Unlink a menu's version; both menus stay. `summary` says what was done, also on the real call |
| `GET /site-texts` | `read` | The site title, tagline and other site texts in every language |
| `PUT /site-texts/{edition}` | `write` | Set or remove site texts of a language other than the main one |
| `GET /strings` | `read` | Texts of the theme, the plugins and the site with their translation in one language, 100 per page; `shown=visitors` for only the texts visitors see (default `all`), `context=button` for the texts whose gettext context holds those words. Before the first scan and while one runs, `next_step` says to scan first or to wait |
| `PUT /strings/{id}/translations/{edition}` | `write` | `{ "text": "…" }` or `{ "plural": [...] }`: translate a theme or plugin text; an empty text removes it. `summary` says what was done and whether visitors see it, also on the real call |
| `POST /strings/scan`, `GET /strings/scan` | `manage`, `read` | Collect the texts of the active theme and plugins in the background; follow the scan |
| `POST /jobs/estimate` | `translate` | What a run would send and cost, stored for an hour; `left_out` names the items it leaves out, and why, `outside_coverage` what it counts that `GET /coverage` leaves out, and `reused` the texts of earlier runs it uses for nothing. `note` says why the run would translate nothing, in the sentence `POST /jobs` answers ("Nothing matches the selection, so no run was started.", or for one page its reason, such as "Already up to date."), and is null when there is work |
| `POST /jobs` | `translate` | Start a run in the background; `"again": true` translates versions that exist again (see "Translating again") |
| `GET /jobs`, `GET /jobs/{id}` | `read` | Runs, newest first; one run with its items, or a stored estimate for the user and connection that made it. `paused` says why a run waits for its source and when it tries again, null when it does not |
| `POST /jobs/{id}/cancel` | `translate` | Stop a run |
| `POST /jobs/{id}/dismiss` | `translate` | Remove a run's row from Needs attention, for everyone; the run and Retry stay. "Nothing to dismiss." (`changed: false`) when it has none |
| `GET /sources` | `read` | Translation sources: readiness, spending this month and cap (`usage.cap: null` when no cap is set) |
| `GET /sources/{id}` | `read` | One translation source, as in the list |
| `PATCH /sources/{id}` | `manage` | `{ "monthly_cap": 50000 }`, `{ "auto_update": true }`; for DeepL `{ "api_key": "…" }`, which DeepL checks before it is saved and which is never shown again, and `{ "api_key": null }` to remove it. `fields` lists the settings that changed, and `summary` says what was done, one sentence each ("Saved the DeepL key ending in 3f9a.", "Set the monthly cap of DeepL to 100,000 characters."; "Would …" on a dry run, "Nothing changed." when nothing did), also on the real call |
| `POST /sources/{id}/test` | `manage` | Check that a source works (a real call) |
| `POST /sources/unspar/connect` | `manage` | `{ "return": { "screen": "settings" } }`: UnSpar's approval page to open |
| `GET /sources/unspar/balance` | `translate` | The team's credits and free words, read from UnSpar now (while a purchase is open in another tab) |
| `DELETE /sources/unspar/connection` | `manage` | Disconnect UnSpar. `summary` says what really happens, also on the real call: ended in UnSpar, removed from UnSpar's connected sites for a team key, or only forgotten here (a copy of the site, or a connection that already ended) |
| `POST /groups` | `write` | Link posts or terms as translations; `members` and `assignments` carry `type` and `title`, and `summary` says what changed and what stayed the same, also on the real call |
| `DELETE /groups/{group}/members/{kind}/{id}` | `write` | Unlink one. `summary` says what was done, also on the real call |
| `POST /imports/polylang` | `manage` | `{ "dry_run": true }`: what taking the site over from Polylang would do (200, the report); `{ "dry_run": false }`: start the import (202, the import) |
| `GET /imports/{id}` | `read` (and `sitechorus_manage`) | The import object (bare, like every single resource) with its status, progress, counts, report, verification and next step |
| `GET /settings`, `PATCH /settings` | `read`, `manage` | Settings; `{ "setup": { "translate_by_hand": true } }` and `{ "setup": { "switcher_placed": true } }` answer the setup checklist, `{ "indexnow": { "enabled": true } }` tells search engines about new and changed pages, `market_page_post_types` and `market_page_taxonomies` choose what market languages show (see "Markets"). `summary` says what changed in words ("Would change the translation notes." on a dry run), also on the real call; `notes_changed` lists the languages whose translation instructions change, and `summary` says what that leads to |
| `GET /seo/check` | `read` | What search engines may get wrong about the site's languages: the last finished SEO check, each finding with one next step, and the check that is queued or running |
| `POST /seo/check` | `translate` | Check again in the background (202), or the check that is already at work (200, `changed: false`). Free, and changes nothing on the site |
| `GET /seo/alternates?url=` | `read` | What a page tells search engines: indexable or not, its canonical address and hreflang links; `as_public=true` reports them as if the site were public |
| `GET /seo/links?edition=` | `read` | Where the links in a language's pages and posts lead: to its own pages, to another language's pages that visitors get in this language, or elsewhere |
| `GET /seo/images?edition=` | `read` | Which images on a language's pages and posts have no alt text in it, and which have an image version in another language but not in this one; `items` lists only those, by the list rule (`limit`, `cursor`) |
| `GET /seo/titles?edition=` | `read` | Which titles more than one of a language's published pages and posts use, each page with its original, and whether the pages come from originals with different titles; by the list rule (`limit`, `cursor`) |
| `GET /switcher/placements` | `read` | Where the language switcher is, which languages' pages show it (`sentences`, every language), the last page that asked for a switcher the theme or a plugin prints from PHP (`seen`), and where the setup would add it |
| `POST /switcher/placements` | `manage` | `{ "placement": "header" }` or `{ "placement": "menu", "menu_id": 12 }`: add the switcher in every language (also needs WordPress's `edit_theme_options`) |
| `GET /export` | `manage` | Everything SiteChorus knows about the site as one JSON document: languages, translation links and where the translations came from, choices, translated texts and settings, without keys, tokens or people; see [Export](#export) |
| `GET /activity` | `read` | The activity log, newest first; filters `kind`, `user`, `connection`, `edition`, `object`, `after`, `before` (`sitechorus_manage`) |
| `GET /connections` | `read` | Your connected tools and personal access tokens; `?user=all` for everyone's (`sitechorus_manage`) |
| `DELETE /connections/{id}` | `write` for your own, `manage` for others' | Disconnect a tool or revoke a personal access token. `summary` says what was done, also on the real call |
| `POST /tokens` | `manage` | Create a personal access token for yourself |
| `GET /oauth/clients` | `manage` | Built-in and registered tools |
| `DELETE /oauth/clients/{id}` | `manage` | Remove a registered tool and end its connections. `summary` says what was done, also on the real call |
| `GET /oauth/metadata`, `POST /oauth/register`, `/oauth/device`, `/oauth/token`, `/oauth/revoke` | none | The OAuth endpoints, in their RFC formats |

## Conventions

- JSON in and out, `snake_case` fields, timestamps in ISO 8601 UTC. Posts are
  identified by ID, terms by `term_id`, both with a `kind` (`post` or `term`).
- Lists with pages answer `{ "items": [...], "next_cursor": "..." }`
  (`/editions`, `/content`, `/strings`, `/jobs`, `/connections`,
  `/oauth/clients`, `/activity`). Ask for up to `limit` items (default 50, at
  most 200) and pass `next_cursor` as `cursor` for the next page; it is
  `null` on the last page. A few short lists come whole, without a cursor:
  `GET /menus` answers `{ "menus": [...] }`, `GET /site-texts`
  `{ "main_edition": "en", "texts": [...] }`, `GET /sources`
  `{ "items": [...] }` and `GET /coverage` `{ "by": "edition", "items": [...] }`.
- A single resource answers as the bare object, never wrapped:
  `GET /jobs/{id}` is a run, `GET /editions/{id}` a language,
  `GET /sources/{id}` a source and `GET /imports/{id}` and
  `POST /imports/polylang` an import. Writes answer
  `{ "action", "dry_run", "changed", … }` with the changed resource inside.
- Errors use WordPress's error shape with a stable code and a plain sentence:
  `{ "code": "sitechorus_edition_not_found", "message": "...", "data": { "status": 404, "request_id": "01JD…", "details": {...}, "next_step": {...} } }`.
  `next_step` says what to do: `text` and `docs` (where the code is
  explained) always, and where they apply `cli` (a command of the
  `sitechorus` command-line tool, which is not WP-CLI), `wp_cli` (the same
  command of WP-CLI, `wp sitechorus …`, where WP-CLI has it) and `api`
  (`method` and `path` of the route to call next), with the IDs of your
  request filled in. Branch on `code`, never on `message`. Problems
  SiteChorus finds in the values are all listed in `details.errors`
  (`field`, `code`, `message`); a parameter or body that does not match the
  route's schema is refused by WordPress first, with
  `sitechorus_invalid_parameter` and each problem in `details.params`
  (parameter name => sentence).
- An error never names a post you may not see, such as another author's
  draft. It keeps its `code` and says "This is about a page you may not
  see.", and its `details` are only `{"hidden": true}`. An error about a
  right you lack keeps its sentence and names the posts you may see; the
  others are `{"hidden": true}` in `details.objects`.
- A few successful answers carry a `next_step` too, with the same fields
  as an error's but without `docs`: `text` (a fact, then what to do), and
  `cli`, `wp_cli` and `api` where they apply. In `cli`, a value you still
  have to write appears as a placeholder in angle brackets, such as
  `<text>`, and `text` says what goes there. They are parts that leave a
  new translation of a published page as a draft, a copy that is not
  published, and `GET /strings` before the first scan or while one runs.
  On those answers `next_step` is always there, `null` when there is
  nothing to add, and its `text` is in the language of the answer's other
  sentences. Each finding of `GET /seo/check` has one too, with `docs` and
  often a `link` (`label` and `url`) to the admin page where a person fixes
  it.
- Sending translated parts (`PUT …/segments`), linking, launching and
  hiding a language, settling a decision, marking as up to date, saving a
  theme or plugin text, changing settings and every
  delete (a language, a link, a menu's version, the UnSpar connection, a
  connected tool and a registered tool) answer a `summary` on the real
  call too, saying what was done. A replay repeats it, and WP-CLI prints
  the same sentences.
- Every answer carries `X-SiteChorus-Request-Id`, a ULID to quote when
  asking for help; errors repeat it as `data.request_id`.
- Discovery (`GET /`) links the guide (`api.guide`) and the documentation
  (`api.docs`), names the login command (`authentication.login_hint`), and
  says what the site offers: `features.segments`, `features.coverage`,
  `features.jobs`, `features.sources` (each source's `id`, `ready` and
  `reason`), `features.seo` (the SEO plugin SiteChorus works with,
  `integration`, and its text `fields`), `features.polylang_data` (the site
  has Polylang data no import has taken over) and
  `features.waiting_for_import`, and `limits` (`list_limit_max` 200,
  `segments_per_put` 200, `job_items_max` 500).

### Dry runs

Every write except `POST /tokens` and the OAuth endpoints accepts
`dry_run=true`, as a query parameter or in the JSON body, and answers with what would happen without changing anything: the same
answer as the real call, with `"dry_run": true` and a `summary` of plain
sentences in people's words, which you can show as they are, such as
`"Copy \"Contact\" into German as a draft."` or `"Mark the German
translation of \"About\" as up to date: …"`. Titles and language names
are in the sentences; the IDs stay in the structured fields next to them.
Where the real call changes where a translation stands, the dry run answers
that state as it would be afterwards: leaving a page untranslated answers
its `status` afterwards, and settling a decision (`POST …/conflicts` with
`keep` or `text`, or a part the original no longer has) answers `status`,
`needs_update` and `conflicts` as the real call then answers them, with a
sentence in `summary` such as "The German translation of "Planning the
beds" is then up to date." Run a language
delete as a dry run first to see what moves or goes to the trash:

```sh
curl -u "$LOGIN" -X DELETE 'https://example.com/wp-json/sitechorus/v1/editions/fr?reassign_to=en&dry_run=true'
```

A dry run of a write that starts a run with a paid source (`POST /jobs`,
`POST …/translations` with `method: "translate"`, `POST …/sync` and
`POST …/conflicts` with `take`) is the one exception to "changes nothing":
it stores the estimate for an hour, so you can confirm it. It queues no work
and changes no content.

### Idempotency keys

Send an `Idempotency-Key` header (1 to 255 visible ASCII characters) with a
write to make sure it runs at most once (answers that hand out a token are
never stored, so `POST /tokens` and the OAuth endpoints ignore the key), for example when a network error
leaves you unsure whether it went through:

- a repeat within 24 hours with the same method, address and parameters gets
  the first response again, with `Idempotent-Replayed: true`, also when the
  first was refused;
- the same key with different parameters gets 409
  `sitechorus_idempotency_conflict`;
- a repeat while the first is still running gets 409
  `sitechorus_idempotency_in_progress` with `Retry-After`;
- keys belong to the user (and to the connection of a token login), so two
  people never see each other's results;
- dry runs ignore the key, so you can preview and then send the real call
  with the same key.

Logins and permissions are checked before a stored response is returned,
including access to the posts and terms the write involved: if you may no
longer edit or read them, you get the refusal instead of the stored response.

## Content and translation state

`GET /content` lists posts first, then terms, each by ascending ID. Every
item has its edition, its group and role (`original`, `translation`,
`adaptation` for an adapted version, `null` without versions, or
`market_only` for a post kept only in its own language; see "Markets" for
the last two), a word count (the words in its
translatable parts), links (edit screen, page, API) and `translations`: one
entry per other language with the member's ID, its status, `needs_update`
and `conflicts`.

`source_edition` narrows the list to the objects whose original is in a
language, or in one of several separated by commas: an original or an
unlinked object by its own language, a translation by its original's. The
main language is a value like any other. With `edition` and `status` it
narrows the originals, so `GET /content?edition=fr&status=any&source_edition=en`
lists the English originals with their French versions. A run's
`selection.filter` takes it too, and the Translations screen shows it under
More filters as "Originals in".

The status is the first that applies:

- `missing`: no version in that language. A page or post whose version is
  in the trash counts as missing too, with `id: null`;
- `left_untranslated`: no version in that language, on purpose: the
  original is marked as left untranslated there, or its post type or
  taxonomy is kept in its own language (`untranslated_post_types`,
  `untranslated_taxonomies` in `PATCH /settings`, and WooCommerce's products
  while only `market_page_post_types` names them). The entry's
  `left_untranslated_by` says which (`item`, `type`, `market` or
  `market_only`). Such items are not
  missing, add nothing to `words_to_translate` and are left out of
  "everything missing" runs; a run or copy that names one still translates
  it, and that takes the item's mark back. In a language that shows market
  pages, `market` says that the language does not show the item, which stays
  at its own address; `market_reason` says why, and `taken_by` names the
  page that has its address there (see "Counts" in "Markets"). In every
  language, `market_only` marks a post kept only in the language it is
  written in (see "Markets");
- `market_page`: no version in that language, which shows the item as a
  market page: the version of the nearest language of its fallback chain
  that shares its base language, at the market address the entry gives as
  `url` (see "Markets"). For a category, tag or other term that is its
  archive, with what the language shows of it. Visitors see that page, so an
  item the language shows is `market_page` there even when it, its post type
  or its taxonomy is marked to be left untranslated;
- `draft`: the translation exists but is not published;
- `unknown_baseline` ("Not checked yet"): SiteChorus does not know which
  version of the original it was made from, for example because it was
  linked by hand. Mark it as up to date to start tracking it. Until then,
  a change of the original does not mark it as outdated. Only page
  and post translations are ever Not checked yet: terms have no versions
  to compare, so a term with a translation is `up_to_date` and a term is
  never `draft` or `outdated`;
- `outdated`: the original changed since the translation was made, or a
  part edited by hand needs a decision;
- `up_to_date`.

`needs_update` says whether work is outstanding, also for drafts, and
`conflicts` counts parts edited by hand whose original changed or was
removed (always 0 for an adapted version, in which nothing waits for a
decision). `GET /content/{kind}/{id}` adds `baseline`, SiteChorus's record of
the last time the translation was brought in line with its original (made
from it, updated, or marked as up to date): when (`created_at`), what wrote
it (`source`: `manual` for a copy, a person's own text saved in wp-admin,
"Mark as up to date" or a decision settled with `keep` or `text`; `agent`
for other parts sent through the segments routes; or the ID of the source
whose run wrote it, such as `wordpress-ai`), and who and from where
(`by.user`, `by.channel`). It does not say who made the translation; that
is `origin` below. `baseline: null` means there is no such record: then
`GET …/sync` has an empty `change_set` and `diff: null` because nothing is
compared, not because the texts match. Every Not checked yet translation
is like this.

Every member also has `origin`: where the translation came from, written
once when it is made and never changed by later edits, updates or
decisions. `human` is a person's copy or translation, `agent` a
translation an agent created through the segments workflow,
`machine:<source id>` (such as `machine:wordpress-ai`) one a translation
run created, and `imported` one an importer brought in. A person's copy
that no source has written into yet takes the origin of the first run (or
agent) that delivers text into it. Side by side and What changed say
"Translated by …" from `origin`.

Each member in `GET /content/{kind}/{id}` also says which source wrote the
translation's current state, the last writer (`source`: `manual`, `agent`,
`wordpress-ai`, …, or `null`; the record's `updated_by`), where it came from
(`origin`, as the detail's `origin` of that member: `machine:unspar` stays
after a person corrects a part), how many parts an outdated translation needs
(`changed_parts`: changed, new and removed parts, and one for everything
that changed outside the texts; moves never count, and in an adapted version
the parts a person wrote count too),
whether a translation run is working on that language now (`translating`)
and the address of the published page (`view`, else `null`). Right after
its `id`, each member has `title`: the title of that language's version, or
a term's name, as plain text, `null` for a missing version and for one you
may not read. Name a version by it, never by its `view` address. Next comes
`post_status`: WordPress's status of that version of a page or post
(`publish`, `draft`, `pending`, `private` or `future`), `null` for terms and
wherever `title` is `null`. Visitors see a version only when it is
`publish` and its language is live. Answers
that include this view, such as `translation` in the answer of
`PUT …/segments`, carry it too. The `translations` entries of
`GET /content` list items have no `title`. `equivalents` lists the post's
equivalents by language (`id`, `title`, `status`, `url` and `editable`;
see "Markets").

Every entry of `members`, `translations` and `equivalents` in
`GET /content/{kind}/{id}` says whether you may edit that version or post
(`editable`: WordPress's `edit_post`, or `edit_term` for a term; `false`
for a missing version). Lead a person who may not edit it to its public
address (`view` of a member, `url` of an equivalent) rather than to its
edit screen, which would refuse them. The lists of `GET /content` leave
it out.

`translations` entries, also those of `GET /content` list items, carry
`changed_parts` as well: for an outdated translation, the parts it needed
when it was last compared with its original, so a list compares nothing.
It is `null` for every other status, and for a translation that was not
compared since you updated SiteChorus, until it or its original is saved
again. `members` count the parts now.

`PATCH /content/{kind}/{id}` with `{ "edition": "de" }` changes the language
of a post or term that was written in another language than the one it is
in. It works only for objects that are not linked: a linked one is refused
with 409 `sitechorus_object_linked`, whose next step is to unlink it first.
A post or term that would share its address with one already in that
language is refused with 409 `sitechorus_slug_taken`, and nothing changes. A
template, template part, synced pattern or navigation menu has no address:
it gets a free slug instead, named as `new_slug`. The change needs
`edit_post` or `edit_term` on the object; a dry run answers with `summary`.
An object that two requests at the same moment gave a language each keeps
only the one asked for, also when it already read as that one: `changed` is
`true`, and one `extra_language_removed` entry in Activity says so ("The
post "Pricking out" had two languages. It is now in German only."), with the
language visitors saw, the first of the two in alphabetical order, in
`details.from` and the one it keeps in `details.to`. When those differ, the
entry says it moved: "Moved the post "Pricking out" to German (it was in
English). It had two languages."

A translation follows the post it was made from (`source_id`). A French page
copied from the German one follows the German page: it becomes outdated
when the German page changes, not when the English one does. A run of the
English page leaves it out and says so in `indirect_left_out` (see "What an
estimate leaves out"); a run of the German page updates it.

Filters:

- `edition=de` lists what is in German;
- `edition=de&status=missing` lists the originals that have no German version
  yet (an unlinked post counts as the original of its own group), except
  those left untranslated in German on purpose; `left_untranslated`, `draft`,
  `unknown_baseline`, `outdated` and `up_to_date` work the same way, so
  `edition=de&status=outdated` is everything whose German version needs an
  update;
- `kind`, `post_type`, `taxonomy` and `search` narrow the list;
- `modified_after=2026-01-01T00:00:00Z` works for posts only and limits the
  list to posts. Any offset is respected (`2026-01-01T02:00:00+02:00` is the
  same moment); a time without one is UTC.
- `edition=de-at&status=market_page` lists the pages and posts German
  (Austria) shows as market pages, then the categories, tags and other terms
  whose archives it shows, each with its market address as the entry's
  `url`;
- `edition=de&status=any` lists every original that is not in German
  itself, whatever the state of its German version;
- `edition=de&conflicts=true` lists the originals whose German translation
  has parts edited by hand that need a decision (it needs `edition`, and
  combines with `status`);
- `author=3` lists posts by user 3;
- `include=41,42` lists only those IDs (at most 100).

`conflicts` and `author` work for posts only: they limit the list to posts,
and with `kind=term` or `taxonomy` the answer is 400
`sitechorus_filter_unsupported`.

### Content that stays in one language

Some content stays in its own language on purpose: a guide section, a
shared footer, resources that stay English. Mark it, and it is not missing
in the other languages:

```sh
# One page stays English in German:
curl -X POST "$SITE/wp-json/sitechorus/v1/content/post/41/leave-untranslated" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"edition": "de", "left": true}'
# {"action": "leave_untranslated", "dry_run": false, "changed": true, "object": {"kind": "post", "id": 41},
#  "edition": "de", "left": true, "status": "left_untranslated", "left_untranslated_by": "item"}

# Every guide stays English in every other language:
curl -X PATCH "$SITE/wp-json/sitechorus/v1/settings" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"untranslated_post_types": ["guide"]}'
```

`GET /content?edition=de&status=left_untranslated` lists them, and every
`GET /coverage` row counts them in `left_untranslated`. Visitors of the
German site get the language's listing policy for them, as for any page
without a German version. WP-CLI: `wp sitechorus leave-untranslated post 41
--edition=de` (`--undo` takes it back).

To keep a page or post out of every other language, such as a legal page
for one country, give it the role `market_only` (see "Markets").

### Which types are translated

`translatable_post_types` and `translatable_taxonomies` in `PATCH /settings`
are lists of names, or null for the default: every public type, the parts a
site is built from, and the types a `wpml-config.xml` declares. WooCommerce's
products and the taxonomies only they use are not in the default. A list
replaces the one before, so name every type you want translated.
`translated_now` in `GET /settings` shows the lists in effect, and
`type_notes` what a translation of a product does not get:

```json
"type_notes": {
  "post_types": {
    "product": "WooCommerce products: a translation gets no price, stock, variations or gallery, so visitors cannot buy it."
  },
  "taxonomies": {
    "product_cat": "WooCommerce product categories, tags, brands and attributes: a translation lists only translated products, which visitors cannot buy."
  }
}
```

It names these types whether they are translated or not, and is empty
without WooCommerce. When a change makes one of them translatable, its
`summary` says the sentence too, also on a dry run:

```sh
curl -X PATCH "$SITE/wp-json/sitechorus/v1/settings?dry_run=true" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"translatable_post_types": ["post", "page", "product"]}'
# {"action": "update_settings", "dry_run": true, "changed": true, "fields": ["translatable_post_types"],
#  "summary": ["Would change which content is translated.",
#              "WooCommerce products: a translation gets no price, stock, variations or gallery, so visitors cannot buy it."], …}
```

A `product` type that WooCommerce did not register is translated by default
like any other.

### What a language shows where a page has no version

Each language's `content_policy` (in `GET /editions`, set with
`PATCH /editions/{id}`) decides what its visitors see where a page, post,
category or tag has no version in it, and `content_policy_text` says it
in a sentence in the site's language:

- `hide` ("Leave it out", the default): the language's lists and menus
  show only its own pages, posts, categories and tags, and its home shows
  its own latest posts when the home page has no version. "Dutch lists
  show only Dutch pages. Where a page has no Dutch version, the switcher
  links the Dutch home."
- `fallback` ("Show the original, hidden from search engines"): where its
  own version is missing, the language's lists of pages and posts show the
  version of the nearest language of its fallback chain (its
  `fallback_edition`, that language's fallback, and so on, then the main
  language), and its menus link to that version, also for categories and
  tags. Its lists of categories and tags leave out those without a
  version. A home page or posts page without a version is shown in place,
  with a notice. Search engines are asked not to index the language's
  pages that show only content of other languages. "Dutch lists show the
  English page where a Dutch one is missing. Search engines are asked not
  to index Dutch pages that show only English content."
- `market_pages` ("Show the original as a market page", only for a
  language with market details): where its own version is missing, the
  language shows the chosen kinds of pages (`market_page_post_types` in
  `GET /settings`) of the nearest language of its fallback chain that
  shares its base language, at its own address and with its own details:
  market pages, which search engines index there. So are the archives of
  the chosen categories, tags and other terms (`market_page_taxonomies`)
  that list something there. Other pages, posts and archives stay at their
  own address, and its menus link them there. A language
  whose chain has no language of its base language shows no market pages
  and behaves as `hide`. "German (Austria) shows the chosen kinds of German
  pages at its own address, with its own details, where it has no version
  of its own. Other pages and posts stay at their German address." A chain
  with two such languages names both ("German (Austria) or German pages",
  "their German (Austria) or German address"). See "Markets".

Feeds list only their own language's items under every policy. The main
language never falls back to another language, so its sentence is always
the first one. Under every policy, the switcher links the language's home
from a page that has no version in it (unless the switcher's `missing`
option greys the entry out or leaves it out), and the language's address of
a page that exists only in another language leads to that page.

### One word count

The words of a missing item are the words a new translation of it sends,
counted the way a run's estimate counts them (its parts, its slug and the
search fields of the SEO plugin). `GET /coverage` `words_to_translate`,
`GET /content` `words`, the Overview and `POST /jobs/estimate` `words`
give the same number for the same items. An estimate counts the items its
selection takes, though: `{ "all": true }` also takes site parts and
unpublished originals, which coverage leaves out, and its
`outside_coverage` says how many words they add. UnSpar's own count is
`source_words` in its estimate.

## Markets

A language can carry the details of a market, and a market language can
show market pages: [Markets](developer/markets.md) explains how they work
for visitors and search engines, and what themes read. `GET /` says
`features.markets: true`.

**Market details** are `market` in `GET /editions/{id}`: `null` for a
plain language, else `country` (two capital letters, required), `currency`
(three capital letters, or `null`), `units` (`metric`, the default, or
`imperial`) and `data` (short lowercase keys with text, numbers or true and
false; `{}` by default). Set the whole market at once:

```sh
curl -X PUT "$SITE/wp-json/sitechorus/v1/editions/de-at/market" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"country": "AT", "currency": "EUR", "units": "metric", "data": {"partner_tag": "at-21"}}'
# The language as PATCH /editions/{id} answers it, with
#  "summary": ["German (Austria) now has market details: Austria, Euro, metric units, and 1 extra detail."]
```

`DELETE /editions/{id}/market` removes them; `PATCH /editions/{id}` takes
`market` as well. A field that breaks a rule is 400
`sitechorus_invalid_market`, naming it. A language that shows market pages
cannot lose its details, and one without details cannot show them: both are
409 `sitechorus_market_required`. Every language except the main one has
`fallback_edition` ("Falls back to"); its chain (the language, its
fallback, that language's fallback, and so on, then the main language)
fills in missing details for themes and decides which language a market
page comes from.

**Market pages** need `content_policy: "market_pages"` on the language and
the kinds of pages to show, `market_page_post_types` in `PATCH /settings`
(none by default; only translatable, public post types and WooCommerce's
products, else 400 `sitechorus_invalid_setting`). Where the language has no
published version of such a page, it shows the version of the nearest
language of its chain that shares its base language: German (Austria) shows
the German page, never the English one.

Archives of categories, tags and other terms are chosen on their own, with
`market_page_taxonomies` (none by default; only translatable taxonomies with
public archives and those of WooCommerce's products, else 400
`sitechorus_invalid_setting`):

```sh
curl -X PATCH "$SITE/wp-json/sitechorus/v1/settings" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"market_page_post_types": ["page", "post"], "market_page_taxonomies": ["category"]}'
```

Where German (Austria) has no version of a category, it then shows the
archive of the German one at `/at/category/…`, with its own posts and the
market pages in it, as long as there is at least one. A category German
(Austria) has a version of lists the market pages of its German version too.

List what a language shows with `GET /content?edition=de-at&status=market_page`
(or `wp sitechorus market-pages list --edition=de-at`), and add `kind=post` or
`kind=term` for one of the two; each entry's `url` is the market address.

**Leave a page out** of a market language, so its market address leads to
its own address:

```sh
curl -X POST "$SITE/wp-json/sitechorus/v1/content/post/41/market-page" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"edition": "de-at", "shown": false}'
# {"action": "market_page", "dry_run": false, "changed": true, "object": {"kind": "post", "id": 41},
#  "edition": "de-at", "shown": false, "status": "left_untranslated", "left_untranslated_by": "market",
#  "url": null, "summary": ["/at/impressum/ now leads to /impressum/."]}
```

`"shown": true` takes it back. The mark sits on the original and applies to
its whole group in that language: it stays when another post becomes the
group's original, and goes when the language is deleted. It can be set
before the language shows market pages.

`status`, `left_untranslated_by` and `url` say where the page then stands
in the language. While the language's own version is not published,
`status` is `draft`, `url` is still the market address visitors get until
then, and a second sentence of `summary` says so.

One address shows one page. While another page has the address the page
would get in the language, showing it is 409 `sitechorus_slug_taken`:
`details.conflicts` names that page, and the message says what to do.

```sh
#  "message": "/at/kontakt/ is already the address of \"Kontakt Wien\" in German (Austria), so \"Kontakt\"
#   cannot be shown there. Link the two as versions of each other, or change the address of one of them."
```

The route needs `edit_post` on the original. A translation is 409
`sitechorus_not_an_original`, and a language without market details, or
the post's own, 409 `sitechorus_not_a_market`. The activity log records
`market_page_changed`. WP-CLI: `wp sitechorus market-pages leave-out 41
--edition=de-at` (`--undo` shows it again).

**Adapted versions** are versions whose text differs from their original on
purpose, such as the Austrian one of a German guide. Make one from the page
German (Austria) shows now:

```sh
curl -X POST "$SITE/wp-json/sitechorus/v1/content/post/41/translations" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"edition": "de-at", "role": "adaptation"}'
# 201 {"action": "copy", "dry_run": false, "changed": true, "post_id": 98, "source_id": 41, "edition": "de-at",
#      "role": "adaptation", "status": "draft", …,
#      "summary": ["Made a draft adapted version of \"Coffee grinders\" for German (Austria).",
#                  "Changes of the German page will show on What changed, but nothing updates it automatically."],
#      "next_step": {"text": "The German (Austria) adapted version is a draft with the German text. Change what differs, then publish it.", …}}
```

It starts from the version the language's market page shows (the nearest
published version in the same base language), whichever version the address
names, and from the named post when there is none; `source_id` says which.
It takes that version's slug when the language has it free, so once it is
published it answers where the market page was. For a child page whose
parent has no version in the language, `summary` says which address it gets
instead. `status: "publish"` publishes it at once. `role: "adaptation"` with
`method: "translate"` is 400 `sitechorus_invalid_parameter`: translate it
first, then change its role.

No run, retry or automatic update ever writes an adapted version, so nothing
is sent or charged for it. When its original changes it is `outdated`, and
`GET /content/post/41/segments?edition=de-at&only=changed` lists what
changed. Bring it in line by hand or with `PUT …/segments`, then
`POST …/mark-up-to-date`. Nothing in it waits for a decision: `conflicts` is
0, and `changed_parts` counts the parts a person wrote too. `GET …/sync`
still lists those under `conflicts`, and `POST …/conflicts` settles one when
you want to, also with `take`, which translates exactly that part.

**Change the role** of a version with `POST /content/post/{id}/role`:

```sh
curl -X POST "$SITE/wp-json/sitechorus/v1/content/post/98/role" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"role": "translation"}'
# {"action": "change_role", "dry_run": false, "changed": true, "object": {"kind": "post", "id": 98},
#  "edition": "de-at", "role": "translation", "previous_role": "adaptation", "status": "outdated",
#  "summary": ["Made it a translation again.",
#              "Runs and automatic updates update it from now on; parts edited by hand stay as they are."]}
```

`translation` and `adaptation` need a version made from another post, else
409 `sitechorus_not_a_translation`. Nothing is sent when a version becomes a
translation again; the next run of the post it was made from (`source_id`)
brings it up to date. When that post is itself a translation, such as the
German page of an English original, runs of the original leave the version
out, and `summary` says so: "It was made from the German page. Runs of that
page update it from now on, and automatic updates do when someone edits that
page. Runs of the original leave it out. Parts edited by hand stay as they
are."

**Keep a post only in its own language** with `{"role": "market_only"}`, such
as an Austrian legal page. Every other language then lists it as
`left_untranslated` with `left_untranslated_by: "market_only"`, none shows
it in its lists or as a market page, and runs leave it alone unless they
name it. `{"role": null}` ends that, and so does giving it a version: a copy,
a run that names it, parts sent for it or a link; the answer then says "It
was only in German (Austria); now it has versions." A post that has versions
is 409 `sitechorus_has_versions`.

**Equivalents** are other pages that stand for a page in a language, such as
the review of an Austrian shop for the review of a German one:

```sh
curl -X PUT "$SITE/wp-json/sitechorus/v1/content/post/44/equivalents" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"de-at": 45}'
# {"action": "set_equivalents", "dry_run": false, "changed": true, "object": {"kind": "post", "id": 44},
#  "equivalents": {"de-at": 45}, "linked_back": [{"object": {"kind": "post", "id": 45}, "edition": "de-at"}],
#  "summary": ["Set \"Shop B review\" as the equivalent of \"Shop A review\" in German (Austria).",
#              "\"Shop B review\" now has \"Shop A review\" as its equivalent in German."]}
```

The body maps language IDs to post IDs; `null` removes one, and languages it
does not name stay as they are (`dry_run` in the body is the flag, not a
language). Each post must be in the language it is named for and must not be
a version of this one, else 400 `sitechorus_invalid_parameter` and nothing
changes; a post you may not read is 404 `sitechorus_object_not_found`, like
one that does not exist. The other post gets the way back when it has none
in this post's language yet and you may edit it (`linked_back`); an existing
one is never replaced. Removing an equivalent removes the way back when it
points here.
The language switcher leads to an equivalent where the page has neither a
version nor a market page; `hreflang` links never name one. Deleting a post
for good removes it from every other post's equivalents.

The three routes are for pages, posts and other post types: a category, tag
or other term is 409 `sitechorus_posts_only`. They need `edit_post` on the
post, take `dry_run` and `Idempotency-Key`, and work on every site, with
market details or not. The activity log records `role_changed` and
`equivalents_set`. WP-CLI: `wp sitechorus adapt 41 --edition=de-at`,
`wp sitechorus set-role 98 translation` and
`wp sitechorus equivalents set 44 de-at=45`.

**Counts.** In a market language, a page shown as a market page is
`market_page`, and so is a category, tag or other term whose archive it
shows. What it does not show is `left_untranslated` with
`left_untranslated_by: "market"`, and `market_reason` in the same entry says
why, the first that applies:

- `type`: its post type or taxonomy is not one of `market_page_post_types` and
  `market_page_taxonomies`;
- `left_out`: the page or post is left out of the language
  (`POST /content/post/{id}/market-page`);
- `address`: another published page or term has its address there.
  `taken_by` names it (`kind`, `id`, `edition`, `title`), or is `null` when you
  may not read it. In `GET /content/{kind}/{id}` it also says whether you may
  edit it (`editable`) and where its page is (`view`), so lead a person who
  may not edit it there. Link the two as versions of each other, or change
  the slug of one;
- `empty`: the archive of the term would list nothing there.

```sh
curl -s -H "Authorization: Bearer $TOKEN" \
  "$SITE/wp-json/sitechorus/v1/content?edition=de-at&status=left_untranslated"
# {"items": [{"kind": "post", "id": 52, "title": "Kontakt", …,
#   "translations": {"de-at": {"id": null, "status": "left_untranslated", "left_untranslated_by": "market",
#     "market_reason": "address", "taken_by": {"kind": "post", "id": 61, "edition": "de-at", "title": "Kontakt Wien"}, …}, …}}, …], …}
```

Both fields are `null` for every other status. A page or post that is not
published in any language the market shows is `missing`, as in any other
language. Menus of the language link what it does not show at its own
address. A version of its own always wins, and a draft keeps `draft`. A
market language whose chain has no language of its base language shows no
market pages, so what it lacks is `missing`, as in any other language.

`GET /coverage` counts market pages in `market_pages` (`total = up_to_date +
outdated + missing + draft + unknown_baseline + left_untranslated +
market_pages`), pages and terms alike, and so do the launch facts. An
adapted version whose original changed counts in `outdated` only: no run
writes it, so it is in none of `needs_update`, `conflicts`,
`words_outdated` and `words_to_translate`. `GET /status` treats market
pages and what the language leaves out as settled, in the setup checklist
and in "ready to launch". Runs that take "everything missing" and the
automatic translation of new pages and posts leave both alone; a run or
copy that names a page still makes the version, which then replaces the
market page.

**Market gaps.** For callers with `sitechorus_manage`, `GET /status` adds a
warning for each setup that does less than it seems to, after the other
warnings, each with the `action` that settles it:

```sh
curl -s -H "Authorization: Bearer $TOKEN" "$SITE/wp-json/sitechorus/v1/status" | jq '.warnings'
# [{"kind": "market_currency_unusual", "sentence": "German (Switzerland) uses German's currency, Euro, but Switzerland usually uses Swiss Franc.",
#   "edition": "de-ch",
#   "action": {"label": "Edit German (Switzerland)", "url": "https://example.com/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=de-ch#sitechorus-market-title",
#              "api": "PUT /editions/de-ch/market"}}]
```

- `market_currency_unusual`: a market language's currency, its own or the
  one it takes from a language further down its chain as visitors get it
  (a hidden language in between lends nothing), is not the usual currency
  of its country. Taking other details along the chain is what the chain
  is for and no gap: German (Austria) taking German's euro and hotline is
  fine. A language that uses no currency, or whose country has no usual
  currency SiteChorus knows, gets none. Giving it the usual currency
  settles it.
- `market_pages_no_kinds`: languages show market pages, but
  `market_page_post_types` and `market_page_taxonomies` are both empty, so
  they show none. One warning names them all in `editions`.
- `market_pages_no_source`: a language shows market pages, but no language
  of its chain shares its base language, so it shows none. The sentence is
  its `content_policy_text`; choose another `fallback_edition`.

`wp sitechorus status` lists the same warnings, and the Overview shows them
in its "Your site" card.

**Core REST writes** without a language prefix create posts and terms in
the main language, unless the site's filter `sitechorus_rest_edition` names
another one for the request, such as the language a publishing tool's
application password writes for ([Markets](developer/markets.md#core-rest-writes-in-a-markets-language)).

## Media texts

A media file is the same file in every language. Its alt text, caption,
title and description in the main language are its own fields in the
WordPress media library; other languages can have their own texts, which
German pages, for example, show instead. A text a language does not have
shows in the main language.

```sh
curl -s -u "$USER:$APP_PASSWORD" "$SITE/wp-json/sitechorus/v1/media/57/texts"
# {"id": 57, "main": {"edition": "en", "alt": "Tomato plants", "caption": "", "title": "tomatoes", "description": ""},
#  "editions": {"de": {"alt": null, "caption": null, "title": null, "description": null,
#                      "from_main": ["alt", "caption", "title", "description"]}}}

curl -s -u "$USER:$APP_PASSWORD" -X PUT -H "Content-Type: application/json" \
  -d '{"alt": "Tomatenpflanzen im Hochbeet", "caption": null}' \
  "$SITE/wp-json/sitechorus/v1/media/57/texts/de"
# {"action": "update_media_texts", "dry_run": false, "changed": true, "media": {…as above…}}
```

- A text sets the language's own; `null` or an empty text removes it; a
  field you leave out stays as it is. Each text is at most 1,000
  characters (`sitechorus_text_too_long`, every problem listed in
  `details.errors`).
- The alt text and the title are stored as plain text; the caption and the
  description keep the HTML allowed in posts, unless you may post
  unfiltered HTML.
- The main language is refused (409 `sitechorus_main_edition_media_texts`):
  change those texts in the media library (`details.edit_url`).
- Changing texts needs the translate permission and the right to edit the
  file. Reading them needs a file that is public (attached to a published
  post, or not attached) or one you may edit.

On the site, a language's texts replace the file's own in the `alt` of
images WordPress builds (featured images, galleries), in images in content
that have no alt text of their own (image blocks), in captions, and in the
title and description on the file's attachment page.

Runs translate image texts too. A run that translates pages and posts with
a source that translates image texts (`capabilities.media` in
`GET /sources`: WordPress AI, DeepL and UnSpar) also fills the texts of the images
those pages show (the featured image, `[gallery]` images and images in the
content without an alt text of their own), as items of their own in the
same estimate. You can also translate images on their own:

```sh
curl -s -u "$USER:$APP_PASSWORD" -X POST -H "Content-Type: application/json" \
  -d '{"selection": {"media": {"filter": {"edition": "de", "status": "missing"}}}, "editions": ["de"], "source": "wordpress-ai", "dry_run": true}' \
  "$SITE/wp-json/sitechorus/v1/jobs"
# {"action": "start_run", "dry_run": true, …, "estimate": {"posts": 0, "media": 12, …,
#  "outside_coverage": {"site_parts": 0, "unpublished": 0, "images": 12, "words": 180,
#                       "sentence": "Of these, about 180 words are in the texts of 12 images, whose words the coverage counts leave out."}, …}}
```

- `{ "media": { "ids": [57, 58] } }` names images by their IDs, and
  `objects` take `{ "kind": "media", "id": 57 }` too.
- A run writes a text only where the image has none in that language when
  it writes; a text you or anyone else stored is never changed. Image items
  are `object: { kind: "media", id }` with `post: null`.
- A text longer than 1,000 characters in the main language is never sent,
  since a translation of about that length could not be kept: it does not
  count as missing, and the image's item says so in its `note` ("The
  description of this image is longer than the 1,000 characters its
  translation can have, so nothing was sent. Shorten it to have it
  translated.").
- A source without `capabilities.media` (By hand, the coding agent) is
  refused for an image selection with 409 `sitechorus_media_unsupported`;
  a run of posts with it simply leaves their images out.
- Images that come along with posts do not count toward the 500 items of
  a run; images you select on their own do.
- No run fills an image's texts in the main language (they are the
  image's own texts) or for a post that is itself in the run's language,
  and an image that a waiting or running item already translates into a
  language is left to that run, also when you select it on its own.
- A post that is up to date is skipped, and its images are still filled,
  also through `POST /content/post/{id}/sync`.

In wp-admin, the Media Library's list view has a bulk action "Translate
texts" for people who may translate: it opens the Translate dialog with the
checked images, into the languages where they miss a text. The Overview's
coverage card says per language how many images need texts ("12 images
need texts in English.") and offers "Translate", which selects
`{ "media": { "filter": { "edition": "en", "status": "missing" } } }`.

### Image versions

An image with words in it, such as a logo, a featured image with a
headline or an infographic, can have an image version per language:
another image from the media library that the language's pages show
wherever the image appears. For other images their texts are enough. The
version swaps the file and keeps the image, so it shows with the image's
texts in that language.

```sh
curl -s -u "$USER:$APP_PASSWORD" -X PUT -H "Content-Type: application/json" \
  -d '{"image": 58}' "$SITE/wp-json/sitechorus/v1/media/57/versions/en"
# {"action": "set_media_version", "dry_run": false, "changed": true,
#  "versions": {"id": 57, "title": "Logo",
#               "versions": [{"edition": "en", "image": {"id": 58, "title": "Logo (English)", "url": "…/logo-en.png", "edit_url": "…"}}],
#               "version_of": [], "sentence": "English pages show \"Logo (English)\" instead of this image. …"},
#  "summary": ["Set \"Logo (English)\" as the English version of the image \"Logo\". …"]}

curl -s -u "$USER:$APP_PASSWORD" "$SITE/wp-json/sitechorus/v1/media/57/versions"
curl -s -u "$USER:$APP_PASSWORD" -X DELETE "$SITE/wp-json/sitechorus/v1/media/57/versions/en"
```

- English pages then show the version's file, with its sizes and
  `srcset`, wherever WordPress shows the image: featured images (also a
  translation's while it is still the original's image), images in content
  (found by their `wp-image-<id>` class or by their address, `-scaled`
  files and sizes included), galleries, the custom logo, the site logo
  block, the site icon, and `og:image` and the X image of The SEO
  Framework, Yoast SEO and Rank Math. A translation's own featured image
  shows as it is.
- Only front-end pages change: the stored content, the texts, the admin,
  the editors, the REST API and WP-CLI see the image itself, and so do
  pages without SiteChorus.
- The rules: both are images and different files, only languages other
  than the main one (409 `sitechorus_main_edition_media_versions`), one
  level only, and an image stands in for at most one image in each
  language. Refusals are `sitechorus_invalid_media_version` with
  `details.reason`: 400 `not_image` or `same_image`, 409 `chained` or
  `taken` (which names the image in `details.image`). All versions
  together are at most 32 KB, about 500 images (409
  `sitechorus_media_versions_full`).
- Changing a version needs the translate permission, the right to edit
  the image and a version you may see. A change is in Activity as
  `media_version_changed`.
- In wp-admin, the image's Languages box (Edit more details in the Media
  Library) has "Image for English pages" with "Choose another image",
  "Change" and "Remove", or a number field without JavaScript.

## Menus

A classic menu can have one version per language. On that language's pages
the version replaces the menu wherever it appears: at its theme locations,
in Navigation Menu widgets and wherever a theme or plugin loads the menu.
The menu keeps its item IDs at its locations, and the version has its own.

```sh
curl -s -u "$USER:$APP_PASSWORD" -X POST -H "Content-Type: application/json" \
  -d '{"edition": "de"}' "$SITE/wp-json/sitechorus/v1/menus/12/translations"
# 201 {"action": "translate_menu", "dry_run": false, "changed": true,
#      "menu": {"id": 57, "name": "Main menu (Deutsch)", "edition": "de", "of": 12},
#      "items": {"copied": 9, "mapped": 7, "custom": 2,
#                "left_off": [{"item": 160, "object": {"kind": "post", "id": 88}, "title": "Pricing", "children_moved": 1}],
#                "untranslated": [{"item": 812, "field": "title", "text": "Book a visit"}]},
#      "next_step": {"text": "1 text of \"Main menu (Deutsch)\" is still the same as in \"Main menu\". Change it under Appearance → Menus if it needs a version in German, or with the command, replacing <text> with the German text.",
#                    "cli": "sitechorus menus texts set 12 --edition de --set 812.title=<text>",
#                    "api": {"method": "PUT", "path": "/menus/12/texts/de"}}}

curl -s -u "$USER:$APP_PASSWORD" "$SITE/wp-json/sitechorus/v1/menus"
# {"menus": [{"id": 12, "name": "Main menu", "items": 10, "locations": ["primary"], "edition": "en", "of": null, "versions": {"de": 57}, "untranslated": null},
#            {"id": 57, "name": "Main menu (Deutsch)", "items": 9, "locations": [], "edition": "de", "of": 12, "versions": null,
#             "untranslated": [{"item": 812, "field": "title", "text": "Book a visit"}]}]}

curl -s -u "$USER:$APP_PASSWORD" -X PUT -H "Content-Type: application/json" \
  -d '{"items": [{"item": 812, "title": "Besuch buchen"}]}' \
  "$SITE/wp-json/sitechorus/v1/menus/12/texts/de"
# {"action": "update_menu_texts", "dry_run": false, "changed": true,
#  "menu": {"id": 57, …, "untranslated": []},
#  "summary": ["Changed 1 text of the German version of \"Main menu\"."]}
```

- The version is a copy named "<menu name> (<language name>)". Items that
  point to pages, posts and terms point to their translations, drafts
  included, so you can publish them later. Items without a translation are
  left off (`left_off`) and their children move up to the nearest remaining
  item. Labels, descriptions and title attributes are copied as they are.
  The menu itself is not changed.
- `untranslated` lists a version's texts that are still the same as in the
  main menu: labels (`title`), descriptions and title attributes
  (`attr_title`), each with its item's ID in the version. A text that is the
  same in both languages, such as "FAQ", stays listed. An item of a page,
  post or term without a label of its own shows its page's or term's title,
  so it has no label to list, and language switcher items are never listed.
  Making a version answers the same list in `items.untranslated`, with the
  main menu's item IDs on a dry run, whose `summary` names the texts, and a
  `next_step` while anything is listed. Its `cli` is the command for the
  texts with the item and field of the first listed text, such as
  `sitechorus menus texts set 12 --edition de --set 812.title=<text>`;
  replace `<text>` with the text, and add one `--set` per text. A dry run
  makes no items yet, so there the command says `<item>.<field>`. WP-CLI
  has no command for menu texts.
- `PUT /menus/{id}/texts/{edition}` sets them, at most 200 items at a time
  (`sitechorus menus texts set <id> --edition de --set <item>.<field>=<text>`
  on the command line); `id` is the main menu or its version. A field you leave out stays as it
  is, and an empty `title` makes the item of a page show the page's title
  again; a custom link needs a label. Everything else about an item stays as
  it is, so a page's item keeps pointing to its page. An item that is not
  one of the version's is refused with 400 `sitechorus_invalid_parameter`,
  each problem naming its item in `details.errors`, and nothing changes. The
  answer's `summary` says what was done, on the real call too, and `menu` is
  the version as `GET /menus` lists it. You can change the same texts under
  Appearance → Menus, where the SiteChorus box on the version's screen lists
  them.
- A second version in the same language is refused (409
  `sitechorus_menu_version_exists`); edit it, or unlink it first with
  `DELETE /menus/{id}/translations/{edition}`. Unlinking keeps both menus.
- Making and unlinking versions and changing their texts needs the
  translate permission and WordPress's right to change menus
  (`edit_theme_options`).

On the site, every menu link to a page, post or term points to its
translation in the visitor's language when that translation is published.
Otherwise the language's setting for missing content decides: a language
that shows originals links to the original (or the fallback language's
version), and other languages leave the item out, with its children moving
up. A draft is never linked. A menu without a version works the same way:
its items link to the translations and, when an item has no title of its
own, show the translation's title. Navigation blocks follow the same rule:
a translated navigation post keeps its labels, and one without a
translation also gets the translations' titles.


## Language switcher

Find where the switcher is, and add it to the header (block themes) or a
menu (classic themes) in every language in one step:

```sh
curl -s -u "$USER:$APP_PASSWORD" "$SITE/wp-json/sitechorus/v1/switcher/placements"
# {"found": [], "seen": null, "sentences": ["The switcher is not on the site yet, so visitors can reach other languages only through links."],
#  "placed": false, "suggested": {"placement": "header", "menu_id": null}, "theme": {"kind": "block"}}

curl -s -u "$USER:$APP_PASSWORD" -X POST -H "Content-Type: application/json" \
  -d '{"placement": "header"}' "$SITE/wp-json/sitechorus/v1/switcher/placements"
# {"action": "place_switcher", "dry_run": false, "changed": true, "placement": "header",
#  "changes": [{"kind": "template_part", "id": 210, "slug": "header", "edition": "en", "created": true},
#              {"kind": "template_part", "id": 233, "slug": "header", "edition": "de", "created": false}],
#  "message": "Added the switcher to your header. Open the Site Editor to move or style it.",
#  "links": {"site_editor": "…"}}
```

A switcher that the theme or a plugin prints from PHP (`sitechorus_switcher()`
in a template, `pll_the_languages()`, or the shortcode or the block printed
from code) is stored nowhere, so `found` never lists it. The first
front-end page that asks for it leaves a small record instead, and the
answer names the last such page under `seen`:

```json
{"found": [], "seen": {"how": "template_function", "url": "https://example.com/en/", "at": "2026-11-23T16:20:00Z"},
 "sentences": ["Your theme or a plugin shows the switcher. SiteChorus last saw it on example.com/en/ on November 23, 2026."],
 "placed": true, "suggested": {"placement": "menu", "menu_id": 12}, "theme": {"kind": "classic"}}
```

A page counts when it asks, also when the switcher shows that visitor
nothing because they can see only one language, as before a language goes
live. The record is written at most once a day and counts while its theme
is active and for 30 days after; feeds, embeds, the admin, REST requests,
WP-Cron and WP-CLI never write it. Its `url` is the page's address without
its query string; for search results and pages that answer 404 it is the
home of their language, so the record holds nothing a visitor typed. `placed`, the setup checklist's switcher
step and the launch facts' `switcher_placed` count a switcher that was
found or seen.

- `header` puts the block right after the header's navigation block, or at
  the end of the header, in every language's version of the header. A
  header that is still the theme's file is saved as your site's own header
  first, as the Site Editor does.
- `menu` adds the switcher item at the end of the menu (`menu_id`, default
  the menu at the theme's first menu location) and of its versions in other
  languages.
- Calling it again changes nothing (`"changed": false`). `header` on a
  classic theme answers 409 `sitechorus_placement_unavailable`, whose
  `next_step` names the ways to place the switcher yourself.
- Placing needs `sitechorus_manage` and WordPress's `edit_theme_options`.

`sentences` say in words which languages' pages show the switcher, and
through which header, template or menu, for every language, hidden ones
included. `found` lists every place that holds the switcher, and a
template or template part once per saved copy, under the language that
owns the copy (`edition`). That is not the list of languages the switcher
offers: the switcher lists every live language. A language's pages show
its own copy of the header (or another template part or template), else
the main language's saved copy, else the theme's file; a menu location
shows the language's version of the menu, else the main menu. On a block
theme where English and German saved their own header and French did not:

```json
{
  "found": [
    {"kind": "block", "template_part": "header", "id": 210, "file": null, "edition": "en"},
    {"kind": "block", "template_part": "header", "id": 233, "file": null, "edition": "de"}
  ],
  "sentences": [
    "English and German pages show the switcher in their own copy of the header.",
    "French pages have no header of their own, so they show the English header, with the switcher."
  ],
  "placed": true,
  "suggested": {"placement": "header", "menu_id": null},
  "theme": {"kind": "block"}
}
```

A language with its own copy of the header without the switcher reads
"Dutch pages have their own copy of the header without the switcher, so
they do not show it there. Placing the switcher in the header again adds
it." On a classic theme: "English pages show the switcher in the menu
"Main menu", and German pages in its German version, "Hauptmenü"." and
"French pages have no version of "Main menu", so they show it, with the
switcher." The switcher in a page's content, a navigation menu, a synced
pattern or a menu at no menu location shows only where that is shown, and
gets a sentence of its own. When nothing is found, the sentence says so,
or, after "Place it myself", that SiteChorus cannot see the switcher the
site places itself.

The suggestion bar is the `suggestion` setting (`PATCH /settings`), off by
default:

```sh
curl -s -u "$USER:$APP_PASSWORD" -X PATCH -H "Content-Type: application/json" \
  -d '{"suggestion": {"enabled": true, "texts": {"de": {"message": "Diese Seite gibt es auch auf Deutsch."}}}}' \
  "$SITE/wp-json/sitechorus/v1/settings"
```

When a visitor clicks "No thanks", the bar remembers it in the browser's
`localStorage` (one entry per suggested language) and stays away for that
language for 90 days. This is not a cookie: nothing is sent to the site,
and the page stays the same for every visitor, so caches keep working.

## Site texts

The site title and the tagline, and texts other plugins register, can read
differently in each language. A text a language does not have shows in the
main language.

```sh
curl -s -u "$USER:$APP_PASSWORD" -X PUT -H "Content-Type: application/json" \
  -d '{"texts": {"blogdescription": "Gemüse aus unserem Garten", "blogname": null}}' \
  "$SITE/wp-json/sitechorus/v1/site-texts/de"
# {"action": "update_site_texts", "dry_run": false, "changed": true,
#  "texts": [{"key": "blogname", "label": "Site title", "main": "Birch Garden", "editions": {"de": null}},
#            {"key": "blogdescription", "label": "Tagline", "main": "Vegetables from our garden",
#             "editions": {"de": "Gemüse aus unserem Garten"}}]}
```

- The body is always `{"texts": {key: text}}`, with the keys of
  `GET /site-texts`. A bare object such as `{"blogname": "Birkengarten"}`
  is refused with 400 `sitechorus_invalid_setting`; its message says what to
  send ("Send the texts inside "texts", as an object of keys and texts, such
  as {"texts": {"blogname": "Birkengarten"}}. Nothing was saved."), with
  `details.errors` (field `texts`) and `details.expected`.
- A text sets the language's own, `null` or an empty text removes it, and
  keys you leave out stay as they are. Texts are plain text of at most
  1,000 characters, and all of them together at most 32 KB. Unknown keys and
  wrong values come back together in 400 `sitechorus_invalid_setting`
  (`details.errors`), and nothing is saved.
- The main language's texts are the site's own: change them under
  Settings → General (409 `sitechorus_main_edition_site_texts`).
- Changing site texts needs the manage permission; reading them the
  translate or manage permission.

## Coming from Polylang

A site that runs Polylang can move to SiteChorus in one step. The import
reads Polylang's data straight from the database (Polylang may be active,
inactive or deleted), never changes it, and keeps every address, every ID
and Polylang's language codes. Starting an import (and its preview) needs
the `manage` scope, reading one with `GET /imports/{id}` the `read` scope;
both need the `sitechorus_manage` capability. The guide for the whole move,
from the backup to going back, is [Migrating from Polylang](migrating-from-polylang.md).

```sh
# 1. The preview: writes nothing.
curl -s -u "$USER:$APP_PASSWORD" -X POST -H "Content-Type: application/json" \
  -d '{"dry_run": true}' "$SITE/wp-json/sitechorus/v1/imports/polylang"
# 200 {"dry_run": true, "summary": ["Polylang will be switched off first: …", …,
#      "German lists show only German pages. Where a page has no German version, the switcher links the German home.",
#      "The import takes about a minute. During it, some German pages may not show yet.", …],
#      "report": {"source": "polylang", "polylang_active": true, "nothing_to_import": false,
#                 "languages": [{"code": "en", "name": "English", "locale": "en_US", "address": "/", "main": true,
#                                "action": "reuse", "state": "live", "edition": {"id": "en", "language": "en", …}},
#                               {"code": "de", "name": "Deutsch", "locale": "de_DE", "address": "/de/", "main": false,
#                                "action": "create", "state": "live", "edition": {"id": "de", "content_policy": "hide", …}}],
#                 "content": {"types": [{"kind": "post", "type": "page", "languages": {"en": {"items": 2, "published": 2, "drafts": 0}, …},
#                                        "groups": 2, "linked_pairs": 2, "draft_pairs": 0, "without_language": 0}, …],
#                             "totals": {…}},
#                 "menus": [{"location": "primary", "menu": 30, "versions": [{"edition": "de", "menu": 31, "action": "link"}],
#                            "switcher_items": 2, …}],
#                 "strings": {"site_texts": 2, "catalogue": 2, …}, "media": {…},
#                 "stays_the_same": ["Every page and post keeps its address and ID.", …],
#                 "changes": […], "outside_changes": […], "not_taken_over": […],
#                 "skipped": [], "blocking": [], "going_back": "To go back, deactivate SiteChorus and activate Polylang again. …"}}

# 2. The import: 202, then follow it.
curl -s -u "$USER:$APP_PASSWORD" -X POST -H "Content-Type: application/json" \
  -H "Idempotency-Key: import-polylang-1" \
  -d '{"dry_run": false}' "$SITE/wp-json/sitechorus/v1/imports/polylang"
# 202 {"id": "01JD5A7K3Q8R2M4N6P8S0T2V4W", "source": "polylang", "status": "queued", "step": "prepare", …}
curl -s -u "$USER:$APP_PASSWORD" "$SITE/wp-json/sitechorus/v1/imports/01JD5A7K3Q8R2M4N6P8S0T2V4W"
# {"id": "01JD5A…", "status": "done", "progress": {"done": 212, "total": 212},
#  "counts": {"editions_created": 1, "groups_linked": 106, "objects_assigned": 212, …},
#  "verification": {"passed": true, "problems": [], "problem_count": 0},
#  "next_step": {"text": "Open your site and check a few pages in each language, …"}, …}
```

- Activating SiteChorus while Polylang is active is safe and changes
  nothing until the import starts: SiteChorus is then waiting for the
  import, leaves routing, queries, links, the page language, head tags,
  sitemaps, feeds, the switcher and the editing screens to Polylang, and
  keeps this API, WP-CLI and the import working. `GET /status` has
  `setup: null`, an empty `attention` and one warning of kind
  `waiting_for_import` whose action is this import; discovery says
  `features.waiting_for_import: true`. A site whose import finished never
  waits again, even with Polylang active.
- What maps to what: each Polylang language becomes a language with
  Polylang's code as its ID (the main one renamed to it when SiteChorus
  holds nothing a person made), the locale and a language tag from it; the
  default language is the main one; the others end up live (Polylang Pro's
  inactive languages stay hidden). Every post and term gets its language,
  every translation group becomes a group with the same members (published
  linked page and post translations are "Not checked yet" (linked terms
  are up to date), unpublished ones show as
  Draft), the active theme's menus become menu versions, the site title and
  tagline become site texts, other texts go to the string catalogue (text
  domain `polylang`), and translated media files give their texts to the
  original file.
- What each other language lists where its own page is missing:
  `content_policies` takes one choice per language code, `hide` ("Leave
  it out", the default: only its own pages, and the switcher links its
  home where a page has no version in it) or `fallback` ("Show the
  original": the main language's page where its own is missing, and
  search engines are asked not to index the language's pages that show
  only the main language's content). A
  language SiteChorus already has keeps its own policy unless named. The
  import stores the choice and every batch uses it;
  `report.languages[].edition.content_policy` shows it. Feeds list only
  the items of their own language under both. 400
  `sitechorus_invalid_content_policy` for another value or a code that is
  not one of Polylang's other languages. WP-CLI:
  `--content-policy=hide|fallback` for every language.
- The import switches Polylang off when it starts (its data stays), places
  the main language's menu at a theme location when another menu is there,
  and refreshes the address rules: the stored rules are dropped at the
  start, so the next request builds them without Polylang, and written
  again at the end; `report.outside_changes` names each. It takes about a
  minute on a typical site (`report.changes` says how long for this one);
  meanwhile pages of the other languages that are not placed yet may
  answer 404.
- `POST /imports/polylang` (202) and `GET /imports/{id}` answer the import
  itself, a bare object like every other single resource (no `import`
  wrapper): `id` (a ULID), `source` (`polylang`), `status`, `step`
  (`prepare`, `content`, `menus`, `strings`, `media`, `verify`, `finish`),
  `started_at`, `finished_at`, `started_by`, `progress` (`done`, `total`),
  `counts`, `report`, `skipped`, `verification` (`passed`, `problems`,
  `problem_count`), `error` and `next_step`.
- `status` is `queued`, `running` or `verifying` while it works, then one of
  the final statuses: `done` (verification passed), `done_with_problems`
  (finished; `verification.problems`, each with its next step) or `failed`
  (`error` with the step and the reason; never retried automatically).
  Poll until it is one of the three. Every step is safe to repeat; a second
  import of the same data changes nothing.
- Errors: 404 `sitechorus_polylang_not_found` ("This site has no Polylang
  data."), 409 `sitechorus_import_blocked` (`details.blocking`, each with a
  next step), 409 `sitechorus_import_running` (`details.import`), 404
  `sitechorus_import_not_found`.
- Polylang's language codes become the languages' IDs, so they follow the
  same rule as `POST /editions`. A code that does not, such as `de_formal`
  or `123`, blocks the import: the preview lists
  `sitechorus_polylang_invalid_code` in `blocking` with the code and the
  rule, and the next step is to rename the code in Polylang.
- Discovery (`GET /`) says `features.polylang_data: true` while the site has
  Polylang data and no import has finished, and
  `features.waiting_for_import: true` while Polylang is also active.

## Theme and plugin texts

Texts that are not content, such as a theme's "Read more" or a plugin's
form labels, are collected by a scan and translated per language. Your
translation wins over the theme's or plugin's language pack and survives its
updates.

```sh
curl -s -u "$USER:$APP_PASSWORD" -X POST "$SITE/wp-json/sitechorus/v1/strings/scan"
# 202 {"action": "scan_strings", "dry_run": false, "changed": true,
#      "scan": {"status": "queued", "sentence": "Reading texts from Birkenhof theme and 3 plugins…", …}}
curl -s -u "$USER:$APP_PASSWORD" "$SITE/wp-json/sitechorus/v1/strings?edition=de&status=untranslated&search=read"
# {"items": [{"id": 412, "domain": "birkenhof", "context": null, "text": "Read more", "plural": null,
#             "source": {"kind": "theme", "slug": "birkenhof", "name": "Birkenhof"}, "placeholders": [],
#             "forms": 1, "seen": true, "shown_to_visitors": true, "edition": "de", "status": "untranslated",
#             "translated_by": null, "language_pack": null, "translation": null}],
#  "next_cursor": null, "edition": "de", "counts": {"untranslated": 212, "translated": 40, "all": 252},
#  "files": {"writable": true, "pending": false, "directory": "wp-content/languages/sitechorus", "next_step": null},
#  "next_step": null}
curl -s -u "$USER:$APP_PASSWORD" -X PUT -H "Content-Type: application/json" \
  -d '{"text": "Weiterlesen"}' "$SITE/wp-json/sitechorus/v1/strings/412/translations/de"
```

- Scan first. Before the first scan, with nothing collected, the list is
  empty and its `next_step` says so: "No texts are collected yet. Scan the
  theme and plugins first. The scan runs in the background, and GET
  /strings/scan says when it is done." with `cli` `sitechorus strings scan`,
  `wp_cli` `wp sitechorus strings scan` and `api` `POST /strings/scan`
  (which needs the `manage` scope). While a scan is queued or running, it
  says that the list may be incomplete and to wait until `GET
  /strings/scan` answers `status: "done"`. Otherwise it is `null`, also for
  a list your filters leave empty. `files.next_step` is a different thing:
  a plain sentence about the folder for the compiled files.

- A scan reads each active theme's and plugin's `.pot` file when it ships
  one, and otherwise its PHP files (gettext calls with literal texts), its
  JavaScript files (`__`, `_x`, `_n`, `_nx`), its `block.json` and its
  `theme.json`. Files are read, never run, and nothing leaves the site.
  Texts a theme or plugin builds at runtime (from variables or joined
  pieces) cannot be found this way. Texts that are no longer found keep
  their translations (`seen: false`).
- Your own code adds texts with the filter `sitechorus_strings`: return
  `array( 'text' => 'Opening hours', 'context' => '…', 'domain' => '…' )`
  entries and show them with `__( 'Opening hours', 'sitechorus-site' )`
  (the domain is `sitechorus-site` unless you name one). They are listed
  under "Texts you added".
- Each text says whether visitors see it (`shown_to_visitors`), as the
  scan decided while it still knew where the text came from. Not shown:
  theme.json labels (palette, gradient, font size and style variation
  names), pattern titles and descriptions, and the text of patterns that
  no template or template part uses. A pattern inserted into a post is
  copied into the post's content, so its text is translated as content.
  Everything else counts as shown, and texts from before the scan recorded
  this count as shown until the next scan.
- `shown=visitors` lists only the texts visitors see, as the Strings screen
  does by default; `shown=all`, the default of the API, lists every text,
  so existing clients see no change. `counts` follow `shown`.
- `context` filters by words in the text's gettext context, without regard
  to case, as `search` does for the texts: to find button texts, filter by
  `context=button`. `counts` follow it, and a run's selection of texts by
  filter takes it too (`{ "strings": { "filter": { "context": "button" } } }`).
- `status` is `untranslated`, `translated` or `all`; a text the language
  pack translates counts as translated (`translated_by: "language_pack"`,
  its text in `language_pack`) but is never copied. `domain` takes a text
  domain or the theme's or plugin's slug (`site` for your own texts).
- A translation keeps every placeholder of the original (`%s`, `%1$d`) and
  adds none: 400 `sitechorus_string_placeholder_mismatch` ("Keep %s;
  WordPress fills it in."). A text with plural forms takes `plural` with
  one text per plural form of the language (`forms`). Translations keep the
  HTML allowed in posts unless you may post unfiltered HTML.
- The answer's `summary` comes on the dry run ("Translate "Read more" into
  German.") and the real call. The real call says what happened: "Saved
  "Weiterlesen" as the German text of "Read more".", "Removed the German
  translation of "Read more". The language pack's text or the original
  shows instead." or "Nothing changed." After a saved text, a second
  sentence says whether visitors see it: "Visitors do not see this text;
  it shows only in the admin." for a text that is not `shown_to_visitors`,
  "Visitors do not see it yet, because SiteChorus cannot write its
  language files." while the folder below cannot be written, "German is
  hidden, so visitors see it once German goes live." for a hidden
  language, and otherwise "Visitors of German see it wherever the theme or
  plugin shows this text." The first of these that applies is the one you
  get.
- Each change writes the language's file for the text domain,
  `wp-content/languages/sitechorus/<site>/<language>/<domain>.l10n.php`.
  `<site>` is the site's table prefix without its trailing underscore,
  such as `wp`, so every site, also each site of a network or of one code
  base that serves several sites, keeps its files in a folder of its own
  and never changes another site's. `files.directory` names the folder to
  make writable, `wp-content/languages/sitechorus`. When the folder cannot
  be written, `files.writable` is false with a next step; the translation
  is saved and written as soon as the folder can be written.
- Runs translate texts too: `POST /jobs` with `{ "selection": { "strings":
  { "filter": { "status": "untranslated" } } }, "editions": ["de"],
  "source": "wordpress-ai" }`, or `{ "strings": { "ids": [412, 413] } }`.
  Only sources whose `capabilities.strings` is true take texts (409
  `sitechorus_strings_unsupported` otherwise). A text you translated
  yourself is never overwritten by a run.

## Translating it yourself

An agent or a script can be the translator: it needs no translation source,
key or account. The routes name the post a translation is made from
(usually the original) and the language to translate into.

1. See what is missing or outdated: `GET /coverage`, or
   `GET /content?edition=de&status=missing`.
2. Fetch the parts: `GET /content/post/41/segments?edition=de` (with
   `only=changed` for an outdated translation, `only=missing` for the parts
   never delivered, `only=conflicts` for the decisions). The answer is a
   `sitechorus.segments.v1` batch. Long posts come in pages (`limit` up to
   200, then `cursor`); every page has the same `batch_id` and
   `source_fingerprint`. If the original changes between pages, the next
   page answers 409 `sitechorus_source_changed`: start again from the first
   page.
3. Translate every part that is not `locked`. Keep each `<1>…</1>` and
   `<2/>` marker exactly once; they stand for links, formatting and
   protected content. Respect `context.max_length` (200 characters for the
   address). Follow the batch's `glossary` and `notes.lines`: the English
   lines every translation source gets for the language (its form of
   address, where its readers live, how to write measurements and facts
   that hold in one country, numbers and dates, and last the site's own
   instructions, which refine the rest). `notes` also holds the language's
   form of address on its own (`form_of_address`: `formal` or `informal` as
   the site asks, or `default` when the site has chosen none, with
   `form_of_address_text` saying it in a sentence) and the site's
   `instructions`. With `default`, use the form the language's published
   pages already use, or the usual one for the kind of text when there are
   none, keep it the same throughout, and tell the person that you chose
   it: it is not the site's setting.
4. Send them back: `PUT /content/post/41/translations/de/segments` with
   `{ "batch_id", "source_fingerprint", "segments": [ { "key", "hash", "text" } ], "status": "publish" }`,
   at most 200 parts per request (send the rest with the same `batch_id`)
   and an `Idempotency-Key`. The first request creates the translation;
   until every part arrived it is outdated. When the page's version in the
   language is in the trash, the parts are those of a new translation, and
   the first request makes it (see "Translating a page afresh").
5. Check: `GET /content/post/41/sync?edition=de` answers
   `"status": "up_to_date"` with an empty `diff`.

Each part of the batch has `existing_translation` and its `target_hash`
(send it back to have the part applied only if nobody changed the
translation since), `locked`, `status` (`missing`, `unknown` for a
translation not checked yet, `added`, `changed` with its `change`,
`conflict` with its `reason`, or `up_to_date`). `structure` lists the parts
the original removed or moved, and what changed outside its texts (`markup`:
what happened, `change`, and to what, `what`: `link`, `code`, `image`,
`layout` or `other`). None of it needs a text, and it is carried out when
you send the current `source_fingerprint`, also with an empty `segments`
list. What changed outside the texts waits until every new text is there,
too. Without the fingerprint, or when it is stale, the answer says
`"structure": "pending"` or `"stale"` and the text parts are still applied
one by one.

The answer lists per part what was `applied`, `skipped` (edited by hand,
with the current text) and `rejected`, each with a full error code such as
`sitechorus_source_changed` (with `current_hash`),
`sitechorus_placeholder_mismatch`, `sitechorus_text_too_long`,
`sitechorus_target_changed` or `sitechorus_unknown_segment` and its next
step. A request where some parts were rejected is still a 200. Its
`summary` says in sentences what the parts did, on the real call too, and
for a dry run what they would do: "Created a published German translation
of "Contact".", "Applied 12 parts.", "Kept 2 parts that were edited by
hand.", "Rejected 1 part; see rejected for why.", "Removed 3 parts the
original no longer has.", "Moved 1 part to where the original now has
it.", "Carried over 1 change outside the texts, such as to code, an image
or the layout." (a dry run says "Create …", "Apply …"). When `status` gives an
existing translation another status, `changed` is true, also without any part,
and the `summary` names the status: "Changed the status of the German
translation to "Published"." A new translation is named
with the status it got: "Created a German draft of "Contact" and linked
it as its translation.", or, when a private original kept it private,
"Created a German translation of "Contact" and linked it as its
translation. Its status is "Private", like its original." A dry run names the
status it would get in the same way. A term's parts
say "Created a German translation of the category "Garden" and linked
it."

Send line breaks as `\n`: a text is written in the line endings of the
post it goes into, so a classic post saved with `\r\n` keeps them and
each part reads back as its original does. A text that does not read back
as one part (a blank line added to a part of a classic text splits it in
two) is rejected with `sitechorus_part_not_kept` and stays not translated;
it is never added a second time. The translation's status is never more
public than the original's: `"status": "publish"` for the parts of a draft
creates a draft, and a scheduled original gives a translation scheduled
for the same moment. The translation of a password-protected post asks
for the same password: a new translation gets the original's password, and
a `status` that makes an existing one scheduled or published gives it the
original's password when it has none of its own. When parts
were sent and none could be applied, the answer is 409
`sitechorus_segments_rejected` with the same lists in `data.details`, and
nothing changed. When `status` still gave the translation another status, as
it does beside a text that does not read back as one part, the answer is a
200 with `changed` true; a malformed request is 400 `sitechorus_invalid_parameter`.

When you may not publish any HTML, WordPress removes some of it from every
page it saves for you, such as an `<iframe>`. A write that would take HTML
from an existing translation that way, also from a part you did not send,
changes nothing: the answer is 409 `sitechorus_html_removed`, also for a
dry run and for applying a waiting update. `data.details.tags` lists what
would go: elements (`iframe`), attributes (`img srcset`), styles that would
lose a part (`p style`), addresses in angle brackets (`https://…`) and
comments (`!-- … --`).

A new translation that WordPress takes HTML from is made, but stays a draft,
whatever `status` says. A part whose text lost HTML is in `rejected`; when that
is every part you sent, no translation is made. Anything else, such as an
`<iframe>` between two paragraphs, also of the excerpt, is in `html_removed`
(`code`, `message` and `tags`, null when nothing is missing), and `needs_update`
is true. Parts you send for that draft later still go in, with `structure`
`pending`. Someone who may publish any HTML puts back what is missing with
`POST /content/post/41/sync`, or by sending parts with the current
`source_fingerprint`; what a person removed from the draft themselves stays
removed, and a title or an excerpt they rewrote stays as it is. Until then
`"status": "publish"` leaves the draft a draft, whoever sends it, and
`html_removed` says what is missing. To publish it without that HTML, mark it as
up to date first. A copy (`method: "copy"`) has the same `html_removed`.

No new text goes into an existing translation that is more public than its
original: when the original is a draft, pending, private or scheduled and
the translation is more public (its status comes later in that order), or
when the original has a password and the scheduled or published
translation has none, the answer is 409 `sitechorus_original_not_public`,
also for a dry run and for parts sent as `edited_by_hand`, and nothing is
written. `data.details.reason` is `not_published` (also when the original
has a password too) or `password`, `post` is the translation and `source`
the original; `data.next_step.text` says what to do: "Publish the original
first, then update the translation." or "Give the translation the
original's password, then update it again." The same 409 answers an update
now (`POST /content/post/41/sync` without `pending`) and `take` and `text`
on `POST /content/post/41/conflicts`, also as dry runs; `keep` writes
nothing and still works. The password itself never appears in an answer.

`"edited_by_hand": true` locks the parts it sends, so automatic updates
never overwrite them. Who wrote them is recorded by how the request logged
in: a person in their browser (WordPress's cookie and a REST nonce, as side
by side does) is recorded as `manual`, any other caller, a token included,
as `agent`. A translation the request creates gets the origin `human` or
`agent` the same way.

Parts a person edited by hand are never overwritten. When their original
changes or is removed they become decisions: settle each with
`POST /content/post/41/conflicts` and `{ "edition": "de", "key": "blocks/3/p", "resolution": "keep" }`,
or `"text"` with a new `text`. `"take"` removes a part the original no longer
has, and for any other part translates it anew with a translation source as
a one-part run (see [Translation runs](#translation-runs)). `keep` and `text`
need the `write` scope, `take` the `translate` scope. A `take` may send
`source_options` as `POST /jobs` does, such as `{ "quality": "standard" }`
for UnSpar; the source checks them, and a source that takes no options
refuses any with 400 `sitechorus_invalid_parameter`.

The answer to `keep` and `text` says what happens next: `part_state` (the
part against the original, `unchanged` once it answers the original's new
version), `locked` (`true`: the part stays the person's, and no update
replaces it) and `next_change`, the sentence "The part stays locked as
edited by hand, so no update replaces it. When the original changes this
part again, it needs a decision again." It also says where the
translation then stands: `status`, `needs_update` and `conflicts` (the
decisions still open), which a dry run answers as they would be
afterwards, so the dry run and the real call agree. `summary` repeats what
was done, says where the translation then stands ("The German translation
of "Planning the beds" is now up to date.", or why it stays outdated: "…
is still outdated, because 1 more decision is open.") and ends with
`next_change`. For a part the original no longer has, `keep` leaves it in
the translation as its own text, no longer compared with the original
(`part_state: null`, `locked: false`). In an adapted version (see
"Markets") `next_change` says instead: "Nothing updates an adapted version
automatically. When the original changes this part again, it shows as
outdated again."

A translation that is not checked yet can be checked side by side and marked
with `POST /content/post/41/mark-up-to-date` and `{ "edition": "de" }`. Parts
sent for it replace the parts with the same key and start tracking it.
Marking as up to date never changes the translation's text and never stops
the tracking: the answer's `recorded` names the original's version the
translation now answers (`original_modified_at`, `original_revision`,
`source_fingerprint` and the `baseline` written), and `next_change` says
that when the original changes later, the translation shows as outdated
again.

Before you mark, read `same_as_original` in the dry run (the real answer
has it too). It counts the translation's parts whose text is still exactly
the text of one of the original's parts, such as list items nobody
translated:

```json
"same_as_original": { "count": 46, "parts": [
  { "key": "blocks/12/3/li", "text": "Blutzucker messen und notieren" } ] }
```

Texts are compared trimmed and with runs of white space collapsed, and
only texts of at least three words count, so numbers, names and terms that
read the same in both languages never do. The address is never compared,
and between two variants of one language, such as German and German
(Austria), nothing counts. `parts` lists the first 20, in the
translation's order and with the translation's keys; `count` counts all of
them, and it is `{ "count": 0, "parts": [] }` when none counts. When
`count` is more than 0, the first `summary` sentence says so: "46 parts
still have the same text as the German original, such as "Blutzucker
messen und notieren". Check them side by side before you mark the
translation as up to date." The mark goes ahead all the same and does not
change these parts: edit them side by side, or translate the page again.

A waiting update (`pending_update` in `GET /content/post/41/sync`) exists
only for a language with "Save updates as drafts" (`update_rule: "draft"`):
a run, or an automatic update, updated a published translation, and the
update waits until someone applies or discards it. `parts` counts the parts
it changes and `texts` lists them, so the update can be read before it is
applied:

```json
"pending_update": { "id": "01JD…", "created_at": "2026-11-12T10:04:00Z", "source": "unspar",
  "by": { "user": 3, "channel": "automatic" }, "parts": 1,
  "texts": [ { "key": "blocks/2/p", "text": "Tomaten brauchen im Juli viel mehr Wasser.",
               "current": "Tomaten brauchen im Sommer viel Wasser." } ] }
```

`text` is the prepared translation and `current` the translation's text of
that part now (null for a part it does not have yet). `null` means that no
update is waiting now; it does not tell whether a run ever translated the
page (`GET /jobs` and `GET /activity` do). The update rules apply whenever a
translation source updates a translation, in a run a person started or in
an automatic update (see Automatic updates), not to parts sent through the
segments routes or to edits by hand.

A French page made from the German one is addressed through the German
page: `GET /content/post/<German ID>/segments?edition=fr`. Asking through the
English original answers 409 `sitechorus_tracks_other_source` with the
German page's ID, if you may see that page.

Terms have parts too: `GET /content/term/7/segments?edition=de` lists the
`name`, the `slug` (while the German term is missing) and the description
(`description/…`), and `PUT /content/term/7/translations/de/segments`
creates the German term from them, or replaces the parts you send in an
existing one and keeps the others. Terms are translated once and then edited
directly: they are never tracked, so `…/sync`, `…/conflicts` and
`…/mark-up-to-date` answer 409 `sitechorus_segments_unsupported` for a term.

```sh
API=https://example.com/wp-json/sitechorus/v1
curl -H "Authorization: Bearer $TOKEN" "$API/content/post/41/segments?edition=de" > todo.json
# translate the texts in todo.json, then:
curl -X PUT -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: translate:41:de:1' -d @done.json "$API/content/post/41/translations/de/segments"
```

`GET /coverage` counts per language (and with `by=type` per post type and
taxonomy) the published originals among the items `GET /content?edition=<id>&status=...` lists:
`total`, `up_to_date`, `outdated`, `missing`, `draft`, `unknown_baseline`,
`needs_update`, `conflicts` (translations with a decision waiting),
`words_to_translate` and `words_outdated`. Posts and terms have rows of their
own. A translation that is not published yet (draft, pending, scheduled or
private) counts as `draft`; only published ones count as translated. An
original that is not published (draft, pending, private or scheduled) is
not counted at all, so it is never `missing` and adds no
`words_to_translate`; `GET /content` still lists it, so you can translate
it on purpose.
Templates, template parts, synced patterns and navigation menus are site
parts: `GET /content` lists them and you can translate them, but coverage,
`GET /status` and the go-live facts do not count them as content.
So `GET /content` lists site parts, unpublished originals and (with
`status=any`) the unlinked items written in the language, which
`GET /coverage` leaves out: its counts can be larger than the coverage's,
as the Translations screen's are larger than the Overview's.

## Translation runs

A run translates or updates posts, and translates terms (categories, tags),
into one or more languages in the background, with a translation source:

- `manual` ("By hand") copies missing translations as drafts and sends
  nothing anywhere; outdated translations are left for you to update.
- `agent` ("Coding agent") is you, through the segments routes above; a run
  cannot use it.
- `wordpress-ai` ("WordPress AI") translates with the AI provider your site
  connected in WordPress 7.0 or later, with your key. It reports no price, so
  it counts as paid: a run needs a confirmed estimate, and its monthly cap is
  in words.
- `deepl` ("DeepL") translates with DeepL and the site's own DeepL API key,
  saved under Settings → Translation sources or with `PATCH /sources/deepl
  { "api_key": "…" }`. It is paid: a run needs a confirmed estimate, and its
  estimates, its monthly cap and a run's `spent` count characters.
- `unspar` ("UnSpar") translates with UnSpar, an optional paid service a
  person connects. It is paid in credits; "Translating with UnSpar" below
  says what is different.

```sh
# 1. Estimate: what would be sent. A paid source stores the estimate for an hour.
curl -u "$LOGIN" -X POST 'https://example.com/wp-json/sitechorus/v1/jobs?dry_run=true' \
  -H 'Content-Type: application/json' \
  -d '{"selection":{"filter":{"edition":"de","status":"missing"}},"editions":["de"],"source":"wordpress-ai"}'
# {"estimate": {"id": "01JD5A…", "title": "21 pages into German with WordPress AI",
#               "sentence": "21 pages, about 9,800 words. Runs with your key; WordPress AI does not report a price.",
#               "words": 9800, "segments": 310, "cost": null, "unit": "words", "paid": true,
#               "left_out": [{"object": {"kind": "post", "id": 57}, "title": "Privacy Policy", "edition": "de",
#                             "status": "failed", "note": "…", "error": {"code": "sitechorus_baseline_unknown", "message": "…"}}],
#               "left_out_more": 0, "reused": null, …},
#  "job": null, "summary": ["21 pages, about 9,800 words …", "Create and publish 21 translations.",
#                           "Leave out \"Privacy Policy\" in German: …", …], …}

# 2. Start with that estimate: 202 with the queued run and the words reserved against the cap.
curl -u "$LOGIN" -X POST 'https://example.com/wp-json/sitechorus/v1/jobs' \
  -H 'Content-Type: application/json' \
  -d '{"selection":{"filter":{"edition":"de","status":"missing"}},"editions":["de"],"source":"wordpress-ai","confirm_estimate":"01JD5A…"}'

# 3. Follow it until it is done, cancelled or failed.
curl -u "$LOGIN" 'https://example.com/wp-json/sitechorus/v1/jobs/01JD5A…'
```

- **What WordPress AI costs**: it sends the texts to the AI provider set up
  in WordPress, with the site's own key, and that provider bills the
  account at its own prices, outside SiteChorus. SiteChorus does not know
  the price, so its estimates and runs count words and `cost` is `null`.
  DeepL counts characters against the site's DeepL plan: its estimates and
  runs count the characters SiteChorus sends (`characters`), `cost` is
  `null`, and `allowance` says what is left on the plan (`null` for a plan
  without a character limit, or when DeepL did not answer). An estimate
  that needs more than is left may still start; DeepL stops translating
  when the plan runs out. UnSpar charges credits to the team's account and
  states the cost in its estimate.
- **What an estimate leaves out**: `left_out` lists the items the run would
  not work on, with why: at most 50, failed ones first, then those kept for
  a decision, left outdated and skipped, each with `object`, `title`,
  `edition`, `status`, `note` and `error` (`code` and `message`);
  `left_out_more` counts the others. A stored estimate keeps
  the list, so `GET /jobs/{estimate id}` shows it, while its `items` stay
  empty until a run exists. The summary names up to three of them with
  their reason, and otherwise says how many the estimate lists.
  `adapted_left_out` counts the adapted versions among them, and the
  summary says it too ("1 adapted version is left to you.").
- **Translations made from another translation**: a French page made from
  the German translation of an English one follows the German page, so a run
  of the English page skips it, although `GET /coverage` counts it as
  outdated. `indirect_left_out` counts these on their own, also beyond the 50
  that `left_out` lists; it is null when there are none. It counts those that
  are outdated or not checked yet, and every one when the run translates
  again:

  ```json
  "indirect_left_out": {
    "count": 3,
    "selected": 3,
    "groups": [{"edition": "fr", "source_edition": "de", "count": 3}],
    "items": [{"object": {"kind": "post", "id": 41}, "title": "Contact", "edition": "fr",
               "translation": 63, "source": 52, "source_edition": "de"}, …],
    "more": 0,
    "sentence": "3 French translations were made from German. Update them from their German pages.",
    "link": {"label": "Review these translations", "url": "https://example.com/wp-admin/admin.php?page=sitechorus-translations&edition=fr&include=41,42,43"}
  }
  ```

  A translation counts once, also when the run names several versions of its
  page; `selected` says for how many of the run's items they were left out.
  `items` lists at most 50 and `more` counts the others. `object.id`,
  `translation` and `source` are null when you may not read that post; the
  counts stay right. To update them, run each `source` instead:
  `{"selection": {"ids": [52]}, "editions": ["fr"], …}`. `link` opens "What
  changed" for one translation, and for several the Translations list with
  just their originals, whichever of their versions the run named. When
  nothing else is selected, `note` is the sentence. A run keeps its estimate,
  so `GET /jobs/{id}` says afterwards too what it left out.
- **What an estimate counts beyond coverage**: an estimate counts what its
  selection takes, not what `GET /coverage` counts. `{ "all": true }`
  takes site parts (templates, template parts, synced patterns and
  navigation menus) and unpublished originals too; a `filter` leaves both
  out unless it names a site part type or `include_unpublished`.
  `outside_coverage` says how many site parts (`site_parts`) and
  unpublished originals (`unpublished`) the estimate works on, how many of
  its `words` they hold (`words`, over every language), and in `sentence`
  the same for people ("Of these, about 650 words are in 5 site parts and
  1 unpublished original, which the coverage counts leave out."; `null`
  when it takes neither). It is in every estimate, also in
  `GET /jobs/{estimate id}` and a run's `estimate`, and `null` in
  estimates stored before it existed. The dry run of `POST /jobs` adds the
  sentence to its `summary` right after the estimate's own. Words are
  counted the same way in both, so for the same items an estimate's
  `words` and coverage's `words_to_translate` match: `all` into a language
  where nothing is outdated gives `words_to_translate` plus
  `outside_coverage.words`.
- **Texts of earlier runs**: when an item failed after its texts had
  arrived, for example because someone translated the page meanwhile, or
  when its run was stopped half-way, those texts are kept. A later run of
  the same source uses them without sending or paying for them again, as
  long as the original part is the same and the source would get the same
  instructions today: the same lines from the language's notes and the same
  glossary entries. `reused` in the estimate says so, also in
  `GET /jobs/{estimate id}` and a run's `estimate`:

  ```json
  { "parts": 186, "words": 2410, "since": "2026-11-23",
    "sentence": "186 parts use texts UnSpar sent on 23 November for an earlier run. They cost nothing." }
  ```

  The estimate's `words`, `segments` and cost leave these parts out, and
  its `sentence` ends with theirs. `since` is the day (UTC) the oldest of
  the texts arrived; texts of several days read "… sent for earlier runs
  since 23 November." `reused` is null when nothing is reused, and in
  estimates stored before it existed. After a change of the notes or the
  glossary for the language, the parts are sent and paid again, and an
  estimate that counted on them answers `sitechorus_estimate_changed` with
  a new one. UnSpar's texts never cross to a higher quality: those of an
  Economy run never fill a Standard run, which is paid for its review
  pass, while those of a Standard run may fill an Economy run (a run that
  kept no quality counts as Economy). Texts an item received during its
  own run are always applied.
- **Selections**: `{ "ids": [41, 42] }` (posts; each is the original for
  every language listed), `{ "objects": [ { "kind": "term", "id": 7 },
  { "kind": "post", "id": 41 } ] }` (posts and terms; a post and a term may
  have the same ID), `{ "filter": {...} }` (the filters of `GET /content`:
  posts and terms, or only one with `kind`; without `post_type` it leaves
  site parts out, so "everything missing" is what coverage counts, and
  `"post_type": "wp_navigation"` selects navigation menus; a filter with `status` or
  `conflicts` but no `edition` asks about each language in `editions`, so
  `{ "filter": { "status": "missing" } }` into `["de", "fr"]` is what is
  missing in each), `{ "all": true }` (every post
  and the terms of translated taxonomies), or
  `{ "job_items_failed_of": "<run>" }` to retry exactly the failed items of a
  run, posts and terms (without `editions`; the run's source, source
  options and creation status unless you name others; items a later run
  translated since are left out). A `filter` takes published originals
  only: drafts, pending, private and scheduled posts are left out and
  counted in the estimate's `unpublished_left_out`, unless the filter says
  `"include_unpublished": true`. `ids` and `objects` take what they name. One run takes at most 500 pairs of a post or term and a
  language; each pair is one item. Terms run first, parents before their
  children, then posts, so new posts carry the new categories and tags. The
  estimate counts `posts` and `terms`, and per post type and taxonomy in
  `post_types` and `taxonomies` (empty in estimates stored before them),
  which a run's title uses ("9 posts and 13 categories into German"; a run
  of one item is titled by its title); `skipped_unsupported` stays for older
  clients and no longer counts terms.
- **Terms** are translated once, then edited directly: a term without a
  translation in the language is created from its translated name, slug and
  description (by hand: a copy), linked to the original. A term that already
  has one is skipped with `sitechorus_term_not_updated` ("Terms are not
  updated by runs. Edit the German category directly."). A term whose parent
  has no translation is created at the top level, and a post whose term has
  none (it failed, for example) is created without it; the item's `note`
  says so. Items carry `object: { "kind", "id" }`; `post` is the post's ID,
  or `null` for a term item.
- **What each item does**: a missing translation is created with `status`
  (`publish` by default; by hand always a draft), never more public than
  its original (a draft gives a draft, a pending post a pending one, a
  private post a private one, a scheduled post one scheduled for the same
  moment), with the original's date, author and password; a translation with work
  outstanding is updated, only the outstanding parts, and keeps its
  publication state, date and author, unless it is more public than its
  original (the original is not published, or has a password the scheduled
  or published translation lacks): then it is `skipped` with
  `sitechorus_original_not_public` and keeps its text, nothing is sent or
  reserved for it, and an estimate counts it in `items.skipped`. The run
  checks this again before it sends anything for the item, so an original
  unpublished after the run started skips it too; a page or post whose
  version is in the trash gets a new translation (see "Translating a page
  afresh" below); parts edited by hand are never sent and are counted in
  the estimate's `kept`; up-to-date ones are skipped; a translation Not
  checked yet fails with `sitechorus_baseline_unknown`; a language whose
  update rule is "Only mark as outdated" leaves it outdated
  (`left_outdated`) before anything is sent or reserved, and so does every
  run an adapted version (see "Markets"), also when it translates again. The
  run checks the role once more right before it writes.
- **Translating a page afresh**: To translate a page afresh, move its
  version to the trash, then translate the page. A page or post whose
  version in a language is in the trash counts as missing there, in
  `GET /content`, in `GET /coverage` and in a run's selection. A run, a copy
  (`POST /content/{kind}/{id}/translations`) and the segments routes make a
  new translation, and the old version is unlinked and stays in the trash. The
  page keeps its group, with the same ID, also when the old version was its
  only translation. The item's `note` says "The earlier English version was in
  the trash. It is no longer linked to this page and stays in the trash.", a
  copy names it in `unlinked_id`, and a dry run says what it would unlink and
  changes nothing. This needs the right to edit the old version. Without it
  the estimate leaves the page out and says why, a run fails the item before
  anything is sent, and a copy or parts are refused with 403
  `sitechorus_forbidden_objects`. Automatic updates, translating again and a
  `take` only update, so they skip the item: "The English version is in the
  trash. Restore it to update it, or translate the page to make a new one.";
  so does an update whose version moves to the trash while the run waits, also
  when its texts have arrived already: they are an update's, so they are
  dropped, and translating the page anew translates every part. `POST
  /content/post/{id}/sync` is refused with the same sentence (409
  `sitechorus_translation_missing`). A version restored after the page was
  translated afresh is a page of its own in its language, linked to nothing.
  Child pages of the old version stay below it, as WordPress keeps them, so
  give them the new version as their parent. Terms have no trash. An adapted
  version in the trash is the exception (see "Markets"): it keeps its language
  and does not count as missing. No run, automatic translation or copy makes a
  translation in its place, and nothing writes into it: a run leaves it to the
  person with the note of every adapted version, also for a `take`; a copy is
  refused with 409 `sitechorus_edition_taken` and `PUT …/segments` with 409
  `sitechorus_adapted_version_in_trash`. Until then it is nobody's parent and
  no navigation link's target, as every version in the trash. Restoring it
  brings it back as it was, and deleting it permanently makes the language
  free again. Adapting a page whose translation is in the trash unlinks that
  translation, and the `summary` says so.
- **Translating again**: a normal run leaves versions that are up to date
  alone; every estimate's `existing` counts the pairs of its selection that
  have a version already. `"again": true` translates those versions again,
  every part anew with today's notes and glossary, for example after a
  language's notes changed:

  ```json
  { "selection": { "ids": [41] }, "editions": ["de"], "source": "unspar", "again": true, "dry_run": true }
  ```

  - Each item is an update in which every part counts as changed. The
    source gets no current translation (`existing_translation`), and no
    text another run received is reused; a retry of the run reuses what
    that run received.
  - Parts edited by hand stay, and the estimate's `edited_by_hand` counts
    them. With `"include_edited": true` they are translated and no longer
    count as edited by hand, also when the update waits for a person.
  - Parts removed by hand stay removed, addresses never change, and the
    language's update rule decides how the new texts are written: published
    at once, or waiting as an update for a person.
  - Filters take only posts that have a version (`{ "filter": { "edition":
    "de", "status": "any" } }`, or `up_to_date`, `outdated` or `draft`). A
    post without a version, a translation not checked yet and a term are
    skipped with their note.
  - Only pages and posts can be translated again, and the refusals come
    before anything is planned: `strings` and `media` selections, and
    `include_edited` without `again`, are 400
    `sitechorus_invalid_parameter`; By hand, which only copies, is 409
    `sitechorus_again_unsupported` (`details.sources` names the sources
    that can).
  - A retry (`job_items_failed_of`) of such a run translates again too,
    without sending `again`.
  - Estimates, runs and their titles say it: `operation: "again"` and
    `include_edited` ("Translate again: 3 pages into German with UnSpar").
    `POST /jobs` ignores fields it does not know, so a site without this
    field starts a normal run: check that the estimate's or the run's
    `operation` is `again`.
  - Automatic updates and automatic translations never translate again.
- **Estimates** are bound to you (user and connection), the source, the
  languages, the operation (the part of a `take`, or translating again
  with or without the parts edited by hand), the creation status, the
  items with each original's state, and how many parts use texts of earlier
  runs. Starting a paid run without one is
  `sitechorus_estimate_required`; after an hour `sitechorus_estimate_expired`;
  for another request `sitechorus_estimate_mismatch` (`details.mismatched`);
  when the content or the notes changed since, `sitechorus_estimate_changed` with
  `details.new_estimate` to confirm instead; and a second use
  `sitechorus_estimate_used`, so one estimate starts one run. The setting
  `run_paid_jobs_without_confirmation` (`PATCH /settings`) skips only the
  need for an estimate.
- **Caps**: `PATCH /sources/wordpress-ai { "monthly_cap": 50000 }` (words,
  `null` for none; a cap counts in the source's `unit`, so characters for
  DeepL). A start reserves its estimate against this calendar
  month's (UTC) spending plus what queued and running runs reserve, and is
  refused with `sitechorus_spending_cap_reached` when it would pass the cap.
  What a run sends stays counted, also when an item fails or its outcome is
  unclear; what it did not use is released when it ends. A run's `spent` is
  derived from what is stored about its items and requests (each item's
  chunks, and per UnSpar request what was charged, or its reservation until
  it settles), so it stays right when a run is interrupted and resumed.
- **Items** (`GET /jobs/{id}`): `id` (a ULID string), `status` (`waiting`, `running`, `done`,
  `kept_for_decision`, `pending_update`, `left_outdated`, `skipped`,
  `failed`, `cancelled`), a `note` sentence, the parts updated and kept, and
  for failures, and for items skipped with a code (such as
  `sitechorus_term_not_updated` or `sitechorus_original_not_public`), an
  `error` with its code and next step. A run that finished with failed
  items is `done` (so you stop polling) with `progress.failed` and a
  `summary` such as "1 of 2 done, 1 failed."; `GET /jobs?status=failed` lists
  it beside the runs where every item failed. A new translation with a part that failed is
  saved as a draft, whatever `status` asked (`error.details.saved_as_draft`);
  retrying the failed items translates that part and gives the translation
  the status the run asked for. `GET /content/post/{id}/sync` marks such
  parts with `failed: true` in its change set. A source that failed keeps one code,
  `sitechorus_source_failed`, and says why in `details.reason`: `refused`
  (the provider refused the request; check the source's settings before
  retrying), `no_answer` (it did not answer; retry), `too_large` (the
  provider's server did not accept a request that large, HTTP 413; nothing
  was charged; retry) or `quota_exceeded` (the site's DeepL plan has no
  characters left; retry when it has characters again). Where a person can
  act in wp-admin, `next_step.link` has a `label` and a `url`: a refusal
  and a used-up plan link to Settings → Translation sources, and an answer
  SiteChorus could not use links to side by side when the translation
  exists. Messages never contain the provider's own text.
- **Posts you may not read**: a run and its estimate never name them, in
  `items`, `left_out`, `indirect_left_out` or `selection`. Such an item keeps
  its place, language and status, but its `object.id`, `post`, `title` and
  `note` are null, and so is `translation` when only the translation is
  closed to you. An `error` about such a post, or one that would name it, is
  answered as every other error is (see "Conventions"): with its `code` and
  `details.hidden: true`, and without a link. `confirm` of an estimate
  repeats your own request as you sent it.
- **Safety**: a run works as the person who started it, and checks their
  rights again for each item (`sitechorus_forbidden` when they lost them).
  A call whose outcome is unclear (a timeout) is never sent again
  (`sitechorus_outcome_unclear`); only rate limits and "service unavailable"
  are retried, at most three times; a source that stays unavailable pauses
  the run (see "Paused runs" below). The one exception is UnSpar, which
  recognises a repeated request by its `Idempotency-Key`: a request whose
  answer was lost is sent again once, identical, and UnSpar answers with
  the job it already made. A run interrupted by a crash ends
  without applying or paying for anything twice. Translated parts that did
  not fit the translation fail the item with `sitechorus_parts_not_applied`;
  their texts are kept, so retrying the failed items applies them without
  paying again while the notes and the glossary stay the same. `POST /jobs/{id}/cancel`
  stops every item that has not started; the running one finishes.
- **Paused runs**: while a source cannot translate at all (UnSpar cannot
  translate any part of a page, or DeepL or WordPress AI do not answer and
  charged nothing), the run pauses instead of failing one item after the
  other. Its `status` stays `running`, its waiting items stay `waiting` and
  cost nothing, and `paused` in `GET /jobs` and `GET /jobs/{id}` is an
  object instead of null:

  ```json
  { "since": "2026-11-23T14:02:11Z", "next_try_at": "2026-11-23T14:22:11Z",
    "reason": "source_unavailable", "source": "unspar",
    "sentence": "Paused: UnSpar cannot translate right now. SiteChorus tries again at 14:22 and goes on by itself when UnSpar works again. Nothing waiting was charged." }
  ```

  SiteChorus tries again after 5 minutes, then after 15, 30 and 60
  minutes, then every hour, or later when the source names a time. Each
  try sends one request, or one item, and nothing is sent before
  `next_try_at`. Once something comes back translated, `paused` is null
  again and the run goes on. After 24 hours without success the waiting
  items fail with `sitechorus_source_failed`, `paused` is null at once, and
  retrying the failed items works as for any run. A try that ends unclear
  (no answer to either send of an UnSpar request) ends the pause too. A
  paused run can be stopped, and `GET /status` lists the paused runs in
  `attention[]` as `run_paused` until they go on: one row per source,
  which counts the runs when there are several ("3 runs are paused: UnSpar
  cannot translate right now. They go on by themselves when UnSpar works
  again.", action `GET /jobs?status=running`). A try after midnight names
  its day in `paused.sentence` ("tries again tomorrow at 09:00"). Automatic
  runs pause the same way. On a site whose upgrade to the column `paused`
  failed or still waits, runs do not pause: their items fail after the
  usual retries, as before. An item of which the source translated some
  parts fails as before; its failed parts can be retried.
- **One post**: `POST /content/post/41/translations` with
  `{ "edition": "de", "method": "translate", "source": "wordpress-ai" }`
  translates it; `POST /content/post/41/sync` with `{ "edition": "de" }`
  updates it now (`source` defaults to the source that last updated it, and
  is needed when that was a person or an agent); `POST
  /content/post/41/conflicts` with `"resolution": "take"` translates one
  decided part anew. Each answers 202 with a one-item run, and their dry
  runs return the estimate to confirm with `confirm_estimate`. An update
  that needs no new text, because parts only moved or went or only
  something outside the texts changed, needs neither a source nor a
  confirmation.

### Contract with the CLI

The `sitechorus` command-line tool builds against these rules and the
OpenAPI document; nothing else about the plugin is part of the contract.

- **The paid path** is: (1) a dry run of `POST /jobs` (or
  `POST /jobs/estimate`), which stores the estimate for an hour and answers
  it in `estimate`; (2) optionally `GET /jobs/{estimate id}`, which answers
  the stored estimate as a run with `status: "estimated"`, its `estimate`,
  `expires_at`, `items: []`, and in `confirm` the request that starts it
  (`method: "POST"`, `path: "/jobs"`, `body`: the same request with
  `confirm_estimate`); (3) `POST /jobs` with that body, 202 with the queued
  run, whose `id` is the estimate's; (4) `GET /jobs/{id}` until the run is
  final; (5) a retry of the failed items with
  `{ "selection": { "job_items_failed_of": "<run id>" } }` (no `editions`;
  a paid source needs its own estimate and confirmation, as in 1 to 3).
- **An estimate's ID binds every source.** A free source such as By hand
  starts without one, with whatever the selection gives at that moment.
  With `confirm_estimate` it starts exactly the estimate's items, under
  the estimate's ID, as a paid source does: when the items changed since
  (a page that the selection now matches too), the start is refused with
  409 `sitechorus_estimate_changed` and its `new_estimate`.
- **A stored estimate is readable only by whoever made it**: the same user
  for a cookie or application-password login, the same connection for an
  OAuth login, the same token for a personal access token. Everyone else
  gets 404 `sitechorus_job_not_found`, as for an unknown ID, so estimates
  never leak between tools. An estimate is no run: cancelling it
  (`POST /jobs/{id}/cancel`) or retrying it (`job_items_failed_of`) answers
  404 `sitechorus_job_not_found` too. A one-part `take` estimate's
  `confirm` names `POST /content/post/{id}/conflicts` with
  `resolution: "take"`.
- **IDs of runs, estimates and run items are strings** (ULIDs, such as
  `"01JD5A7K3Q8R2M4N6P8S0T2V4W"`): `id`, `items[].id`, `confirm_estimate`
  and `job_items_failed_of`.
- **Run statuses**: `estimated` (a stored estimate), `queued`, `running`,
  and the final `done`, `cancelled` and `failed`, where a tool that waits
  stops. A run that waits for its source stays `running`; its `paused`
  says until when, so a tool that waits can print `paused.sentence` and go
  on waiting. A `done` run can carry failed items: `progress.failed`,
  `counts.failed` and `summary` ("1 of 2 done, 1 failed.") say so, and
  `GET /jobs?status=failed` lists it. A run is `failed` only when every item
  failed. `progress` has `done` (items that ended, failed ones included),
  `total` and `failed`; `counts` has the items per item status. `summary`
  counts only the items the run works on: items left as they are from the
  start, such as pages that are up to date, are in `progress` but not in
  `summary`.
- **Words for people**: a run's `title` ("\"Contact\" into Dutch with
  WordPress AI", "21 pages into German with UnSpar"), its `summary`, a
  finished run's `cost_sentence` in `GET /jobs/{id}` ("4,310 words, 3
  credits.", "310 words, 0 credits (free start)." or, for a run that
  reserved credits and was charged none, "4,310 words. UnSpar did not
  charge this run."), a paused run's `paused.sentence`, the estimate's
  `title`, `sentence`, `outside_coverage.sentence` and `reused.sentence`
  (the last is part of `sentence` already), the switcher placements' `sentences`, a
  language's `update_rule_text` and `content_policy_text`, the parts'
  `notes.form_of_address_text`, and every `summary` (a decision's and every
  delete's on the real call too) are
  written for people, with titles and language names; print them as they
  are. The IDs and codes stay in the structured fields next to them.
- **Site texts**: `PUT /site-texts/{edition}` takes
  `{ "texts": { "<key>": "<text>" } }` (see Site texts). A bare object of
  keys is refused with 400 `sitechorus_invalid_setting` whose `message`
  names the expected shape, so the error reads without `--json`.
- **Imports**: `POST /imports/polylang` (202) and `GET /imports/{id}` answer
  the bare import object, like every other single resource; its final
  statuses are `done`, `done_with_problems` and `failed` (see Coming from
  Polylang). The request takes `content_policies`.
- **Sources**: `auto_update` in `GET /sources` and `GET /sources/{id}` is
  always an object, so `auto_update.on` is always true or false.
- **Next steps**: `next_step.cli` is a command of the `sitechorus` tool;
  `next_step.wp_cli` is the WP-CLI one where WP-CLI has it.

## Translation sources

`GET /sources` lists each source with `ready` (`true`, `false`, or `null`
when not checked yet), a `reason` (`needs_wordpress_7` before WordPress
7.0, `ai_unavailable` on WordPress 7.0 or later without its AI client,
`ai_disabled`, `no_ai_provider`, `not_checked`) and the next step, its
capabilities, and for
paid sources this month's `usage` (`spent`, `reserved`, `cap`, `remaining`).
Reading sources never contacts a provider. `GET /sources/wordpress-ai`
answers one source the same way, or 404 `sitechorus_source_not_found` with
the available IDs. `POST /sources/wordpress-ai/test`
does: it checks that WordPress has an AI provider for text, sends a tiny
prompt, and stores the result.

### Automatic updates

A source that translates in runs (WordPress AI, DeepL, UnSpar) can keep its
translations up to date by itself. It is off until someone turns it on:

```sh
curl -u "$LOGIN" -X PATCH -H 'Content-Type: application/json' \
  -d '{"auto_update":true}' \
  'https://example.com/wp-json/sitechorus/v1/sources/unspar'
```

The person turning it on must be allowed to start translation runs (403
`sitechorus_forbidden` otherwise). The automatic runs start for them, their
rights are checked for each page, and turning automatic updates on is the
standing approval of those runs' estimates, so they need no
`confirm_estimate`; the monthly cap still applies. By hand and the coding
agent refuse `auto_update` with 400 `sitechorus_invalid_setting`. Each source
in `GET /sources` and `GET /sources/{id}` has `auto_update`, always an
object: `{ "on": true, "by": { "id": 3, "name": "Lena Hartmann" }, "since":
"2026-11-12T10:04:00Z" }` when on, and `{ "on": false, "by": null, "since":
null }` when off, also for By hand and the coding agent, which have none.
The guide (`GET /guide`) says per source whether it updates translations by
itself.

When a published original changes, its outdated translations that this
source made (their `origin` is `machine:<source>`, which stays when a
person corrects a part) are updated a few minutes after the latest save, in
one run per source and language, only the changed parts, never a part
edited by hand, and following the language's update rule ("Only mark as
outdated" starts nothing). Categories, tags and theme texts are never
updated automatically. Such a run has `by.channel: "automatic"`,
`by.automatic: "update"` and a title like "Automatic update of 3 pages in
German with UnSpar"; no request can start one. (`by.automatic` is null for
runs a person or a tool started.) While it is queued, `GET /content/post/{id}` says
`auto_update_queued: true` for that language's member (the block editor
shows "Updates by itself in a few minutes" with "Update now…"), and the
activity log names the person who turned automatic updates on: "Automatic
update of "Contact" in German with UnSpar (turned on by Lena Hartmann)."

When the source does not answer, cannot be reached or asks to slow down,
the update waits and is tried again by itself after 5, 15, 30 and 60
minutes, then every hour, for up to a day. A page that changes meanwhile
does not wait for the others. An automatic run that got no answer from the
source is repeated once for the pages whose item says that nothing was
charged (`error.details.charged` is `no`). Any other page is updated by
itself again only after its original changes once more. While another run
with the same source works on a page, the page waits until that run ended.
What a run since the change may have been charged for (`yes` or `unclear`),
one a person started included, is not sent again: `attention[]` lists the
page as below.

When a person has to do something first (the source is not ready, UnSpar
reports missing credits, the run would go over the monthly cap), nothing
starts, nothing is tried again by itself, the translations stay outdated
and `GET /status` lists it in `attention[]` as `auto_update_blocked`, with
the next step in `action` and "Update them" in `secondary`. The same row
names what waits for its next try, from the second failed try on, and what
the source did not translate for a day; "Update them" is then its `action`.
The row stays until each of its pages is up to date, and a later run takes
only the pages it covers out of it. With more than 500 pages the action is
"Update the first 500", as many as one run takes, and the row stays for the
others. The row names, links and counts only pages you may read. The cap is
its reason only until the month (UTC) ends. When the person it ran for may
no longer start runs, automatic updates of that source turn themselves off
and `attention[]` has `auto_update_stopped` for seven days.

### Automatic translation of new pages and posts

A language can translate new pages and posts of the main language by
itself, a few minutes after they are published, with a source that
translates in runs. It is off until someone who may manage languages and
start runs turns it on for that language:

```sh
curl -u "$LOGIN" -X PATCH -H 'Content-Type: application/json' \
  -d '{"auto_translate_new":"unspar"}' \
  'https://example.com/wp-json/sitechorus/v1/editions/en'
```

Send another source ID to change the source and `null` to turn it off,
which needs only the right to manage languages. The automatic runs start
for the person who turned it on, without a `confirm_estimate` (turning it
on approved them) and within the source's monthly cap. A value that is
neither a source ID nor null, the main language, By hand and the coding
agent are refused with 400 `sitechorus_invalid_setting`, an unknown source
with 404 `sitechorus_source_not_found`, and a person who may not start runs
with 403 `sitechorus_forbidden`. Every language in `GET /editions` and
`GET /editions/{id}` has `auto_translate_new`, always an object:
`{ "on": true, "source": "unspar", "by": { "id": 2, "name": "Lena Hartmann" },
"since": "2026-11-23T10:00:00Z", "sentence": "New pages and posts in German
are translated into English with UnSpar a few minutes after they are
published." }`, or `on: false` with no source, no one and no time; the
`sentence` is null for the main language. Changing any other field of a
language keeps it as it is, with who turned it on and when.

Only pages and posts that become published count, a scheduled one when it
goes live: never drafts, pending or private posts, items left untranslated
on purpose, posts of another language or the translations SiteChorus
makes. When the run is due, posts that have a version in that language by
then are left out, and posts another run is translating into it wait until
that run ended. The run also makes the post's categories and tags that have
no version in that language yet, before the posts, unless another run is
making them already (the post then gets them once they are made), and
publishes each translation like its original. It never changes an existing
translation. Such a run has `by.channel: "automatic"`,
`by.automatic: "new"` and a title like "Automatic translation of 3 new
posts into English with UnSpar"; no request can start one. `GET /status`
lists the setting of each language in `site.auto_translate_new`, and the
guide states it too.

When the source does not answer, the posts wait and are tried again by
themselves, as automatic updates are. Each try leaves out what has a
version by then, is left untranslated or is no longer published.

It never sends again by itself what an earlier run may have paid for
without a result: its failed item says `error.details.charged` `yes` or
`unclear`, or the run was stopped after texts had arrived. A category, a
tag or an image text of that kind stays behind, and such a post is listed
in `auto_translate_blocked`. A run a person starts translates them.

When a person has to do something first (the source is not ready, UnSpar
reports missing credits, the run would go over the monthly cap), nothing
starts, nothing is tried again by itself, the posts stay missing and
`GET /status` lists it in `attention[]` as `auto_translate_blocked`, with
the next step in `action` and "Translate them" in `secondary`, or with
"Translate them" as `action` in the same cases as `auto_update_blocked`.
The row stays until each of its posts has a version in that language, is
left untranslated there or is gone, or the setting is turned off. With more
than 500 posts the action is "Translate the first 500". Another source
takes over the posts that wait. When the person it ran for may no longer
start runs, the language's setting turns itself off and `attention[]` has
`auto_translate_stopped` for seven days.

### UnSpar

UnSpar (`unspar`) is an optional paid translation service. Connect it in
wp-admin under SiteChorus → Settings → Translation sources ("Connect
UnSpar" opens UnSpar's approval page in the same tab; it needs HTTPS when
you use app.unspar.com), or with a team API key made with the
"Translations (SiteChorus)" preset:

```sh
curl -u "$LOGIN" -X PATCH -H 'Content-Type: application/json' \
  -d '{"api_key":"usk_..."}' \
  'https://example.com/wp-json/sitechorus/v1/sources/unspar'
```

The key is checked with UnSpar, stored encrypted and never returned; a key
UnSpar refuses is 400 `sitechorus_unspar_key_invalid`. `PATCH
/sources/unspar` also takes `quality` (`economy` or `standard`) and
`monthly_cap` in credits. Its item in `GET /sources` adds, from the last
check, `team`, `credits`, `allowance_words` (`{ left, total }`),
`allowance_state` (`granted`, `under_review` while UnSpar checks a new
sign-up before it grants the free start, `none`, or null when UnSpar does
not say), `usage_this_month` (`{ words, credits }`), `quality` and `connection` (how
it is connected, the WordPress user who connected it, when it was approved
and ends, the site address it belongs to, and `ended` with the reason when
it ended). `reason` is `not_connected`, `connection_ended` or `other_site`
(the connection was made for another address, such as the original of a
copied site; SiteChorus never uses it there). `POST /sources/unspar/test`
reads the team's credits and this month's use again. `DELETE
/sources/unspar/connection` ends the connection in UnSpar and forgets it
here; with a key the site is removed in UnSpar and the key stays valid. `POST /sources/unspar/connect
{ "return": { "screen": "settings" } }` answers `authorization_url` for a
tool that opens a browser; it takes no `Idempotency-Key`, as every call
starts a new approval. `return.screen` may also be `overview`,
`translations` (with `filter`), `editor` (with `post_id`) or `strings`,
with the `selection` and `options` of the Translate dialog: after the
approval that screen opens the dialog again with UnSpar chosen.

UnSpar ties a one-click connection to the address the person approved it
from: the WordPress admin, at the WordPress Address (`siteurl`). The site
registers with UnSpar under its Site Address (`home`). When the two are on
different hosts (or ports), such as `www.example.com` and
`admin.example.com`, UnSpar would refuse the site after the approval, so
`POST /sources/unspar/connect` answers 409
`sitechorus_unspar_address_mismatch` first, before it contacts UnSpar,
with both hosts in `details.site` and `details.admin`: "The one-click
connection needs the site and its admin on one address. This site is at
www.example.com, but its admin is at admin.example.com. Paste a team API
key instead." Such a site connects with a team API key, as a site without
HTTPS does (409 `sitechorus_unspar_https_required`). The same host with
another scheme, letters in another case or a default port is one address.
A site that is already connected is never checked.

A run UnSpar did not charge, for example because the credits it reserved
expired while it ran, says so: its `cost_sentence` and Activity line read
"4,310 words. UnSpar did not charge this run.", and the Jobs screen shows
"Not charged". A run the free start paid for reserves nothing and keeps
"(free start)".

#### Translating with UnSpar

Runs with UnSpar work like every run (`POST /jobs/estimate`, then `POST
/jobs` with `confirm_estimate`), with these differences:

- **The estimate asks UnSpar.** UnSpar knows its translation memory, the
  team's free words and its rounding, so `POST /jobs/estimate` (and a dry
  run of `POST /jobs`) asks it for the price of the run, and sends
  it the texts, the glossary and the language's notes for that, one call per
  request of up to 200 items and 1,000,000 bytes (usually one). `cost` is
  the credits of the run after free words and words translated before; the
  estimate adds `available` (the team's credits), `free_words`,
  `memory_words` (words translated before, free), `credits_missing`,
  `purchase_url` (UnSpar's purchase page, open it in a new tab) and
  `quality`. Starting with `confirm_estimate` asks UnSpar nothing.
- **Large runs stay one run.** When UnSpar's server refuses a request of
  the estimate as too large (HTTP 413), the estimate splits it and asks
  again. A page too large for one request even alone is left out:
  `left_out` lists it as `skipped` with a `note` that names it and no
  `error` ("The page "Insulin pumps compared" is too large for UnSpar to
  take in one request, so it is left out of this run. Split it into
  shorter pages, or translate it another way."), and the run never sends
  it. A 413 while the run is running fails only that request's items with
  `sitechorus_source_failed` and `details.reason: "too_large"`: nothing
  was charged, and retrying them estimates them anew.
- **Quality per run**: `source_options: { "quality": "standard" }` (or
  `economy`); without it the card's quality is used. It is part of the
  estimate: a start with another quality is 409 `sitechorus_estimate_mismatch`
  with `details.mismatched: ["source_options"]`. Other sources refuse
  `source_options` with 400 `sitechorus_invalid_parameter`.
- **A free start**: when the team cannot pay the whole run but its free
  words cover a part, `free_run` offers that part (its newest posts while
  their words fit; never terms or theme texts) with `selection` and its own
  `estimate`. Start it with that selection, the same editions and
  `confirm_estimate: free_run.estimate.id`.
- **Refreshing**: pass `previous_estimate` with the estimate you refresh,
  and `price_change` says why the price changed ("The price changed because
  the glossary or the translation notes changed. The new estimate is 5
  credits.").
- **Languages**: UnSpar translates into English, German, Spanish, French,
  Italian, Dutch, Portuguese and Polish (any region). Other languages are
  refused before any call with 409 `sitechorus_unsupported_language`.
- **While it runs**: UnSpar works on the run as one job (or one per 200
  items, sent one after the other). Each finished page is applied as soon
  as UnSpar finished it; `GET /jobs/{id}` shows it `done` while the others
  are still `running`. Items carry no money of their own; the run's
  `reserved` is the confirmed credits and `spent` what UnSpar reserved and,
  once each job settled, what it charged, counted once also when a run is
  interrupted. Failed and cancelled parts cost nothing.
- **Item problems**: `sitechorus_insufficient_credits` (the credits ran out
  when the item's turn came; the next step links to UnSpar's purchase page),
  `sitechorus_source_connection_ended` (connect again),
  `sitechorus_part_too_long` (a part over 20,000 characters, never sent),
  `sitechorus_placeholder_mismatch`, `sitechorus_source_failed` (UnSpar
  could not translate a part this time; retrying sends it again) and
  `sitechorus_estimate_changed` (UnSpar's price for these items rose since
  the estimate; retry to see the new price).
- **Stopping**: `POST /jobs/{id}/cancel` asks UnSpar to stop; parts it
  already finished are applied, because they are paid for. Disconnecting
  UnSpar stops its runs the same way first. A job that makes no progress for
  a day is stopped too. When UnSpar has neither finished nor stopped a job
  another day later, for example because it cannot be reached, SiteChorus
  gives it up: its items fail with `details.charged: "unclear"` and are
  never sent again by themselves, its credits stay counted as spent, and
  the run ends.
- **A purchase in another tab**: `GET /sources/unspar/balance` answers `{
  credits, allowance_words, checked_at }`, read from UnSpar at most every
  two seconds. It is the one read that contacts UnSpar; call it only while
  a purchase is open.

## Settings for translating

`GET /settings` and `PATCH /settings` also hold what every translation
source receives with the parts it translates:

- `glossary`: up to 500 terms that are always translated the same way. Each
  is `{ "term": "raised bed", "translations": { "de": "Hochbeet" }, "note": "Garden term." }`;
  `term` is in the main language and `translations` uses language IDs.
- `translation_notes`: per language ID, how to translate into it:
  - `form_of_address`: `default`, `formal` or `informal`. `formal` and
    `informal` are what the site asks; `default` means the site has chosen
    none, so translation sources get no instruction about it and choose one
    themselves.
  - `readers`: where its readers live, `"everywhere"` or a country or
    region of at most 60 characters, such as `"Austria"`. Leave it out (or
    send `null`) for the language's default: the region of a tag such as
    `en-GB` ("United Kingdom"), and everywhere for tags like `en`, `de` or
    `es-419`.
  - `measurements`: `original_first` (the default: the original's units,
    with the readers' in brackets), `readers_first` or `as_written`. Doses,
    lab values and nutrient amounts are never converted unless the
    instructions ask for it.
  - `local_facts`: `explain` (the default: say which country a law, an
    insurance, a public office, a phone number or a price applies to, with
    a short hint for readers elsewhere where it helps) or `keep`.
  - `instructions`: up to 1,000 characters of the site's own words.

  For example `{ "de": { "form_of_address": "formal", "readers": "Austria", "measurements": "original_first", "local_facts": "explain", "instructions": "Keep product names in English." } }`.
  A note with only defaults is not stored. Every source gets the same
  English lines made from the note, which `GET /editions/{id}` shows as
  `translator_lines` ("Address the reader in the formal form.", "The
  readers live in this country or region: Austria.", …, and last
  "Instructions from the site: Keep product names in English.", which
  refine the rest): WordPress AI in its prompt, UnSpar as the notes of
  every batch, never cut. The parts of a page, post or term
  (`GET …/segments`) carry them as `notes.lines`, beside
  `form_of_address`, `instructions` and `form_of_address_text`, the form
  of address in a sentence in the site's language for people ("Address
  readers formally in German, as this site asks.", or for `default` "No
  form of address is set for German. Use the one the German pages already
  use, and keep it the same throughout."), which no source gets.
- `translatable_meta_keys`: custom fields whose text is translated, such as
  `["subtitle"]`. A custom field is written as its translation comes, so a
  translation source's text for it (as for SEO fields, theme and plugin
  texts and block settings) keeps only the HTML WordPress allows in posts
  and the elements and attributes the original field has: a `<script>` or
  an `onerror` that the original does not have never gets in, whoever the
  run is for, and a `<` right before a placeholder or template variable is
  written as `&lt;` unless the original has it there. Texts without
  anything that starts a tag, such as "5 < 10", are written as they came.
- `copied_meta_keys`: custom fields copied unchanged into every new
  translation, such as `["reading_time"]`. The same key rules apply as for
  `translatable_meta_keys` (keys starting with `_sitechorus_`, `_wp_` or
  `_edit_` are refused).
- `ignored_meta_keys`: custom fields you chose to leave alone: neither
  translated nor copied, whatever a theme's or plugin's `wpml-config.xml`
  declares. The same key rules apply.

A key can be in only one of the three lists. A key in none of them follows
the rule a theme's or plugin's `wpml-config.xml` declares, else it is left
alone. The read-only `rule_sources` lists the rules in effect that came
from such files, with the file and the theme or plugin that declared each:

```json
"rule_sources": {
  "meta_keys": {
    "garden_shop_subtitle": {
      "rule": "translate",
      "file": "wp-content/plugins/garden-shop-extras/wpml-config.xml",
      "plugin": "Garden Shop Extras"
    }
  },
  "post_types": {},
  "taxonomies": {},
  "options": {}
}
```

`post_types` and `taxonomies` list the file's types only while
`translatable_post_types` or `translatable_taxonomies` is null, and
`options` the option values translated as site texts. File rules are never
written into the settings. See [Plugins that ship
wpml-config.xml](developers.md#plugins-that-ship-wpml-configxml).

Each of these five is replaced as a whole when you send it. If something is
wrong, the answer is 400 `sitechorus_invalid_setting` and
`data.details.errors` lists every problem with its field (for example
`glossary[2].term`); nothing is saved.

```sh
curl -u "$LOGIN" -X PATCH -H 'Content-Type: application/json' \
  -d '{"translation_notes":{"de":{"form_of_address":"formal","instructions":"Keep product names in English."}}}' \
  'https://example.com/wp-json/sitechorus/v1/settings'
# {"action": "update_settings", "dry_run": false, "changed": true, "fields": ["translation_notes"],
#  "notes_changed": ["de"],
#  "summary": ["Changed the translation notes.",
#              "From now on, German pages are translated with the new instructions. SiteChorus offers to translate their 415 pages again under Needs attention."],
#  "settings": {…}}
```

`notes_changed` lists the languages whose translation sources get other
instructions from the change: other lines from their notes, or other
glossary entries for the pair of languages a page is translated between.
SiteChorus compares each pair from the main language into every other
language, and each pair from another language into any language, the main
one included, that has translations, the same instructions that decide
whether earlier texts are reused. It holds language IDs in display order
and may name the main language, for example when its own notes change and
pages were translated into it, or when a glossary entry's English word
changes on a site whose English originals have German translations. The
pages counted are the translations SiteChorus tracks in the named
languages whose originals are published and in a language whose pair
changed; Needs attention offers to translate only those again, with the
new instructions, and its "Translate again" selects them with the filter
`source_edition`. A second change before the offer is taken joins the
languages. A language without such translations gets no offer, so its
sentence ends after "…translated with the new instructions.".
When a change of the notes or the glossary names no language, such as a new
glossary term without translations, the summary says "No language's
translation instructions change." A dry run (`?dry_run=true`) answers the
same `notes_changed` and says what would happen: "Would change how to
translate." and "From now on, German pages would be translated with the new
instructions, and SiteChorus would offer to translate their 415 pages
again."

## Who can translate

`roles` in `GET /settings` lists every role of the site with its two
rights: `translate` (`sitechorus_translate`) and `manage`
(`sitechorus_manage`, languages and settings). Until a site changes it,
the answer shows the defaults as they apply: administrators both, editors
translate, other roles neither. `PATCH /settings` sets the rights you name
and leaves the rest as they are; the roles' capabilities change at once,
and later plugin updates keep what you set.

```sh
curl -u "$LOGIN" -X PATCH -H 'Content-Type: application/json' \
  -d '{"roles":{"author":{"translate":true},"editor":{"manage":true}}}' \
  'https://example.com/wp-json/sitechorus/v1/settings'
```

An unknown role or right is 400 `sitechorus_invalid_setting` with its
field (`roles.gardener`). A change that leaves no role with `manage` is
refused the same way, with the field of the role that would lose it
(`roles.administrator.manage`) and the next step "Give another role manage
first.", so the site can never lock itself out.

## Activity

`GET /activity` (`sitechorus_manage`) lists what changed, newest first,
50 per page with `next_cursor`. Each entry has the `message` the change
stored when it was made (a sentence starting with its verb that names
pages, posts, categories and tags by their titles and settings in words;
IDs and stored names are in `object` and `details`), who made it (`user_id`,
`channel`, `client`, `connection`), what it is about (`object`, `edition`,
`group`), `details` (IDs and values, never secrets or translated texts),
the stored `action` and its `kind`:

| `kind` | Actions |
| --- | --- |
| `languages` | `edition_created`, `edition_updated`, `edition_launched`, `edition_hidden`, `edition_deleted`, `editions_reordered`, `index_rebuilt`, `switcher_placed`, `polylang_imported`, `auto_translate_stopped` |
| `translations` | `copied`, `linked`, `unlinked`, `edition_assigned`, `extra_language_removed`, `marked_up_to_date`, `marked_all_up_to_date`, `left_untranslated`, `market_page_changed`, `role_changed`, `equivalents_set`, `parts_saved`, `update_applied`, `update_discarded`, `decision_settled`, `media_texts_updated`, `media_version_changed`, `menu_translated`, `menu_unlinked`, `menu_texts_updated`, `strings_scanned`, `strings_translated`, `site_texts_updated`, `polylang_call_refused` |
| `runs` | `run_started`, `run_paused`, `run_finished`, `run_cancelled`, `run_dismissed`, `translate_again_offer_dismissed` |
| `settings` | `settings_changed`, `roles_changed`, `source_changed`, `source_key_changed`, `source_connected`, `source_disconnected`, `source_connection_ended`, `auto_updates_stopped`, `wpml_config_read`, `personal_data_erased` |
| `tools` | `tool_connected`, `tool_disconnected`, `personal_token_created`, `oauth_client_removed`, `refresh_token_reused`, `authorization_code_reused` |
| `search_engines` | `search_engines_notified`, `search_engines_refused` |

A run writes no entry per item. When it ends it writes one `run_finished`
entry per language with that language in `edition`: "UnSpar translated
\"Contact\" into German. 310 words, 0 credits." or "UnSpar translated 21
items into German. 4,310 words, 3 credits. 1 item could not be
translated." Its `details` have the run (`job`), the `counts` of its items
in that language, the `words` of the items done, what that language cost
(`spent`, in `unit`; a run into several languages with a source that prices
whole requests shares its cost by words) and `subject: "source"`: such a
`message` already starts with the source that did the work, so show it as
it is. A source whose unit is words (WordPress AI) reports no price, so its
line has the words only; a run by hand says "Copied 2 items into German as
drafts." and starts with its verb like other entries. A stopped run keeps
its `run_cancelled` entry. An automatic run's entries have `channel:
"automatic"` and the person who turned the feature on in `user_id`. Its
`run_started` message is the run's title, such as "Automatic update of
\"Contact\" in German with UnSpar.", and the Activity screen adds that
person: "… with UnSpar (turned on by Lena Hartmann)."; its other entries
start with their verb and read "SiteChorus …" there. An automatic translation of new
pages and posts finishes with "UnSpar translated 3 new posts into English.
2,410 words, 3 credits." (one item: "UnSpar translated the new post
"Insulin pumps" into English. …"). Settings entries name only the
settings that changed, and the log keeps facts, not instructions.

"Mark all as up to date" (the Translations screen, and
`wp sitechorus mark-up-to-date --all-not-checked`) writes one
`marked_all_up_to_date` entry for all the translations it marked, never
one per translation: "Marked 52 German translations as up to date.", and
"3 could not be marked." when some were skipped or failed. Its `edition` is
the language and it has no `object`. Its `details` are `{ marked, skipped,
failed, items, items_more }`: at most 100 `items` (`source_id`,
`translation_id`, `result`, `code`), those that could not be marked first,
and how many more there are. Marking one translation
(`POST /content/{kind}/{id}/mark-up-to-date`) keeps its own
`marked_up_to_date` entry.

An action a newer release adds reads as `other`. Filters combine; send them
again with `cursor` for the next page:

- `kind`: one of the kinds above.
- `user`: a user ID. `connection`: a connected tool's connection ID.
- `edition`: a language ID; runs over several languages count for each.
- `object`: `post:41` or `term:7`.
- `after` (at or after) and `before` (before): an ISO 8601 date, which
  means midnight UTC, or a time such as `2026-11-10T09:00:00+01:00`.

```sh
curl -s -u "$LOGIN" "$API/activity?kind=translations&edition=de&after=2026-11-01"
# {"items": [{"id": "01JD…", "created_at": "2026-11-09T14:02:11Z", "action": "parts_saved",
#             "kind": "translations", "object": {"kind": "post", "id": 41}, "edition": "de",
#             "user_id": 3, "channel": "admin", "client": "", "connection": "",
#             "message": "Edited 1 part of the post \"Tomaten gießen\" by hand.", "details": {"parts": 1, "edited_by_hand": true, "source_id": 12}, …}],
#  "next_cursor": null}
```

A filter that is not valid is 400 `sitechorus_invalid_parameter` naming
it.

### How long records are kept

`keep_activity` in `GET /settings` and `PATCH /settings` says how long
Activity entries are kept: `90_days`, `1_year` (the default), `2_years`
or `forever`. `keep_old_change_records` says how long an older copy of an
original is kept after a newer one replaced it: `3_months`, `1_year` (the
default) or `forever`. The copy a translation was last brought in line
with is always kept. Once a day SiteChorus deletes what is older, except
the `personal_data_erased` and `roles_changed` entries: who erased
someone's personal data and who changed someone's rights stays on record.
The same cleanup erases a tool's registration details (the address and
browser it registered from) once no login uses the tool any more,
deletes the marks of items left untranslated on purpose in languages that
no longer exist, and deletes the counts of a personal data erasure that
stopped half-way once its last page is more than a day old.
Any other value is 400 `sitechorus_invalid_setting` at its field, naming
the choices. `wp sitechorus settings set --keep-activity=<value>
--keep-old-change-records=<value>` does the same from the command line.

```sh
curl -u "$LOGIN" -X PATCH -H 'Content-Type: application/json' \
  -d '{"keep_activity":"2_years","keep_old_change_records":"3_months"}' \
  'https://example.com/wp-json/sitechorus/v1/settings'
```

What SiteChorus keeps about a person is exported and erased with
WordPress's Tools → Export Personal Data and Erase Personal Data; there is
no route for it. The export lists the person's Activity, runs, connected
tools and personal access tokens, and what SiteChorus remembers for them on
its screens ("SiteChorus choices"); a tool's registration details (the
address and browser it registered from) only when nobody else uses that
tool. The erasure goes page by page, as WordPress's tools ask: up to 100
runs or 5,000 Activity entries per page. After it, the person's entries
have `user_id` 0 with `client` and `connection` empty, and entries whose
sentence named them or the tools they connected are worded again without
them, with no login or tool left in their `details`. Every tool the person
still has a login, a stored login or a login code with loses its
registration details, also when other people still use it; a tool whose
last login ended loses them with the daily cleanup. Their finished runs have `by.user` null, a
failed part's note says "the person this run is for" where it named them,
and nothing with the `_sitechorus_` prefix is left in their user meta. One
`personal_data_erased` entry, led by whoever erased, says what was
anonymised and ended; when people erase their own data, it is led by
"A removed user". Its `details` hold the counts (`activity_entries`,
`runs`, `connected_tools`, `personal_access_tokens`). A run that is still
working keeps its person until it ends; the erasure says so, and erasing
again later finishes it. So does an erasure the database did not answer
in full: it stops, says to erase again later, and the next one goes on
from there. Who made each translation and who last changed each theme and
plugin text stay, by user ID, as a record of the site's content: when the
person did either, the last page says so, and WordPress shows the request
as one that kept data (`items_retained`).

## Export

`GET /export` (`sitechorus_manage`) answers what SiteChorus knows about
the site's content as one JSON document. "Download the export" under
SiteChorus → Settings → Data and privacy saves the same document as
`sitechorus-export-<host>-<date>.json`, `wp sitechorus export` prints it or
writes it to a file, and the `sitechorus` tool saves it through this route
with `sitechorus export --out <file>`. Exporting changes nothing.

```sh
curl -s -u "$LOGIN" "$API/export" > sitechorus-export.json
# {"format": "sitechorus.export.v1", "exported_at": "2026-12-20T09:12:04Z",
#  "site": "https://example.com/", "plugin_version": "0.1.0",
#  "editions": [{"id": "de", "main": true, "language": "de", "locale": "de_DE", …}, …],
#  "groups": [{"id": "01KD…", "members": [
#    {"kind": "post", "id": 12, "edition": "de", "role": "original", "type": "page",
#     "guid": "https://example.com/?page_id=12", "path": "ueber-uns/team", "status": "publish"}, …]}, …],
#  "provenance": [{"kind": "post", "id": 31, "source_id": 12, "origin": "machine:deepl"}, …], …}
```

| Section | What it holds |
| --- | --- |
| `format` | The format's name, `sitechorus.export.v1` |
| `exported_at`, `site`, `plugin_version` | When the export was made (UTC), from which site and by which version |
| `editions` | Every language, hidden ones included, with its settings. `main` marks the main language, and `previous_addresses` lists earlier prefixes and domains that still redirect. `market` has all four fields, `country`, `currency` (or null), `units` and `data` (an object, also when empty), or is null for a plain language and for stored details without a valid country |
| `groups` | Which posts, and which terms, are versions of each other. Each member has its `kind`, `id`, `edition` and `role` (`original`, `translation` or `adaptation`), its `type` (post type or taxonomy), `path`, and for posts `guid` and `status`. A version in the trash is still a member, with the status `trash` |
| `provenance` | Where the members came from: what each was made from (`source_id`) and how (`origin`: `human`, `agent`, `imported` or `machine:<source>`, null when none is stored) |
| `left_untranslated` | Posts and terms left in their own language on purpose, and for which languages, each with its `type`, `guid`, `path` and `status` as group members have them |
| `not_in_market` | Posts left out of a market language on purpose ("Leave out of German (Austria)"), and of which languages, each with its `type`, `guid`, `path` and `status` |
| `market_only` | Posts kept only in their own language ("Only in German (Austria)"): they are in no group, so each is listed here like a group member, with the `role` `market_only` |
| `equivalents` | Posts with an equivalent in another language: one that serves the same purpose there without being a translation. The entry and each equivalent have `id`, `type`, `guid`, `path` and `status`. Entries are written as stored, so a pair set through SiteChorus is listed from both sides; only an equivalent that no longer exists is left out |
| `menus` | Menus with a version in another language, by ID, `slug` and name; menus may share a name, never a slug |
| `media` | Images with texts in another language or an image version for it |
| `strings` | Theme, plugin and site texts that have a translation, with who wrote it (`origin`: `person`, `run` or `import`) and when |
| `site_texts` | The site title, the tagline and other site texts per language |
| `settings` | The settings: what is translated, glossary, notes for translators, words in addresses, the language suggestion, roles, how long records are kept, and which kinds of pages and archives market languages show (`market_page_post_types`, `market_page_taxonomies`) |

IDs are this site's own. `guid`, `path` and `file` (of images) are there to
find the same page, term or image on another site with the same content.
`path` is the slugs of the parents and then its own, without the language's
prefix or domain. A post in the trash, and a parent in the trash, count
with the slug they had before, which they get back when they are restored,
not WordPress's `__trashed` one. Every list has a fixed order, so two exports of an
unchanged site differ only in `exported_at`, and comparing two of them
shows what changed.

A page that is linked to nothing is not in `groups`: its address and
language are in WordPress's own export, under the same ID. The language of a
category or tag that is linked to nothing is in neither yet.

Never in the export:

- the pages, menu items and images themselves, which are in WordPress's own
  export (Tools → Export);
- keys, passwords, tokens and connected tools, and the settings of the
  translation sources;
- people: user IDs, names, email addresses and who changed what;
- what SiteChorus finds or counts again by itself, such as word counts and
  texts without a translation;
- runs, Activity and change records, which say what happened on this site.

The export does name pages that are not published and hidden languages, so
keep the file where only people who manage the site can read it.

[export-schema.json](export-schema.json) is the format's JSON Schema
(2020-12). It describes the export of the plugin version it came with. Later
versions may add fields, so ignore fields you do not know; a field that
changes its meaning gets a new `format`. SiteChorus cannot import an export
yet. When the database does not answer in full, the answer is 500
`sitechorus_export_failed`, a failure on the server, never an export that
misses something.

## Addresses per language

`bases` in `GET /settings` and `PATCH /settings` translates the address bases
of each language other than the main one, by language ID:

```json
{ "bases": { "de": { "taxonomies": { "category": "c", "post_tag": "t" }, "post_types": { "product": "produkte" }, "author": "autor", "search": "suche", "page": "seite", "front": "beitraege" } } }
```

Every key is optional; a missing or empty value keeps the main language's
base. A post type's value is used for its posts and its archive
(`/de/produkte/…/` and `/de/produkte/`). `front` translates the fixed words
at the start of the permalink structure (`blog` of `/blog/%postname%/`,
several segments such as `blog/artikel` allowed): the language's posts,
date and author archives, and the archives whose rewrite uses the front,
then start with its word (`/de/beitraege/<slug>/`,
`/de/beitraege/author/<name>/`), each with its own translated base after it;
pages, search and the home's feeds never carry it. It works only with
readable addresses and a structure that starts with fixed words; otherwise
it is kept and does nothing. Sending a language replaces its whole entry.
The main language always uses WordPress's permalink settings. When a base
changes, the old one keeps redirecting with one 301 and is listed in the
read-only `bases_previous`; `bases_active` is `false` with plain
permalinks, where bases have no effect. The read-only `bases_main` lists
the main language's words that each key translates, in the shape of
`bases_previous` (`"front": ["blog"]`, or `[]` without fixed words at the
start). Two parts of a language may never share an address, the front
included: a search word equal to the front would catch every post. Problems
come back together as 400 `sitechorus_invalid_setting` with every field in
`data.details.errors`.

```sh
curl -u "$LOGIN" -X PATCH -H 'Content-Type: application/json' \
  -d '{"bases":{"de":{"taxonomies":{"category":"kategorie"}}}}' \
  'https://example.com/wp-json/sitechorus/v1/settings'
```

When a language's prefix or domain changes (`PATCH /editions/{id}`), the old
one is kept in its read-only `previous_addresses` and redirects to the new
address; the dry run's summary says so.

Slugs are unique per language. Moving a post or term into a language where
another one already uses its address (`POST /groups` with an `edition`, or
`DELETE /editions/{id}?reassign_to=…`) is refused with 409
`sitechorus_slug_taken`, dry runs too; `data.details.conflicts` lists every
conflict and nothing changes.

Templates, template parts, synced patterns and navigation menus have a slug
but no address, so they are never refused. Where the language already uses
their slug they get a free one, such as `de-header` or `main-menu-2`, and the
answer names it as `new_slug`, on a dry run too. Deleting a language with
`reassign_to` never changes what the other language shows: a moved template
or template part also gets a free slug where the main language or the theme
uses its slug or WordPress would pick it by its name (`single-post`), and a
moved navigation menu gets a date before the other language's own, because
WordPress shows the newest one where a header names none. A site part that
stays the translation of the main language's becomes the other language's
version instead, as a page does.

## Search engines

[The SEO check](#the-seo-check) says in one answer what search engines may
get wrong about the site's languages. The reports before it answer single
questions.

`GET /seo/alternates?url=` serves a page of your site inside the request
(no HTTP request is made) and reports what its head tells search engines.
Two separate answers: `indexable` and `reason` say whether search engines
may index the page, `hreflang` and `hreflang_reason` whether it lists its
versions in other languages.

```sh
curl -s -u "$LOGIN" "$API/seo/alternates?url=https://example.com/de/tomaten/"
# {"url": "https://example.com/de/tomaten/", "edition": "de", "request": "singular", "page": 1,
#  "indexable": true, "reason": null, "hreflang": true, "hreflang_reason": null,
#  "canonical": "https://example.com/de/tomaten/",
#  "alternates": [{"edition": "en", "hreflang": "en", "url": "https://example.com/tomatoes/"},
#                 {"edition": "de", "hreflang": "de", "url": "https://example.com/de/tomaten/"}],
#  "x_default": "https://example.com/tomatoes/"}
```

- `request` is the kind of page: `singular`, `front_page`, `posts_page`,
  `term`, `post_type_archive`, `author`, `date`, `search`, `route` or
  `other`. A `route` is a page the site serves from its own rewrite rules
  and describes with the filter `sitechorus_own_routes` (see
  [Markets](developer/markets.md#pages-from-your-own-rewrite-rules)), which
  answers its canonical address and language links. When such a page reads
  `posts_page` or `front_page` instead, the filter does not know it yet.
- `reason` is `blog_not_public` ("Discourage search engines" is on),
  `not_published`, `hidden_edition`, `stand_in` (another language's front
  page or posts page shown in place of a missing one), `no_own_content` (an
  archive without posts of its own language and, in a market language,
  without market pages), `search`, `password_protected`, `seo_plugin` or
  `shared_content` (content that is not translated, seen in another
  language than the main one: search engines list it at its address in the
  main language, which is its `canonical`, and its head has no `noindex`). A
  page with a password is for the people you gave it to: no other
  language's page and no sitemap entry names it as a version, it names
  none itself, and SiteChorus never sends its address to IndexNow. Its
  head gets no `noindex` and keeps the canonical address.
- `hreflang_reason` is `request_type` (date and search pages never list
  versions), `paginated` (page 2 and later), `not_indexable` or
  `no_counterparts` (no other language has an indexable version). An
  author's archive lists the same author's archive in every language where
  that author has published posts of their own, on its first page. A
  paginated or date page is still indexable and has its own canonical
  address, such as `https://example.com/de/blog/page/2/`.
- On a site that asks search engines not to index it, every page answers
  `blog_not_public` and lists no language links, and `GET /status` has the
  warning `not_public`. Add `as_public=true` to see the links, `x-default`,
  canonical and robots answer the page would have if the site were public,
  for example on a staging site before a move goes live. It writes nothing.
  WP-CLI: `wp sitechorus seo alternates <url> --as-public`.
- `x_default` in `GET /settings` and `PATCH /settings` chooses where
  `x-default` points: a language's ID, hidden or live, `"none"` to leave
  it out, or `null` (the default) for the main language. It appears only
  when that language's version is in the hreflang links, so a hidden
  language gives pages no `x-default` until it goes live, and applies
  from its launch on. The `summary` says so when you choose a hidden one
  ("French is hidden. Pages get no x-default link until French goes
  live."), and so does the launch (`facts.x_default`). Deleting the
  language sets `x_default` back to null.
- An address of another site, one that answers 404 or redirects
  (`data.details.redirect`), or one without a page (feeds, sitemaps, the
  admin) is 404 `sitechorus_url_not_found`.

Links in content lead to the page's own language when a page is served: a
link to another language's post, page or term archive leads to its
published version in the language of the post that holds it, while the
stored text keeps the address as written. `GET /seo/links?edition=` counts
where a language's links lead, from the record SiteChorus keeps of what
each address shows:

```sh
curl -s -u "$LOGIN" "$API/seo/links?edition=en"
# {"edition": "en", "links": 130, "own_language": 0, "mapped": 123, "other_language": 5,
#  "other_addresses": 0, "not_checked": 2, "index": {"state": "done", "left": 0},
#  "sentence": "English pages and posts hold 130 links to pages of this site. 123 point to pages in German that have a version in English, ..."}
```

- `mapped` links lead visitors to the version in this language;
  `other_language` links lead to another language's page without one and
  stay as they are; `other_addresses` lead to addresses that show no post,
  page or term archive (the home when it lists posts, other archives,
  files).
- `not_checked` counts links whose address has not been checked yet (it is
  checked in the background after a post is saved) or showed nothing when
  it was last checked; those are checked again whenever a post is
  published, and every post's links are checked again when the site's
  address changes.
- It counts the links of the language's published posts, pages and other
  posts that are pages of their own, each address once per page or post.
  Templates, template parts, synced patterns and navigation menus are left
  out: their links show inside other pages, which leave them as they are.
  An address that names its page only in its query string, such as
  `/?p=8`, is not counted and stays as written.
- `index` says whether that record is complete. After an install or an
  update SiteChorus reads the links of the existing posts in the
  background; until then `state` is `building`, the counts are too low,
  and the `sentence` says so first: "SiteChorus is still reading the links
  of 120 pages, so these counts are not complete yet." `left` is the
  number of posts still to read, or null before the background work has
  started ("SiteChorus has not read the links of your pages yet, so these
  counts are not complete."). It starts with WordPress's
  [scheduled tasks](scheduled-tasks.md). Never take 0 links for an answer
  while `state` is `building`.
- An unknown language is 404 `sitechorus_edition_not_found`.

`GET /seo/images?edition=` names the images on a language's pages that
have no alt text in it, and those that have an image version in another
language but not in this one (SiteChorus cannot see words inside an
image, so that is the gap it can name). It reads the image lists stored
with the language's own published pages and posts and renders no page:

```sh
curl -s -u "$LOGIN" "$API/seo/images?edition=en"
# {"edition": "en", "images": 140, "alt_missing": 12, "version_missing": 1,
#  "index": {"state": "done", "left": 0},
#  "sentence": "12 of 140 images on English pages have no English alt text. 1 image has a version in French but not in English.",
#  "items": [{"id": 57, "title": "…", "alt": "main_language", "version": null, "version_missing": false}, …],
#  "next_cursor": null}
```

- `alt` is `translated`, `main_language` (only the main language's alt
  text shows) or `none`; `version` is the image version the language's
  pages show instead.
- The counts cover every image; `items` lists only the images with
  something missing, 50 per page by default (`limit` up to 200, then
  `cursor`). `wp sitechorus seo images --edition=en` prints them all.
- `index` is the same as in `GET /seo/links`, for the lists of images: while
  `state` is `building`, `left` posts still wait for theirs, and the
  sentence starts with "SiteChorus is still reading the images of 120
  pages, so these counts are not complete yet."
- A run of image texts fills the missing alt texts:
  `{ "selection": { "media": { "filter": { "edition": "en", "status": "missing" } } } }`.

`GET /seo/titles?edition=` names the titles that more than one of a
language's published pages and posts use. Search engines may take such
pages for duplicates. For the main language these are its originals, for
the others their translations and the posts written in them; site parts
are left out, and no page is rendered:

```sh
curl -s -u "$LOGIN" "$API/seo/titles?edition=en"
# {"edition": "en", "titles": 2, "pages": 5,
#  "sentence": "2 titles are each used by more than one published English page (5 pages). For 1 of them, the pages come from German originals with different titles.",
#  "items": [{"title": "What to do about low blood sugar", "originals_differ": true,
#             "pages": [{"id": 4302, "type": "post", "title": "What to do about low blood sugar", "url": "…",
#                        "original": {"id": 3305, "title": "Unterzuckerung: was tun?"}}, …]}, …],
#  "next_cursor": null}
```

- The database compares the titles, without spaces at either end. On
  WordPress's usual database settings, titles that differ only in case
  are one title.
- `original` is the original the page was translated from, or null for a
  page that is an original itself. Its `title` is null when you may not
  read the original, such as someone else's draft or private page: "(from
  an original you may not read)". `originals_differ` is true when at
  least two of the pages come from published originals with different
  titles: the translations lost a difference, and a new title for one of
  them tells the pages apart again.
- The counts cover every shared title; `items` lists them in title order,
  50 per page by default (`limit` up to 200, then `cursor`), each with its
  pages in ID order. `wp sitechorus seo titles --edition=en` prints them
  all.
- The Overview's coverage card says how many titles the last SEO check
  (below) found in each language besides the main one ("2 titles in
  English are used by more than one page."), with a link to SiteChorus →
  Overview → Search engines, which lists the pages. This route also
  answers for the main language.

### The SEO check

`GET /seo/check` answers what search engines may get wrong about the site's
languages, each finding with one next step. SiteChorus checks once a day
while the site has a second language, and whenever someone asks for it. A
check reads what SiteChorus, WordPress and the active SEO plugin (The SEO
Framework, Yoast SEO or Rank Math) store. It opens no page and changes
nothing, so it does not see what a theme or a server rule adds.

```sh
curl -s -u "$LOGIN" "$API/seo/check"
# {"status": "done", "checked_at": "2026-12-20T09:12:04Z", "started_at": null, "progress": null,
#  "sentence": "Checked today at 09:12: 1 problem, 1 to look at.",
#  "counts": {"error": 1, "warning": 1, "notice": 1},
#  "findings": [
#   {"code": "canonical_conflict", "severity": "error", "edition": "en", "source": "seo_plugin",
#    "message": "2 English pages name another address as their canonical address in Yoast SEO, often their German original, so search engines treat them as copies and ignore their language links.",
#    "count": 2, "items": [{"kind": "post", "id": 4231, "type": "page", "title": "Insulin pens", "url": "https://example.com/en/insulin-pens/"}, …],
#    "next_step": {"text": "Remove the canonical address in each page's Yoast SEO settings.",
#                  "docs": "https://www.sitechorus.com/docs/seo-check/#canonical_conflict",
#                  "link": {"label": "Edit the first page", "url": "https://example.com/wp-admin/post.php?post=4231&action=edit"}}}, …]}
```

- `status` is `never`, `queued`, `running`, `done` or `failed`, and
  `sentence` says the same in words. Before the first check `checked_at`
  and `findings` are null: nothing is known yet. While a new check works,
  and after one failed, they stay the last finished one's, so look at
  `checked_at`.
- `failed` means the last check stopped before it was done: a step threw,
  the site's background tasks gave up on it, or it made no step for half
  an hour while none of its actions waited or ran. A check that
  `wp sitechorus seo check --again` works through, which nothing else
  continues, fails when one of its steps comes more than two minutes after
  the one before. A check whose action is only late, as on a site whose
  server runs the scheduled tasks once an hour, stays `queued` or
  `running` and goes on when the action runs. `failed` is final: it is
  stored, and an action of the check that runs late changes nothing. Its
  `sentence` says so ("The last check stopped before it was done. These
  findings are from the check before, today at 09:12."), and `next_step`,
  null otherwise, says what to do: check again (`api`, or `wp_cli` in the
  server's own process), and look in the site's error log if it stops
  again, where SiteChorus writes what stopped it. The next check that
  starts takes its place.
- `severity` is `error` when search engines get something wrong now,
  `warning` when they likely do or a part of the site is left out, and
  `notice` for what is good to know and often on purpose, such as a
  language that is still hidden. The findings are in that order.
- `count` is how many pages, images or titles a finding is about, and
  `items` names the first 20 (`kind` is `post`, `term` or `media`). Findings
  about the whole site or a whole language have `count` 0 and no items.
  A page that is no longer published, or a term or image that is gone,
  since the check is left out of `items` when the result is read, while
  `count`, `message` and `counts` stay as the check counted them; a
  `link` that opened it opens the next page that is left, or is left out.
- `next_step.text` says what to do; `link` is the admin page for it, and
  `cli`, `wp_cli` and `api` the command or route that does it or lists
  every page, where there is one.
- Later versions may add codes and sources.

| Code | Severity | What it says |
| --- | --- | --- |
| `alternate_redirects` | error | The SEO plugin redirects pages that their other versions list as theirs, so search engines miss the links back. Redirects in Rank Math's own table are not read |
| `canonical_conflict` | error | Pages name another address as their canonical address in the SEO plugin, so search engines take them for copies |
| `site_not_public` | error | "Discourage search engines from indexing this site" is on, so language links are off |
| `hidden_language_linked` | warning | Published pages link to pages of a hidden language (`edition`), which visitors cannot open |
| `links_other_language` | warning | Links on a language's pages lead to pages without a version in it. `items` are the pages that hold them; `GET /seo/links` has the counts |
| `scheduled_tasks_off` | warning | WordPress's scheduled tasks do not run, so background work waits |
| `seo_text_untranslated` | warning | Translations whose SEO title or description in the SEO plugin is still the original's |
| `adapted_seo_text_untranslated` | warning | Adapted versions whose SEO title or description is still that of the page they were adapted from, in another language. They are edited, not translated again |
| `titles_shared` | warning | Titles several pages of a language use. `GET /seo/titles` lists them all |
| `x_default_hidden` | warning | The default version for search engines (`x_default`) is a hidden language |
| `market_currency_unusual` | warning | A market language uses a currency its country does not usually use, often one it takes from the language it falls back to (source `languages`) |
| `market_pages_no_kinds` | warning | Market languages are set to show market pages, but no kind of page is chosen for them (source `settings`, `edition` null when several languages are named) |
| `market_pages_no_source` | warning | A market language is set to show market pages, but none of the languages it falls back to is in its own language (source `languages`) |
| `edition_hidden` | notice | A language is hidden, so search engines see none of its pages |
| `images_alt_missing` | notice | Images on a language's pages have no alt text in it. `GET /seo/images` lists them all |
| `images_version_missing` | notice | Images have a version in another language, but not in this one |
| `index_building` | notice | SiteChorus is still reading the links or the images of the pages (`source` `link_index` or `image_lists`, one finding each), so those findings are not complete |
| `shared_content` | notice | Kinds of content that are not translated have published pages, so every language shows the same ones, and search engines list them at the main language's addresses (source `settings`, `edition` null). For the site as a whole, on sites with more than one language |
| `version_noindex` | notice | The SEO plugin keeps a version out of search engines while its original is in them |
| `x_default_missing` | notice | No language is the default for search engines (`x_default` is `none`) |

`links_other_language`, `titles_shared`, `images_alt_missing` and
`images_version_missing` are only about the languages besides the main one.
`GET /seo/links`, `GET /seo/titles` and `GET /seo/images` answer for the
main language too, with its ID as `edition`. For a market language that
shows market pages, these findings count only its own pages, its adapted
and market-only ones, and say so ("on German (Austria)'s own pages"): a
market page is its original and is checked under the original's
language. The three `market_*` findings are the market gaps
`GET /status` lists under `warnings`, hidden market languages included,
with the same next step and no `items`; on the screen their button is
shown only to people who may manage SiteChorus.

What each finding means and what to do about it is also described, one
section per code, in [the SEO check's page](seo-check.md).

Check again after a repair:

```sh
curl -s -u "$LOGIN" -X POST "$API/seo/check"
# 202 {"action": "check_seo", "dry_run": false, "changed": true, "status": "queued", "started_at": "…",
#      "sentence": "Checking your pages…", "findings": […], …}
```

It needs the scope `translate`, costs nothing and works in the background.
Read `GET /seo/check` every few seconds until `status` is `done` or
`failed`; reading it also starts the next step, and schedules it again
when it was lost, so a check finishes on a site whose
[scheduled tasks](scheduled-tasks.md) are off. While one is at work,
another `POST` answers 200 with `changed: false` and that one; after one
failed, the next `POST` starts a new one. While the site's background
tasks (Action Scheduler) are not ready, as on a site of a network where
they never ran, nothing would run a check: `POST /seo/check`, also as a
dry run, answers 409 `sitechorus_seo_check_unavailable` and starts
nothing, and the daily check stores nothing. WP-CLI checks at once, in its
own process, with `wp sitechorus seo check --again`. People see the same
findings in wp-admin under SiteChorus → Overview → Search engines.

### Telling search engines about changes (IndexNow)

Search engines that take part in IndexNow, such as Bing and Yandex, can
learn about new and changed pages within minutes instead of on their next
visit. It is off by default; turn it on with `PATCH /settings`:

```sh
curl -s -u "$LOGIN" -X PATCH "$API/settings" -H 'Content-Type: application/json' \
  -d '{"indexnow": {"enabled": true}}'
# {"action": "update_settings", "dry_run": false, "changed": true, "fields": ["indexnow"], "notes_changed": [],
#  "summary": ["Changed whether search engines are told about changes (IndexNow).",
#              "SiteChorus now tells search engines about new and changed pages (IndexNow)."],
#  "settings": {…, "indexnow": {"enabled": true,
#    "key_url": "https://example.com/5f1c0e2b9a4d4c7e8f3a6b1d2c9e0f47.txt",
#    "other_sender": null, "pending": {"pages": 0, "launches": []}, "last": null,
#    "sentence": "SiteChorus tells search engines about new and changed pages in your live languages a few minutes after they change."}}}
```

- While it is on, a page or post that is published, that loses its
  password, or whose title, text, excerpt or address changes while it is
  published, in a live language, goes out a few minutes later, together
  with the other changes of those minutes: its own address, and its address
  in every live market language that shows it as a market page. A language
  that goes live sends its pages once, its home first; a market language
  sends its own pages and archives, then its market pages and the archives
  it shows. A live market language that starts showing pages of another
  language sends its market pages and the archives it shows once more,
  without its home and its own pages: when a language of its fallback chain
  goes live, when `market_page_post_types` or `market_page_taxonomies`
  gains a kind, when its `content_policy` becomes `market_pages`, or when
  its chain gains a language of its base language. Category, tag and other
  term archives go out only with a launch, not when a page in them changes.
  While an import from Polylang runs, this waits until the import is done,
  so it includes the pages the import moves in.
  Each host (a language on its own domain is a host of its own) gets at
  most one request every 10 minutes, with at most 10,000 addresses; a
  larger launch continues in the next request.
- Only public pages are sent: nothing of a hidden language, no drafts, no
  page with a password, no page that search engines may not index, no
  address on a host that is not the home of one of your live languages,
  and nothing at all while the site asks search engines not to index it
  ("Discourage search engines").
- The key file at `key_url` shows the key, so IndexNow can check that the
  addresses are yours. Whoever has the key can send addresses in your
  site's name, so only people who manage SiteChorus (the capability
  `sitechorus_manage`) get its address: for everyone else `key_url` is
  null, and the sentence about a refusal (403) leaves the address out.
- The key file needs readable addresses. With plain permalinks nothing is
  sent, and `sentence` says so: "Readable addresses are off, so search
  engines cannot fetch the IndexNow key and SiteChorus sends nothing until
  you turn them on." The `summary` that turns the setting on ends with the
  same sentence.
- `{ "indexnow": { "enabled": false } }` turns it off and drops what is
  waiting. Another key inside `indexnow` is 400
  `sitechorus_invalid_setting` at the field `indexnow`.
- `pending` counts the pages waiting to go out and lists the languages
  whose launch waits, market pages sent once more included. `last` is the
  last run's result (null before the first; when that run sent to several
  hosts, a refusal or an unclear outcome shows before a wait, and a wait
  before a success): `kind` (`changes` or `launch`, with `edition`; the
  `sentence` of market pages sent once more says "market pages"),
  `host`, `addresses`, `result` (`accepted`, `refused`, `waiting` when
  IndexNow asked to wait, or `unclear` when it did not answer), `status`
  (null when unclear) and a `sentence` that says what to fix after a
  refusal. Refused and unclear addresses are not sent again; search
  engines find those pages on their next visit.
- When the IndexNow plugin or Rank Math's Instant Indexing already sends
  IndexNow, `other_sender` names it: SiteChorus leaves saved pages to it
  and still tells search engines when a language goes live.
- Each request writes one Activity line of the kind `search_engines`
  (`GET /activity?kind=search_engines`).
- WP-CLI: `wp sitechorus seo indexnow --notify=on` (or `off`, with
  `--dry-run` to see the change first), and `wp sitechorus settings get
  indexnow` for the state.

## Examples

Add German, make it live and copy a post into it:

```sh
API=https://example.com/wp-json/sitechorus/v1
curl -u "$LOGIN" -H 'Content-Type: application/json' -H 'Idempotency-Key: add-german' \
  -d '{"id":"de","language":"de","locale":"de_DE","name":"German","native_name":"Deutsch"}' "$API/editions"
curl -u "$LOGIN" -X POST "$API/editions/de/launch"
curl -u "$LOGIN" -H 'Content-Type: application/json' -d '{"edition":"de"}' "$API/content/post/12/translations"
```

Link an English post with one written in German that is still marked as
English:

```sh
curl -u "$LOGIN" -H 'Content-Type: application/json' \
  -d '{"members":[{"kind":"post","id":12},{"kind":"post","id":34,"edition":"de"}]}' "$API/groups"
```
