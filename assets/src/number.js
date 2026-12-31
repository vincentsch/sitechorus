/**
 * Numbers in the admin user's locale, for every script. In wp-admin, the
 * block editor included, the page's `<html lang>` already is that locale
 * (WordPress prints `get_bloginfo( 'language' )`, which follows
 * `determine_locale()`), so the scripts write "801,021" where the PHP
 * screens do with `number_format_i18n()`, whatever language the browser
 * itself uses.
 */

let cached = { lang: null, format: null };

/**
 * The number format of a language tag. A tag the browser cannot read,
 * such as WordPress's "pt-PT-ao90", falls back to its language, then to
 * the browser's own format.
 *
 * @param {string} lang The page's language tag, empty when it has none.
 * @return {Intl.NumberFormat} Format.
 */
function numberFormat( lang ) {
	for ( const tag of [ lang, lang.split( '-' )[ 0 ] ] ) {
		if ( tag ) {
			try {
				return new Intl.NumberFormat( tag );
			} catch {
				// Not a tag Intl reads: try the next one.
			}
		}
	}
	return new Intl.NumberFormat();
}

/**
 * A number as the admin user's locale writes it: "801,021" in English,
 * "801.021" in German.
 *
 * @param {number} value Number.
 * @return {string} The number for people.
 */
export function formatNumber( value ) {
	const lang = document.documentElement.lang || '';
	if ( cached.lang !== lang ) {
		cached = { lang, format: numberFormat( lang ) };
	}
	return cached.format.format( value );
}
