# Garden Shop Extras (test fixture)

A fictional plugin written for WPML. It is never shipped and is left out of
PHPCS. Its `wpml-config.xml` declares, the way real plugins do:

- custom fields to translate (`garden_shop_subtitle`, `garden_shop_care`),
  copy (`garden_shop_price`), copy once (`garden_shop_sku`) and ignore
  (`garden_shop_views`), plus one WordPress-reserved key SiteChorus refuses;
- term fields to copy (`garden_range_colour`) and to translate
  (`garden_range_tagline`, not supported: terms have no custom fields as
  parts);
- a custom type (`garden_product`) and a taxonomy (`garden_range`) to
  translate, and one type with `translate="0"`;
- the block `garden-shop/notice` with the translatable attributes `heading`
  and `buttonLabel`, a link attribute and an `xpath`;
- nested admin texts below the option `garden_shop_settings`, the option
  `garden_shop_footer`, and a wildcard key (not supported);
- a shortcode section and language switcher settings, which SiteChorus
  ignores.

The plugin registers the type, the taxonomy and the block on `init`, none of
them public. `tests/fixtures/wpml-plugin-broken/` ("Garden Shop Broken
Add-on") ships a `wpml-config.xml` that is not valid XML.
