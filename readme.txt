=== SiteChorus ===
Contributors: webtq
Tags: multilingual, translation, languages, i18n, localization
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

SiteChorus is a free WordPress plugin for multilingual sites.

== Description ==

SiteChorus is a free WordPress plugin for multilingual sites. Every translation is a real page, and SiteChorus shows you when the original changes so you can update just that part.

SiteChorus is free, with no Pro version, no license key and no account. Every way to translate is optional: by hand, with a coding agent, with WordPress AI and your own AI key, or with DeepL or UnSpar, which you pay for yourself if you choose them.

= Languages and addresses =

* Add a language, check it while it is hidden, and make it live when it is ready. New languages start hidden, so visitors see nothing until you go live.
* Each language has its own addresses: under a prefix such as /de/, on its own domain, or at the root for the main language, with translated slugs and address words (such as /de/kategorie/ instead of /de/category/). Old addresses redirect to the new ones.
* Visitors get a language switcher as a block, a menu item, a shortcode or a template function, and an optional bar that suggests their language. SiteChorus never redirects visitors by their browser's language.

= Translations that keep up =

* Every translation is a real WordPress post, page or term, linked with its original.
* Each translation remembers what it was made from. When the original changes, the translation shows as Outdated, What changed shows the changed parts, Side by side lets you fix them, and an update changes only those parts. Parts you edited by hand are never overwritten.
* Translate categories, tags, menus, the site title and tagline, templates and template parts, image texts, and your theme's and plugins' texts.
* The translation notes of each language tell every translation source the form of address, where the readers live and how to write measurements, and a glossary keeps your terms.

= Ways to translate =

* By hand: copy a post into another language and translate it in the editor.
* With a coding agent, part by part, through the SiteChorus API.
* With WordPress AI, with the AI provider and key you connected in WordPress (WordPress 7.0 or later).
* With DeepL, with your own DeepL API key.
* With UnSpar, an optional paid translation service.
* One Translate dialog starts every run with an estimate first. Paid runs never start without your confirmation unless you allow it, monthly caps keep spending in bounds, and automatic updates and automatic translation of new pages and posts run only when you turn them on.

= Markets =

* Sell into several countries with a language for each market, such as German (Austria) at /at/, with its own country, currency, units and details of your own, such as a hotline. A market language can show the pages of the language it falls back to at its own addresses until you adapt one for its country, keep a page for one country only, and name a page's equivalent in another market.

= Search engines =

* hreflang links with x-default, canonical addresses and a sitemap for each language, also with The SEO Framework, Yoast SEO and Rank Math, whose SEO titles and descriptions are translated with the rest of each page.
* The SEO check says what search engines may get wrong about your languages, with the next step for each finding.
* IndexNow tells search engines about new and changed pages when you turn it on.

= Your data =

* The export (Settings, Data and privacy) puts what SiteChorus knows about your content into one JSON file: your languages, which pages are translations of each other, the choices you made, translated texts and settings.
* WordPress's Export Personal Data and Erase Personal Data include what SiteChorus keeps about a person, and SiteChorus suggests a text for your privacy policy.

= For tools and developers =

* A REST API under /wp-json/sitechorus/v1 with an OpenAPI document, OAuth logins for tools that a person approves, and personal access tokens for scripts.
* WP-CLI commands (wp sitechorus) and the separate sitechorus command-line tool.
* WordPress abilities for AI agents.

= Moving from Polylang =

* Take a Polylang site over in one step, with a preview first. Every ID stays, and so does every address, unless Polylang took the language from the content or used its /language/ base; the preview says for each language which addresses change. Nothing of Polylang is deleted, so you can go back.

== Installation ==

1. In wp-admin, go to Plugins, Add New Plugin, search for SiteChorus, and click Install Now. Or upload the plugin's zip file with Upload Plugin on the same screen.
2. Click Activate. On a network, you can activate it for every site at once.
3. Open SiteChorus, Overview, and follow its four steps: add a language, translate your content, add the language switcher, and go live.

SiteChorus needs WordPress 6.9 or later and PHP 8.2 or later. Translating with WordPress AI needs WordPress 7.0 or later.

== Frequently Asked Questions ==

= Do I need an account or a paid service? =

No. SiteChorus is free, with no Pro version, no license key and no account. SiteChorus charges nothing, whichever way you translate. By hand costs nothing at all; a coding agent may cost money at its own provider. WordPress AI uses the AI provider and key you connected in WordPress, and DeepL and UnSpar are services you pay for yourself, only if you choose them.

= What are the OAuth endpoints for? =

They are SiteChorus's own login for tools, such as the sitechorus command-line tool or an AI agent. A tool asks to connect, and a person approves it in wp-admin and sees what it may do. Nothing becomes reachable without that approval. Tokens only work over HTTPS, except on development sites, and you can disconnect a tool at any time under SiteChorus, Settings, Connected tools, or on your profile.

