# Keeping translations in step

Translations go out of date when someone edits the original. SiteChorus
notices this for each translation and shows you which parts changed. An
update then changes only those parts, and never a part you edited by
hand.

## How SiteChorus keeps track

When a translation is made or updated, SiteChorus records which version
of each part of the original it answers, whichever way it was made. When
you save the original, SiteChorus compares it with that record, so it
knows which parts changed. When you save a translation, it notices the
parts you changed or deleted there.

## Status of a translation

The Translations screen and the editor show each translation's state
with a chip:

| Chip | What it means |
| --- | --- |
| Up to date | The original has not changed since the translation was made or last marked. |
| Outdated | The original changed since then. The chip counts the parts when it can, such as "Outdated · 3 parts". |
| Missing | The page has no version in this language yet. |
| Draft | The translation exists but is not published. |
| Not checked yet | SiteChorus does not know which version of the original the translation was made from. |
| Needs a decision | A part you edited by hand changed in the original, and you decide what happens. |
| Translating | A run is working on it. |
| Left in English on purpose | The page stays in its own language here on purpose, so it is not missing. |

Sites with markets have a few more chips, such as "Market page", which
[Selling into several countries](selling-into-several-countries.md)
explains. On Translations, an outdated chip opens What changed, and a
missing one opens the Translate dialog.

In the post lists, the "Languages" column shows these states as symbols,
such as ✓ for up to date and ↻ for outdated. Point at a symbol to read
its state.

Categories and tags are translated once and then edited directly.
SiteChorus does not track their changes, so this guide is about pages and
posts.

## Where you see what changed

- Under Needs attention, the Overview counts outdated pages per language,
  such as "3 German pages are outdated.", with "See what changed".
- In the editor's "Translations" panel, an outdated translation has
  "Update…", with "What changed" and "Side by side" next to it.
- Before you publish an original in the block editor, SiteChorus says
  which translations it marks outdated. For a language that does not
  update itself, it adds the next step, such as "Update German afterwards
  with "Update…" in the Translations panel."

## What changed

What changed lists each part of the original that changed since the
translation was made. A changed part shows three texts:

- **Before** is the part as it was, with the removed words marked.
- **Now** is the part as it is, with the added words marked.
- **In German now** is the translation as it is today.

The intro says who changed the original and in how many places, such as
"Since the German version was made on 12 November 2026, Lena Hartmann
changed the original in 2 places." Parts that only moved are listed
apart and not counted, because their translations are kept. What changed
outside the texts, such as a code block or an image, is listed under them:
all of it together counts as one part. A paragraph you wrote anew counts as
one part too. What changed then offers these steps:

- **Update 3 parts** opens the Translate dialog for those parts only.
- **Edit by hand** opens side by side with the changed parts, so you can
  fix them yourself.
- **Mark as up to date** keeps the translation as it is, for a change
  that needs nothing new in it.

## Side by side

Side by side shows the original and the translation part by part. Its
intro says who translated it and when, such as "Translated by DeepL on 3
November." Filters at the top narrow it down, for example to the changed
parts. "Edit" changes one part in place. Once you save, the part is
yours, and no update overwrites it.

A part the translation lacks shows "Not in German yet.", with "Write
it". A part a run could not translate shows "This part could not be
translated.", with "Retry". For an outdated translation, the top of the
screen offers "Update 3 parts" and "Edit by hand".

## Updates touch only what changed

An update translates only the parts that changed in the original. Every
other part keeps its translation.

- A part that only moved keeps its translation and moves with it.
- A part added to the original is translated and added in its place.
- A part removed from the original is removed from the translation too, as
  soon as the new texts of the same update are there.
- Text a person added to the translation is never touched.
- What changes outside the texts is carried over too: a link's address, a
  code block, a form, a video, an image, or the layout around a text, such
  as a heading's level, a section's color or a group around paragraphs.
- An image you replace or add in the translation is never touched, and a
  link, an alignment or a code block you change there stays. What you
  remove there stays away.
- The address of a translation never changes in an update.

When you built a translation differently than its original, a changed part
may have no place there, such as a new paragraph in a group you removed.
The update leaves it out and says so: change the translation by hand, then
mark it as up to date.

SiteChorus records what stands around the texts when a translation is made,
updated or marked as up to date. A translation from before SiteChorus did
this follows such changes after its next update, or once you mark it as up
to date. A translation written in another format than its original, such as
Markdown beside blocks, does not follow them.

An update that needs no new text, because parts only moved or were removed
or only something outside the texts changed, costs nothing and needs no
translation source: "Update 1 part" lists what it does and carries it out at
once.

When someone who may not publish any HTML saves a page, WordPress removes
some of it, such as an embedded map (`<iframe>`), a note in a comment,
some styles or the words after a lone `<`, as in "< 5 °C"; on a network that
is everyone but super admins. SiteChorus does not save a translation then: the
update changes nothing and says which HTML would go, and someone with that
right can retry it or apply the waiting update. Texts already translated for
it are kept, so nothing is paid twice.

