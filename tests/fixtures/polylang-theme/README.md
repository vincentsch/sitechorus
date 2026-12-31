# Garden Notes Child (test fixture)

A fictional child theme of the pinned Twenty Twenty-One, written only against
Polylang's documented public functions, the way themes made for Polylang call
them. SiteChorus's integration tests and the Polylang parity lab use it as the
theme of the imported Polylang fixture site. It is never shipped and is left
out of PHPCS.

Every page prints one element, `#garden-notes-languages`, after the footer.
Its `data-` attributes hold what the theme asked (JSON for lists and maps), so
tests and crawls can compare a SiteChorus site with the same site on Polylang:

| Attribute | Call |
| --- | --- |
| `data-current`, `data-current-locale`, `data-current-name` | `pll_current_language()` with `slug`, `locale`, `name` |
| `data-default` | `pll_default_language()` |
| `data-languages`, `data-language-numbers` | `pll_languages_list()` with `fields` `slug` and `term_id` |
| `data-translations` | `pll_get_post_translations()` of the queried post |
| `data-post-language` | `pll_get_post_language()` of the queried post |
| `data-other-version` | `pll_get_post()` of the queried post in the other language |
| `data-term-translations`, `data-term-family`, `data-term-language` | `pll_get_term_translations()`, all IDs of its family, `pll_get_term_language()` of the queried term |
| `data-mixed` | a listing of every language: `get_posts()` with `'lang' => ''` (and `suppress_filters`), one post per translation group, the current language preferred |
| `data-english-categories` | `get_terms()` with `'lang' => 'en'` |
| `data-strings` | `pll__()` of the theme's texts |
| `data-home` | `pll_home_url()` |
| `data-switcher` | `pll_the_languages( array( 'raw' => 1 ) )`: code => URL |

The header prints `pll_the_languages()` in a list (`.garden-notes-switcher`).
