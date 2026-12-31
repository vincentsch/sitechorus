# Scheduled tasks

WordPress runs work that should not hold up a page through its scheduled
tasks (WP-Cron). SiteChorus uses them for everything it does in the
background. When they do not run, that work waits.

## What SiteChorus does in the background

- **Automatic updates.** A translation source with automatic updates on
  updates translations five minutes after the latest change of their
  original, and at most 30 minutes after the first change that waits.
- **Automatic translations.** A language that translates new pages and
  posts automatically gets their translations on the same schedule after
  they are published. When the source of an automatic update or
  translation does not answer, SiteChorus tries again after 5, 15, 30 and
  60 minutes, then every hour, for up to a day.
- **Translation runs.** A run works through its pages in batches, each one
  in the background. Once an hour, SiteChorus also picks up runs whose next
  step got lost.
- **Links in your pages.** After you save a page, SiteChorus works out in
  the background which page of your site each of its links leads to, so
  that links lead to the version in the page's own language. Until then, a
  new link stays as you wrote it. On a site with market languages, it does
  the same for links to a page's address in them once you keep the page
  only in its own language, or no longer do, and when you publish, take
  offline or delete a page and another one has the same address word.
- **Telling search engines.** With "Tell search engines about new and
  changed pages (IndexNow)" on (Settings → Addresses), SiteChorus sends new
  and changed pages a few minutes later.
- **The SEO check.** Once a day, while the site has a second language,
  SiteChorus checks what search engines may get wrong about its languages
  (see [The SEO check](seo-check.md)).
- **Cleanups.** Every hour, expired estimates go. Every day, expired logins
  of connected tools and used `Idempotency-Key` records go, and so do old
  change records and Activity entries, as "Keep old change records for" and
  "Keep activity for" say (Settings → Data and privacy, see
  [Privacy and data](privacy.md)).
- **After activation.** SiteChorus gives existing posts and terms the main
  language and counts their words in small batches.
- **Imports and scans.** The import from Polylang and reading theme and
  plugin texts for Strings run in batches too.

[Background work](developers.md#background-work) in the notes for theme
and plugin developers lists every scheduled hook.

## What works without scheduled tasks

Without WP-Cron and without a server cron job, the hourly and daily tasks
do not run at all, and the rest of SiteChorus's background work moves on
only while someone has the WordPress admin open. These work all the same:

- `wp sitechorus translate … --wait`, and the other run commands with
  `--wait`, work through the run in the terminal.
- `wp sitechorus import polylang` and `wp sitechorus import resume <id>`
  work through the import from Polylang in the terminal.
- `wp sitechorus seo check --again` runs the SEO check in the command.
- "Check again" on the Search engines screen works as long as the screen
  stays open.

## How to tell whether scheduled tasks run

By default WordPress runs its scheduled tasks when the site gets visits.
Some sites turn that off with this line in `wp-config.php`:

```php
define( 'DISABLE_WP_CRON', true );
```

Then something else has to run them, usually a server cron job. When
nothing does, the SiteChorus Overview shows people who manage SiteChorus
one row first under Needs attention: "WordPress's scheduled tasks are off
on this site, and background work is overdue. Automatic updates and
translations, large runs and cleanups can wait until you turn scheduled
tasks on or add a server cron job." Its link "How to add a server cron job"
leads to this page. While you set up SiteChorus, the row stays above the
setup checklist. While SiteChorus waits for the import from Polylang, it is
not shown.

The row appears once WordPress's own scheduled tasks are more than an hour
overdue, so a server cron job that runs every 15 or 30 minutes is never
reported. A site with WP-Cron on is never reported either, because its
tasks run on the next visit. While the row applies, SiteChorus screens hide
Action Scheduler's own notice about past-due actions. The SEO check gives
the same advice where its next
step depends on the scheduled tasks: "Turn scheduled tasks on, or add a
server cron job."

Tools and agents read the same fact in `GET /status`, under
`site.scheduled_tasks`:

```json
{ "wp_cron": false, "stalled": true, "overdue_since": "2026-11-14T08:00:00Z",
  "sentence": "WordPress's scheduled tasks are off on this site, and background work is overdue. …" }
```

`wp_cron` is false while `DISABLE_WP_CRON` is set, `stalled` is true when
nothing runs the scheduled tasks, and `overdue_since` says since when.
`wp sitechorus status` lists the row under `attention`, but not
`site.scheduled_tasks`.

## How to add a server cron job

You can either turn WordPress's scheduled tasks back on, by removing the
`DISABLE_WP_CRON` line from `wp-config.php`, or keep them off and let the
server run them every five minutes. Pick one of these two ways.

**With your host's cron settings.** Most hosts have a page for cron jobs
in their control panel. Add a job that runs every five minutes and calls
your site's `wp-cron.php`, for example:

```sh
*/5 * * * * curl -s "https://example.com/wp-cron.php?doing_wp_cron" > /dev/null
```

Use your site's address in place of `https://example.com`. A site behind a
password (such as a staging site) refuses this request, so use WP-CLI there.

**With WP-CLI.** When the server has WP-CLI, run the tasks that are due
every five minutes:

```sh
*/5 * * * * wp cron event run --due-now --path=/path/to/wordpress --quiet
```

Use the folder WordPress is installed in for `--path`. Run the job as the
user who owns the site's files.

Within a few minutes the overdue tasks run, the row on the Overview goes
away, and `GET /status` reports `stalled: false`.
