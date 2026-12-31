# Contributing to SiteChorus

SiteChorus is a free WordPress plugin for multilingual sites. Each language is
an "edition" in the code and API, and a "language" everywhere people read it.
Translations are real WordPress posts and terms, and SiteChorus works without
any outside service.

## Local setup

You need PHP 8.2 or newer with the `curl`, `intl`, `mbstring`, `mysqli` and
`zip` extensions, Composer 2, the `mysql` command-line client, Docker, and
for the JavaScript, Node in the version from `.nvmrc`.
Run `composer install`, then the checks listed in [README.md](README.md).

### Database

The integration tests and the lab sites need MySQL. By default the scripts
start a project container called `sitechorus-db` (MySQL 8.0, on
`127.0.0.1:33460`, data in the Docker volume `sitechorus-db-data`) the first
time they need it. `bash tools/db.sh up|status|down|destroy` manages it. The
scripts only ever touch that container and volume.

To use another MySQL server instead, set these variables:

| Variable | Meaning | Default |
| --- | --- | --- |
| `SITECHORUS_DB_HOST` | Host, with `:port` if needed. Setting it turns off the project container. | `127.0.0.1:33460` |
| `SITECHORUS_DB_USER` | User that may create and drop databases. | `root` |
| `SITECHORUS_DB_PASSWORD` | Password. | `sitechorus` for the project container, empty otherwise |
| `SITECHORUS_TESTS_DB_NAME` | Integration test database. | `sitechorus_tests` |
| `SITECHORUS_WP_VERSION` | WordPress version for tests and new lab sites. | `6.9.11` |

The test suite empties its database on every run. The scripts refuse any
database whose name does not start with `sitechorus_tests` (tests) or
`sitechorus_lab_` (lab sites). Never point them at a database you use for
anything else.

Each test database also has its own language folder (`WP_LANG_DIR`) and
uploads folder in the system's temporary folder, named after the database
server and the database name, so two runs at the same time on databases of
their own never touch each other's files, also when one of them calls
phpunit directly. Every phpunit process starts with both emptied, the
language folder holding only the language files of WordPress's own test
suite.

WordPress, the WordPress test suite and other downloads are cached in
`.lab/cache/`. Like everything under `.lab/`, they are never committed.

### Lab sites

`tools/lab.sh` makes disposable WordPress sites under `.lab/sites/`, each with
its own database and its own port on `127.0.0.1`, served by PHP's built-in
server. SiteChorus is symlinked in, so your changes show up right away. A lab
gets a random free port from 20000 to 29999 when it is made, `main`
included, so labs that two checkouts make at the same moment do not take the
same one; `--port` chooses it instead. A lab keeps its port, and `lab.sh`
prints it when it makes the lab (`bash tools/lab.sh info` shows it later).

```sh
bash tools/lab.sh create            # site "main" on a free port from 20000 to 29999, with fictional content
bash tools/lab.sh reset             # fresh database and content, same files and port
bash tools/lab.sh destroy           # stop the server, drop the database, delete the files
bash tools/lab.sh wp -- option get sitechorus_settings   # WP-CLI against the lab
bash tools/lab.sh create classic --wp 7.1.4               # more labs, other versions
bash tools/lab.sh create blog --seed bilingual            # English at the root, German at /de/, hidden French
bash tools/lab.sh create blog-classic --seed bilingual --theme classic   # the same on Twenty Twenty-One
bash tools/lab.sh create formats --seed formats           # the bilingual blog plus a post in each content format
bash tools/lab.sh create market --seed market             # German at the root, German (Austria) with market pages at /at/
bash tools/lab.sh create pll --seed polylang               # a small bilingual Polylang site, Polylang active
bash tools/lab.sh create pll-myisam --seed polylang --engine myisam   # the same with every table on MyISAM
bash tools/lab/import-scenario.sh pll-myisam              # the import from Polylang over HTTP on that lab
```

