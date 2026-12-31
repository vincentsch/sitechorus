# Translating

Every translation in SiteChorus is a real page or post in its language.
SiteChorus remembers which version of the original each one was made
from, so it can show you later what changed. That part is in
[Keeping translations in step](what-changed.md).

## The ways to translate

SiteChorus is free and needs no account. Every way to translate is
optional, and you can mix them, even on one page.

| Way | What you need | What it costs |
| --- | --- | --- |
| By hand | Nothing | Nothing |
| Coding agent | An agent such as Claude Code or Codex, with the `sitechorus` command-line tool | Nothing in SiteChorus; the agent may cost money at its own provider |
| WordPress AI | WordPress 7.0 or later, with an AI provider connected in WordPress | What your AI provider bills you |
| DeepL | Your own DeepL API key, Free or paid | Characters on your DeepL plan |
| UnSpar | A connection to UnSpar, an optional paid service | Credits, after a free start |

Translation sources and coding agents get your glossary and each
language's translation notes from Settings → General.
[Translation notes](translation-notes.md) explains them.

## By hand

Choose "By hand" in the Translate dialog. SiteChorus copies the originals
into the language as drafts and sends nothing anywhere. You translate
each draft in the editor, or side by side, which shows the original and
the translation part by part.

The dialog makes up to 20 copies right away, each one item in one
language. A larger choice becomes a run in the background. By hand does
not copy the texts of images or of your theme and plugins. You write
those in each image's "Languages" box and on the Strings screen.

## With a coding agent

A coding agent such as Claude Code or Codex can translate your pages
itself. It needs only a login with the `sitechorus` command-line tool.
The agent can start the login and hand you the link to approve, as
[Command line and logging in](logging-in.md) explains.

A run in the background cannot use an agent, so the Translate dialog does
not offer one. The agent works in steps of its own. Here it translates
the post with the ID 41 into French:

```sh
sitechorus content list --edition fr --status missing --json
sitechorus segments get 41 --edition fr --json > todo.json
sitechorus segments apply 41 --edition fr --file done.json --status publish --dry-run
sitechorus segments apply 41 --edition fr --file done.json --status publish
sitechorus diff 41 --edition fr --json
```

1. `content list` finds the pages that have no French translation yet.
2. `segments get` writes the parts to translate to `todo.json`. For an
   outdated translation, `--only changed` takes only the changed parts.
3. The agent translates each part into `done.json`.
4. With `--dry-run`, `segments apply` checks the file and changes nothing.
   Without it, the parts go to your site. A new translation stays a draft
   unless the command says `--status publish`.
5. `diff` confirms that nothing is left to translate.