= How does SiteChorus behave on a multisite network? =

You can activate it on one site or for the whole network. Activated for the network, it sets itself up on every site, and on sites added later when they are created. Each site keeps its own languages, settings and translations. Deactivating it stops its scheduled tasks and deletes nothing. When you delete the plugin, each site's setting decides whether that site's SiteChorus data goes, and the data all sites share (user settings and network options) goes only when no site keeps its data.

= What happens when I uninstall it, and how do I remove all its data? =

Deactivating deletes nothing. Deleting the plugin keeps your SiteChorus data by default, so you can install it again and carry on, except the UnSpar connection and the DeepL key, which are always forgotten (without contacting UnSpar or DeepL). To remove all of it, turn on "Delete all SiteChorus data when the plugin is deleted" under SiteChorus, Settings, Data and privacy, before you delete the plugin. Deleting then removes SiteChorus's tables, settings and scheduled tasks, the language of each post and term and the links between versions, SiteChorus's post, term and user data, its compiled translation files and the rights it added to roles. Your translations stay as normal pages.

= Can I move from Polylang? =

Yes: SiteChorus finds your Polylang languages, translations, menus and translated texts, shows you a preview, and takes them over. Every ID stays, and so does every address, unless Polylang took the language from the content or used its /language/ base; the preview says for each language which addresses change. Nothing of Polylang is deleted, so you can go back, and the guide [Migrating from Polylang](https://www.sitechorus.com/docs/migrating-from-polylang/) walks you through it.

= Does SiteChorus work with WooCommerce? =

SiteChorus does not translate WooCommerce products yet. A translated product would be a new page without a price, stock, variations or gallery, so visitors could not buy it. Products are therefore not translated by default: every language shows the one product you have, with its price and stock. The pages, posts and menus of your shop's site are translated as on any other site. Translate the cart, checkout and account pages too, and visitors stay in their language up to the finished order. A language for another country, such as German (Austria) on a German site, can show your products at its own addresses. You can still turn products on under SiteChorus, Settings, Content.

= Does it load anything from other servers? =

Pages and screens load no files from other servers. The server contacts only the services listed under External services.

= Where is the documentation? =

At [sitechorus.com/docs](https://www.sitechorus.com/docs/). Every SiteChorus screen links to it in its footer, and in the API's answers each error and each finding of the SEO check links to its entry.

== Screenshots ==

1. The Overview: what needs you, and how far each language is translated.
2. The Translate dialog: choose how to translate, and see the estimate before anything is translated or charged.
3. What changed: each changed part of the original, before and now, next to the translation as it is.
4. Side by side: the original and the translation part by part, with the changed parts marked.
5. The Translations panel in the block editor, with the state of every language.
6. A language's page: its name, its address, and what it shows where a page is not translated.
7. The language switcher in the site's header, on a German page.
8. The SEO check: what search engines may get wrong about your languages, each finding with its next step.

== External services ==

SiteChorus contacts no outside service on its own. Activation, page loads, admin screens and listing translation sources make no requests. It uses the services below only when a person sets them up or asks for them, as each entry says.

Automatic updates: when a person turns on automatic updates for a translation source, SiteChorus sends the changed parts of an original, and the alt text, caption, title and description of the images on that page that have none in the target language, to that source a few minutes after the original is saved, without asking again, until automatic updates are turned off. Saving a post itself never contacts the source.

Automatic translation of new pages and posts: when a person turns it on for a language, SiteChorus sends each page or post published in the main language, with its categories and tags that have no version in that language yet and the alt text, caption, title and description of the images on that page that have none in that language, to the chosen source a few minutes after it is published, without asking again, until it is turned off. Publishing itself never contacts the source.

WordPress AI: SiteChorus uses WordPress's AI client (WordPress 7.0 or later), which sends requests to the AI provider you connected in WordPress's AI settings, with your key, under that provider's terms and privacy policy. SiteChorus does not choose the provider. When you ask for an estimate or start a run with WordPress AI, WordPress may check with the provider that it can generate text; no content is sent for that. Testing the source sends a short fixed test prompt. A translation run sends the texts of the pages, posts, categories and tags you chose, with the title and type of each page and the texts around each part as context, the alt text, caption, title and description of the images on those pages that have none in the target language (or of the images you chose), and the theme and plugin texts you chose, with your glossary and the translation notes you set for the language (its form of address, where its readers live, how to write measurements and facts that hold in one country, and your instructions), and nothing else. A run sends nothing until you confirm its estimate (or allow paid runs without confirmation in the settings).

DeepL (api.deepl.com, or api-free.deepl.com for DeepL API Free keys): an optional translation service you pay DeepL for yourself. SiteChorus contacts DeepL only after a person adds a DeepL API key under SiteChorus, Settings, Translation sources, and never on page loads, admin screens, listing translation sources or saving other settings. Saving a key and "Test" read your DeepL plan's character use and limit and DeepL's list of languages, which send no content. Each estimate, also the one the Translate dialog makes when it opens with DeepL chosen, and the start of each run read the plan's use once. A translation run, including the automatic runs a person turned on, sends the texts of the parts being translated with the title of their page, post, category, tag or image (or the name of their theme or plugin) as context, the alt text, caption, title and description of the images on those pages that have none in the target language (or of the images you chose), the theme and plugin texts you chose, your glossary entries for the language (kept as a glossary in your DeepL account, which SiteChorus makes or changes when a run needs it), the form of address and the other translation notes you set for the language as DeepL's instructions, and nothing else; a run sends nothing until you confirm its estimate (or allow paid runs without confirmation). The key is kept on your site encrypted with your site's security keys and is never shown again; removing it, or deleting the plugin, forgets it without contacting DeepL (glossaries SiteChorus made stay in your DeepL account). DeepL's terms: https://www.deepl.com/pro-license. DeepL's privacy policy: https://www.deepl.com/privacy.

UnSpar (app.unspar.com): an optional paid translation service. SiteChorus contacts UnSpar only after a person connects it under SiteChorus, Settings, Translation sources, and never on page loads or admin screens. Connecting sends UnSpar your site's address and name, the SiteChorus version, your languages and the address of the Translation sources screen, and, for UnSpar's own pages, the language of the person connecting. An estimate or a translation run sends the texts of the parts being translated with their context (the texts around them and the field they come from), the address, ID and type of each page, post, category, tag or image, for an update the part's current translation, the alt text, caption, title and description of the images on those pages that have none in the target language (or of the images you chose), the theme and plugin texts you chose, your glossary and the translation notes you set for the language (its form of address, where its readers live, how to write measurements and facts that hold in one country, and your instructions), and nothing else. UnSpar prices the texts themselves, so the Translate dialog sends them when it shows UnSpar's estimate; nothing is translated or charged until you confirm it (or allow paid runs without confirmation). SiteChorus reads your UnSpar team's credit balance, free words and this month's use when you connect, when you click "Check again", with each estimate, when a run's UnSpar job ends, and while a purchase you started in another tab waits for credits. The connection is kept on your site with its sign-in encrypted with your site's security keys; deleting the plugin forgets it without contacting UnSpar (the connection then ends in UnSpar after 30 days without use). UnSpar's terms: https://app.unspar.com/terms. UnSpar's privacy policy: https://app.unspar.com/privacy.

IndexNow (api.indexnow.org): when a person turns on "Tell search engines about new and changed pages (IndexNow)" under SiteChorus, Settings, Addresses, SiteChorus sends to api.indexnow.org the addresses of the pages and posts that were published or changed in the site's live languages, a few minutes after the change, and a language's addresses when it goes live or, for a market language, when it starts to show market pages, with the site's host and its IndexNow key. api.indexnow.org shares them with the search engines that take part in IndexNow, such as Bing, Naver, Seznam.cz, Yandex and Yep. SiteChorus sends nothing else, nothing for hidden languages or pages with a password, and nothing until the setting is on; page loads, admin screens and saving a post never contact it. The key file the site then answers at its address (the key followed by .txt) only shows the key. About IndexNow: https://www.indexnow.org/. The terms of IndexNow.org, which include its privacy section: https://www.indexnow.org/terms.

WordPress.org language files (api.wordpress.org and downloads.wordpress.org): when you add a language with "Install WordPress's language files for the new language" ticked (the box shows, ticked, where WordPress may install languages) or click Install or Install all next to languages whose files are missing, SiteChorus has WordPress's own installer fetch WordPress's language files for that language. WordPress asks api.wordpress.org which language files exist, sending its version and the site's current language (it keeps the answer for three hours), and downloads the language's files from downloads.wordpress.org. Both requests carry WordPress's usual user agent, which names the WordPress version and your site's address. Nothing is sent for English (United States), for a language whose files are installed already, or when you untick the box. WordPress.org's privacy policy: https://wordpress.org/about/privacy/.

== License ==

SiteChorus is licensed under the GNU General Public License, version 3 or any later version. See LICENSE for the full terms and THIRD_PARTY_NOTICES.txt for the licenses of bundled components.

== Changelog ==

= 0.1.0 =
* First release.
* Languages with their own addresses, slugs and address words, a language switcher and an optional suggestion bar, and languages that stay hidden until you make them live.
* Translations that remember their original, show what changed and update only those parts, by hand, with a coding agent, WordPress AI, DeepL or UnSpar.
* Markets, hreflang, canonicals and a sitemap for each language, the SEO check and IndexNow.
* The export, WordPress's personal data tools, the REST API with OAuth logins, WP-CLI, WordPress abilities, and moving from Polylang.