The bilingual seed (`tools/lab/bilingual-site.php`, shared with the bench)
builds a bilingual blog: English at the root, German live at `/de/` (it
lived at `/deutsch/` first, so that address redirects) with the translated
bases `c`, `t` and `produkte`, and hidden French at `/fr/`. It has pages with
a hierarchy and shared slugs, a static front page and posts page, enough
linked posts for pagination, categories and tags (one with the same name and
slug in both languages), and a lab `product` post type whose single and
archive bases differ. `--theme block` (the default) uses Twenty Twenty-Five;
`--theme classic` installs the pinned Twenty Twenty-One with a menu and
footer widgets. The seed writes `wp-content/sitechorus-lab-seed.json`, the
addresses and expectations the crawl uses. Check it by hand with `curl -I` (status codes, `Location`, `Set-Cookie`).
The formats seed adds one post per content format from
`tests/fixtures/formats/` (blocks, classic HTML, Markdown and a
LiveCanvas-style page), installs and activates the pinned Githuber MD, and
prints the format SiteChorus detects for each post with its number of parts.
The market seed (`tools/lab/market-site.php`, shared with the bench)
builds a fictional German comparison site about coffee grinders: German is
the site's language and the main language at the root, German (Austria) is
live at `/at/` with market details and market pages for pages and the lab
`product` type (with the product base `produkte`), and German (Switzerland)
is hidden at `/ch/`. Its buying guides show the offers of the demo module
`tools/lab/market-module.php` (a mu-plugin that answers the market hooks
and caches its offers per language), and one of them has an adapted
version for Austria. It also has ten products, twenty ordinary posts that
stay at their German address, a German imprint left out of German
(Austria), an Austrian one kept only there, two shop reviews that are each
other's equivalent, and an Austrian version of the footer menu. It works
with both themes and with `--seo`.
`--seo tsf|yoast|rank-math` adds one pinned SEO plugin (The SEO Framework,
Yoast SEO or Rank Math) to the bilingual, formats or market seed, with its
remote features off, SEO titles and descriptions and homepage texts in each
language (and, on the bilingual and formats seeds, a `noindex` post and
tag); without `--wp` the lab uses a WordPress version the plugin supports.
The polylang seed installs the pinned Polylang and builds the importer's
fixture site (`tools/lab/polylang-site.php`: English, German and an inactive
French, linked pages, posts, categories and tags, menus with switcher items
and translated texts) through Polylang's own functions, with Polylang left
active. `--engine myisam` converts every table to MyISAM after seeding.

Sign in at `/wp-admin` with `admin` and `password`. Lab sites block outgoing
HTTP requests and log every attempt to
`wp-content/sitechorus-lab-http.log`, noting whether SiteChorus made it and
whether it goes to the site itself (`loopback`).
`package:smoke` and `plugin-check` use their own labs and remove them
afterwards; set `KEEP_LAB=1` to keep one for a look.

### The bench and the crawl

`composer run bench` measures the front-end performance budget in the
WordPress test suite on the bilingual seed's content, with Twenty
Twenty-Five and Twenty Twenty-One: for each kind of page in each live
language, the extra database queries (cold and warm object cache) and the
time against the same page with SiteChorus switched off. It then measures
the market seed's German (Austria) pages (a market page, the home, a
product archive and the sitemaps) against German at the root, with Twenty
Twenty-Five, under `market` in the JSON. It prints a table,
writes `.lab/bench/latest.json` and fails when a page breaks the budget.
`SITECHORUS_BENCH_QUERIES=cold composer run bench` lists every query. The
same run renders every SiteChorus admin screen and state as an
administrator on the same content (`tests/bench/AdminScreensBudgetTest.php`)
and fails when a screen needs more database queries than its fixed budget,
or more once 30 posts per language are added; the median time of five
renders per screen is reported under `admin` in the JSON, never failed.

