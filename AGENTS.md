# SiteChorus

SiteChorus is a free WordPress plugin for multilingual sites: every translation
is a real WordPress post, translations stay in sync with their originals, and
everything is available through its own API, OAuth login and the `sitechorus`
command-line tool.

Good places to start when you work on the plugin:

- `README.md`: what the plugin does and the checks to run
- `CONTRIBUTING.md`: local development, code layout and the rules every change keeps
- `docs/README.md`: the map of the guides
- `docs/developers.md` and `docs/api.md`: hooks, filters and the REST API
- `SECURITY.md`: how to report a security issue privately
- `.vroni/wip/notes/agents.md`: the maintainer's own working notes, only where
  that folder exists (it is not part of this repository)

To manage a site that runs SiteChorus instead, use the `sitechorus` command-line
tool or the API; `docs/logging-in.md` says how a tool logs in.
