# Harbor Notes (test fixture)

A fictional classic theme that prints SiteChorus's language switcher from
PHP, the way many themes do: its header calls `sitechorus_switcher()`.
Nothing about the switcher is stored in a template, a menu or a post, so
SiteChorus can only learn that the theme shows it when a page asks for it.
SiteChorus's integration tests load the header with `load_template()`
without switching the site's theme. It is never shipped.
