# SiteChorus documentation

SiteChorus is a free WordPress plugin for multilingual sites. Every
translation is a real page, and SiteChorus shows you when the original
changes so you can update just that part.

These pages are the plugin's documentation. The website shows them at
[sitechorus.com/docs](https://www.sitechorus.com/docs/), and every
SiteChorus screen links there in its footer. Each line below names the
page's address on the website and, where one file feeds several website
pages, all of them. If you are new, start with
[Add your first language](first-language.md).

## Getting started

- [Add your first language](first-language.md): install SiteChorus, add a
  language, translate your content, add the language switcher and go live,
  the four steps of the Overview's checklist. On the website:
  `/docs/first-language/`.

## Languages

- [Languages and addresses](addresses.md): hidden and live languages, the
  main language, language prefixes, translated slugs and address words,
  redirects, the language switcher and the suggestion bar. On the website:
  `/docs/addresses/`.

## Translating

- [Translating](ways-to-translate.md): every way to translate, all
  optional (by hand, a coding agent through the API, WordPress AI, DeepL
  and UnSpar), the Translate dialog with its estimate and spending caps,
  runs, automatic updates, image texts, and theme and plugin texts. On the
  website: `/docs/ways-to-translate/`.
- [Readers and translation notes](translation-notes.md): the form of
  address, where the readers live, measurements and facts for one country,
  your own instructions, the glossary, and "translate again". On the
  website: `/docs/translation-notes/`.
- [Keeping translations in step](what-changed.md): what Outdated means,
  What changed, Side by side, parts edited by hand, and Mark as up to date.
  On the website: `/docs/what-changed/`.

## Search engines

- [Search engines](seo.md): hreflang and x-default, canonical addresses,
  sitemaps, the SEO plugins SiteChorus works with, links and image texts in
  every language, and IndexNow. On the website: `/docs/seo/`.
- [The SEO check](seo-check.md): what each finding of the SEO check means
  and what to do about it. Each finding in the API's answers links to its
  entry here. On the website: `/docs/seo-check/`.

## Your data

- [Privacy and data](privacy.md): what SiteChorus stores and for how long,
  the Activity screen, the personal data export and eraser, the suggested
  privacy text, the export of what SiteChorus knows about your content,
  and what uninstalling removes. On the website: `/docs/privacy/`.

## Markets

- [Selling into several countries](selling-into-several-countries.md):
  markets, for sites that sell into several countries, also with a single
  language. On the website: `/docs/markets/`, together with
  [Markets for developers](developer/markets.md).

## Moving from Polylang

- [Migrating from Polylang](migrating-from-polylang.md): what the import
  takes over, the preview, and how to go back. On the website:
  `/docs/polylang-import/`, which `/docs/migrating-from-polylang/`
  forwards to.

## Tools and developers

- [The command line and logging in tools](logging-in.md): WP-CLI, the
  `sitechorus` tool, how tools log in with your approval, what they may
  do, personal access tokens and disconnecting a tool.
  On the website: `/docs/logging-in/`.
- [WordPress abilities for AI agents](abilities.md): what SiteChorus offers
  through WordPress's abilities, who may use them, and the
  `sitechorus_abilities` filter. On the website: `/docs/abilities/`.
- [The SiteChorus API](api.md): where the API lives, requests and answers,
  errors and their next step, safe writes, paid runs and what the API
  covers. On the website: `/docs/api/`.
- [openapi.json](openapi.json): the API reference, an OpenAPI 3.1
  description of every route and answer. Every site also serves it at
  `/wp-json/sitechorus/v1/openapi.json`. Generated from the code; the
  website has no page for it.
- [API errors](developer/api-errors.md): every error code of the API with
  its status, meaning and next step. Generated from the code. Each error's
  `next_step.docs` links to its entry. On the website: `/docs/api/errors/`.
- [WP-CLI commands](cli.md): every `wp sitechorus` command. On the
  website: `/docs/cli/#wp-cli-commands`; the rest of that page describes the
  `sitechorus` tool, whose own docs live in its repository.
- [Notes for theme and plugin developers](developers.md): the language of
  a request, addresses and links, listings, menus, site texts, theme and
  plugin texts, the switcher, search engines, and the Polylang and WPML
  code SiteChorus answers. On the website: `/docs/hooks/`, and it also
  feeds `/docs/polylang-and-wpml-code/`.
- [Markets for developers](developer/markets.md): a market's details and
  fallback chain, functions and hooks for themes, prices and units, market
  pages and their addresses. On the website: part of `/docs/markets/`.
- [export-schema.json](export-schema.json): the JSON Schema of the export
  of what SiteChorus knows about your content. The website has no page for
  it.
- [Benchmark against other multilingual plugins](benchmark.md): database
  queries and server time of the same site under SiteChorus, Polylang and
  TranslatePress. The website has no page for it.

## Help

- [Scheduled tasks](scheduled-tasks.md): why SiteChorus needs WordPress's
  scheduled tasks, and how to add a server cron job. On the website:
  `/docs/scheduled-tasks/`.

The website's `/docs/introduction/` and `/docs/faq/` come from the plugin's
readme (`readme.txt`): its description and its FAQ.
