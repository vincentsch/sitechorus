# Changelog

## 0.1.0 - 2026-12-31

The first public release.

### What it does

- Languages with their own addresses (a prefix, a domain, or the root for
  the main language), translated slugs and address words, and redirects from
  old addresses. New languages stay hidden until you make them live.
- Every translation is a normal WordPress post, page or term that is linked
  with its original. When the original changes, SiteChorus shows what changed
  and updates only those parts. Parts edited by hand are never overwritten.
- Works with the block editor, the classic editor, Markdown written with WP
  Githuber MD, and LiveCanvas.
- Menus, the site title and tagline, templates and template parts, image
  texts, categories and tags, and the texts of themes and plugins in every
  language.
- Translating by hand, with a coding agent through the API, with WordPress
  AI, with DeepL or with UnSpar. Every paid run starts with an estimate, and
  monthly caps limit what a source may use.
- Markets: a language for one country with its own currency, units, details
  and pages, which shows the pages of the language it falls back to.
- hreflang, canonical addresses and sitemaps for each language, also with The
  SEO Framework, Yoast SEO and Rank Math, a check of what search engines may
  get wrong, and IndexNow when you turn it on.
- A language switcher as a block, a menu item, a shortcode and a template
  function, and an optional bar that suggests a visitor's language.
- A REST API with an OpenAPI document, OAuth logins that a person approves,
  personal access tokens, WP-CLI commands and WordPress abilities.
- Moving over from Polylang with a preview; nothing of Polylang is deleted.
- An export of what SiteChorus knows about your content, and support for
  WordPress's personal data tools.

### What it needs

- WordPress 6.9 or later and PHP 8.2 or later. WordPress AI needs WordPress
  7.0 or later.

### Good to know

- SiteChorus has no Pro version and needs no account. Your AI provider,
  DeepL and UnSpar charge you for what you use there.
- It contacts another service only when you set one up or ask for it. The
  readme lists each service and what it gets. An estimate with UnSpar sends
  the texts to UnSpar, because UnSpar works out the price.
- WooCommerce products are not translated yet. Every language shows the same
  product with its price and stock; cart, checkout and account pages can be
  translated.
- Removing the plugin keeps your translations as normal pages, and keeps
  SiteChorus's own data unless you choose to delete it.
- The API is version 1. Until SiteChorus 1.0, a release may change commands,
  hooks and API fields; the changelog names every such change.
