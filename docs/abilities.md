# WordPress abilities for AI agents

WordPress has a list of abilities: things a plugin can do that AI agents may
use, each with a name, a description and the input it takes. SiteChorus adds
21 of them under the category "SiteChorus" ("Languages, translations and
translation runs of this site."). With them, an agent can see where your
translations stand, translate a page itself or start a translation run.
Three of them change the site only when the agent confirms, so it can ask
you first. They come with the free plugin and need no account. The details for developers are in
[WordPress Abilities](developers.md#wordpress-abilities).

## What the abilities do

These change nothing:

- "Site status" (`sitechorus/get-status`): where the site stands, with setup
  steps, what needs a person, runs working now and warnings.
- "Languages" (`sitechorus/list-editions`): your languages with their
  address, whether they are live or hidden and which one is the main one.
- "Coverage" (`sitechorus/get-coverage`): per language, how many
  translations are up to date, outdated, missing or drafts, and the words
  left to translate.
- "Content" (`sitechorus/list-content`) and "One post or term"
  (`sitechorus/get-content`): your originals and the status of each
  version.
- "Parts to translate" (`sitechorus/get-segments`): the parts of a page to
  translate into a language, with context, glossary and notes, at most
  1,000 parts per call.
- "What changed" (`sitechorus/get-sync`): what changed in an original since
  its translation.
- "One translation run" (`sitechorus/get-job`): the progress and results of
  a run.
- "Translation sources" (`sitechorus/list-sources`): which sources are
  ready, whether they cost money, and their use and caps.
- "Theme and plugin texts" (`sitechorus/list-strings`): those texts in each
  language, with their translations.

These change the site:

- "Add a language" (`sitechorus/create-edition`). A new language starts
  hidden.
- "Apply translated parts" (`sitechorus/apply-segments`): writes the
  agent's translation, and creates the translation when it is missing, at
  most 200 parts per call.
- "Estimate a translation run" (`sitechorus/estimate-job`): the words, parts
  and cost of a run. It starts nothing and costs nothing, and the site keeps
  the estimate for an hour. An estimate with UnSpar sends the texts to
  UnSpar for the price, with your glossary and the language's notes.
- "Start a translation run" (`sitechorus/create-job`) and "Stop a
  translation run" (`sitechorus/cancel-job`). Finished pages stay when a run
  stops.
- "Link translations" (`sitechorus/link-translations`): links existing
  posts or terms as versions of each other.
- "Translate a theme or plugin text" (`sitechorus/set-string`).
- "Place the language switcher" (`sitechorus/place-switcher`): adds it to
  the header or a menu.

These change the site only with a confirmation (see
[Confirmations](#confirmations)):

- "Launch a language" (`sitechorus/launch-edition`): makes a language
  visible to visitors and search engines.
- "Mark up to date" (`sitechorus/mark-up-to-date`): records a translation
  as current without changing it.
- "Settle a decision" (`sitechorus/resolve-conflict`): for a part someone
  edited by hand, keeps that text, saves new text, or takes a new
  translation of the part from a source.

## Who may use them

An ability runs as the WordPress user the agent is connected as, with that
user's SiteChorus permissions, exactly as the SiteChorus API does. Visitors
who are not logged in and subscribers may run none. People whose role has
"Translate" (SiteChorus → Settings → General, "Who can translate") may run
all of them except three, which need "Manage languages and settings": "Add
a language", "Launch a language" and "Place the language switcher". Placing
the switcher also needs WordPress's right to change the header and menus,
which administrators have. Each ability still checks the pages, terms and
runs it touches.

## How an agent reaches them

Agents reach the abilities through WordPress's MCP adapter, a separate
plugin from WordPress (`mcp-adapter`). SiteChorus marks its abilities as
public for the adapter, so the adapter's default server offers them. An
agent finds them there, reads what one takes and runs it by name, for
example `sitechorus/get-status`.

The agent always works as a WordPress user:

- on the server, through the adapter's server in WP-CLI:
  `wp mcp-adapter serve --server=mcp-adapter-default-server --user=<login>`;
- over HTTP, with an application password of that user.

WordPress also lists and runs abilities through its own REST routes
(`wp-abilities/v1`), for logged-in people who may use them.

The tokens of connected tools do not work here. They log in only to the
SiteChorus API, so an ability started with one is refused. An agent that
should log in with your approval instead of a WordPress user can use the
`sitechorus` tool's own MCP server, which offers the same 21 tools and logs
in as described in [The command line and logging in tools](logging-in.md).

## Confirmations

The abilities that change the site take `dry_run: true`. The answer then
says what would happen, and nothing changes.

"Launch a language", "Mark up to date" and "Settle a decision" change the
site only with `confirm: true`. Without `confirm` and without `dry_run`,
they answer `sitechorus_confirmation_required`: "This changes the site only
with confirm: true. Nothing was changed." So an agent calls them with
`dry_run` first, shows you the result, and calls again with `confirm: true`
once you agree.

Paid work needs an estimate you saw. "Start a translation run" with a
source that costs money needs `confirm_estimate`, the ID of an estimate
from "Estimate a translation run". Without it, the answer is
`sitechorus_estimate_required` and nothing starts. The same holds for
taking a new text with a paid source in "Settle a decision". This applies
even when your site starts paid runs without a confirmed estimate.

A write sent with `idempotency_key` runs at most once: a repeat within 24
hours with the same key and input gets the first answer again. When an
ability refuses, its message ends with the next step.

## Offering fewer abilities

The filter `sitechorus_abilities` chooses which abilities your site offers:

- `all`, the default: every ability;
- `read`: only the ten that change nothing;
- `none`: no ability and no "SiteChorus" category.

Any other answer, `false` too, counts as `none`. The filter has no setting
or screen. Add it in a small plugin or in your theme's `functions.php`:

```php
add_filter( 'sitechorus_abilities', fn () => 'read' );
```

`read` limits only which abilities are offered. It does not limit the
WordPress user behind the agent: with the same application password, the
agent can still change everything that user may change through the
SiteChorus API and WordPress's own routes. For a tool that may only read,
connect it with a token limited to Read instead (see
[The command line and logging in tools](logging-in.md)).
