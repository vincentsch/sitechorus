# The command line and logging in tools

SiteChorus works from two command lines. WP-CLI runs on your server and
needs no login. The separate `sitechorus` tool runs on your own computer,
on a build server or next to a coding agent, and works with your site
through the SiteChorus API. Tools like it log in through your WordPress
admin and never get your password. This page explains that login, what a
tool may do, tokens for scripts and how to disconnect a tool. All of it is
part of the free plugin and needs no account anywhere.

## WP-CLI on the server

`wp sitechorus …` commands run on the server like every other WP-CLI
command, so they need no login. Without `--user`, the person at the
server's command line is trusted. With `--user=<login>`, a command runs as
that user, with their SiteChorus permissions. Every command is listed in
[WP-CLI commands](cli.md).

## The sitechorus tool

The `sitechorus` tool is a program of its own that talks to the SiteChorus
API. What it does and how to get it is described at
https://www.sitechorus.com/docs/cli/. This page covers its login from the
site's side, which works the same for every tool that connects.

## Who can connect tools

You can connect a tool when your role has "Translate" or "Manage languages
and settings" under SiteChorus → Settings → General, "Who can translate".
By default, administrators have both and editors have "Translate". Other
accounts see "Your account cannot connect tools to SiteChorus. Ask an
administrator for access."

The site must use HTTPS. Otherwise the screen says "Connect tools only over
HTTPS. Open this page with the https address of the site." Only local
development addresses work without it: `localhost`, `127.0.0.1`, `::1` and
names ending in `.test`, `.local` or `.localhost`.

## Logging in from a terminal

1. Run `sitechorus login example.com` with your site's address.
2. The tool shows a code such as `ABCD-EFGH` and opens the "Connect a tool"
   screen of your WordPress admin. If you are not logged in to WordPress,
   you log in first.
3. The screen says "Check the code and what it may do, then allow or
   deny." It shows the code, the tool, the device it runs on, and when and
   from which address it asked, such as "Asked 40 seconds ago from …".
   Under "What it may do", the permissions the tool asked for are ticked.
   Untick what it does not need.
4. Check that the code matches the one in your terminal, then choose
   "Allow". The screen says "Done. Go back to your terminal; it is logged
   in as …", with your name and the permissions the tool got.

If the screen opens without a code, type it under "Code from your terminal"
and choose "Continue". "Not this code?" takes you back to that field. A
code works for 10 minutes and only once. A wrong, expired or used code gets
"There is no waiting request with this code. Check the code your tool
shows, or start the login again." "Deny" ends the request: "Denied. The
tool was told no."

The screen also says "Only continue if you just ran `sitechorus login`
yourself." Never allow a code that someone else sent you, because the tool
would then work as you.

When the browser is on another computer, `sitechorus login example.com
--no-browser` shows the address and the code instead of opening a browser.
A coding agent can start the login this way and hand both to you.

## Logging in from an app with a browser

Apps that open a browser window of their own log in with a code flow
(OAuth with PKCE). They show a "Connect a tool" screen too: "Check what it
may do, then allow or deny." It names the tool, says where you go back to
("Returns to: …") and has the same "What it may do" list with "Allow" and
"Deny". After you decide, you go back to the app.

Such apps register themselves with the site before they ask. A tool whose
registration the site no longer has, because it was removed or did not
complete a login within a day, gets "This tool is not known to the site.
Ask its developer to register it, then try again." A request that is not
complete gets "This request is not complete. Start again from the tool."
The details for developers are in the [API reference](api.md#logging-in).

## What a tool may do

A tool asks for one or more permissions, and the approval screen lists them
in plain words:

| Permission | On the approval screen |
| --- | --- |
| Read | See languages, content and its translation state, settings and activity |
| Write | Create and link translations |
| Translate | Start and cancel translation runs with any source, including paid ones |
| Manage | Change languages and settings, and manage connected tools |

You can only grant what your own account may do. Read needs "Translate" or
"Manage languages and settings", Write and Translate need "Translate", and
Manage needs "Manage languages and settings". A permission your account
cannot grant shows "(your account cannot do this)". As the screen says,
"The tool can never do more than your own account can." Every request
checks the permission and your account's rights again, so a tool loses what
your role loses.

A tool that names no permission asks for all four. The `sitechorus` tool
asks for Read, Write and Translate. For work that needs Manage, such as
languages, settings, imports and tokens, log in with `sitechorus login
example.com --scope read,write,translate,manage`.

## How long a login lasts

A tool gets a token that works for one hour and renews it by itself. The
login ends after 30 days without use, and 90 days after you allowed it at
the latest. Then you log in again.

Tokens work only for the SiteChorus API. They are not a WordPress login:
they open no admin screen and no other plugin's routes. The site keeps only
a fingerprint of each token, never the token itself. Tokens start with
`sc_at_`, `sc_rt_` or `sc_pat_`, so secret scanners can spot them.

If an old login token is used again, someone may have copied it, so
SiteChorus ends the whole connection. Activity then says "Ended the
connection "…" because an old login token was used again. Connect the tool
again if this was you."

## Personal access tokens for scripts

A script or an automated build cannot open a browser. Give it a personal
access token instead. On your profile page (Users → Profile), in the
section "SiteChorus connected tools", or under SiteChorus → Settings →
Connected tools, fill in "Create a personal access token":

- "Name", such as "Deploy script";
- "Permissions", as in the table above, within your own;
- "Expires after": 30 days, 90 days (the default) or 1 year.

"Create token" shows "Your personal access token "…" is ready. Copy it now.
SiteChorus cannot show it again." Keep it as a secret: "Anyone with the
token can work as you, within the permissions you choose." Only people who
may connect tools see the form, and it works only over HTTPS.

The `sitechorus` tool reads a token from `SITECHORUS_TOKEN` and the site's
address from `SITECHORUS_SITE_URL`. It can also create tokens with
`sitechorus auth token create`, but only with a login that has Manage.
Scripts of your own send the token as `Authorization: Bearer sc_pat_…`.
Some hosts drop that header, so SiteChorus also reads
`X-SiteChorus-Authorization` with the same value. See
[Personal access tokens](api.md#personal-access-tokens-ci-and-scripts).

Existing scripts can keep using WordPress application passwords (see
[Application passwords](api.md#application-passwords)). An application
password can do everything its user can, while a token can be limited, for
example to Read.

## Seeing and disconnecting tools

The section "SiteChorus connected tools" on your profile page has the card
"Your tools". It lists the tools you connected and your personal access
tokens, with their permissions, when each was created and last used, and
when it expires. A personal access token says "Personal access token" under
its name. "Disconnect" ends a connection at once: "Disconnected. The tool
can no longer use your account." SiteChorus → Settings → Connected tools
shows the same cards.

People who manage SiteChorus also see these cards there:

- "Everyone's tools": the tools and tokens of everyone on the site, with
  the person each one works for, "Disconnect" and "Show older
  connections".
- "Registered tools": the built-in "SiteChorus CLI" and "SiteChorus MCP
  server", and tools that registered themselves. "Remove" ends every
  connection of a tool: "The tool was removed and all its connections
  ended." The built-in tools cannot be removed, and a registered tool that
  never completes a login is removed after a day.

`sitechorus logout` ends the login on the site and removes it from your
computer. Deleting a user, or removing them from the site, ends their
connections too. Activity records each new connection and token and each
disconnect, such as "Connected the tool "…"." and "Disconnected "…"."