Formatting inside a part comes as markers such as `<1>…</1>`, which the
agent keeps. The tool checks every part first, and when one is wrong, it
sends nothing. Your site keeps the parts you edited by hand, even when an
agent sends a new text. `sitechorus guide` prints the guide your site
writes for agents, as [The guide for agents](api.md#the-guide-for-agents)
and [Translating it yourself](api.md#translating-it-yourself) describe.

## Translation sources

Settings → Translation sources has a card for each way to translate. Each
card shows whether it is ready, and if not, the next step.

Each paid source has a "Monthly cap" in its own unit. Leave it empty for
no cap. Its card also has "Keep translations up to date automatically",
as [Automatic updates](#automatic-updates) describes. The card "Running
paid runs" has "Start paid runs without confirming the estimate", for
scripts and agents that run unattended. The cap still applies.

### WordPress AI

WordPress 7.0 lets your site connect to an AI provider with your own key.
SiteChorus translates through that connection. It uses the key WordPress
holds and never sees it.

1. Turn on AI features in WordPress.
2. Connect an AI provider that writes text in WordPress's AI settings.
   "Open WordPress AI settings" on the card leads there.
3. Click "Test". It sends one short request to the provider.

The card reads "Not checked yet" until a test or your first estimate
checks the connection, then "Ready". Your provider bills you directly and
reports no price, so estimates and the cap count words. On WordPress 6.9
the card says "Update WordPress to version 7.0 or later to use WordPress
AI." The other ways to translate work on 6.9.

### DeepL

DeepL translates with your own DeepL API key, Free or paid, and counts
the characters of each run against your DeepL plan. Copy your key from
your DeepL account, under API keys. Paste it into "DeepL API key" on the
DeepL card, then click "Save key".

The card then shows how many characters your plan has left. Estimates and
the cap count characters, and an estimate warns you when a run needs
more than your plan has left. For each language, the card says which of
your notes DeepL follows. SiteChorus keeps your glossary in your DeepL
account as one glossary named "SiteChorus", changed only while a run
translates. For a language DeepL does not translate into, nothing is
sent, and the run says so.

When DeepL stops accepting the key, the card reads "Key not working", and
"Replace key" takes a new one. "Remove key" makes SiteChorus forget it.
The glossary in your DeepL account stays, and so do your translations.

### UnSpar

[UnSpar](https://www.unspar.com) is an optional, paid translation service
with a free start. SiteChorus never needs it.

"Connect UnSpar" on its card opens UnSpar's approval page. Once you
approve there, the card shows what your UnSpar team has left and has used
this month. Below the button, "Use a team API key instead" opens a field
for a team API key. Without HTTPS, or with the site and its admin on
different addresses, the one-click connection cannot work: the card then
says why and shows only that field. The card also sets the quality.
Economy translates in one pass, and Standard adds a review pass, which the
free start does not include. UnSpar sets its own prices, so this guide
does not quote them.

In the Translate dialog, UnSpar's estimate shows the words and credits a
run needs, and its cap counts credits. Words UnSpar translated for you
before are free. When your free words cover only part of a run, the
dialog offers to translate that part for free, or to buy the credits for
all of it. A language UnSpar does not translate into is left out, and the
dialog says so.

"Disconnect" asks first. Translations already in your site stay, and runs
in progress stop. When the connection ends, for example after 30 days
without use, the card says why and offers "Connect again".

## The Translate dialog

One dialog starts every translation. You open it from these places:

- "Translate…", or "Update…" when outdated, next to a language in the
  editor's "Translations" panel
- "Translate…" in the admin bar, and as a bulk action on Translations
  and in the post lists
- the "Translate" buttons on the Overview and on Translations
- "Translate texts" in the Media Library, and "Translate checked with…"
  on Strings

The dialog names what you chose, with "Change". Under "How do you want to
translate?" you pick the source. A source that is not ready comes last,
with the step that makes it ready. With a source that translates, you
choose "Publish right away" or "Save as drafts". By hand always saves
drafts. The button names the result, such as "Translate 12 pages".

When you translate everything missing, originals that are not published
yet are left out. The dialog says so, such as "1 unpublished item left
out.", with "Include". Their translations stay as unpublished as their
originals.

"Translate again" translates existing versions once more, with today's
notes and glossary, as [Translation notes](translation-notes.md) explains.

## Estimates and monthly caps

Before a run with a paid source, the dialog works out an estimate in the
source's unit. WordPress AI and DeepL get no texts for that. UnSpar prices
the texts themselves, so the texts of the items you chose go to UnSpar as
soon as the dialog shows its estimate. Nothing is translated or charged
until you click the button. Parts you edited by hand are not counted. Texts
a source sent earlier for a run that could not use them are used again, at
no cost. An estimate starts one run and lasts one hour. When it is older,
or the content changed, the dialog gets a new one.

A monthly cap counts calendar months in UTC. When a run starts, it holds
its estimate against the cap, on top of what was spent and what other
runs hold. A run that would pass the cap does not start, and the dialog
offers "Change the cap". When SiteChorus cannot tell whether a paid
request went through, it does not send it again. So nothing is paid for
twice. With WP-CLI, `--dry-run` prints the estimate and starts nothing, as
[Translating with a translation source](cli.md#translating-with-a-translation-source)
shows.

## Runs and the Jobs screen

Runs work in the background through WordPress's
[scheduled tasks](scheduled-tasks.md). The dialog shows how far a run got.
"Run in the background" closes it and leaves the notice "Follow it under
Jobs".

Jobs lists the runs, newest first. Each run's page lists its items, each
with its state and a note that says what happened or what to do.

- "Stop" asks "Stop this run?" first. Items already translated stay, and
  parts not started are not charged.
- A run with a failed part never reads as done. It says "1 of 2 done, 1
  failed.", with "Retry 1 failed item" on its page.
- A new translation with a failed part stays a draft. Side by side shows
  "This part could not be translated." with "Retry". After a good retry,
  the translation gets the status the run asked for.
- A new translation also stays a draft when WordPress removes HTML from it,
  such as an embedded map, because the person the run is for may not publish
  that HTML. The run says what is missing. A retry by someone who may publish
  any HTML puts it back.

When a source cannot translate for a while, the run pauses and charges
nothing for what waits. It tries again after 5, 15, 30 and 60 minutes,
then every hour. After a day the items left count as failed, so you can
retry them.

When UnSpar has a page for a day without any progress, SiteChorus stops it
there. Another day later it gives up, even if UnSpar cannot be reached.
What that page may have cost stays counted.

One run takes up to 500 items. Each original in each language is one
item, and images that come along with their posts do not count.
Categories and tags are translated once, and later runs leave them as
they are. [Translation runs](api.md#translation-runs) describes runs for
tools that use the SiteChorus API.

## What a translation takes from its original

A new translation is never more public than its original. A translation
of a draft stays a draft. A scheduled original gives a translation that
goes live at the same moment. After that, each page is published and
taken offline on its own: when you publish the original later, its
translation stays a draft until you publish it too, and when you move
an original to the trash, its translations stay public. A new
translation keeps the original's date and author, and asks for the
original's password. When the person translating may not edit other
people's posts, that person becomes its author instead.

## Automatic updates

Each paid source can keep its translations up to date by itself. This is
off until you turn on "Keep translations up to date automatically" on
the source's card. Only someone who may start translation runs can do
that, and the runs start in that person's name.

SiteChorus then updates the translations this source made, also those a
person corrected afterwards. The update starts 5 minutes after the
latest save of the original, and at most 30 minutes after the first. So
several saves in a row make one update.

- Only the changed parts are sent, with the alt text, caption, title and
  description of the page's images that have none in that language yet.
  Parts edited by hand stay as they are.
- The runs need no confirmed estimate, and they count against the cap.
- The language's rule "When a translation is updated" decides what an
  update does, as [Keeping translations in step](what-changed.md) says.
- Only pages and posts are updated, never categories or tags. Theme and
  plugin texts and adapted versions are left out too.

When the source does not answer, SiteChorus tries again by itself: after
5, 15, 30 and 60 minutes, then every hour, for up to a day. When a person
has to do something first, for example because the run would go over the
cap, nothing starts and the pages stay outdated. Needs attention on the
Overview says why, with a step such as "Update them" or "Change the cap".
Its row stays until each of those pages is up to date.

In Jobs, these runs are called "Automatic update of …", and their
"Started" column says "Automatically (turned on by Lena Hartmann)".

## Translating new pages and posts automatically

A language can also translate new pages and posts by itself. On its page
under Languages, the card "New pages and posts" offers "Not
automatically" or "Automatically with" a source. The Translate dialog
offers it too, as "Also translate new pages and posts automatically".

When a page or post in the main language is published, SiteChorus
translates it a few minutes later, with its categories and tags that
have no version yet and the alt text, caption, title and description of
its images that have none in that language yet. The translation is
published like its original. A scheduled post is translated a few
minutes after it goes live.

Only published pages and posts count, and existing translations never
change. What you leave untranslated stays as it is. Pages and posts that
are missing now are not included, so translate those from the Overview.
The runs need no confirmed estimate, and they count against the cap.

Only people who may start translation runs can turn this on. When the
source does not answer, SiteChorus tries again by itself for up to a day,
as with automatic updates. It never sends again by itself what a failed
run may have charged for. When a person has to do something first, Needs
attention says why, with "Translate them". Its row stays until each of
those pages and posts has a translation or is left untranslated.

## Image texts

Each image keeps one file, with texts of its own in each language, such
as the alt text and the caption. You write them in the "Languages" box on
the image's edit screen. An empty field shows the main language's text in
grey.

A run with a paid source also fills in the texts of the images its posts
show. These are the featured image and the images of a `[gallery]`
shortcode. Images in the content count when they have no alt text there.
An alt text written in the content is translated with the post. A run
only fills in texts an image lacks, and never changes one it has.

To translate image texts alone, check the images in the Media Library's
list view and choose "Translate texts", for up to 100 at a time. The
Overview says when images need texts in a language, with "Translate".
For an image with words in it, such as a logo, "Choose another image"
under "Image for German pages" sets the file German pages show instead.

## Theme and plugin texts

The Strings screen translates texts that are not content, such as your
theme's "Read more" or a plugin's form labels. "Scan for texts" collects
them in the background. It reads the files of your active theme and its
parent, and of every active plugin, without running them. Only someone
who manages SiteChorus can start it. The card "Your site" holds each
language's own site title and tagline.

The list shows the texts your visitors see, and "All texts" adds the
rest. To translate one yourself, type it under "Translation into German"
and save. Keep placeholders such as `%s`, because WordPress fills them in.
Your translation wins over the language pack and survives its updates.

"Translate checked with…" opens the Translate dialog for the checked
texts, with a paid source. Their translations show on your site when the
run ends. A run never changes a text a person translated.

## Content that stays in one language

On Translations, "Leave untranslated" keeps a page in its own language
for a language you choose. It then shows as "Left in English on purpose",
and runs for everything missing leave it out. "Translate after all" takes
this back, and so does translating it. For a whole content type, choose
"Keep in English" under Settings → Content.

## WooCommerce products

SiteChorus does not translate WooCommerce products by default. A
translation is a new page: it gets the title, the address, the
descriptions and the main image, but no price, stock, variations or
gallery, so visitors cannot buy it. Until you choose otherwise, every
language shows the one product you have, with its price and stock and with
its texts in your main language. Product categories, tags, brands and
attributes are not translated by default either. Your pages, posts, menus
and other texts are translated as on any site.

To translate products anyway, check "Products" under Settings → Content,
"What gets translated". The sentence under it says what a translation does
not get. Products you translated with Polylang stay translated after the
import.

For another country with the language your products are written in, you
need no translated products: a market language can show them at its own
addresses ([Choosing market pages and
archives](selling-into-several-countries.md#choosing-market-pages-and-archives)).

Search engines list a product you do not translate once, at its address in
your main language ([Content you do not
translate](seo.md#content-you-do-not-translate)).

All this is about the products of the WooCommerce plugin. A content type
called `product` that your theme or another plugin adds is translated like
any other.

### Cart, checkout and account pages

Translate WooCommerce's Cart, Checkout and My account pages like any other
page, and keep the WooCommerce block or shortcode in them. Once they are
published, WooCommerce uses them in that language: "View cart", "Proceed to
checkout", the account links and the page after the order all lead to them,
so visitors stay in their language from the product to the finished order.
The terms and refund pages follow too.

Without these translations, visitors can still buy. From the cart on they
continue on the pages of your main language, and stay there.

The Shop page is different, because WooCommerce shows your products at its
address. Its translation gives the shop its title and introduction in that
language, at `/de/shop/`. The page's own address, such as `/de/laden/`,
leads there.

Three things to know:

- A cart belongs to one domain. When a language has its own domain,
  visitors who switch the language start there with an empty cart. With
  addresses such as `/de/`, the cart stays.
- The emails WooCommerce sends right after an order are in the visitor's
  language. Later ones, such as "Your order is now complete", are in your
  main language.
- Product names, prices and what you typed in WooCommerce's settings are the
  same in every language.
