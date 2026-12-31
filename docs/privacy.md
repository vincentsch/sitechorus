# Privacy and data

SiteChorus keeps its records on your site. It is free and needs no
account. This page says what it keeps and for how long, how WordPress's
privacy tools export and erase a person's data, what to put in your
privacy policy, and what deleting the plugin removes. The settings are on
SiteChorus → Settings → Data and privacy, for roles with "Manage languages
and settings" (Settings → General).

## What SiteChorus stores

| What | How long it stays |
| --- | --- |
| Your languages and their settings, which pages are translations of each other, and your translated theme, plugin and image texts | Until you delete the plugin with its data |
| Copies of originals and translations, to show what changed | The current copy always. One older copy per translation, as long as "Keep old change records for" says |
| Activity: who changed what, and when, with their user account and whether they used the dashboard, WP-CLI or a connected tool | As long as "Keep activity for" says |
| Translation runs: who started each one, what it translated, its result and its cost | No cleanup deletes finished runs. An estimate nobody confirms expires after an hour and is deleted a day later |
| Connected tools and personal access tokens: the name of each, the device it runs on, when it was last used, and the IP address and browser or tool of that use | A tool's login until it ends, after 90 days at the latest. A personal access token until it expires, after a year at the latest, or someone deletes it |
| Logins of tools that someone approved or declined, with the IP address and browser or tool that asked | About a day |
| Tools that registered themselves, with the IP address and browser or tool they registered from | Until someone removes the tool. Where it registered from is erased once no login uses the tool any more. A tool that never finished a login goes after a day |
| Answers to some requests from tools, kept so that a request sent twice runs once | A day |
| Who made each translation, who last changed each theme and plugin text, who turned on automatic updates or automatic translation, and who started a scan or a Polylang import, by user account | Until that person's data is erased. Who made a translation or changed a text stays, as a record of the content |
| What each person chose last on SiteChorus's screens, such as the source of their last run | Until that person's data is erased, or the plugin is deleted with its data |
| The DeepL key, who saved it and how much of your DeepL plan is used | Until you remove the key |
| The UnSpar connection: the team, its credits and this month's use, who connected it, and the sign-in to UnSpar | Until you disconnect UnSpar |

The DeepL key and the sign-in to UnSpar are encrypted with your site's
security keys. Connected tools and personal access tokens are kept only in
a form that cannot be turned back, so nobody can read them from the site.

