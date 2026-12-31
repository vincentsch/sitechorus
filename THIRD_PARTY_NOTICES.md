# Third-party notices

SiteChorus's own code and the installable plugin as a whole are distributed
under GPL-3.0-or-later. See `LICENSE` for the full terms. Bundled components
keep their own licenses and copyright notices. The installable zip carries
this file as `THIRD_PARTY_NOTICES.txt`.

The installable zip includes:

- Action Scheduler (`woocommerce/action-scheduler`), GPL-3.0-or-later. It runs
  SiteChorus's background tasks. Its license is at
  `vendor/woocommerce/action-scheduler/license.txt`.
- The Cron Expression library bundled inside Action Scheduler, MIT. Its
  license is at `vendor/woocommerce/action-scheduler/lib/cron-expression/LICENSE`.
- The `WP_Async_Request` class from WP Background Processing by Delicious
  Brains, bundled inside Action Scheduler at
  `vendor/woocommerce/action-scheduler/lib/WP_Async_Request.php`,
  GPL-2.0-or-later. The file's header names version 2.0; the project's
  `composer.json` states "or later":
  <https://github.com/deliciousbrains/wp-background-processing/blob/1.0.2/composer.json>.
- The generated Composer autoloader, MIT. Composer's license is at
  `vendor/composer/LICENSE`.
- The flag images in `assets/flags/` from flag-icons 7.6.0 by Panayiotis
  Lipiridis and contributors, MIT. They show next to language names in the
  language switcher when a site turns flags on. Its license is at
  `assets/flags/LICENSE`.
- The tables of countries and currencies in `data/countries.php` and
  `data/currencies.php`, generated from the Unicode Common Locale Data
  Repository (CLDR) 44.1, Copyright © 1991-2023 Unicode, Inc., under the
  Unicode License v3. They name the countries and currencies a language's
  market details offer. Its license is at `data/UNICODE-LICENSE.txt`.

Development tools listed under `require-dev` in `composer.json` are not part
of the installable zip. Neither are the tests; their fixture
`tests/Support/fixtures/openapi-3.1-schema.json` is the OpenAPI 3.1 schema
published by the OpenAPI Initiative under Apache-2.0, with the license's text
next to it in `tests/Support/fixtures/openapi-3.1-schema.LICENSE.txt`.
