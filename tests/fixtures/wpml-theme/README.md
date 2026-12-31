# Potting Shed Child (test fixture)

A fictional child theme of the pinned Twenty Twenty-One, written only against
WPML's documented language hooks and `icl_object_id()`, the way themes and
page builders made for WPML call them. SiteChorus's integration tests use it.
It is never shipped and is left out of PHPCS.

It registers its texts with `wpml_register_single_string` (context "Potting
Shed") on `after_setup_theme`, and every page prints one element,
`#potting-shed-languages`, after the footer. Its `data-` attributes hold what
the theme asked (JSON for lists and maps):

| Attribute | Call |
| --- | --- |
| `data-current`, `data-default` | `wpml_current_language`, `wpml_default_language` |
| `data-languages`, `data-missing` | `wpml_active_languages` with `skip_missing=0&orderby=code`: code => `url`, and the codes with `missing` |
| `data-translations` | `wpml_object_id` of the queried post in each language, `null` without one |
| `data-details` | `wpml_element_language_details` of the queried post |
| `data-other-version` | `icl_object_id()` of the queried post in the other language, the original when missing |
| `data-linked-page` | the address of the page in the option `potting_shed_linked_page` through `wpml_object_id` with the original as fallback, as a page builder's "link to page 12" |
| `data-strings` | `wpml_translate_single_string` of the theme's texts |