`composer run test:crawl` seeds a bilingual lab and a market lab with each
theme and one of each per pinned SEO plugin (`bash tools/crawl.sh tsf` or
`bash tools/crawl.sh market-tsf` crawls only that one), crawls them over
HTTP and runs the checks in `tools/lab/crawl/checks/`; on the bilingual SEO
plugin labs it then runs `tools/lab/seo-scenario.php` (translation and
tracking of the plugin's fields through its own save path) and
`tools/lab/seo-check-scenario.php` (the SEO check finds problems planted on
German pages, each with a next step, and finds them gone once they are
removed). A check file
returns named checks that each take the crawl and return their problems as
sentences; add new files there for new checks (the market checks are the
`market-*.php` files, which only the market labs' manifests turn on).
`KEEP_LAB=1` keeps the labs for a look, and the reports are in
`.lab/crawl/`. `SITECHORUS_CRAWL_PREFIX=mine` names the labs and reports
`mine-<lab>` instead of `crawl-<lab>`, so two crawls can run side by side.

`composer run bench:compare` is not part of `ci`: it builds the same
two-language site with SiteChorus, Polylang and TranslatePress (and WPML
from a local copy whose folder is in `SITECHORUS_WPML_DIR`; WPML is never
downloaded) in disposable labs, with plain WordPress as the reference,
measures the same pages the same way, and writes the method and the
results to `docs/benchmark.md`. Every lab but SiteChorus's is made with
`tools/lab.sh create … --without-sitechorus`, which links SiteChorus but
leaves it inactive. `--only=<plugins>` measures some plugins only and
leaves the document alone; `tools/bench-compare.sh` describes the other
options. The raw results go to `.lab/bench/compare-<date>.json`.

### The version matrix

`composer run matrix` (`tools/matrix.sh --keep-going`) runs `composer run ci`
in Docker on PHP 8.2, 8.3, 8.4 and 8.5 with WordPress 6.9.11 and 7.1.4 on
MySQL 8.0, on MariaDB 10.11 for the lowest and highest pair, and checks that
PHP 8.1 and 7.4 get the requirement notice. It goes on after a failed cell
and fails at the end when any cell failed. It is the check before a
release, run on the tree that is released. The crawl (`test:crawl`) and the
browser tests (`test:browser`) run only in the lowest and highest MySQL cell (PHP 8.2 with WordPress 6.9.11, PHP
8.5 with WordPress 7.1.4), and the JavaScript tests (`test:js`) only in the
lowest one, because they depend on Node alone; the script turns them off in
the other cells with `SITECHORUS_CRAWL=0`, `SITECHORUS_BROWSER=0` and
`SITECHORUS_JS=0`. Each cell runs on a fresh copy of the repository with its
own database container, and installs the locked Composer and npm packages
itself (`vendor/` and `node_modules/` never come from your machine). The
image carries the Node version from `.nvmrc` (its download checked against
the SHA-256 in `tools/matrix.Dockerfile`) and the Chromium of the
`@playwright/test` version in `package.json`, with its system libraries. Pick cells with `--php`, `--wp` and `--db`, for example
`composer run matrix -- --php 8.4 --wp 7.1.4 --db mysql`. Containers and
images are named `sitechorus-matrix-*`; the script removes only the
containers it started. Results are written to `.lab/matrix/results/`, one
file per cell with its result and its time.

Each cell runs every check of `composer run ci`, so it takes hours, longer
on a busy machine. Run the whole matrix as five groups side by side, each
in the background with its own log, and leave the tree alone until they
finish (each cell copies it when it starts):

```bash
mkdir -p .lab/matrix
for php in 8.2 8.3 8.4 8.5; do
	setsid nohup composer run matrix -- --php "$php" --db mysql > ".lab/matrix/php$php-mysql.log" 2>&1 &
done
setsid nohup composer run matrix -- --db mariadb > .lab/matrix/mariadb.log 2>&1 &
```

Then run `composer run matrix -- --unsupported-php`.

### What GitHub checks

The GitHub workflow (`.github/workflows/ci.yml`) runs only what takes
minutes, on every pull request and on `main`: `composer run ci:fast` (the
generated files, the unit tests, the coding standard and static analysis) on
PHP 8.2 and 8.5, the check for known security advisories, the JavaScript
tests with a fresh build compared to `assets/build`, and the requirement
notice on PHP 8.1 and 7.4. It does not start WordPress or a database. Run the
integration, crawl and browser tests your change touches yourself, and the
whole matrix before a release.

### JavaScript

The block editor scripts of the language switcher block and the Show in
languages block (`assets/src/show-in-block`), the two small front-end
scripts (the dropdown switcher and the suggestion bar), the admin script,
the script for categories and tags in the classic editor and the post lists
(`assets/src/post-terms`), the Translate dialog (`assets/src/translate`, a
React component on WordPress's `element`, `components`, `api-fetch` and
`i18n` packages, which WordPress provides at run time) and the block
editor's Translations panel (`assets/src/editor`, also on WordPress's
`plugins`, `editor` and `data` packages; its styles are
`assets/admin/editor.css`) are built with
`@wordpress/scripts` from `assets/src/` into `assets/build/`. The built
files are committed and both directories ship in the zip, so a site never
needs a build step and reviewers can read the sources.

Use the Node version in `.nvmrc` (`nvm use` picks it up), then:

```sh
npm ci                  # install the locked packages
npm run build           # build assets/build; commit it together with your source change
npm run start           # rebuild on every change while you work
npm run lint:js         # ESLint with the WordPress rules
composer run test:js    # Jest tests, the size budget, and a check that assets/build is up to date
```

The front-end scripts are plain JavaScript without WordPress packages, so
they load nothing else, and they have no texts of their own: the switcher's
markup and the suggestion bar's texts come from PHP, in the page's languages.
The suggestion bar, with the CSS it injects, stays within 2 KB after
minification and `gzip -9`; `tests/js/size.test.js` checks the built file.
Jest tests live in `tests/js/` and run in jsdom. `@wordpress/components`,
`@wordpress/api-fetch`, `@wordpress/data`, `@wordpress/editor` and
`@wordpress/plugins` are not installed; `jest.config.js` maps them to small
stand-ins in `tests/js/stubs/` (a dialog, buttons and form controls, an
api-fetch whose answers each test sets, and an editor store whose saves a
test plays).

### Browser tests

`composer run test:browser` (`tools/test-browser.sh`) checks what visitors
and site owners see in a real browser: Playwright with headless Chromium
and axe (WCAG 2.2 AA, limited to SiteChorus's own markup). It seeds three
disposable labs. Two get the bilingual seed and `tools/lab/seed-browser.php`,
which adds a live right-to-left Arabic language at `/ar/`, a "Language
switcher" page with the three standalone layouts in English, German and
Arabic, a `translator` user (password `password`), a second administrator
`night` (password `password`) with the Midnight colour scheme and the
suggestion bar: `browser-block` on Twenty Twenty-Five and `browser-classic`
on Twenty Twenty-One. The third, `browser-plain`, gets the plain seed and
`tools/lab/seed-browser-plain.php`: a German single-language blog with
SiteChorus installed but not activated, and the `night` user. The tests in
`tests/browser/` cover the standalone switcher, the classic menu item in its
list and dropdown layouts (opened through the theme's own submenu toggle),
the suggestion bar and the keyboard, with and without JavaScript, in German
and in Arabic, and check that anonymous visitors get no cookie. The admin
tests (`admin-*.spec.js`) walk the first run on `browser-plain`, from
activating the plugin to a live second language, once with the keyboard
only and once with axe on every state, translate with the Translate
dialog on `browser-block` (three posts from Translations, a run in the
background followed under Jobs, a failed item retried), walk What changed
and side by side (`admin-compare.spec.js`: a hand edit, both kinds of
decision, the keyboard only, axe, and an Arabic translation; the posts come
from `tools/lab/parts-scenario.php`), and SiteChorus in WordPress's own
screens (`admin-editor.spec.js`: a post translated from the block editor's
Translations panel, changed and saved there until What changed opens from
the panel; two posts translated from the Posts list's bulk "Translate…";
the posts come from `tools/lab/editor-scenario.php`). The
`chromium-no-js` project runs the tests tagged `@no-js` with JavaScript
off: the Overview, Languages, Translations, Jobs, side by side and What
changed flows, and linking an existing page from the classic editor's
Translations box. Every lab gets the lab's fake AI client for WordPress AI
(`tools/lab/fake-ai-client.php`) and a lab mu-plugin that opens the posts
a test marks in the classic editor (`tools/lab/classic-editor.php`), and
the tests work runs through with `wp action-scheduler run`. They reset
`browser-plain` before each run. After the tests, the script fails when a
lab logged a request by SiteChorus to another address.

The script installs the locked npm packages when they are missing and
Playwright's own Chromium when it is missing (`npx playwright install
chromium`; on Linux, `npx playwright install-deps chromium` adds the system
libraries once if Chromium does not start). It never uses your own browser
or profile. The labs are destroyed afterwards, also when a test fails.

```sh
composer run test:browser                                   # all browser tests
KEEP_LAB=1 composer run test:browser                        # keep the three labs for a look
SITECHORUS_BROWSER_SCREENSHOTS=/tmp/shots composer run test:browser   # screenshots at 390, 768 and 1440 px
bash tools/test-browser.sh tests/browser/suggestion.spec.js # one file; Playwright's arguments pass through
```

Screenshots show the switcher page with the dropdown open (German and
Arabic), the classic menu item in both layouts and the suggestion bar.

Playwright's results for failed tests (a screenshot and the page's
accessibility tree) go to `.lab/browser/results/`.

`composer run ux:screens [directory]` (`tools/ux-screens.sh`) takes the
screenshots for a review round: the same labs and script, only the
screenshot specs, into `.lab/screens/<date>/` unless a directory is given.
It takes the full set on the newest WordPress the labs support (7.1.4),
then, into `<directory>/wordpress-6.9.11/`, only the states that look
different on the lowest supported one: the block editor panel and its
pre-publish check, the classic editor box, the admin bar node and the
Translation sources cards. `--wp-version=<version>` takes one pass on that
version; `--states=all|version-differences|<names>` chooses what (a
regular expression of manifest names, such as `--states='strings-'`).
`wordpress-versions.tsv` in the directory records which WordPress version
each file was taken on.
`tests/browser/admin-screens.spec.js` is the manifest: one entry per admin
screen and `view=` state, each at 390, 768 and 1440 px as the default
administrator and as `night` (Midnight). New screens add their entries
there. SiteChorus in WordPress's own screens (the editor panel in each
state, the classic box, terms, the Posts list, media, menus and the admin
bar) has its own test in the manifest, so `bash tools/test-browser.sh
tests/browser/admin-screens.spec.js --grep "WordPress screens"` with
`SITECHORUS_BROWSER_SCREENSHOTS` set takes only those. The script writes
nowhere outside `.lab` (or the directory given).

## Code layout

```
sitechorus.php     header, constants and the version guards; then Plugin::boot()
uninstall.php      runs Runtime\Uninstaller
src/
  Plugin.php       wiring only: loads Action Scheduler, calls each module's register_hooks()
  Runtime/         activation, deactivation, uninstall, the upgrade routine, scheduled events
  Storage/         schema manager, migrations, migration lock, ULIDs, the index and activity tables
  Editions/        editions: value objects, document, registry, validation, the editions service
  Routing/         the request edition, addresses and links, redirects, front page per edition, locale
  Query/           listings limited to an edition through the index table
  CoreRest/        core REST behaviour under prefixes and for hidden languages
  Seo/             <html lang> and dir, WordPress's built-in sitemaps
  Content/         edition of posts and terms, translation groups, copying, background assignment
  Security/        capabilities, the permission policy, actors
  Settings/        the settings document and the settings service
  Support/         the service error every service throws
  Admin/           server-rendered screens, Ui helpers, Labels
  Cli/             WP-CLI commands
  Api/             the sitechorus/v1 REST API: routes, schemas, OpenAPI document, idempotency
  Auth/            the OAuth 2.1 server: clients, device and code logins, tokens, connections, bearer logins
  Abilities/       the WordPress abilities: one per CLI MCP tool, each running its API route
  Export/          the export of everything SiteChorus knows: its builder and the database reads
  Privacy/         what SiteChorus stores, for uninstall; how long records are kept; personal data
  Sync/            content formats, segments, units and byte-preserving rebuilds, the segment exchange batch
assets/admin/      the admin stylesheet
assets/src/        JavaScript and CSS sources: the switcher block, the dropdown switcher, the suggestion bar
assets/build/      the built files (npm run build), committed
docs/              user and developer documentation (cli.md for WP-CLI)
languages/         sitechorus.pot (regenerate with composer run i18n:pot)
tests/unit/        unit tests with in-memory WordPress fakes
tests/integration/ tests in the WordPress test suite, single site and network
tests/Support/     shared test helpers
tests/fixtures/    fictional content fixtures (formats/: one file per content format)
tests/js/          Jest tests of the JavaScript
tests/browser/     Playwright and axe tests in headless Chromium on lab sites
tools/             developer scripts; never shipped
```

Later modules follow the layout in the architecture notes: `Switcher/`,
`Sources/`, `Jobs/` and others.

Integration tests that need Githuber MD active carry `@group githuber`. Two
pinned releases of Githuber MD are installed into the test WordPress, because
versions 1 and 2 have different classes, and `composer run test:integration`
runs that group once with each, after the single-site and network passes:
with `SITECHORUS_TEST_GITHUBER=1` and with `SITECHORUS_TEST_GITHUBER=2`. The
labs use version 2.
Tests that need an SEO plugin active carry `@group tsf`, `@group yoast` or
`@group rank-math` and run in one more pass each with
`SITECHORUS_TEST_SEO=<plugin>`; the pinned plugins are installed into the
test WordPress, and a plugin that needs a newer WordPress than the one in
use runs on WordPress 7.1.4.
Tests of the importer that need Polylang carry `@group polylang` and run in
their own pass with `SITECHORUS_TEST_POLYLANG=1`; the pinned Polylang is
installed into the test WordPress, and `tests/Support/PolylangSite` builds
the fixture site through Polylang's functions in each test, then switches
Polylang off.

### API routes

Routes of `sitechorus/v1` are defined once in `src/Api/Routes.php`, each with
the scope it needs and the permission policy action it performs, its
parameters, its schemas and its error codes. Registration and the OpenAPI
document are built from that list. Controllers only translate between HTTP
and a service; they never repeat a rule. When you add or change a route, a
schema or an error code (`src/Api/ErrorCatalogue.php`), run
`composer run openapi` and commit `docs/openapi.json`,
`docs/export-schema.json` and `docs/developer/api-errors.md`; `composer run ci`
fails while they are out of date. Integration tests send requests through
`tests/Support/ApiTestCase.php`, which checks every response against the
OpenAPI document.

The OAuth protocol endpoints (`/oauth/metadata`, `/oauth/register`,
`/oauth/device`, `/oauth/token`, `/oauth/revoke`) are routes too, marked
`protocol: true`: they follow their RFCs (form-encoded requests, `{ "error" }`
responses, `client_id` instead of a login) and skip the error mapping, dry
runs and idempotency. A write that hands out a token is marked
`issues_secret: true` and is never stored. Tokens and codes are stored only
as SHA-256 hashes; never log, record or return one outside the response that
issues it. `tests/Support/OAuthTestCase.php` logs tools in through the device
flow and the real approval screen, and `composer run test:oauth-e2e`
(`tools/oauth-e2e.sh`) does the same over real HTTP against a lab site.

The WordPress abilities (`src/Abilities/`) run these routes too: each entry
of `AbilityTable` names a route, and the abilities' input and output schemas
are built from the route definitions at registration, so a route's change
reaches them without a second edit. Keep their labels and descriptions the
CLI's MCP tool titles and descriptions. `tests/integration/Abilities/` runs
every ability, and `composer run test:abilities-e2e`
(`tools/abilities-e2e.sh`) talks to them through the pinned WordPress MCP
adapter on a lab site.

Business rules live in services (`Editions\EditionService`,
`Content\TranslationGroups`, `Content\PostCopier`, `Settings\SettingsService`
and others). Each takes the acting `Security\Actor`, checks
`Security\Policy`, supports a dry run, records activity, and throws
`Support\ServiceError` with a stable code and a plain sentence. The admin
screens, WP-CLI and the API call these services and never repeat their rules.
Build a refusal into a variable and then `throw $refusal;`: messages are plain
text for JSON and the command line, and front ends escape them where they
print HTML.

Classes are `final`, files start with `declare(strict_types=1)`, and value
objects are immutable. There is no dependency container: one `Plugin` class
calls each module's static `register_hooks()`, and services take optional
constructor arguments that default to the real collaborators, so tests can
pass fakes.

## Storage

### Adding a migration

SiteChorus tables are named `$wpdb->prefix . 'sitechorus_*'`. The schema
version lives in the autoloaded option `sitechorus_schema_version` and is
separate from the plugin's release version.

1. Add a class implementing `SiteChorus\Storage\Migration` and append it to
   `Migrations::all()`. Its `version()` is the previous highest version plus
   one. Never change or remove a migration that has shipped.
2. `tables()` returns every table it creates or changes, keyed by suffix
   (`index` for `wp_sitechorus_index`), with the full column and key list in
   dbDelta format: one column per line, two spaces after `PRIMARY KEY`, and
   `KEY name (column)` for indexes. A later migration that changes a table
   repeats its full definition. After dbDelta, the schema manager checks that
   every column and index you list exists, so a denied change fails the
   migration instead of being skipped.
   When the table's class constant moves on to the new shape, the shipped
   migration keeps a frozen copy of its old definition, so it never changes
   (see `JobsMigration::JOB_ITEMS_DEFINITION`). When several migrations run
   in one upgrade, each creates or changes its tables straight to the latest
   definition among them, and recreated missing tables get the latest one
   too, so running the steps again over current tables makes no schema
   change. dbDelta adds columns and keys
   but never changes or drops an existing key: replace a key in `setup()`,
   checking its columns with `SHOW INDEX` first so the step is safe to run
   again (see `ContentKindsMigration`).
3. `setup()` holds the one-off steps that belong to the migration, such as
   creating default data or scheduling a background task. It runs after the
   tables exist. Do not rely on things registered on `init`; it may run during
   activation, after `init` has fired. Throw to stop the upgrade.
4. Add an upgrade test based on `tests/Support/UpgradeTestCase.php`: start at
   the previous version, seed existing content and settings, run the upgrade,
   then check the new tables and that nothing existing was lost.

Tests that need SiteChorus's tables extend `tests/Support/SchemaTestCase.php`
(real tables, cleaned up afterwards, shipped tables recreated for the next
test) or `tests/Support/EditionsTestCase.php` (a freshly set up site with the
main edition `en`). Tests of front-end requests extend
`tests/Support/RequestsTestCase.php`: `request()` runs detection, WordPress's
request parsing, the main query and `template_redirect`, and returns the
first redirect instead of sending it.

The same upgrade routine runs on activation and whenever the version check on
page load finds an older stored version, so active sites pick up new
migrations without being reactivated. Migrations run under a lock, one request
at a time. A failed migration is recorded in `sitechorus_schema_failure`;
automatic retries then stop until the site is reactivated or a release raises
the target version, and people who manage the plugin see one notice. Admin
page loads recreate tables of applied migrations that have gone missing.

### Other stored data

Everything SiteChorus stores must be found again by uninstall
(`src/Privacy/DataInventory.php`):

- options, network options and transients start with `sitechorus_`;
- post, term and user meta keys start with `_sitechorus_`;
- capabilities start with `sitechorus_`; raise `Capabilities::VERSION` when
  you add grants;
- WP-Cron hooks are listed in `ScheduledEvents::cron_hooks()`, and Action
  Scheduler actions use the group `ScheduledEvents::ACTION_GROUP`;
- the language taxonomies are listed in `DataInventory::TAXONOMIES`.

What people decided or wrote and nothing can find again also belongs in the
export: name its fields in `src/Export/` and describe them in
`src/Api/ExportSchemas.php`. Nothing is exported by itself, and a key, a token
or a person never is.

Public IDs are ULIDs (`SiteChorus\Storage\Ulid::generate()`). Only the editions
document and the small settings document `sitechorus_settings` are autoloaded,
besides the integer schema and capability versions.

## Rules every change keeps

- Escape at the point of output. Never echo HTML that a helper returned
  without escaping it there.
- Check the nonce and the capability in the same function that reads the
  request input.
- Startup code never takes a site down: the version and file guards in
  `sitechorus.php` run before anything is autoloaded and stay parseable on old
  PHP versions.
- No outgoing HTTP request unless the site owner turned on the feature that
  makes it: a translation source and an action they started, or IndexNow,
  which sends from a background action. Activation, front-end requests and admin page loads
  make none. Requests to the site itself that run background work (WP-Cron
  and the bundled Action Scheduler's queue runner) stay on the site; the lab
  log marks them as `loopback`.
- Outgoing HTTP goes only through the WordPress HTTP API, so tests can fake it.
- No cookies for anonymous visitors.
- Deactivating leaves every post and term intact and readable.
- Nothing is written into post content to mark a language.
- No output buffering on the front end. Front-end work stays within the
  query budget in the architecture notes: at most two extra database queries
  per page with a warm object cache, four without one.
- Every request has one request edition (`Routing\CurrentRequest`), detected
  when the plugin loads. Read it there; never detect the language again.
  `home_url` carries it on the front end only; links to posts and terms
  always use the object's own edition.
- Listings are limited through query filters, which WordPress skips for
  queries with `suppress_filters` (the default of `get_posts()`). Such
  queries stay unlimited unless they name a language, which is then applied
  through their taxonomy query (see [docs/developers.md](docs/developers.md));
  anything that protects hidden languages checks the object directly as
  well.
- Stored formats, option names, meta keys and routes stay backward
  compatible; sites upgrade in place.
- Text domain `sitechorus` on every string, with a `translators:` comment
  where a string has placeholders. After changing a text, run
  `composer run i18n:pot` and commit `languages/sitechorus.pot`;
  `composer run i18n:check` (part of `composer run ci`) fails while it is
  out of date.
- Do not copy code, copy, schemas or assets from other multilingual plugins.
  Compatibility layers implement documented public function and filter names
  only.

Tests never need a live service, a real API key or a live WordPress site. Use
fake HTTP transports and lab sites, and keep fixtures fictional.

Write user-facing text in everyday words: "language", not "edition"; "part",
not "segment". No em dashes.

To report a security issue, read [SECURITY.md](SECURITY.md).
