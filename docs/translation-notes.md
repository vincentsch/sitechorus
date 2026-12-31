# Readers and translation notes

Translation notes tell every translation source how to write for the
readers of each language: how to address them, where they live, what to do
with measurements and with facts that hold in one country, and anything
else you want to say. The glossary keeps your terms the same in every
translation. When you change either, SiteChorus offers to translate the
pages of that language again.

Notes and the glossary count from the next run on, for new translations
and for updates. Translations that exist stay as they are until you
translate them again.

## Where to find them

Settings → General has the card "Translation notes" with a group for each
language other than the main one, and the card "Glossary" below it. One
"Save" at the end saves the whole tab. Only people who manage SiteChorus
can change them.

Each language's page on the Languages screen shows the same notes in its
"Translation notes" card: "What SiteChorus asks every translation source
for German pages:", followed by the lines. "Change the translation notes
for German" leads to its group in the settings.

The main language has no group. Its notes count only for pages written in
another language and translated into the main one, and you set them through
the API, see [settings for translating](api.md#settings-for-translating).

## Form of address

"Form of address" is "Default", "Formal" or "Informal". With "Formal" or
"Informal", every source is told "Address the reader in the formal form."
or the informal one. With "Default", the site has chosen none, and each
source picks a form itself.

## Where your readers live

"Where your readers live" is "In many countries" or "Mainly in one country
or region", with the "Country or region" in up to 60 characters. Sources
then write for those readers: "The readers live in this country or region:
Austria."

Until you choose, the field shows the language's default:

- the country of its market details, when it has its own;
- else the region of its tag, such as United Kingdom for `en-GB`;
- else "In many countries", for tags such as `de` or `en`.

If you leave the suggested place as it is, it keeps following the
language, for example when you later change its market's country.

## Measurements

"Measurements" has three choices:

- "Keep the original's values and add your readers' units in brackets",
  the default, such as "5 km (3.1 miles)".
- "Use your readers' units and keep the original's values in brackets",
  such as "3.1 miles (5 km)".
- "Keep them as the original writes them".

Doses, lab values and nutrients are never converted unless your
instructions ask for it. With the first two choices, a language with market
details also tells the sources whether its readers use metric or imperial
units, see
[Selling into several countries](selling-into-several-countries.md#adding-a-market).

## Facts that hold in one country

"Facts that hold in one country" covers laws, health insurance, public
offices, phone numbers and prices:

- "Say which country they apply to, with a short hint for readers
  elsewhere", the default.
- "Keep them as the original states them".

Every language also gets one line you cannot turn off: "Write numbers,
dates and times the way readers of the target language write them."

## Your own instructions

"Instructions" takes up to 1,000 characters of your own words, for example
"Keep product names in English." They are "sent to every translation
source that takes instructions, with each run". They come last, as
"Instructions from the site: …", so they refine the lines before them.

## What SiteChorus asks the translator

Each group has "What SiteChorus asks the translator", which lists the
saved lines. "Translation sources get these lines in English with every
part they translate into German." For German with "Formal", readers in
Austria, the default measurements and facts, and the instruction above,
the lines are:

- Address the reader in the formal form.
- The readers live in this country or region: Austria.
- Keep the original's measurements, and where the readers usually use
  other units, add the converted value in brackets, for example "5 km
  (3.1 miles)".
- Never convert doses of medicine, lab values or nutrient amounts unless
  the site's instructions ask for it.
- When the original states something that holds only in one country, such
  as a law, health insurance, a public office, a phone number or a price,
  say which country it applies to, and where it helps, add one short hint
  for readers elsewhere.
- Write numbers, dates and times the way readers of the target language
  write them.
- Instructions from the site: Keep product names in English.

## How each source uses them

- **WordPress AI** gets the lines and the glossary in its prompt.
- **DeepL** uses its own formal or informal form where the language has
  one, and takes the other lines as instructions. It takes at most 10
  instructions of up to 300 characters, and not every language takes
  them. The DeepL card under Settings → Translation sources says under
  "Your notes" what DeepL follows for each language.
- **UnSpar** gets the lines with every batch it translates.
- **A coding agent** gets the lines and the glossary with the parts it
  fetches.
- **By hand** copies pages for you to translate, so no notes go anywhere.

The notes also go with image texts and with theme and plugin texts.
[Ways to translate](ways-to-translate.md) describes each source.

## The glossary

The "Glossary" card holds "Terms that must always be translated the same
way. Sources that support a glossary get them." Its table has a "Term"
column in the main language, a column for each other language and a
"Note". "Add a term" adds a row.

- Up to 500 terms, each field up to 500 characters.
- Each term once: "Raised bed" and "raised bed" count as the same term.
- Empty rows are removed when you save.
- A translation gets a term only where both of its languages are filled
  in. For a page written in German and translated into French, the German
  column is the term.

Sources differ in how they use it:

- WordPress AI and coding agents get every term that fits the two
  languages.
- UnSpar gets at most the first 200 of them with each item.
- DeepL gets the glossary only for originals in the main language.
  SiteChorus keeps one glossary for your site in your DeepL account and
  updates it when a run translates, never when you save.

If a large glossary has more fields than your server takes in one form,
the card says so and names the value to ask your host for (the PHP
setting `max_input_vars`).

## Translate again

When you save a change to a language's notes, to glossary entries it uses
or to its market details, and the language has translations made from an
original, SiteChorus offers to translate them again. The offer shows under
Needs attention on the Overview, marked "Translation notes", to people who
can translate. While the setup checklist is on the Overview, it shows only
on the language's page, in its "Translation notes" card.

The offer says what changed and what it would take, for example "The
translation notes for German changed on 3 December. 12 pages were
translated before that. Translate them again? About 8,000 words." It says
"Up to about" when some parts were edited by hand. With UnSpar connected,
it also names about how many credits that takes. SiteChorus counts the
words of pages it has not counted yet when the offer shows, for about two
seconds each time. If some are left, the offer estimates them: it says
"About" and names no credits until a later visit has counted the rest.

- **"Translate again"** opens the Translate dialog for those pages, with
  "Translate again" ticked. More than 500 items do not fit in one run, so
  the offer sends you to Translations to choose them.
- **"Not now"** removes the offer for everyone. The pages can still be
  translated again from Translations.

A later change adds to the offer and moves its date. The offer ends when a
run that translates the language again starts, and when the language is
removed.

What a run that translates again does:

- It translates every part of the existing versions anew, "with today's
  notes and glossary". In the Translate dialog it needs WordPress AI,
  DeepL or UnSpar, since "By hand" only copies pages.
- Parts you edited by hand stay as they are, unless you tick "Also
  translate parts edited by hand again".
- The pages keep their addresses. The language's setting "When a
  translation is updated" decides whether the new texts are published or
  saved as drafts. With "Only mark as outdated", the run translates nothing
  in that language and says so for each page, so choose another setting
  first.
- It leaves out categories and tags, translations not checked yet and
  adapted versions.

You can also translate single pages again: "Translate again" in a row of
the Translations screen, or "Translate again…" for a selection. Nothing
translates again by itself. From the command line, use
`wp sitechorus translate --again`, and for "Not now"
`wp sitechorus editions dismiss-offer de`, see
[WP-CLI commands](cli.md#translating-again).