A new translation or copy made for such a person stays a draft and says which
HTML is missing. It counts as outdated, and the first update by someone with
that right puts the HTML back where the original has it. Until then Side by
side does not publish the draft. Afterwards someone with that right has to
publish it, as WordPress would remove the HTML again when it saves the page for
anyone else: Side by side refuses that, and a run leaves the draft and says so. What you remove from the draft yourself stays
removed, and a title or an excerpt you rewrite stays as you wrote it. To publish
the page without the HTML, mark it as up to date first.

## Translations made from another translation

A translation can be made from another translation: a French page made from
the German translation of an English page. It follows the German page, so it
shows Outdated when the German page changes. A run over the English page
leaves it out, because English would replace what the German page says.

The Translate dialog tells you so, such as "3 French translations were made
from German. Update them from their German pages." "Review these
translations" opens Translations with just these pages. An outdated chip
there opens What changed, which compares the French page with the German one
and updates it from there. The run's page under Jobs says the same after the
run. A run that updates the German pages can leave their French versions
outdated; the next run then tells you about them.

## Parts edited by hand

A part you change or delete in a translation counts as edited by hand, in
the editor as well as side by side. No update overwrites it, and the text
you wrote is never sent to a translation source. Two things replace it, and
only when you ask: "Translate this part" on a decision, and "Translate
again" with "Also translate parts edited by hand again" ticked, which
[Translation notes](translation-notes.md) describes.

## Decisions

A part you edited by hand can change later in the original. The
translation then shows "Needs a decision", and the Overview lists it
under Needs attention. A run that meets such a part does not wait. It
updates the other parts and keeps that one for your decision.

You decide side by side, where the part shows "Original now" next to
"Your text":

- **Keep mine** keeps your text and accepts the original as it is now.
- **Translate this part** opens the Translate dialog for this one part,
  with a paid source.
- **Edit** lets you write a new text.

When the original no longer has the part, the choices are "Keep mine"
and "Remove it". A part you deleted stays deleted when its original
changes, until you decide. Settling one decision leaves the others open.

## Mark as up to date

Sometimes you fix a typo in the original, and the translation needs
nothing new. "Mark as up to date" accepts the original as it is now. The
translation keeps its text and shows as Up to date. When the original
changes later, it shows as Outdated again.

You find it on What changed and side by side, where a dialog first asks
"Mark as up to date without changing the German text?". When parts of
three words or more still have the original's text, the dialog warns
you, and you can still mark it. On Translations and in the post lists,
it is also a bulk action. In the post lists it marks right away, and for
a checked original it marks its outdated and not checked translations.

## Not checked yet

Translations you linked to their original by hand start as "Not checked
yet", and so do translations from an import, such as from Polylang.
SiteChorus does not know which version of the original they were made
from. So a run cannot update them, and it says so for each one. Compare
such a translation side by side. When it fits, click "Mark as up to
date", and SiteChorus starts tracking changes from then on.

Under Needs attention, the Overview counts them in one row, such as "40
German translations are not checked yet." or, with several languages, "55
translations in German and French are not checked yet." "Check them"
lists them on Translations for the language with the most of them; choose
another language there for the rest. Once you have checked them, "Mark all
as up to date" marks them in one go, in every language, leaving out
translations you may not edit. Activity then shows one line per language,
not one per translation.

## What an update does in each language

The card "When a translation is updated" on a language's page under
Languages sets what happens when a translation source updates a
translation. It applies to runs a person starts and to automatic
updates. A source updates translations by itself only after you turn on
automatic updates for it, as
[Translating](ways-to-translate.md#automatic-updates) describes.

- **Publish updates.** The new text replaces the old one right away.
  Drafts stay drafts.
- **Save updates as drafts.** Visitors keep seeing the current text, and
  the update waits on What changed. Each part shows a fourth text, "In
  German after the update", with "Apply update" and "Discard". Drafts are
  updated directly.
- **Only mark as outdated.** Translation sources do not update pages in
  this language. You update them yourself.

The rule is only for translation sources. Parts you send yourself, such
as with `sitechorus segments apply`, and edits by hand are saved right
away.

## When the original is not public

An update never puts new text into a translation that is more public
than its original. Say the translation is published, and the original
went back to a draft or has a password the translation lacks. The
translation then keeps its text and stays outdated, and the run says why.
Publish the original, or give the translation the same password, then
update it again.

## What counts as a part

SiteChorus splits each page or post into parts:

- every block of text in the body, such as a paragraph or a list item
- the title and the excerpt
- the search and sharing texts of a supported SEO plugin, as
  [SEO](seo.md) describes
- the custom fields set to "Translate" under Settings → Content
- texts inside the content's markup, such as an image's alt text

The address is translated once, when the translation is created, and
updates never change it. Formatting inside a part, such as a link, stays
in place. Code, web addresses and email addresses are never translated.
Shortcodes stay as they are, apart from the text of a caption.
[Content formats](developers.md#content-formats) lists the formats
SiteChorus reads.