On the front end, SiteChorus sets no cookies. When a visitor closes the
suggestion of their language (Settings → Addresses, "Suggest the visitor's
language"), their browser remembers that for 90 days in its own storage.
That never leaves the browser.

## How long records are kept

Two cards on Settings → Data and privacy decide how long the records that
keep growing stay. Both save with the tab's "Save" button.

- **Keep activity for**: 90 days, 1 year (the default), 2 years or
  Forever. The records of who erased personal data and who changed rights
  are always kept.
- **Keep old change records for**: 3 months, 1 year (the default) or
  Forever. SiteChorus keeps a copy of each translation's original as it
  was when the translation was last brought up to date, to show what
  changed since. An older copy goes once a newer one replaced it longer
  ago than this. The current copy always stays.

What is older goes with the daily cleanup, which runs with WordPress's
[scheduled tasks](scheduled-tasks.md). It deletes for about 20 seconds a
day, so on a site with a long history the rest goes the next day.
Whatever the settings, the same cleanup also:

- erases where a tool registered from once no login uses the tool;
- forgets what was left untranslated on purpose for languages you have
  since deleted (the pages stay);
- deletes the counts of an erasure that stopped half-way, once its last
  page is more than a day old ([Erasing a person's
  data](#erasing-a-persons-data)).

From the command line, `wp sitechorus settings set --keep-activity=2_years`
changes the first setting ([WP-CLI reference](cli.md#settings)). Through
the API it is `PATCH /settings` ([API guide](api.md#how-long-records-are-kept)).

## Activity

SiteChorus → Activity lists "Everything SiteChorus changed or was told to
change, newest first", for people who manage SiteChorus. Each entry is one
sentence led by who did it: a person, a connected tool working for a
person, or SiteChorus itself for its background work. An entry about a run
has "Open the run".

- The chips at the top show one kind: Languages, Translations, Runs,
  Settings, Tools or Search engines, or All.
- "By" shows the entries of one person or one connected tool, and
  "Language" those of one language.
- "More filters" adds "From" and "To", and "Kind" with "ID" for the
  entries about one post, page, category or tag, such as 41.
- "Details" under an entry shows what it was recorded as, its languages,
  the user ID and what it came through: the admin, WP-CLI, a connected
  tool or an application password, SiteChorus in the background, or an
  automatic run.

Activity never shows a token, a password or a key. How long it keeps
entries is "Keep activity for" above. Tools read the same entries through
the API ([Activity](api.md#activity)).

## A person's data

SiteChorus adds its part to WordPress's own privacy tools. It finds the
person by their user account, so an email address without an account on
the site has nothing in SiteChorus.

### Exporting a person's data

In Tools → Export Personal Data, add a request with the person's email
address. The file WordPress makes has four sections from SiteChorus, and
never a token, a key or any other secret:

- **SiteChorus activity**: each entry the person made, with its time, its
  sentence as the Activity screen shows it, its languages and what it came
  through.
- **SiteChorus connected tools**: their tools and personal access tokens,
  and the logins of tools they answered that are still stored. Where a
  tool registered from shows only when nobody else uses that tool.
- **SiteChorus translation runs**: the runs they started, by hand or
  through an automatic rule they turned on, and the settings they set up,
  such as automatic updates or the DeepL key. A page the person may no
  longer read is not named.
- **SiteChorus choices**: what SiteChorus remembers for them on its
  screens, such as the source they chose last.

### Erasing a person's data

In Tools → Erase Personal Data, add a request with the person's email
address, then erase their data. Translations, pages and history stay; only
the link to the person goes:

- Their Activity entries and finished runs stay, without their name or
  the tools they used.
- Why automatic updates or translations stopped is written again without
  their name, also in entries others made and in the notice under "Needs
  attention". Entries about their tools no longer say which tool or login
  they were about, and those about connecting UnSpar lose the team's name.
- Their tool logins and personal access tokens end, and the logins they
  answered go. Every tool they had a login with forgets where it
  registered from, even when other people use it too.
- What SiteChorus remembered for them on its screens goes, with the
  estimates they did not confirm and the answers kept for their requests.
- SiteChorus forgets that they connected UnSpar or saved the DeepL key. It
  also forgets that they started the last scan of theme and plugin texts
  or a finished Polylang import, and that they made the change behind an
  offer to translate a language again.

WordPress erases page by page. SiteChorus does the small steps on the
first page, then up to 100 runs and then up to 5,000 Activity entries per
page. Between pages it keeps only the counts for its closing Activity line
and the time of the last page, in the option `sitechorus_erasure_<user ID>`.
The last page deletes it, and so does deleting the user. If an erasure
stops half-way, for example because you closed the tab, erase again: it
goes on where it stopped. Counts whose last page is more than a day old no
longer count, and the daily cleanup deletes them.

When the erasure changed anything, it ends with one Activity line, led by
whoever erased, that never names the person: "Erased the personal data
SiteChorus kept about a user: 140 activity entries and 3 runs anonymised, 2
connected tools ended." When you erase your own data, the line reads "A
removed user erased the personal data SiteChorus kept about them: …".

### What an erasure keeps

WordPress shows SiteChorus's messages at the end. They say what stayed and
what to do:

- **Who made each translation and who last changed each theme and plugin
  text** stays, by user ID, as a record of the site's content.
- **Work the person started that is still running**, such as a translation
  run or a Polylang import, keeps them. Erase again when it has finished.
- **Automatic updates** and **the automatic translation of new pages and
  posts** keep running for the person who turned them on. Turn them off,
  or on again yourself, then erase again. Automatic updates are on the
  source's card under Settings → Translation sources; automatic
  translation is on the language's page under SiteChorus → Languages.
- **The records of who erased someone's personal data or changed someone's
  rights** are never deleted by the daily cleanup. They name the person
  who did it until that person's own data is erased.

If finished runs or Activity entries still name the person and a page
could change none of them, for example because the database did not
answer, the last message is "SiteChorus could not finish erasing this
person's data. Erase again later." The next erasure goes on from there.

## Your privacy policy

WordPress's privacy policy guide, which you open from Settings → Privacy,
has a suggested text from SiteChorus in three parts. Copy what fits your
site:

- **People who work on this site**: what SiteChorus keeps about the people
  who translate and manage the site, and for how long.
- **Visitors**: SiteChorus sets no cookies. A closed suggestion of the
  visitor's language is remembered in their browser for 90 days and never
  leaves it.
- **Translation services**: SiteChorus contacts a service only if your
  site sets it up. It sends the texts being translated, with your glossary
  and translation notes, when someone starts a run or an automatic rule
  runs, and to UnSpar already when someone asks for its estimate. It never
  sends anything about visitors. WordPress AI, DeepL
  and UnSpar, an optional paid service, each have a line that starts "If
  this site translates with …", so the text holds whichever you use.

Its sentence about Activity follows "Keep activity for", such as "Activity
is deleted after 1 year." with the records kept longer, or "Activity is
kept with no time limit." When you change the setting, WordPress marks
the suggestion as updated, so you know to check your policy.

With "Tell search engines about new and changed pages (IndexNow)" checked
under Settings → Addresses (off by default), SiteChorus sends search
engines only the addresses of public pages in live languages. [Search
engines](seo.md) has the details.

When you add a language with "Install WordPress's language files for the
new language" ticked, or click Install on SiteChorus → Languages,
WordPress's own installer downloads its translation files for that
language from WordPress.org, as it does when you choose a site language.
Its requests name your WordPress version, the language and your site's
address.

## Downloading the export

"Download the export" in the "Export" card of Settings → Data and privacy
saves what SiteChorus knows about your content as one JSON file,
`sitechorus-export-<host>-<YYYY-MM-DD>.json`. Opening the tab builds
nothing, and exporting changes nothing and writes no Activity entry. The
file holds:

- your languages, hidden ones too, with their settings;
- which pages, posts and terms (such as categories and tags) are
  translations of each other, and where each translation came from;
- what you left untranslated or left out on purpose, the pages you keep in
  one language only, and equivalents in other languages;
- menu and image versions, and the texts of images in each language;
- translated theme, plugin and site texts, and your settings.

It never holds keys, passwords or the sign-ins of connected tools, or
anything about people, such as who changed what. Runs, Activity and change
records are not in it. Neither are the settings of your translation
sources, such as monthly caps and automatic updates, or the automatic
translation of new pages and posts. Your pages, menus and images
themselves are in WordPress's own export, under Tools → Export.

The file names hidden languages and pages that are not published yet, so
keep it private. `wp sitechorus export` and `GET /export` give the same
document ([WP-CLI reference](cli.md#export), [API guide](api.md#export)).

## When you delete the plugin

Deactivating SiteChorus deletes nothing. It stops SiteChorus's scheduled
tasks until you activate it again.

Deleting the plugin on the Plugins screen always forgets the DeepL key and
the UnSpar connection, with any approval in UnSpar still in progress.
SiteChorus does not contact DeepL or UnSpar for this. The connection ends
in UnSpar by itself after 30 days without use, and glossaries SiteChorus
made stay in your DeepL account.

Everything else stays, unless "Delete all SiteChorus data when the plugin
is deleted" is checked and saved in the "When the plugin is deleted" card.
It is off by default. With it on, deleting the plugin removes:

- SiteChorus's own database tables, with Activity, runs, change records,
  connected tools and translated theme and plugin texts;
- its settings and other options, such as the translated site title and
  tagline;
- the language of every post and term, the links between versions and
  the texts of images in other languages;
- the rights to translate and manage that it gave roles and people;
- its scheduled tasks and the background work it queued;
- its files of translated theme and plugin texts in
  `wp-content/languages/sitechorus/`;
- what it remembered for each person.

Translations stay as normal pages, and your posts, menus and images stay
as they are. To keep a copy of SiteChorus's records, download the export
first. It does not hold runs, Activity or change records.

On a network, each site follows its own setting. What SiteChorus keeps
with people's accounts and in network-wide options is shared by all
sites, so it goes only when no site keeps its SiteChorus data.
