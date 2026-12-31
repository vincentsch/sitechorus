/**
 * What the Translate dialog decides without drawing anything: the order of
 * the sources, which one is preselected, the sentences and the label of the
 * primary button, the problem a refusal stands for, and the items By hand
 * copies itself. Kept apart from the component so the tests can check each
 * rule directly.
 */
import { __, _n, _nx, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../number';

export const MANUAL = 'manual';
export const WORDPRESS_AI = 'wordpress-ai';
export const DEEPL = 'deepl';
export const UNSPAR = 'unspar';

/**
 * The sources that work with a key saved on this site and send the pages to
 * their own service (`KeyedSource` in PHP).
 */

/**
 * Readiness reasons of WordPress AI that no setting changes: WordPress
 * before 7.0, or a later one without the AI client.
 */
const CANNOT_RUN = [ 'needs_wordpress_7', 'ai_unavailable' ];

/**
 * The screens "Connect UnSpar" can come back to with the dialog reopened.
 */
const RETURN_SCREENS = [ 'overview', 'translations', 'editor', 'strings' ];

/**
 * Refusals that mean the source did not work this time; the dialog offers
 * "Try again" and says nothing was started.
 */
const SOURCE_PROBLEMS = [
	'sitechorus_source_unavailable',
	'sitechorus_source_failed',
	'sitechorus_rate_limited',
	'sitechorus_outcome_unclear',
	'sitechorus_run_busy',
];

/**
 * Language names as one phrase: "English", "English and French",
 * "English, French and Dutch".
 *
 * @param {string[]} names Names.
 * @return {string} Phrase.
 */
export function languageList( names ) {
	if ( names.length < 2 ) {
		return names[ 0 ] || '';
	}
	const first = names.slice( 0, -1 ).reduce( ( list, name ) =>
		sprintf(
			/* translators: 1: Languages so far, 2: The next language. */
			__( '%1$s, %2$s', 'sitechorus' ),
			list,
			name
		)
	);
	return sprintf(
		/* translators: 1: Languages separated by commas, 2: The last language. */
		__( '%1$s and %2$s', 'sitechorus' ),
		first,
		names[ names.length - 1 ]
	);
}

/**
 * Names as alternatives: "WordPress AI", "WordPress AI or DeepL",
 * "WordPress AI, DeepL or UnSpar".
 *
 * @param {string[]} names Names.
 * @return {string} Phrase.
 */
export function alternativesList( names ) {
	if ( names.length < 2 ) {
		return names[ 0 ] || '';
	}
	const first = names.slice( 0, -1 ).reduce( ( list, name ) =>
		sprintf(
			/* translators: 1: Names so far, 2: The next name. */
			__( '%1$s, %2$s', 'sitechorus' ),
			list,
			name
		)
	);
	return sprintf(
		/* translators: 1: Names separated by commas, such as "WordPress AI, DeepL", 2: The last name, such as "UnSpar". */
		__( '%1$s or %2$s', 'sitechorus' ),
		first,
		names[ names.length - 1 ]
	);
}

/**
 * The sources the dialog offers, in the order of `ux.md` 5.4: By hand,
 * WordPress AI, then the other registered sources in their order; sources
 * that are not ready come last. Sources that cannot run (the coding agent)
 * are left out.
 *
 * @param {Object[]} sources Sources from `GET /sources`.
 * @return {Object[]} Sources to offer.
 */
export function orderSources( sources ) {
	const rank = ( source ) =>
		( source.ready === false ? 10 : 0 ) +
		( { [ MANUAL ]: 0, [ WORDPRESS_AI ]: 1 }[ source.id ] ?? 2 );
	return sources
		.filter( ( source ) => source.runnable !== false )
		.map( ( source, index ) => ( { source, index } ) )
		.sort(
			( a, b ) => rank( a.source ) - rank( b.source ) || a.index - b.index
		)
		.map( ( entry ) => entry.source );
}

/**
 * The sources a run over theme and plugin texts may use: those whose
 * capabilities say they translate them.
 *
 * @param {Object[]} sources Sources.
 * @return {Object[]} Sources that translate texts.
 */
export function forStrings( sources ) {
	return sources.filter(
		( source ) =>
			Boolean( source.capabilities ) &&
			source.capabilities.strings === true
	);
}

/**
 * The "Then" line of a run over theme and plugin texts.
 *
 * @return {string[]} Sentences.
 */
export function stringsThenLines() {
	return [
		__(
			'Translations show on your site when the run ends. Texts you translated yourself are kept.',
			'sitechorus'
		),
	];
}

/**
 * The sources a run that names images may use: those whose capabilities
 * say they translate the texts of images.
 *
 * @param {Object[]} sources Sources.
 * @return {Object[]} Sources that translate image texts.
 */
export function forMedia( sources ) {
	return sources.filter(
		( source ) =>
			Boolean( source.capabilities ) && source.capabilities.media === true
	);
}

/**
 * Whether a selection names images: a `media` selection, or images among
 * its objects.
 *
 * @param {Object} selection Selection.
 * @return {boolean} Whether it names images.
 */
export function namesMedia( selection ) {
	if ( ! selection ) {
		return false;
	}
	if ( selection.media ) {
		return true;
	}
	return ( selection.objects || [] ).some(
		( object ) => object.kind === 'media'
	);
}

/**
 * Whether a selection is of images alone: a `media` selection, or objects
 * that are all images. Such a run makes no page, so it has no publish
 * choice.
 *
 * @param {Object} selection Selection.
 * @return {boolean} Whether it is of images alone.
 */
export function onlyMedia( selection ) {
	if ( ! selection ) {
		return false;
	}
	if ( selection.media ) {
		return true;
	}
	const objects = selection.objects || [];
	return (
		objects.length > 0 &&
		objects.every( ( object ) => object.kind === 'media' )
	);
}

/**
 * The "Then" line of a run of images alone.
 *
 * @return {string[]} Sentences.
 */
export function mediaThenLines() {
	return [
		__(
			"Each image's texts show on its pages in these languages as soon as they are translated. Texts the images already have in these languages are kept.",
			'sitechorus'
		),
	];
}

/**
 * Whether a source can be chosen: ready, or not checked yet (the check runs
 * with the estimate).
 *
 * @param {Object} source Source.
 * @return {boolean} Whether it can be chosen.
 */
export function usable( source ) {
	return source.ready !== false;
}

/**
 * The preselected source, in this order: the one asked for, then the last
 * one used, each when it can be chosen; then the first source that
 * translates and is known to be ready (`ready: true`); then the first one
 * not checked yet; then By hand. A source that is not ready is never
 * preselected. The Translate dialog's page (`TranslatePage`) follows the
 * same order.
 *
 * @param {Object[]} sources Ordered sources.
 * @param {string}   last    The person's last source.
 * @param {string}   asked   A source asked for, such as a run's source for a retry.
 * @return {string} Source ID, empty when none can be chosen.
 */
export function preselect( sources, last, asked = '' ) {
	const choosable = sources.filter( usable );
	const find = ( id ) => choosable.find( ( source ) => source.id === id );
	const chosen =
		( asked && find( asked ) ) ||
		( last && find( last ) ) ||
		choosable.find(
			( source ) => source.id !== MANUAL && source.ready === true
		) ||
		choosable.find( ( source ) => source.ready !== true ) ||
		find( MANUAL );
	return chosen ? chosen.id : '';
}

/**
 * The source as the dialog shows it once an estimate it asked for by
 * itself was refused because the source is not ready
 * (`sitechorus_source_unavailable` with the readiness reason in
 * `details.reason`): not ready, with that reason and the refusal's next
 * step, which its card then shows as it does for a source `GET /sources`
 * lists as not ready. Null for any other refusal.
 *
 * @param {Object} source The source the estimate was for.
 * @param {Object} error  The API's error.
 * @return {Object|null} The source, not ready.
 */
export function notReadyFrom( source, error ) {
	const data = ( error && error.data ) || {};
	const details = data.details || {};
	if (
		! error ||
		error.code !== 'sitechorus_source_unavailable' ||
		! details.reason
	) {
		return null;
	}
	return {
		...source,
		ready: false,
		reason: details.reason,
		next_step:
			( data.next_step && data.next_step.text ) || source.next_step || '',
	};
}

/**
 * The line of help on a source card.
 *
 * @param {Object}  source    Source.
 * @param {string}  names     Target language names.
 * @param {boolean} canManage Whether the person may manage SiteChorus.
 * @param {boolean} updates   Whether the run only updates translations.
 * @return {string} Help.
 */
export function sourceHelp(
	source,
	names,
	canManage = false,
	updates = false
) {
	if ( source.id === MANUAL && source.reason === 'again_unsupported' ) {
		return source.next_step || '';
	}
	if ( source.id === MANUAL && updates ) {
		return sprintf(
			/* translators: %s: Language names. */
			__(
				'You change the texts in %s yourself, in the editor or side by side.',
				'sitechorus'
			),
			names
		);
	}
	if ( source.id === MANUAL ) {
		return sprintf(
			/* translators: %s: Language names. */
			__(
				'Copies the originals into %s as drafts. You translate in the editor or side by side.',
				'sitechorus'
			),
			names
		);
	}
	if ( source.id === UNSPAR ) {
		return unsparHelp( source );
	}
	if ( source.id === DEEPL ) {
		return deeplHelp( source, canManage );
	}
	if ( source.ready === false && source.reason === 'needs_wordpress_7' ) {
		return __( 'Needs WordPress 7.0.', 'sitechorus' );
	}
	if ( source.ready === false && source.reason === 'ai_unavailable' ) {
		return __( 'Not available on this site.', 'sitechorus' );
	}
	if ( source.ready === false ) {
		return source.next_step || '';
	}
	if ( source.id === WORDPRESS_AI ) {
		return __(
			"Uses the key you saved in WordPress's AI settings.",
			'sitechorus'
		);
	}
	return '';
}

/**
 * DeepL's line on its card: "Uses your DeepL key." when it can run;
 * otherwise why not and what to do, which for someone who may translate but
 * not manage SiteChorus is to ask someone who may (`ux.md` 5.4).
 *
 * @param {Object}  source    DeepL from `GET /sources`.
 * @param {boolean} canManage Whether the person may manage SiteChorus.
 * @return {string} Help.
 */
export function deeplHelp( source, canManage ) {
	if ( source.ready !== false ) {
		return __( 'Uses your DeepL key.', 'sitechorus' );
	}
	if ( source.reason === 'no_key' ) {
		return canManage
			? __( 'Add your key in Translation sources.', 'sitechorus' )
			: __(
					'Ask someone who manages SiteChorus to add a DeepL key.',
					'sitechorus'
				);
	}
	const problem =
		source.reason === 'key_unreadable'
			? __(
					'SiteChorus can no longer read the saved DeepL key.',
					'sitechorus'
				)
			: __( 'DeepL no longer accepts the saved key.', 'sitechorus' );
	return `${ problem } ${
		canManage
			? __( 'Replace the key in Translation sources.', 'sitechorus' )
			: __(
					'Ask someone who manages SiteChorus to replace the DeepL key.',
					'sitechorus'
				)
	}`;
}

/**
 * The footer line of a source that sends the texts to a service, in the
 * word that also covers the images a run of posts brings along. UnSpar
 * prices the texts themselves, so its estimate already sends them.
 *
 * @param {string}  source  Source ID.
 * @param {boolean} updates Whether the run only updates translations.
 * @return {string} Line.
 */
export function sentLine( source, updates = false ) {
	if ( updates ) {
		return source === UNSPAR
			? __(
					'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Update.',
					'sitechorus'
				)
			: __(
					'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Update.',
					'sitechorus'
				);
	}
	return source === UNSPAR
		? __(
				'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Translate.',
				'sitechorus'
			)
		: __(
				'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Translate.',
				'sitechorus'
			);
}

/**
 * Whether a run needs more characters than are left on the provider's plan
 * (`allowance` of a DeepL estimate), so its estimate line is a warning. The
 * run may still start.
 *
 * @param {Object|null} estimate Estimate.
 * @return {boolean} Whether it needs more than is left.
 */
export function overAllowance( estimate ) {
	return Boolean(
		estimate &&
		estimate.allowance &&
		typeof estimate.allowance.left === 'number' &&
		typeof estimate.characters === 'number' &&
		estimate.characters > estimate.allowance.left
	);
}

/**
 * UnSpar's description on its card (`ux.md` 7.9): a paid service of its
 * own, free to start, with the review pass of Standard. A connected team
 * whose free start UnSpar holds for review, or that gets none, is never
 * told it is free to start.
 *
 * @param {Object} source UnSpar from `GET /sources`.
 * @return {string} Help.
 */
export function unsparHelp( source ) {
	const noFreeStart =
		source.ready !== false &&
		[ 'under_review', 'none' ].includes( source.allowance_state );
	return noFreeStart
		? __(
				'Paid service by UnSpar. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.',
				'sitechorus'
			)
		: __(
				'Paid service by UnSpar, free to start. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.',
				'sitechorus'
			);
}

/**
 * Where a source that is not ready is set up, for people who may.
 *
 * @param {Object} source Source.
 * @param {Object} urls   Addresses from the dialog's configuration.
 * @return {{url: string, label: string}|null} Link.
 */
export function sourceLink( source, urls ) {
	// UnSpar's card connects from the dialog itself; By hand greyed while translating again has nothing to set up.
	if (
		source.ready !== false ||
		source.id === UNSPAR ||
		source.reason === 'again_unsupported'
	) {
		return null;
	}
	if ( source.id === WORDPRESS_AI ) {
		return CANNOT_RUN.includes( source.reason ) || ! urls.aiSettings
			? null
			: {
					url: urls.aiSettings,
					label: __( 'Open WordPress AI settings', 'sitechorus' ),
				};
	}
	return urls.settings
		? { url: urls.settings, label: __( 'Set up', 'sitechorus' ) }
		: null;
}

/**
 * The work items of an estimate: `create` and `update`, and `images`, the
 * items among `create` that fill the texts of an image and make no
 * translation.
 *
 * @param {Object|null} estimate Estimate.
 * @return {{create: number, update: number, images: number}} Counts.
 */
function work( estimate ) {
	const items = ( estimate && estimate.items ) || {};
	const create = items.create || 0;
	const images =
		estimate && typeof estimate.media_items === 'number'
			? Math.min( create, estimate.media_items )
			: 0;
	return { create, update: items.update || 0, images };
}

/**
 * Whether a run only updates existing translations. Filling the texts of
 * images makes no translation.
 *
 * @param {Object|null} estimate Estimate.
 * @return {boolean} Whether it does.
 */
export function updatesOnly( estimate ) {
	const { create, update, images } = work( estimate );
	return create === images && update > 0;
}

/**
 * Whether the dialog speaks of an update: there is nothing to create, but
 * versions that exist, also when all of them are up to date or the chosen
 * source has nothing to do. A run that only translates the images of such
 * posts is none.
 *
 * @param {Object|null} estimate Estimate.
 * @return {boolean} Whether it does.
 */
export function isUpdate( estimate ) {
	return (
		updatesOnly( estimate ) ||
		( 0 === work( estimate ).create &&
			Boolean( estimate && estimate.existing > 0 ) )
	);
}

/**
 * Whether an update needs no source: none of the texts changed, only
 * something around them, such as an image, or their order. Something the
 * chosen source leaves outdated could need another one.
 *
 * @param {Object|null} estimate Estimate.
 * @return {boolean} Whether it does.
 */
export function needsNoSource( estimate ) {
	return (
		updatesOnly( estimate ) &&
		! estimate.segments &&
		! estimate.reused &&
		! estimate.items.left_outdated
	);
}

/**
 * The items and languages a run of this estimate works on: `objects`, the
 * posts, terms and texts with work, and the images selected on their own
 * (an item is one of them, whatever the number of languages; the images
 * that come along with the posts are not counted), and `languages`, the
 * languages with work. Older estimates without those counts read as their
 * work items in one language.
 *
 * @param {Object|null} estimate Estimate.
 * @return {{objects: number, languages: number}} Counts.
 */
export function workObjects( estimate ) {
	const { create, update } = work( estimate );
	return {
		objects:
			estimate && typeof estimate.work_objects === 'number'
				? estimate.work_objects
				: create + update,
		languages:
			estimate && typeof estimate.work_editions === 'number'
				? Math.max( 1, estimate.work_editions )
				: 1,
	};
}

/**
 * Counts per post type or taxonomy from an estimate's breakdown, with
 * sorted names; empty when unknown.
 *
 * @param {Object|undefined} value Breakdown, such as `{ "page": 3 }`.
 * @return {Object<string, number>} Counts.
 */
function tallyOf( value ) {
	const tally = {};
	Object.keys( value && typeof value === 'object' ? value : {} )
		.sort()
		.forEach( ( name ) => {
			const count = value[ name ];
			if ( name && Number.isInteger( count ) && count > 0 ) {
				tally[ name ] = count;
			}
		} );
	return tally;
}

/**
 * The groups a count names, each a word and its number, as
 * `JobView::count_groups()` makes them: pages and posts apart only when
 * the breakdown counts every post and has no other type, categories and
 * tags apart only when every term is one, images only when there is
 * nothing else.
 *
 * @param {Object|null} estimate Estimate: `posts`, `terms`, `media`, `post_types`, `taxonomies`.
 * @return {Array<Array>} Groups: `[ word, count ]`.
 */
function countGroups( estimate ) {
	const posts = Number( ( estimate && estimate.posts ) || 0 );
	const terms = Number( ( estimate && estimate.terms ) || 0 );
	const images = Number( ( estimate && estimate.media ) || 0 );
	const types = tallyOf( estimate && estimate.post_types );
	const taxonomies = tallyOf( estimate && estimate.taxonomies );
	const sum = ( tally ) =>
		Object.values( tally ).reduce( ( total, count ) => total + count, 0 );
	const groups = [];
	if ( posts > 0 ) {
		const names = sum( types ) === posts ? Object.keys( types ).join() : '';
		if ( names === 'page' ) {
			groups.push( [ 'page', posts ] );
		} else if ( names === 'page,post' ) {
			groups.push( [ 'post', types.post ], [ 'page', types.page ] );
		} else {
			groups.push( [ 'post', posts ] );
		}
	}
	if ( terms > 0 ) {
		const names =
			sum( taxonomies ) === terms ? Object.keys( taxonomies ).join() : '';
		if ( names === 'category' || names === 'post_tag' ) {
			groups.push( [ names, terms ] );
		} else if ( names === 'category,post_tag' ) {
			groups.push(
				[ 'category', taxonomies.category ],
				[ 'post_tag', taxonomies.post_tag ]
			);
		} else {
			groups.push( [ 'term', terms ] );
		}
	}
	if ( groups.length === 0 && images > 0 ) {
		groups.push( [ 'image', images ] );
	}
	return groups;
}

/**
 * A number in the word of a group: "22 posts", "1 category or tag".
 *
 * @param {string} word  `post`, `page`, `category`, `post_tag`, `term`, `image` or `item`.
 * @param {number} count Number.
 * @return {string} Phrase.
 */
function wordPhrase( word, count ) {
	const number = formatNumber( count );
	switch ( word ) {
		case 'page':
			return sprintf(
				/* translators: %s: Number of pages. */
				_n( '%s page', '%s pages', count, 'sitechorus' ),
				number
			);
		case 'post':
			return sprintf(
				/* translators: %s: Number of posts. */
				_n( '%s post', '%s posts', count, 'sitechorus' ),
				number
			);
		case 'category':
			return sprintf(
				/* translators: %s: Number of categories. */
				_n( '%s category', '%s categories', count, 'sitechorus' ),
				number
			);
		case 'post_tag':
			return sprintf(
				/* translators: %s: Number of tags. */
				_n( '%s tag', '%s tags', count, 'sitechorus' ),
				number
			);
		case 'term':
			return sprintf(
				/* translators: %s: Number of categories and tags. */
				_n(
					'%s category or tag',
					'%s categories and tags',
					count,
					'sitechorus'
				),
				number
			);
		case 'image':
			return sprintf(
				/* translators: %s: Number of images. */
				_n( '%s image', '%s images', count, 'sitechorus' ),
				number
			);
		default:
			return sprintf(
				/* translators: %s: Number of items. */
				_n( '%s item', '%s items', count, 'sitechorus' ),
				number
			);
	}
}

/**
 * A number in the word of a group as the object of a verb, for the
 * buttons and the line of a run that works: "Translate 22 posts",
 * "Translating 3 pages." Its entries are apart from those of the counts
 * in headings (`wordPhrase()`), so a language with cases can use the form
 * the verb takes ("Перевести 1 страницу" on the button, "1 страница" in
 * the heading), as `JobView::object_phrase()` does.
 *
 * @param {string} word  `post`, `page`, `category`, `post_tag`, `term`, `image` or `item`.
 * @param {number} count Number.
 * @return {string} Phrase.
 */
function objectPhrase( word, count ) {
	const number = formatNumber( count );
	switch ( word ) {
		case 'page':
			return sprintf(
				/* translators: %s: Number of pages. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
				_nx(
					'%s page',
					'%s pages',
					count,
					'object of a verb',
					'sitechorus'
				),
				number
			);
		case 'post':
			return sprintf(
				/* translators: %s: Number of posts. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
				_nx(
					'%s post',
					'%s posts',
					count,
					'object of a verb',
					'sitechorus'
				),
				number
			);
		case 'category':
			return sprintf(
				/* translators: %s: Number of categories. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
				_nx(
					'%s category',
					'%s categories',
					count,
					'object of a verb',
					'sitechorus'
				),
				number
			);
		case 'post_tag':
			return sprintf(
				/* translators: %s: Number of tags. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
				_nx(
					'%s tag',
					'%s tags',
					count,
					'object of a verb',
					'sitechorus'
				),
				number
			);
		case 'term':
			return sprintf(
				/* translators: %s: Number of categories and tags. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
				_nx(
					'%s category or tag',
					'%s categories and tags',
					count,
					'object of a verb',
					'sitechorus'
				),
				number
			);
		case 'image':
			return sprintf(
				/* translators: %s: Number of images. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
				_nx(
					'%s image',
					'%s images',
					count,
					'object of a verb',
					'sitechorus'
				),
				number
			);
		default:
			return sprintf(
				/* translators: %s: Number of items. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
				_nx(
					'%s item',
					'%s items',
					count,
					'object of a verb',
					'sitechorus'
				),
				number
			);
	}
}

/**
 * What was selected, counted in the words of its own types, as
 * `JobView::count_phrase()` says it: "22 posts", "3 pages", "20 posts and
 * 2 pages", or "24 items" for three types or more. The images that come
 * along with the posts are not counted (`imagesSentence()` names them), so
 * the count never changes with the source.
 *
 * @param {Object|null} estimate Estimate.
 * @return {string} Phrase.
 */
export function countPhrase( estimate ) {
	const groups = countGroups( estimate );
	if ( groups.length === 0 ) {
		return wordPhrase( 'post', 0 );
	}
	if ( groups.length === 1 ) {
		return wordPhrase( ...groups[ 0 ] );
	}
	if ( groups.length === 2 ) {
		return sprintf(
			/* translators: 1: Posts, such as "20 posts", 2: Pages, categories or tags, such as "2 pages". */
			__( '%1$s and %2$s', 'sitechorus' ),
			wordPhrase( ...groups[ 0 ] ),
			wordPhrase( ...groups[ 1 ] )
		);
	}
	return wordPhrase(
		'item',
		groups.reduce( ( total, group ) => total + group[ 1 ], 0 )
	);
}

/**
 * The word for a number of the groups of `countGroups()`: the one group's
 * word, and `item` for two groups or more, or when the number is higher
 * than the groups hold (posts, and images selected on their own beside
 * them), as `JobView::one_word()` picks it.
 *
 * @param {Array<Array>} groups Groups: `[ word, count ]`.
 * @param {number}       count  Number.
 * @return {string} Word.
 */
function oneWord( groups, count ) {
	return groups.length === 1 && count <= groups[ 0 ][ 1 ]
		? groups[ 0 ][ 0 ]
		: 'item';
}

/**
 * How many of the selected things a run works on, or the selected number
 * when none has work or the estimate does not say
 * (`JobView::worked_of()`).
 *
 * @param {Object|null} estimate Estimate.
 * @param {number}      selected Things selected.
 * @return {number} Number.
 */
function workedOf( estimate, selected ) {
	return Number( ( estimate && estimate.work_objects ) || 0 ) || selected;
}

/**
 * The images whose texts a run fills. `media_items` counts them once per
 * language and `media` counts also those with nothing to fill, so it is
 * the smaller of the two (`JobView::images_with_work()`).
 *
 * @param {Object|null} estimate Estimate.
 * @return {number} Images.
 */
function imagesWithWork( estimate ) {
	const images = Number( ( estimate && estimate.media ) || 0 );
	return estimate && typeof estimate.media_items === 'number'
		? Math.min( images, estimate.media_items )
		: images;
}

/**
 * The pages, posts, categories and tags of an estimate's selection.
 *
 * @param {Object|null} estimate Estimate.
 * @return {number} Number.
 */
function selectedContent( estimate ) {
	return (
		Number( ( estimate && estimate.posts ) || 0 ) +
		Number( ( estimate && estimate.terms ) || 0 )
	);
}

/**
 * The images a run takes along with its pages and posts; none when the
 * images are what was selected (`JobView::images_along()`).
 *
 * @param {Object|null} estimate Estimate.
 * @return {number} Images.
 */
function imagesAlong( estimate ) {
	const selected = selectedContent( estimate );
	if ( selected < 1 ) {
		return 0;
	}
	// More objects with work than pages, posts and terms: the others are images selected on their own.
	const own = Math.max( 0, workedOf( estimate, 0 ) - selected );
	return Math.max( 0, imagesWithWork( estimate ) - own );
}

/**
 * Whether several pages and posts were selected, none of them has work,
 * and the run fills the texts of the images they use
 * (`JobView::only_images_along()`).
 *
 * @param {Object|null} estimate Estimate.
 * @return {boolean} Whether they are all the run does.
 */
function onlyImagesAlong( estimate ) {
	return (
		Boolean( estimate ) &&
		estimate.work_objects === 0 &&
		selectedContent( estimate ) > 1 &&
		imagesWithWork( estimate ) > 0
	);
}

/**
 * What a run works on, for the dialog's first sentence, with the number of
 * the button (`workPhrase()`): the selection in the words of its types ("5
 * posts and 2 pages") when all of it has work. When some of it has none,
 * only the number with work counts, in the word of the selection's one
 * type ("1 post") or as "items" ("6 items"); `leftAsIsSentence()` names
 * the others. When only the images the selected pages and posts use have
 * work, they are the run ("2 images"). The same as
 * `JobView::selection_phrase()`.
 *
 * @param {Object|null} estimate Estimate, or the counts of the opener.
 * @return {string} Phrase.
 */
function selectionPhrase( estimate ) {
	if ( onlyImagesAlong( estimate ) ) {
		return wordPhrase( 'image', imagesWithWork( estimate ) );
	}
	const groups = countGroups( estimate );
	const selected = groups.reduce( ( sum, group ) => sum + group[ 1 ], 0 );
	const worked = workedOf( estimate, selected );
	return worked === selected
		? countPhrase( estimate )
		: wordPhrase( oneWord( groups, worked ), worked );
}

/**
 * "1 other item is left as it is.", under the first sentence, when more
 * was selected than has work: pages that are up to date, that wait for a
 * person, or whose every part was edited by hand. Empty when all of it has
 * work or none has, when one thing was selected, and for adapted versions,
 * which have a sentence of their own (`JobView::left_as_is_sentence()`).
 *
 * @param {Object|null} estimate Estimate.
 * @return {string} Sentence.
 */
export function leftAsIsSentence( estimate ) {
	const { create, update } = work( estimate );
	const selected =
		Number( ( estimate && estimate.strings ) || 0 ) ||
		countGroups( estimate ).reduce( ( sum, group ) => sum + group[ 1 ], 0 );
	if (
		selected < 2 ||
		create + update < 1 ||
		typeof estimate.work_objects !== 'number'
	) {
		return '';
	}
	const left =
		selected -
		estimate.work_objects -
		Number( estimate.adapted_left_out || 0 );
	return left < 1
		? ''
		: sprintf(
				/* translators: %s: Number of items that were selected and have nothing to translate. */
				_n(
					'%s other item is left as it is.',
					'%s other items are left as they are.',
					left,
					'sitechorus'
				),
				formatNumber( left )
			);
}

/**
 * The counts an opener knows before the estimate answers (`posts`,
 * `terms`, `media`, `post_types`, `taxonomies`, as the Translations list
 * reads them from its rows), when they account for every selected object.
 *
 * @param {Object|undefined} counts Counts from the opener.
 * @param {number}           total  Selected objects.
 * @return {Object|null} The counts, or null.
 */
function openerCounts( counts, total ) {
	if ( ! counts || total < 1 ) {
		return null;
	}
	const sum =
		Number( counts.posts || 0 ) +
		Number( counts.terms || 0 ) +
		Number( counts.media || 0 );
	return sum === total ? counts : null;
}

/**
 * What a run works on, for its button: the number in the word of the
 * selection's one type ("22 posts"), or "items" for two types or more
 * ("22 items"), as `JobView::work_phrase()` says it, in the words that
 * follow a verb (`objectPhrase()`). When the selected pages and posts are
 * up to date and only the images they use have texts to fill, the run
 * works on those images, and the phrase names them ("2 images").
 *
 * @param {number}      count    The objects the run works on (`work_objects`).
 * @param {Object|null} estimate Estimate.
 * @return {string} Phrase.
 */
export function workPhrase( count, estimate ) {
	const images = imagesWithWork( estimate );
	if ( count < 1 && images > 0 ) {
		return objectPhrase( 'image', images );
	}
	return objectPhrase( oneWord( countGroups( estimate ), count ), count );
}

/**
 * The images a run takes along with the pages and posts that use them,
 * in a sentence of their own: "Also the texts of 1 image it uses.", "Also
 * the texts of 2 images these posts use." Only sources that translate
 * image texts take images along. Empty when none come along, or when the
 * images are what was selected or all the run does
 * (`JobView::estimate_images_sentence()`).
 *
 * @param {Object|null} estimate Estimate.
 * @return {string} Sentence.
 */
export function imagesSentence( estimate ) {
	const images = imagesAlong( estimate );
	if ( images < 1 || onlyImagesAlong( estimate ) ) {
		return '';
	}
	const posts = Number( estimate.posts || 0 );
	const terms = Number( estimate.terms || 0 );
	const number = formatNumber( images );
	if ( posts + terms === 1 ) {
		return sprintf(
			/* translators: %s: Number of images. */
			_n(
				'Also the texts of %s image it uses.',
				'Also the texts of %s images it uses.',
				images,
				'sitechorus'
			),
			number
		);
	}
	const groups =
		terms === 0 ? countGroups( { ...estimate, terms: 0, media: 0 } ) : [];
	const word = groups.length === 1 ? groups[ 0 ][ 0 ] : '';
	if ( word === 'page' ) {
		return sprintf(
			/* translators: %s: Number of images. */
			_n(
				'Also the texts of %s image these pages use.',
				'Also the texts of %s images these pages use.',
				images,
				'sitechorus'
			),
			number
		);
	}
	if ( word === 'post' ) {
		return sprintf(
			/* translators: %s: Number of images. */
			_n(
				'Also the texts of %s image these posts use.',
				'Also the texts of %s images these posts use.',
				images,
				'sitechorus'
			),
			number
		);
	}
	return sprintf(
		/* translators: %s: Number of images. */
		_n(
			'Also the texts of %s image they use.',
			'Also the texts of %s images they use.',
			images,
			'sitechorus'
		),
		number
	);
}

/**
 * The primary button's label, which names what the run works on of the
 * selection and, with several, the languages: "Translate 22 posts",
 * "Translate 60 posts into 3 languages", "Translate 22 items" for a
 * selection of two types or more, "Copy 12 pages" (By hand), "Update 3
 * posts" (only updates, with the images whose texts the run fills) or
 * "Translate 26 pages again". The images that come along with the posts
 * are not counted, so the count never changes with the source, unless the
 * posts are up to date and the images are all the run does: "Translate 2
 * images". The same as `TranslatePage::primary_label()`. Null when there
 * is nothing to do.
 *
 * @param {string}      source   Source ID.
 * @param {Object|null} estimate Estimate.
 * @param {boolean}     onePart  Whether the run translates one decided part ("Translate this part").
 * @param {boolean}     again    Whether the run translates again ("Translate 26 pages again").
 * @return {string|null} Label.
 */
export function primaryLabel(
	source,
	estimate,
	onePart = false,
	again = false
) {
	const { create, update } = work( estimate );
	if ( onePart ) {
		return create + update > 0
			? __( 'Translate this part', 'sitechorus' )
			: null;
	}
	const { objects, languages } = workObjects( estimate );
	// One label for one language, the other with the number of languages.
	const label = ( one, several ) =>
		languages > 1
			? sprintf(
					several,
					workPhrase( objects, estimate ),
					formatNumber( languages )
				)
			: sprintf( one, workPhrase( objects, estimate ) );
	if ( again ) {
		return update > 0
			? label(
					/* translators: %s: What is translated again, such as "26 pages". */
					__( 'Translate %s again', 'sitechorus' ),
					/* translators: 1: What is translated again, such as "26 pages", 2: Number of languages. */
					_n(
						'Translate %1$s again in %2$s language',
						'Translate %1$s again in %2$s languages',
						languages,
						'sitechorus'
					)
				)
			: null;
	}
	if ( source === MANUAL && create > 0 ) {
		return label(
			/* translators: %s: What is copied, such as "12 posts". */
			__( 'Copy %s', 'sitechorus' ),
			/* translators: 1: What is copied, such as "12 posts", 2: Number of languages. */
			_n(
				'Copy %1$s into %2$s language',
				'Copy %1$s into %2$s languages',
				languages,
				'sitechorus'
			)
		);
	}
	if ( create + update === 0 ) {
		return null;
	}
	if ( updatesOnly( estimate ) ) {
		return label(
			/* translators: %s: What is updated, such as "3 posts". */
			__( 'Update %s', 'sitechorus' ),
			/* translators: 1: What is updated, such as "3 posts", 2: Number of languages. */
			_n(
				'Update %1$s in %2$s language',
				'Update %1$s in %2$s languages',
				languages,
				'sitechorus'
			)
		);
	}
	return label(
		/* translators: %s: What is translated, such as "22 posts". */
		__( 'Translate %s', 'sitechorus' ),
		/* translators: 1: What is translated, such as "22 posts", 2: Number of languages. */
		_n(
			'Translate %1$s into %2$s language',
			'Translate %1$s into %2$s languages',
			languages,
			'sitechorus'
		)
	);
}

/**
 * What a line under the progress says: "Done: About us", with what is
 * missing in it when WordPress removed HTML from a copy, or "Failed: …"
 * with what went wrong.
 *
 * @param {Object} line Line: `title`, `failed`, `message`.
 * @return {string} Sentence.
 */
export function lineSentence( line ) {
	if ( line.failed ) {
		return sprintf(
			/* translators: 1: Title, 2: What went wrong. */
			__( 'Failed: %1$s. %2$s', 'sitechorus' ),
			line.title,
			line.message
		);
	}
	if ( line.message ) {
		return sprintf(
			/* translators: 1: Title, 2: What is missing in it. */
			__( 'Done: %1$s. %2$s', 'sitechorus' ),
			line.title,
			line.message
		);
	}
	return sprintf(
		/* translators: %s: Title. */
		__( 'Done: %s', 'sitechorus' ),
		line.title
	);
}

/**
 * The lines of a finished run or copy with the terms collapsed into one
 * line ("8 categories and tags"), after the pages and posts: a run makes
 * terms first, so the terms a post uses exist, and a newcomer's first
 * visible results should be pages. Failed terms keep their own line, with
 * "Retry".
 *
 * @param {Object[]} lines Lines: `key`, `title`, `kind`, `failed`, `message`, `url`.
 * @return {Object[]} Lines to show.
 */
export function collapseTerms( lines ) {
	const terms = lines.filter(
		( line ) => line.kind === 'term' && ! line.failed
	);
	if ( terms.length < 2 ) {
		return lines;
	}
	const others = lines.filter(
		( line ) => line.kind !== 'term' || line.failed
	);
	return [
		...others,
		{
			key: 'terms',
			kind: 'terms',
			title: sprintf(
				/* translators: %s: Number of categories and tags. */
				_n(
					'%s category or tag',
					'%s categories and tags',
					terms.length,
					'sitechorus'
				),
				formatNumber( terms.length )
			),
			failed: false,
			message: '',
			url: '',
		},
	];
}

/**
 * What a run translates, for the line that follows it while it works and
 * the notice of a run in the background: the button's words ("22 posts",
 * or "2 images" when only the images of up-to-date posts have work) with
 * the images that come along, which the progress counts too ("22 posts and
 * 2 images"), or its items when the estimate is not at hand.
 *
 * @param {Object|null} estimate The run's estimate.
 * @param {number}      total    The run's items, for the fallback.
 * @return {string} Phrase.
 */
export function runningPhrase( estimate, total ) {
	const { objects } = workObjects( estimate );
	if ( ! estimate || ( objects < 1 && work( estimate ).images < 1 ) ) {
		return objectPhrase( 'item', total );
	}
	const what = workPhrase( objects, estimate );
	const along = objects > 0 ? imagesAlong( estimate ) : 0;
	return along > 0
		? sprintf(
				/* translators: 1: Posts, such as "20 posts", 2: Pages, categories or tags, such as "2 pages". */
				__( '%1$s and %2$s', 'sitechorus' ),
				what,
				objectPhrase( 'image', along )
			)
		: what;
}

/**
 * The line that follows a run while it works.
 *
 * @param {string}  what     What it translates (`runningPhrase()`).
 * @param {string}  names    Target language names.
 * @param {Object}  progress How far it got (`runProgress()`).
 * @param {boolean} updates  Whether the run only updates translations.
 * @return {string} Sentence.
 */
export function runningSentence( what, names, progress, updates ) {
	const done = formatNumber( progress.done );
	const total = formatNumber( progress.total );
	return updates
		? sprintf(
				/* translators: 1: What is updated, such as "22 posts", 2: Language names, 3: Items done, 4: Items. */
				__( 'Updating %1$s in %2$s. %3$s of %4$s done.', 'sitechorus' ),
				what,
				names,
				done,
				total
			)
		: sprintf(
				/* translators: 1: What is translated, such as "22 posts", 2: Language names, 3: Items done, 4: Items. */
				__(
					'Translating %1$s into %2$s. %3$s of %4$s done.',
					'sitechorus'
				),
				what,
				names,
				done,
				total
			);
}

/**
 * How far a run got with the items it works on, for the bar and the
 * sentences: its `progress` without the items it left as they are from the
 * start, such as pages that are up to date, so the numbers are those the
 * dialog named before the run started. Items that were stopped before they
 * started are not done (`JobView::work_progress()`).
 *
 * @param {Object|null} job The run.
 * @return {{done: number, total: number, failed: number}} Progress: `done` with the failed items.
 */
export function runProgress( job ) {
	const { done = 0, total = 0, failed = 0 } = ( job && job.progress ) || {};
	const { create, update } = work( job && job.estimate );
	const items = ( job && job.estimate && job.estimate.items ) || {};
	const left =
		create + update > 0
			? ( items.skipped || 0 ) +
				( items.left_outdated || 0 ) +
				( items.kept_for_decision || 0 )
			: 0;
	const stopped = ( job && job.counts && job.counts.cancelled ) || 0;
	const worked = Math.max( 0, total - left );
	const broken = Math.min( worked, failed );
	return {
		done: Math.max( broken, Math.min( worked, done - left - stopped ) ),
		total: worked,
		failed: broken,
	};
}

/**
 * The dialog's first sentence: what is translated into which languages.
 *
 * @param {Object}      request  `selection`, `editions` and the one item's `title`.
 * @param {string}      names    Target language names.
 * @param {Object|null} estimate Estimate, for the count.
 * @param {boolean}     updates  Whether the run only updates translations.
 * @return {string} Sentence.
 */
export function whatSentence( request, names, estimate, updates = false ) {
	const selection = request.selection || {};
	if ( selection.take ) {
		return sprintf(
			/* translators: 1: Title of a post, 2: Language name. */
			__( 'One part of "%1$s" into %2$s.', 'sitechorus' ),
			request.title || '',
			names
		);
	}
	// A selection that names no objects has no count until its estimate answers, and none when it fails: a sentence without a number, never "0".
	if ( selection.job_items_failed_of ) {
		if ( ! estimate || ! estimate.items ) {
			return __(
				'The failed items of this run, in the languages they were translated into.',
				'sitechorus'
			);
		}
		const failed = estimate.items.total;
		return sprintf(
			/* translators: %s: Number of items. */
			_n(
				'%s failed item, in the languages it was translated into.',
				'%s failed items, in the languages they were translated into.',
				failed,
				'sitechorus'
			),
			formatNumber( failed )
		);
	}
	if ( selection.strings ) {
		const ids = selection.strings.ids || [];
		const texts = estimate
			? workedOf( estimate, estimate.strings || 0 )
			: ids.length;
		const filter = selection.strings.filter || {};
		if ( ! estimate && ! ids.length && filter.status === 'untranslated' ) {
			return sprintf(
				/* translators: %s: Language names. */
				__(
					'Everything untranslated in %s: theme and plugin texts.',
					'sitechorus'
				),
				names
			);
		}
		if ( ! estimate && ! ids.length ) {
			return sprintf(
				/* translators: %s: Language names. */
				__( 'Theme and plugin texts into %s.', 'sitechorus' ),
				names
			);
		}
		if ( filter.status === 'untranslated' ) {
			return sprintf(
				/* translators: 1: Language names, 2: Number of texts. */
				_n(
					'Everything untranslated in %1$s: %2$s theme or plugin text.',
					'Everything untranslated in %1$s: %2$s theme or plugin texts.',
					texts,
					'sitechorus'
				),
				names,
				formatNumber( texts )
			);
		}
		return sprintf(
			/* translators: 1: Number of texts, 2: Language names. */
			_n(
				'%1$s theme or plugin text into %2$s.',
				'%1$s theme or plugin texts into %2$s.',
				texts,
				'sitechorus'
			),
			formatNumber( texts ),
			names
		);
	}
	if ( selection.media ) {
		const images = estimate
			? workedOf( estimate, estimate.media || 0 )
			: ( selection.media.ids || [] ).length;
		if ( selection.media.filter && ! estimate ) {
			return sprintf(
				/* translators: %s: Language names. */
				__( 'Image texts missing in %s.', 'sitechorus' ),
				names
			);
		}
		if ( selection.media.filter ) {
			return sprintf(
				/* translators: 1: Language names, 2: Number of images. */
				_n(
					'Image texts missing in %1$s: %2$s image.',
					'Image texts missing in %1$s: %2$s images.',
					images,
					'sitechorus'
				),
				names,
				formatNumber( images )
			);
		}
		return sprintf(
			/* translators: 1: Number of images, 2: Language names. */
			_n(
				'%1$s image into %2$s.',
				'%1$s images into %2$s.',
				images,
				'sitechorus'
			),
			formatNumber( images ),
			names
		);
	}
	const objects = selection.objects || selection.ids || [];
	if ( objects.length === 1 && request.title ) {
		return updates
			? sprintf(
					/* translators: 1: Title of a post or term, 2: Language names. */
					__( '"%1$s" in %2$s.', 'sitechorus' ),
					request.title,
					names
				)
			: sprintf(
					/* translators: 1: Title of a post or term, 2: Language names. */
					__( '"%1$s" into %2$s.', 'sitechorus' ),
					request.title,
					names
				);
	}
	if ( objects.length > 1 && onlyMedia( selection ) ) {
		const images = estimate
			? workedOf( estimate, estimate.media || objects.length )
			: objects.length;
		return sprintf(
			/* translators: 1: Number of images, 2: Language names. */
			_n(
				'%1$s image into %2$s.',
				'%1$s images into %2$s.',
				images,
				'sitechorus'
			),
			formatNumber( images ),
			names
		);
	}
	// What the run works on, with the number of the button: what was selected, in the words of its types ("22 posts", "20 posts and 2 pages"), or the part of it with work ("6 items"). The images that come along have a sentence of their own (`imagesSentence()`). Before the estimate answers, the types the opener knows keep the words from changing when it does.
	const counts = estimate || openerCounts( request.counts, objects.length );
	const what = counts
		? selectionPhrase( counts )
		: wordPhrase( 'item', objects.length );
	const status = selection.filter ? selection.filter.status : '';
	// A selection by filter has no count until the estimate answers, and none when it fails: a sentence without a number, never "0 items".
	if ( ! counts && selection.filter && status === 'missing' ) {
		return sprintf(
			/* translators: %s: Language names. */
			__( 'Everything missing in %s.', 'sitechorus' ),
			names
		);
	}
	if ( ! counts && selection.filter && status === 'outdated' ) {
		return sprintf(
			/* translators: %s: Language names. */
			__( 'Everything outdated in %s.', 'sitechorus' ),
			names
		);
	}
	if ( ! counts && selection.filter ) {
		return sprintf(
			/* translators: %s: Language names. */
			__( 'Everything selected, into %s.', 'sitechorus' ),
			names
		);
	}
	if ( status === 'missing' ) {
		return sprintf(
			/* translators: 1: Language names, 2: What is missing, such as "22 posts" or "20 posts and 2 pages". */
			__( 'Everything missing in %1$s: %2$s.', 'sitechorus' ),
			names,
			what
		);
	}
	if ( status === 'outdated' ) {
		return sprintf(
			/* translators: 1: Language names, 2: What is outdated, such as "22 posts" or "20 posts and 2 pages". */
			__( 'Everything outdated in %1$s: %2$s.', 'sitechorus' ),
			names,
			what
		);
	}
	return updates
		? sprintf(
				/* translators: 1: What is updated, such as "22 posts" or "20 posts and 2 pages", 2: Language names. */
				__( '%1$s in %2$s.', 'sitechorus' ),
				what,
				names
			)
		: sprintf(
				/* translators: 1: What is translated, such as "22 posts" or "20 posts and 2 pages", 2: Language names. */
				__( '%1$s into %2$s.', 'sitechorus' ),
				what,
				names
			);
}

/**
 * The publish behaviour in sentences (`ux.md` 5.4, "Then").
 *
 * @param {Object[]} editions Target languages: `name`, `live`, `rule`.
 * @param {string}   status   `publish`, `draft`, or empty for By hand.
 * @param {boolean}  updates  Whether existing translations are updated too.
 * @param {boolean}  creates  Whether new translations are made; false for a run that only updates, which has nothing to say about them.
 * @return {string[]} Sentences.
 */
export function thenLines( editions, status, updates, creates = true ) {
	const lines = [];
	if ( ! creates ) {
		// Only the lines about updates follow.
	} else if ( ! status ) {
		lines.push( __( 'Copies are saved as drafts.', 'sitechorus' ) );
	} else if ( status === 'draft' ) {
		lines.push( __( 'Translations are saved as drafts.', 'sitechorus' ) );
	} else if ( ! editions.length ) {
		lines.push(
			__( 'Translations are published right away.', 'sitechorus' )
		);
	} else {
		const hidden = editions.filter( ( edition ) => ! edition.live );
		lines.push(
			hidden.length
				? sprintf(
						/* translators: %s: Language names. */
						_n(
							'Translations are published right away. %s is hidden, so only you see them.',
							'Translations are published right away. %s are hidden, so only you see them.',
							hidden.length,
							'sitechorus'
						),
						languageList(
							hidden.map( ( edition ) => edition.name )
						)
					)
				: sprintf(
						/* translators: %s: Language names. */
						_n(
							'Translations are published right away. %s is live.',
							'Translations are published right away. %s are live.',
							editions.length,
							'sitechorus'
						),
						languageList(
							editions.map( ( edition ) => edition.name )
						)
					)
		);
	}
	if ( updates ) {
		editions.forEach( ( edition ) => {
			if ( edition.rule === 'draft' ) {
				lines.push(
					sprintf(
						/* translators: %s: Language name. */
						__(
							'Updates in %s are saved as drafts for you to apply.',
							'sitechorus'
						),
						edition.name
					)
				);
			} else if ( edition.rule === 'flag_only' ) {
				lines.push(
					sprintf(
						/* translators: %s: Language name. */
						__(
							'Updates in %s are only marked as outdated, as its settings say.',
							'sitechorus'
						),
						edition.name
					)
				);
			} else {
				lines.push(
					sprintf(
						/* translators: %s: Language name. */
						__(
							'Updates in %s are published right away.',
							'sitechorus'
						),
						edition.name
					)
				);
			}
		} );
	}
	return lines;
}

/**
 * Whether a selection may translate again: posts and pages, listed or by a
 * filter; never a retry, which keeps the operation of the run it retries,
 * a decided part, theme and plugin texts or images.
 *
 * @param {Object} selection The dialog's selection.
 * @return {boolean} Whether "Translate again" can be offered.
 */
export function canTranslateAgain( selection ) {
	if (
		! selection ||
		selection.take ||
		selection.strings ||
		selection.media ||
		selection.job_items_failed_of
	) {
		return false;
	}
	if ( selection.objects ) {
		return ! namesMedia( selection );
	}
	return Boolean( selection.filter );
}

/**
 * The sources of a run that translates again: By hand greyed, since it
 * copies pages, with a sentence that names the sources that can:
 * "Translating again needs WordPress AI, DeepL or UnSpar."
 *
 * @param {Object[]} sources Sources.
 * @return {Object[]} Sources.
 */
export function forAgain( sources ) {
	const names = sources
		.filter( ( source ) => source.id !== MANUAL )
		.map( ( source ) => source.label );
	const sentence = names.length
		? sprintf(
				/* translators: %s: Source names, such as "WordPress AI, DeepL or UnSpar". */
				__( 'Translating again needs %s.', 'sitechorus' ),
				alternativesList( names )
			)
		: __(
				'Translating again needs a source that translates.',
				'sitechorus'
			);
	return sources.map( ( source ) =>
		source.id === MANUAL
			? {
					...source,
					ready: false,
					reason: 'again_unsupported',
					next_step: sentence,
				}
			: source
	);
}

/**
 * The "Then" lines of a run that translates again: the pages keep their
 * addresses, and each language's update rule decides, as for every update.
 *
 * @param {Object[]} editions Languages with `name` and `rule`.
 * @return {string[]} Lines.
 */
export function againThenLines( editions ) {
	return [
		__( 'The pages keep their addresses.', 'sitechorus' ),
		...thenLines( editions, 'publish', true, false ),
	];
}

/**
 * What happens to the parts edited by hand when translating again, as the
 * estimate says it: they stay, or are translated again too.
 *
 * @param {Object|null} estimate Estimate, with `edited_by_hand`, `operation` and `include_edited`.
 * @return {string} Sentence, empty when there are none or the run does not translate again.
 */
export function handEditsSentence( estimate ) {
	const edited =
		estimate && typeof estimate.edited_by_hand === 'number'
			? estimate.edited_by_hand
			: 0;
	if ( ! estimate || estimate.operation !== 'again' || edited < 1 ) {
		return '';
	}
	return estimate.include_edited
		? sprintf(
				/* translators: %s: Number of parts. */
				_n(
					'%s part you edited by hand is translated again too.',
					'%s parts you edited by hand are translated again too.',
					edited,
					'sitechorus'
				),
				formatNumber( edited )
			)
		: sprintf(
				/* translators: %s: Number of parts. */
				_n(
					'%s part you edited by hand stays as it is.',
					'%s parts you edited by hand stay as they are.',
					edited,
					'sitechorus'
				),
				formatNumber( edited )
			);
}

/**
 * Whether a language translates new pages and posts by itself.
 *
 * @param {Object} edition Language, with `autoTranslate` from the configuration.
 * @return {boolean} Whether it does.
 */
function translatesNewPosts( edition ) {
	return Boolean( edition.autoTranslate && edition.autoTranslate.on );
}

/**
 * What happens with the next new page or post (`ux.md` 5.4, "Then"): the
 * sentence of each language of the run besides the main one that
 * translates new pages and posts by itself, naming its own source. Only
 * for runs that create translations with a source that translates in runs.
 *
 * @param {Object[]} editions Languages of the run, with `autoTranslate`.
 * @param {string}   main     The main language's ID.
 * @return {string[]} Sentences.
 */
export function autoTranslateLines( editions, main ) {
	return editions
		.filter(
			( edition ) =>
				edition.id !== main &&
				translatesNewPosts( edition ) &&
				edition.autoTranslate.sentence
		)
		.map( ( edition ) => edition.autoTranslate.sentence );
}

/**
 * "Also translate new pages and posts automatically": the languages of the
 * run besides the main one that do not translate new pages and posts by
 * themselves yet, and the help that names them all in one sentence, for
 * people who may manage languages and start runs; null when there is none.
 *
 * @param {Object[]} editions Languages of the run, with `autoTranslate`.
 * @param {Object}   config   The dialog's configuration: `main`, `mainName`, `canAutoTranslate`.
 * @param {string}   source   The run's source, by name.
 * @return {Object|null} `editions` (IDs) and `help`.
 */
export function autoTranslateOffer( editions, config, source ) {
	if ( ! config.canAutoTranslate ) {
		return null;
	}
	const off = editions.filter(
		( edition ) =>
			edition.id !== config.main && ! translatesNewPosts( edition )
	);
	if ( ! off.length ) {
		return null;
	}
	return {
		editions: off.map( ( edition ) => edition.id ),
		help: sprintf(
			/* translators: 1: Main language name, such as "German", 2: Language names, such as "English and French", 3: Source name, such as "UnSpar". */
			__(
				'From now on, new pages and posts in %1$s are translated into %2$s with %3$s a few minutes after they are published. Their translations are published like their originals. These runs start without asking you to confirm the estimate, and count against the monthly cap.',
				'sitechorus'
			),
			config.mainName || '',
			languageList( off.map( ( edition ) => edition.name ) ),
			source
		),
	};
}

/**
 * Keep a language's setting that the dialog turned on in the page's
 * configuration, from the answer of `PATCH /editions/{id}`. The page does
 * not always reload after a run (a run sent to the background, the block
 * editor), so a later dialog on it then states the language's sentence and
 * does not offer to turn it on again, which could switch its source.
 *
 * @param {Object} config The page's configuration, with `editions` by ID.
 * @param {string} id     Language ID.
 * @param {Object} answer The answer of the change.
 */
export function rememberAutoTranslate( config, id, answer ) {
	const setting =
		answer && answer.edition && answer.edition.auto_translate_new;
	if ( ! setting || ! config.editions || ! config.editions[ id ] ) {
		return;
	}
	config.editions[ id ].autoTranslate = {
		on: Boolean( setting.on ),
		source: setting.source || null,
		sentence: setting.sentence || null,
	};
}

/**
 * The "not enough credits" problem, built from the estimate's fields: an
 * UnSpar estimate says what is missing (`credits_missing`); another source
 * that reports what is left (`available`) and costs more says how much is
 * missing. `purchase_url` is the next step, bought in a second tab. With a
 * free first run on offer there is no problem: the free part can start.
 * When the team has no credits, UnSpar's estimate line already says so
 * ("This run needs 1 credit. You have none."), so the problem keeps only
 * its action.
 *
 * @param {Object|null} estimate Estimate.
 * @return {Object|null} Problem.
 */
export function creditsProblem( estimate ) {
	if ( ! estimate || estimate.free_run ) {
		return null;
	}
	const link = estimate.purchase_url
		? {
				url: estimate.purchase_url,
				label: __( 'Buy credits', 'sitechorus' ),
				buy: true,
			}
		: null;
	if ( typeof estimate.credits_missing === 'number' ) {
		if ( estimate.credits_missing <= 0 ) {
			return null;
		}
		return {
			tone: 'warn',
			message:
				estimate.available === 0
					? ''
					: sprintf(
							/* translators: %s: Number of credits missing. */
							_n(
								'You need %s more credit for this run.',
								'You need %s more credits for this run.',
								estimate.credits_missing,
								'sitechorus'
							),
							formatNumber( estimate.credits_missing )
						),
			link,
			blocks: true,
		};
	}
	if (
		typeof estimate.available !== 'number' ||
		typeof estimate.cost !== 'number' ||
		estimate.cost <= estimate.available
	) {
		return null;
	}
	return {
		tone: 'warn',
		message: sprintf(
			/* translators: 1: Amount missing, 2: Unit, such as "credits". */
			__( 'You need %1$s more %2$s for this run.', 'sitechorus' ),
			formatNumber( estimate.cost - estimate.available ),
			estimate.unit
		),
		link,
		blocks: true,
	};
}

/**
 * The problem a refused request stands for, one at a time in the
 * callout: its plain sentence and next step, never a raw error.
 *
 * @param {Object}  error    The API's error (`code`, `message`, `data`).
 * @param {Object}  urls     Addresses from the dialog's configuration.
 * @param {boolean} starting Whether the refusal answered the start.
 * @return {Object} `tone`, `message`, `retry` (offer "Try again"), `link`, `estimate` (a new one to show).
 */
export function problemFrom( error, urls, starting ) {
	const code = ( error && error.code ) || '';
	const data = ( error && error.data ) || {};
	const details = data.details || {};
	const next = data.next_step && data.next_step.text;
	if ( data.status === 400 ) {
		return badRequestProblem( code );
	}
	let message =
		( error && error.message ) ||
		__( 'SiteChorus did not answer. Try again in a minute.', 'sitechorus' );

	if ( code === 'sitechorus_estimate_changed' ) {
		return {
			tone: 'warn',
			message,
			estimate: details.new_estimate || null,
		};
	}
	if ( code === 'sitechorus_estimate_expired' ) {
		return {
			tone: 'warn',
			message: __(
				'The estimate was older than an hour, so here is a new one.',
				'sitechorus'
			),
			refresh: true,
		};
	}
	if ( code === 'sitechorus_insufficient_credits' ) {
		return {
			tone: 'warn',
			message,
			link: details.purchase_url
				? {
						url: details.purchase_url,
						label: __( 'Buy credits', 'sitechorus' ),
						buy: true,
					}
				: null,
			blocks: true,
		};
	}
	if (
		code === 'sitechorus_unspar_address_mismatch' ||
		code === 'sitechorus_unspar_https_required'
	) {
		// The one-click connection cannot work on this site, a team key can: its own sentence, and the way to the key field.
		return {
			tone: 'warn',
			message,
			link: urls.settings
				? {
						url: urls.settings,
						label: __( 'Paste a team API key', 'sitechorus' ),
					}
				: null,
		};
	}
	if ( code === 'sitechorus_spending_cap_reached' ) {
		// A cap doing its job is a limit, not a failure.
		return {
			tone: 'warn',
			message,
			link: urls.settings
				? {
						url: urls.settings,
						label: __( 'Change the cap', 'sitechorus' ),
					}
				: null,
			blocks: true,
		};
	}
	if ( SOURCE_PROBLEMS.includes( code ) || ! code ) {
		if ( starting ) {
			message += ' ' + __( 'Nothing was started.', 'sitechorus' ).trim();
		}
		return { tone: 'bad', message, retry: true };
	}
	if ( next && ! message.includes( next ) ) {
		message += ' ' + next;
	}
	return { tone: 'bad', message, retry: false };
}

/**
 * The plain sentence of a refused request (400): never the validation
 * text, which names fields, but what happened and the next step. Codes
 * the dialog does not know fall back to one sentence, with the code in
 * small print for support.
 *
 * @param {string} code The error's code.
 * @return {Object} Problem: `tone`, `message`, `code` (for the small print), `blocks`.
 */
export function badRequestProblem( code ) {
	const known = {
		sitechorus_selection_too_large: __(
			'This is more than one run can take. Choose fewer items, then try again.',
			'sitechorus'
		),
		sitechorus_invalid_selection: __(
			'What you selected changed in the meantime. Reload the page and choose again.',
			'sitechorus'
		),
		sitechorus_invalid_filter: __(
			'This list cannot be translated as it is filtered. Reload the page and choose again.',
			'sitechorus'
		),
		sitechorus_filter_unsupported: __(
			'This list cannot be translated as it is filtered. Reload the page and choose again.',
			'sitechorus'
		),
		sitechorus_type_not_translatable: __(
			'This kind of content is not translated on this site. Turn it on in Settings → Content, then try again.',
			'sitechorus'
		),
		sitechorus_source_required: __(
			'Choose how to translate, then try again.',
			'sitechorus'
		),
	};
	if ( known[ code ] ) {
		return { tone: 'bad', message: known[ code ], retry: false };
	}
	return {
		tone: 'bad',
		message: __(
			'SiteChorus could not start this. Reload the page and try again.',
			'sitechorus'
		),
		code: code || 'http_400',
		retry: false,
	};
}

/**
 * Whether a refusal from a copy means the item has a version already.
 *
 * @param {Object} error The API's error.
 * @return {boolean} Whether to count it as already there.
 */
export function alreadyTranslated( error ) {
	return Boolean( error ) && error.code === 'sitechorus_edition_taken';
}

// What a filter never takes, as in runs: a version is reached through its original, and a post kept only in its own language is translated only when it is named.
const ROLES_LEFT_BY_FILTERS = [ 'translation', 'adaptation', 'market_only' ];

/**
 * The pairs (object and language) By hand copies itself, or null when the
 * selection is larger than the limit and becomes a run. Objects are the
 * selection's own, or the originals the list of a filter shows; a filter
 * leaves out originals that are not published unless it says
 * `include_unpublished`, and posts kept only in their own language, as
 * runs do.
 *
 * @param {Object}   request `selection` and `editions`.
 * @param {Function} list    Lists the rows of a filter in a language: ( filter, limit ) => Promise<rows>.
 * @param {number}   limit   Most pairs to copy in the dialog.
 * @return {Promise<Object[]|null>} Pairs `{ kind, id, edition, title }`, or null for a run.
 */
export async function directPairs( request, list, limit ) {
	const selection = request.selection || {};
	const editions = request.editions || [];
	// By hand copies posts and terms; it never takes images, which it does not translate.
	if (
		selection.job_items_failed_of ||
		selection.all ||
		selection.strings ||
		namesMedia( selection )
	) {
		return null;
	}
	if ( selection.objects || selection.ids ) {
		const objects =
			selection.objects ||
			selection.ids.map( ( id ) => ( { kind: 'post', id } ) );
		const pairs = [];
		objects.forEach( ( object ) =>
			editions.forEach( ( edition ) =>
				pairs.push( {
					...object,
					edition,
					title: objects.length === 1 ? request.title || '' : '',
				} )
			)
		);
		return pairs.length <= limit ? pairs : null;
	}
	// "Everything missing" leaves out what the owner has not published, unless asked.
	const filter = { ...( selection.filter || {} ) };
	const unpublished = Boolean( filter.include_unpublished );
	delete filter.include_unpublished;
	const pairs = [];
	for ( const edition of filter.edition ? [ filter.edition ] : editions ) {
		const rows = await list( { ...filter, edition }, limit + 1 );
		rows.filter(
			( row ) =>
				! ROLES_LEFT_BY_FILTERS.includes( row.role ) &&
				( unpublished ||
					row.kind !== 'post' ||
					! row.post_status ||
					row.post_status === 'publish' )
		).forEach( ( row ) => {
			const targets = filter.edition ? editions : [ edition ];
			targets.forEach( ( target ) =>
				pairs.push( {
					kind: row.kind,
					id: row.id,
					edition: target,
					title: row.title,
				} )
			);
		} );
		if ( pairs.length > limit ) {
			return null;
		}
	}
	return pairs;
}

/**
 * The base language of a tag: `pt` of `pt-BR`.
 *
 * @param {string} tag BCP 47 tag.
 * @return {string} Base language, lowercase.
 */
export function baseLanguage( tag ) {
	return String( tag || '' )
		.split( /[-_]/ )[ 0 ]
		.toLowerCase();
}

/**
 * The name of a base language UnSpar translates into, for its sentence.
 *
 * @param {string} code Base language.
 * @return {string} Name.
 */
export function languageName( code ) {
	const names = {
		en: __( 'English', 'sitechorus' ),
		de: __( 'German', 'sitechorus' ),
		es: __( 'Spanish', 'sitechorus' ),
		fr: __( 'French', 'sitechorus' ),
		it: __( 'Italian', 'sitechorus' ),
		nl: __( 'Dutch', 'sitechorus' ),
		pt: __( 'Portuguese', 'sitechorus' ),
		pl: __( 'Polish', 'sitechorus' ),
	};
	return names[ code ] || code;
}

/**
 * The chosen languages a source does not translate into: those whose base
 * language is not among its `capabilities.languages`.
 *
 * @param {Object}   source   Source.
 * @param {Object[]} editions Chosen languages: `id`, `name`, `language`.
 * @return {Object[]} Languages it does not translate into.
 */
export function unsupportedEditions( source, editions ) {
	const languages = source.capabilities && source.capabilities.languages;
	if ( ! Array.isArray( languages ) ) {
		return [];
	}
	return editions.filter(
		( edition ) =>
			edition.language &&
			! languages.includes( baseLanguage( edition.language ) )
	);
}

/**
 * "UnSpar does not translate into Finnish yet. It translates into
 * English, German, … and Polish."
 *
 * @param {Object[]} editions  Languages it does not translate into.
 * @param {string[]} languages The base languages it translates into.
 * @return {string} Sentence.
 */
export function unsupportedSentence( editions, languages ) {
	return sprintf(
		/* translators: 1: Language names, 2: Language names. */
		__(
			'UnSpar does not translate into %1$s yet. It translates into %2$s.',
			'sitechorus'
		),
		languageList( editions.map( ( edition ) => edition.name ) ),
		languageList( languages.map( languageName ) )
	);
}

/**
 * "UnSpar does not translate into Basque yet, so Basque is left out of
 * this run."
 *
 * @param {Object[]} editions The languages left out.
 * @return {string} Sentence.
 */
export function leftOutLanguagesSentence( editions ) {
	const names = languageList( editions.map( ( edition ) => edition.name ) );
	return sprintf(
		/* translators: 1: Language names, 2: The same language names. */
		_n(
			'UnSpar does not translate into %1$s yet, so %2$s is left out of this run.',
			'UnSpar does not translate into %1$s yet, so %2$s are left out of this run.',
			editions.length,
			'sitechorus'
		),
		names,
		names
	);
}

/**
 * The sources with UnSpar fitted to the chosen languages: greyed when it
 * translates into none of them (`reason: "unsupported_language"`,
 * `sentence`); when it translates into some, it stays a choice for those,
 * with the others in `left_out` (their IDs) and the sentence that names
 * them. A source that is not ready keeps its own reason, so it can be
 * connected first.
 *
 * @param {Object[]} sources  Sources from `GET /sources`.
 * @param {Object[]} editions Chosen languages: `id`, `name`, `language`.
 * @return {Object[]} Sources.
 */
export function withLanguages( sources, editions ) {
	return sources.map( ( source ) => {
		if ( source.id !== UNSPAR || source.ready === false ) {
			return source;
		}
		const missing = unsupportedEditions( source, editions );
		if ( ! missing.length ) {
			return source;
		}
		if ( missing.length < editions.length ) {
			return {
				...source,
				left_out: missing.map( ( edition ) => edition.id ),
				left_out_sentence: leftOutLanguagesSentence( missing ),
			};
		}
		return {
			...source,
			ready: false,
			reason: 'unsupported_language',
			sentence: unsupportedSentence(
				missing,
				source.capabilities.languages
			),
		};
	} );
}

/**
 * The languages a run with a source covers: all chosen ones, less those
 * the source left out (UnSpar's languages it does not translate into).
 *
 * @param {Object[]}    editions Chosen languages: `id`, `name`, ….
 * @param {Object|null} source   The chosen source.
 * @return {Object[]} Languages of the run.
 */
export function runEditions( editions, source ) {
	const out = ( source && source.left_out ) || [];
	return out.length
		? editions.filter( ( edition ) => ! out.includes( edition.id ) )
		: editions;
}

/**
 * What UnSpar's card says below its description, and whether it offers
 * "Connect UnSpar": the team and its credits when connected; greyed with
 * the connect button (for people who may manage SiteChorus) while not
 * connected, ended or made for another site; greyed with the language
 * sentence for a language it does not translate into.
 *
 * @param {Object}      source    UnSpar from `GET /sources`.
 * @param {boolean}     canManage Whether the person may connect it.
 * @param {Object|null} estimate  UnSpar's estimate of the run, whose balance the card shows.
 * @return {{lines: string[], connect: boolean}} Card.
 */
export function unsparCard( source, canManage, estimate = null ) {
	if ( source.reason === 'unsupported_language' ) {
		return { lines: [ source.sentence || '' ], connect: false };
	}
	if ( source.ready === false ) {
		const lines = [];
		if ( source.reason === 'connection_ended' ) {
			lines.push( __( 'The UnSpar connection ended.', 'sitechorus' ) );
		} else if ( source.reason === 'other_site' ) {
			lines.push(
				__(
					'This UnSpar connection was made for another site address.',
					'sitechorus'
				)
			);
		}
		if ( ! canManage ) {
			lines.push(
				__(
					'Ask someone who manages SiteChorus to connect UnSpar.',
					'sitechorus'
				)
			);
		}
		return { lines, connect: Boolean( canManage ) };
	}
	const lines = [ connectedLine( source, estimate ) ];
	if ( source.allowance_state === 'under_review' ) {
		lines.push( freeStartReviewSentence() );
	}
	if ( source.left_out_sentence ) {
		lines.push( source.left_out_sentence );
	}
	return { lines, connect: false };
}

/**
 * "Your free start is being checked.", with what that means and the
 * purchase as the way to translate now (UnSpar's trial gate holds the
 * free words of some new sign-ups until it checked them).
 *
 * @return {string} Sentences.
 */
export function freeStartReviewSentence() {
	return __(
		"Your free start is being checked. UnSpar checks some new sign-ups before it grants the free words; until then, buy credits to translate now, or ask UnSpar's support to finish the check.",
		'sitechorus'
	);
}

/**
 * Whether a run pays in credits although free words of the starting
 * allowance are left: UnSpar applies them to Economy only, so the estimate
 * of a Standard run that uses none of them says why
 * (`JobService::outside_free_start()`).
 *
 * @param {Object}      estimate UnSpar's estimate.
 * @param {Object|null} source   UnSpar from `GET /sources`.
 * @return {boolean} Whether the free start does not apply.
 */
export function outsideFreeStart( estimate, source ) {
	const left =
		source && source.allowance_words && source.allowance_words.left;
	return (
		estimate.quality === 'standard' &&
		! estimate.free_words &&
		estimate.cost > 0 &&
		typeof left === 'number' &&
		left > 0
	);
}

/**
 * The credits a run needs when the team has none, or when the free start
 * does not apply to it, with `<strong>` around the credits: "This run needs
 * <strong>1 credit</strong>. You have none." and "Standard is not part of
 * the free start, so this run needs <strong>1 credit</strong>. You have
 * none." (`JobService::credits_needed_sentence()`).
 *
 * @param {Object}  estimate UnSpar's estimate.
 * @param {boolean} outside  Whether the free start does not apply.
 * @return {string} Sentences with markup.
 */
function creditsNeededSentence( estimate, outside ) {
	const credits =
		'<strong>' +
		sprintf(
			/* translators: %s: Number of credits. */
			_n( '%s credit', '%s credits', estimate.cost, 'sitechorus' ),
			formatNumber( estimate.cost )
		) +
		'</strong>';
	const needs = outside
		? sprintf(
				/* translators: %s: Credits, such as "1 credit". */
				__(
					'Standard is not part of the free start, so this run needs %s.',
					'sitechorus'
				),
				credits
			)
		: sprintf(
				/* translators: %s: Credits, such as "1 credit". */
				__( 'This run needs %s.', 'sitechorus' ),
				credits
			);
	if ( typeof estimate.available !== 'number' ) {
		return needs;
	}
	return (
		needs +
		' ' +
		( estimate.available === 0
			? __( 'You have none.', 'sitechorus' )
			: sprintf(
					/* translators: %s: Number of credits. */
					_n(
						'You have %s credit.',
						'You have %s credits.',
						estimate.available,
						'sitechorus'
					),
					formatNumber( estimate.available )
				) )
	);
}

/**
 * "Connected to UnSpar (Birkenhof) · 25 credits": the team's name stands
 * in parentheses, never next to the word "team", as UnSpar names personal
 * teams "Lena's Team". With no credits, the free words the starting
 * allowance has left. Once UnSpar estimated the run, the balance is the
 * estimate's (`available`), so the card and the estimate line never
 * disagree. The dialog's page says the same (`TranslatePage`).
 *
 * @param {Object}      source   UnSpar from `GET /sources`.
 * @param {Object|null} estimate UnSpar's estimate of the run, if any.
 * @return {string} Line.
 */
export function connectedLine( source, estimate = null ) {
	let line;
	if (
		estimate &&
		typeof estimate.available === 'number' &&
		typeof estimate.cost === 'number'
	) {
		source = { ...source, credits: estimate.available };
	}
	if ( source.team && typeof source.credits === 'number' ) {
		line = sprintf(
			/* translators: 1: UnSpar team name, 2: Number of credits. */
			_n(
				'Connected to UnSpar (%1$s) · %2$s credit',
				'Connected to UnSpar (%1$s) · %2$s credits',
				source.credits,
				'sitechorus'
			),
			source.team,
			formatNumber( source.credits )
		);
	} else if ( source.team ) {
		line = sprintf(
			/* translators: %s: UnSpar team name. */
			__( 'Connected to UnSpar (%s)', 'sitechorus' ),
			source.team
		);
	} else {
		line = __( 'Connected', 'sitechorus' );
	}
	const left = source.allowance_words && source.allowance_words.left;
	if ( ! source.credits && typeof left === 'number' && left > 0 ) {
		line +=
			' · ' +
			sprintf(
				/* translators: %s: Number of words. */
				_n(
					'%s free word left',
					'%s free words left',
					left,
					'sitechorus'
				),
				formatNumber( left )
			);
	}
	return line;
}

/**
 * The quality of an UnSpar run: the one chosen in the dialog, else the
 * site's from the source card, else economy.
 *
 * @param {string}      chosen Quality chosen in the dialog, or empty.
 * @param {Object|null} source UnSpar from `GET /sources`.
 * @return {string} `economy` or `standard`.
 */
export function qualityOf( chosen, source ) {
	const quality = chosen || ( source && source.quality ) || 'economy';
	return quality === 'standard' ? 'standard' : 'economy';
}

/**
 * Whether an estimate carries UnSpar's credits.
 *
 * @param {Object|null} estimate Estimate.
 * @return {boolean} Whether the dialog builds UnSpar's line.
 */
export function isUnsparEstimate( estimate ) {
	return Boolean( estimate ) && typeof estimate.cost === 'number';
}

/**
 * UnSpar's estimate line (`ux.md` 5.4): "9,800 words. 1,900 words were
 * translated before and are free. <strong>4 credits</strong> of your 25.
 * Economy quality (one pass)." Texts of an earlier run it reuses end it
 * ("186 parts use texts UnSpar sent on 23 November for an earlier run.
 * They cost nothing."). With a free first run its sentence comes
 * first instead ("9,800 words. Your free start covers 5,000 words, …"),
 * as text; `marked` holds `<strong>` around the credits. With no credits,
 * or with free words left that a Standard run cannot use, the credits get
 * a sentence of their own that says so ("UnSpar counts 54 words. Standard
 * is not part of the free start, so this run needs 1 credit. You have
 * none.").
 *
 * @param {Object}      estimate UnSpar's estimate.
 * @param {Object|null} source   UnSpar from `GET /sources`, with the free words left.
 * @return {{plain: string, marked: string}} The free run's sentence, and the line with its markup.
 */
export function unsparEstimate( estimate, source = null ) {
	const parts = [];
	const count = ( value ) => ( typeof value === 'number' ? value : 0 );
	const plain =
		estimate.free_run && estimate.free_run.sentence
			? estimate.free_run.sentence
			: '';
	const outside = ! plain && outsideFreeStart( estimate, source );
	const needs =
		outside || ( estimate.available === 0 && count( estimate.cost ) > 0 );
	if ( ! plain ) {
		// UnSpar's own count, which can differ from SiteChorus's, appears only here.
		const words = count(
			typeof estimate.source_words === 'number'
				? estimate.source_words
				: estimate.words
		);
		const memory = count( estimate.memory_words );
		if ( memory > 0 ) {
			parts.push(
				sprintf(
					/* translators: %s: Number of words. */
					_n(
						'%s word was translated before and is free.',
						'%s words were translated before and are free.',
						memory,
						'sitechorus'
					),
					formatNumber( memory )
				)
			);
		}
		const free = count( estimate.free_words );
		if ( free > 0 ) {
			parts.push(
				sprintf(
					/* translators: %s: Number of words. */
					_n(
						'Your free start covers %s word.',
						'Your free start covers %s words.',
						free,
						'sitechorus'
					),
					formatNumber( free )
				)
			);
		}
		const cost = count( estimate.cost );
		let lead;
		if ( needs ) {
			parts.push( creditsNeededSentence( estimate, outside ) );
			lead = sprintf(
				/* translators: %s: Number of words UnSpar counts. */
				_n(
					'UnSpar counts %s word.',
					'UnSpar counts %s words.',
					words,
					'sitechorus'
				),
				formatNumber( words )
			);
		} else if ( typeof estimate.available === 'number' ) {
			lead = sprintf(
				/* translators: 1: Number of words UnSpar counts, 2: Number of credits, 3: Credits of the team. */
				_n(
					'UnSpar counts %1$s words: <strong>%2$s credit</strong> of your %3$s.',
					'UnSpar counts %1$s words: <strong>%2$s credits</strong> of your %3$s.',
					cost,
					'sitechorus'
				),
				formatNumber( words ),
				formatNumber( cost ),
				formatNumber( estimate.available )
			);
		} else {
			lead = sprintf(
				/* translators: 1: Number of words UnSpar counts, 2: Number of credits. */
				_n(
					'UnSpar counts %1$s words: <strong>%2$s credit</strong>.',
					'UnSpar counts %1$s words: <strong>%2$s credits</strong>.',
					cost,
					'sitechorus'
				),
				formatNumber( words ),
				formatNumber( cost )
			);
		}
		parts.unshift( lead );
	}
	parts.push(
		estimate.quality === 'standard'
			? __( 'Standard quality (with a review pass).', 'sitechorus' )
			: __( 'Economy quality (one pass).', 'sitechorus' )
	);
	// Translating again: what happens to the parts edited by hand, which the estimate counts.
	const hand = handEditsSentence( estimate );
	if ( hand ) {
		parts.push( hand );
	}
	// Texts UnSpar sent for an earlier run with the same notes, which cost nothing.
	if ( estimate.reused && estimate.reused.sentence ) {
		parts.push( estimate.reused.sentence );
	}
	return { plain, marked: parts.join( ' ' ) };
}

/**
 * The callout of a price that changed since the last estimate, from the
 * estimate's `price_change`. A change the person just made (the quality)
 * needs no explanation.
 *
 * @param {Object|null} estimate Estimate.
 * @return {Object|null} Problem.
 */
export function priceChangeProblem( estimate ) {
	const change = estimate && estimate.price_change;
	if ( ! change || ! change.sentence || change.reason === 'quality' ) {
		return null;
	}
	return { tone: 'warn', message: change.sentence };
}

/**
 * The buttons of a free first run (`ux.md` 7.3): "Translate 6 pages for
 * free", and "Buy 3 credits and translate all 12" when credits are
 * missing and can be bought; for two posts "Buy 1 credit and translate
 * both". The free part is counted in the words of its content type, as
 * every count of what was selected (`TranslatePage::free_run_labels()`).
 *
 * @param {Object|null} estimate Estimate.
 * @return {{primary: string, secondary: string|null}|null} Labels, null without a free run.
 */
export function freeRunLabels( estimate ) {
	const run = estimate && estimate.free_run;
	if ( ! run || ! run.estimate || ! run.estimate.id ) {
		return null;
	}
	const items = run.items || 0;
	const total = run.total || 0;
	const missing = estimate.credits_missing || 0;
	let secondary = null;
	if ( missing > 0 && estimate.purchase_url ) {
		secondary =
			total === 2
				? sprintf(
						/* translators: %s: Number of credits. */
						_n(
							'Buy %s credit and translate both',
							'Buy %s credits and translate both',
							missing,
							'sitechorus'
						),
						formatNumber( missing )
					)
				: sprintf(
						/* translators: 1: Number of credits, 2: Number of pages and posts. */
						_n(
							'Buy %1$s credit and translate all %2$s',
							'Buy %1$s credits and translate all %2$s',
							missing,
							'sitechorus'
						),
						formatNumber( missing ),
						formatNumber( total )
					);
	}
	return {
		primary: sprintf(
			/* translators: %s: What is translated, such as "1 post" or "6 pages". */
			__( 'Translate %s for free', 'sitechorus' ),
			workPhrase( items, { posts: items, ...run.estimate } )
		),
		secondary,
	};
}

/**
 * The credits a purchase must reach before the run can start: the whole
 * run's cost, else what the team has plus what is missing.
 *
 * @param {Object} estimate Estimate.
 * @return {number|null} Credits, null when the estimate does not say.
 */
export function creditsNeeded( estimate ) {
	if ( typeof estimate.cost === 'number' ) {
		return estimate.cost;
	}
	return typeof estimate.available === 'number' &&
		typeof estimate.credits_missing === 'number'
		? estimate.available + estimate.credits_missing
		: null;
}

/**
 * Whether a balance from `GET /sources/unspar/balance` covers a run.
 *
 * @param {Object}      balance `credits`.
 * @param {number|null} needed  Credits the run needs.
 * @return {boolean} Whether the run can start.
 */
export function balanceCovers( balance, needed ) {
	return (
		Boolean( balance ) &&
		typeof balance.credits === 'number' &&
		typeof needed === 'number' &&
		balance.credits >= needed
	);
}

/**
 * The callout of a purchase in the other tab (`ux.md` 7.4): waiting, the
 * credits that arrived (green), or the end of ten minutes of waiting.
 *
 * @param {Object|null} purchase `status` (`waiting`, `covered`, `stopped`) and `credits`.
 * @return {Object|null} Callout: `tone`, `message`, `check` (offer "Check again").
 */
export function purchaseCallout( purchase ) {
	if ( ! purchase ) {
		return null;
	}
	if ( purchase.status === 'covered' ) {
		return {
			tone: 'ok',
			message: sprintf(
				/* translators: %s: Number of credits. */
				_n(
					'%s credit is on your team.',
					'%s credits are on your team.',
					purchase.credits || 0,
					'sitechorus'
				),
				formatNumber( purchase.credits || 0 )
			),
		};
	}
	if ( purchase.status === 'stopped' ) {
		return {
			tone: 'info',
			message: __(
				'No purchase arrived in ten minutes. Check again once you have bought credits.',
				'sitechorus'
			),
			check: true,
		};
	}
	return {
		tone: 'info',
		message: __(
			'Waiting for your purchase in the other tab. This updates by itself.',
			'sitechorus'
		),
		check: true,
	};
}

/**
 * The `return` of `POST /sources/unspar/connect`: the screen the dialog
 * was opened from (another screen comes back to Translations, which opens
 * the dialog too), the selection and the options to reopen it with.
 *
 * @param {Object} config  The page's configuration: `screen`, `postId`, `filter`.
 * @param {Object} request The dialog's request.
 * @param {Object} options `editions`, `status`, `quality`, `source`, `title`.
 * @return {Object} Return.
 */
export function connectReturn( config, request, options ) {
	const screen = RETURN_SCREENS.includes( config.screen )
		? config.screen
		: 'translations';
	const back = { screen, selection: request.selection, options };
	if ( screen === 'editor' && config.postId > 0 ) {
		back.post_id = config.postId;
	}
	if (
		screen === 'translations' &&
		config.filter &&
		Object.keys( config.filter ).length
	) {
		back.filter = config.filter;
	}
	return back;
}

/**
 * The options the dialog reopens with after connecting, without the
 * empty ones.
 *
 * @param {Object}  request       The dialog's request.
 * @param {string}  status        Publish behaviour of new translations, or empty.
 * @param {string}  quality       UnSpar's quality.
 * @param {boolean} again         Whether "Translate again" is ticked.
 * @param {boolean} includeEdited Whether "Also translate parts edited by hand again" is ticked.
 * @return {Object} Options.
 */
export function resumeOptions(
	request,
	status,
	quality,
	again = false,
	includeEdited = false
) {
	const options = {
		editions: request.editions || [],
		source: UNSPAR,
		quality,
	};
	if ( status ) {
		options.status = status;
	}
	if ( again ) {
		options.again = true;
		options.include_edited = Boolean( includeEdited );
	}
	if ( request.title ) {
		options.title = request.title;
	}
	return options;
}

/**
 * The request of a dialog that reopens after connecting UnSpar, from the
 * configuration's `resume`, with UnSpar chosen; null when there is none.
 *
 * @param {Object} config The page's configuration.
 * @return {Object|null} Request.
 */
export function resumeRequest( config ) {
	const resume = config && config.resume;
	if ( ! resume || ! resume.selection ) {
		return null;
	}
	const options = resume.options || {};
	const request = {
		selection: resume.selection,
		editions: resume.editions || [],
		source: UNSPAR,
		options: {
			status: [ 'publish', 'draft' ].includes( options.status )
				? options.status
				: '',
			quality: [ 'economy', 'standard' ].includes( options.quality )
				? options.quality
				: '',
		},
	};
	if ( typeof options.title === 'string' && options.title ) {
		request.title = options.title;
	}
	if ( options.again === true ) {
		request.again = true;
		request.include_edited = options.include_edited === true;
	}
	if ( resume.counts ) {
		request.counts = resume.counts;
	}
	if ( resume.cancelled ) {
		request.cancelled = true;
	}
	return request;
}

/**
 * The callout of a dialog reopened after the person cancelled on
 * UnSpar's consent page (`ux.md` 7.7).
 *
 * @return {Object} Problem.
 */
export function cancelledProblem() {
	return {
		tone: 'info',
		message: __(
			'You cancelled in UnSpar. Nothing was connected.',
			'sitechorus'
		),
	};
}

/**
 * Whether a confirmed estimate may still start the run: it is not past
 * its expiry. An estimate without one is left to the server to judge.
 *
 * @param {Object|null} estimate Estimate.
 * @param {number}      now      Time in milliseconds.
 * @return {boolean} Whether it is still valid.
 */
export function estimateStillValid( estimate, now ) {
	if ( ! estimate || ! estimate.id ) {
		return false;
	}
	const expires = estimate.expires_at
		? Date.parse( estimate.expires_at )
		: NaN;
	return Number.isNaN( expires ) || expires > now;
}

/**
 * The selection with the originals a filter left out because they are not
 * published taken in again ("Include"), or as it is.
 *
 * @param {Object}  selection The request's selection.
 * @param {boolean} include   Whether to include them.
 * @return {Object} Selection.
 */
export function withUnpublished( selection, include ) {
	if ( ! include || ! selection || ! selection.filter ) {
		return selection;
	}
	return { filter: { ...selection.filter, include_unpublished: true } };
}

/**
 * The line under the selection when a filter left out originals that are
 * not published: "1 unpublished item left out." Empty when none were.
 *
 * @param {Object|null} estimate Estimate.
 * @return {string} Sentence.
 */
export function leftOutSentence( estimate ) {
	const count = estimate ? Number( estimate.unpublished_left_out || 0 ) : 0;
	if ( count < 1 ) {
		return '';
	}
	return sprintf(
		/* translators: %s: Number of items. */
		_n(
			'%s unpublished item left out.',
			'%s unpublished items left out.',
			count,
			'sitechorus'
		),
		formatNumber( count )
	);
}

/**
 * "1 adapted version is left to you.", under the selection when it holds
 * adapted versions with changes, which no run writes. Empty when it holds
 * none.
 *
 * @param {Object|null} estimate Estimate.
 * @return {string} Sentence.
 */
export function adaptedSentence( estimate ) {
	const count = estimate ? Number( estimate.adapted_left_out || 0 ) : 0;
	if ( count < 1 ) {
		return '';
	}
	return sprintf(
		/* translators: %s: Number of adapted versions. */
		_n(
			'%s adapted version is left to you.',
			'%s adapted versions are left to you.',
			count,
			'sitechorus'
		),
		formatNumber( count )
	);
}

/**
 * Whether translations made from another translation are the only reason
 * that a run has nothing to do: their sentence then says it all.
 *
 * @param {Object|null} estimate Estimate.
 * @return {boolean} Whether every selected item is one.
 */
export function onlyIndirect( estimate ) {
	const left = estimate && estimate.indirect_left_out;
	return Boolean(
		left &&
		estimate.items &&
		( left.selected || left.count ) === estimate.items.total
	);
}

/**
 * The two shares of a run's bar, in per cent of all its items: what worked
 * and what failed, so a run with 1 of 2 items failed is half accent and
 * half red, never all red. `failed` is empty when nothing failed.
 *
 * @param {Object} progress The run's `runProgress()`: `done` (the failed ones included), `total` and `failed`.
 * @return {{worked: string, failed: string}} Widths, such as "50%".
 */
export function progressShares( progress ) {
	const total = progress.total || 0;
	const done = Math.min( progress.done || 0, total );
	const failed = Math.min( progress.failed || 0, done );
	const share = ( count ) =>
		total ? `${ Math.round( ( 100 * count ) / total ) }%` : '0%';
	return {
		worked: share( done - failed ),
		failed: failed > 0 ? share( failed ) : '',
	};
}

/**
 * How far a finished or running run got: the run's own `summary` ("1 of 2
 * done, 1 failed."), or the count when an older site sent none.
 *
 * @param {Object} job The run.
 * @return {string} Sentence.
 */
export function runSummary( job ) {
	if ( job && job.summary ) {
		return job.summary;
	}
	const progress = runProgress( job );
	return sprintf(
		/* translators: 1: Items done, 2: Items. */
		__( '%1$s of %2$s done.', 'sitechorus' ),
		formatNumber( progress.done ),
		formatNumber( progress.total )
	);
}

/**
 * The request that retries the failed items of a run in the dialog, with
 * the run's source, publish choice and quality.
 *
 * @param {Object} job The run.
 * @return {Object} Request.
 */
export function retryRequest( job ) {
	const estimate = job.estimate || {};
	return {
		selection: { job_items_failed_of: job.id },
		editions: job.editions || [],
		source: job.source || '',
		options: {
			status: job.creation_status || '',
			quality: estimate.quality || '',
		},
	};
}
