# SiteChorus

SiteChorus is a free WordPress plugin for multilingual sites. Every
translation is a real WordPress page with its own address, and each one keeps
track of the original it came from, so you can see when the original changed
and update only what changed.

It works on its own: translate by hand, with your own AI key through
WordPress, with your own DeepL key, or with a translation service such as
UnSpar. Everything the admin can do is also available through its API and
the `sitechorus` command-line tool.

![The SiteChorus overview: what needs you, and how far each language is translated](.wordpress-org/screenshot-1.png)

## Install

1. Download `sitechorus.zip` from the
   [latest release](https://github.com/vincentsch/sitechorus/releases/latest).
   Choose the attached plugin zip, not GitHub's "Source code" file.
2. In WordPress, open **Plugins > Add Plugin > Upload Plugin**, choose the
   file, then install and activate it.
3. Open **SiteChorus** in the admin menu and
   [add your first language](docs/first-language.md). Visitors see nothing
   until you make the language live.

SiteChorus has no Pro version, no license key and no account. It is young:
0.1.0 is its first version, and until 1.0 a release may still change
commands, hooks and API fields. The [changelog](CHANGELOG.md) names every
such change.

## Documentation

[docs/README.md](docs/README.md) lists every page of the documentation, with
the address each one has on [sitechorus.com/docs](https://www.sitechorus.com/docs/).
The guides for people who run a site:

- [Add your first language](docs/first-language.md): install, add a
  language, translate, add the switcher and go live.
- [Languages and addresses](docs/addresses.md), with the language switcher
  and the suggestion bar.
- [Translating](docs/ways-to-translate.md): by hand, with a coding
  agent, WordPress AI, DeepL or UnSpar, runs, image texts and theme texts.
- [Readers and translation notes](docs/translation-notes.md): your readers, the form of
  address, the glossary and translating again.
- [Keeping translations in step](docs/what-changed.md): Outdated, What
  changed, Side by side and Mark as up to date.
- [Search engines](docs/seo.md) and [the SEO check](docs/seo-check.md).
- [Selling into several countries](docs/selling-into-several-countries.md).
- [Privacy and data](docs/privacy.md).
- [Migrating from Polylang](docs/migrating-from-polylang.md).
- [Scheduled tasks](docs/scheduled-tasks.md).

For tools and developers: [the command line and logging in
tools](docs/logging-in.md),
[WP-CLI commands](docs/cli.md), [the SiteChorus API](docs/api.md) with its
[OpenAPI document](docs/openapi.json) and
[error codes](docs/developer/api-errors.md),
[WordPress abilities](docs/abilities.md), and the
[notes for theme and plugin developers](docs/developers.md) and
[on markets](docs/developer/markets.md).

Website: [sitechorus.com](https://www.sitechorus.com)

## Requirements

- WordPress 6.9 or newer
- PHP 8.2 or newer
- MySQL 5.7.8 or newer, or MariaDB 10.3 or newer (tested on MySQL 8.0 and
  MariaDB 10.11)

## Checks

Install the development tools with `composer install`, then run:

| Command | What it checks |
| --- | --- |
| `composer run ci:fast` | The checks that take minutes and need no database: the generated files, the unit tests, the coding standard and static analysis. GitHub runs them on every pull request. |
| `composer run ci` | Every check below except the matrix, and also the checks of the generated files, the Polylang parity check, the JavaScript tests and the browser tests. |
| `composer run i18n:check` | The translation template `languages/sitechorus.pot` holds every text of the code as `composer run i18n:pot` writes it. When it fails, it names that command. |
| `composer run test:unit` | Unit tests. |
| `composer run test:integration` | Integration tests in the WordPress test suite, as a single site and as a network. |
| `composer run lint:phpcs` | WordPress coding standards. |
| `composer run analyse` | PHPStan at level 8. |
| `composer run audit:dependencies` | Known security advisories in the locked dependencies. |
| `composer run bench` | The front-end performance budget: extra queries (cold and warm cache) and time per kind of page, against the same pages without SiteChorus, with a block and a classic theme, and for a market language's market pages. Prints a table. |
| `composer run package:smoke` | Builds the zip, then installs and activates it on a throwaway site. |
| `composer run test:oauth-e2e` | Logs a tool in over real HTTP on a throwaway site: device login, API calls, refresh, disconnect, code login with PKCE and a personal access token. Takes about a minute. |
| `composer run test:abilities-e2e` | Talks to the WordPress abilities as an AI agent does, through the pinned WordPress MCP adapter on a throwaway site: lists them, reads the site's status and coverage, gets an estimate and is refused a paid run without it. Prints one line and skips when the adapter can be neither downloaded nor found in the cache. |
| `composer run test:crawl` | Seeds a bilingual throwaway site with a block and a classic theme, and with each supported SEO plugin, and crawls it over HTTP: every link answers, each language has its own addresses and bases, old addresses redirect, nothing links to a hidden language, sitemaps and search engine tags per language, no cookies for visitors. |
| `composer run plugin-check` | Plugin Check on the built zip. It must find no errors and no warnings. |
| `composer run matrix` | `composer run ci` on every supported PHP and WordPress version, on MySQL and MariaDB, in Docker, then the requirement notice on PHP 8.1 and 7.4. It goes on after a failed cell and takes more than a day; `composer run matrix -- --php 8.4 --db mysql` runs some cells only. |

The integration tests, the package smoke test and Plugin Check start a local
database container the first time they run. See
[CONTRIBUTING.md](CONTRIBUTING.md) for the setup, the lab sites and the code
layout.

## License

SiteChorus is licensed under the GNU General Public License, version 3 or any
later version; see [LICENSE](LICENSE). The installable zip bundles libraries
with their own licenses; see [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
