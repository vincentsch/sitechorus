/**
 * What the Translations panel of the block editor decides without drawing
 * anything: the state and chip of each language, why a market does not show
 * the post, the row's action and links,
 * where a link to a version or an equivalent leads,
 * the Translate dialog's request, the pages that can be linked, what the
 * post can become among its versions, the languages an equivalent counts
 * in, the sentences of the pre-publish check and the sentence of a
 * refusal. Kept apart from the components so the tests can check each rule
 * directly.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../number';
import { languageList } from '../translate/logic';

export const API = '/sitechorus/v1';

// How often the panel asks again while a run translates one of the languages.
export const POLL_MS = 5000;

// How long the first load may take before the panel shows a spinner.
export const SPINNER_DELAY_MS = 300;

// How long the link search waits after the last key press.
export const SEARCH_DELAY_MS = 300;

// Statuses of a translation SiteChorus keeps up with the original.
const TRACKED = [ 'up_to_date', 'outdated', 'draft' ];

// States of a language the post has neither a version nor a market page in,
// where the language switcher leads to an equivalent.
const NOTHING_THERE = [
	'missing',
	'left_untranslated',
	'not_in_market',
	'market_only',
];

// Refusals that mean the login ended.
const LOGIN_EXPIRED = [ 'rest_cookie_invalid_nonce', 'rest_not_logged_in' ];

/**
 * An address from a template of the configuration, with `{id}` and
 * `{edition}` filled in.
 *
 * @param {string} template Address with placeholders.
 * @param {Object} values   Values by placeholder name.
 * @return {string} Address.
 */
export function fillUrl( template, values ) {
	return String( template || '' ).replace( /\{(\w+)\}/g, ( match, name ) =>
		name in values ? encodeURIComponent( values[ name ] ) : match
	);
}

/**
 * Where a link to a version of the post, to an equivalent or to the page
 * that has the post's address in a market leads: its edit screen, unless
 * the person may not edit it (`editable: false`), which that screen would
 * refuse; then its public address, or null for plain text when it has
 * none. An entry without `editable`, from an older answer, keeps its edit
 * screen.
 *
 * @param {Object}      entry   An entry of `members` or `equivalents`, or a `taken_by` (`id`, `editable`).
 * @param {string|null} address Its public address, if any.
 * @param {Object}      urls    Addresses of the configuration (`edit`).
 * @return {string|null} Address, or null for plain text.
 */
export function addressOf( entry, address, urls ) {
	if ( entry.editable === false ) {
		return address || null;
	}
	return fillUrl( urls.edit, { id: entry.id } );
}

/**
 * The entry of `members` of a post, by its ID, such as the original's in
 * a translation's view; only the ID when none has it.
 *
 * @param {Object} detail The post.
 * @param {number} id     Post ID.
 * @return {Object} Entry.
 */
export function memberById( detail, id ) {
	return (
		Object.values( detail.members || {} ).find(
			( entry ) => entry.id === id
		) || { id }
	);
}

/**
 * A language of the site by ID; unknown IDs get their ID as name.
 *
 * @param {Object} config Configuration (`editions`).
 * @param {string} id     Language ID.
 * @return {Object} Language.
 */
export function editionOf( config, id ) {
	return (
		( config.editions || [] ).find( ( edition ) => edition.id === id ) || {
			id,
			name: id,
			language: id,
			direction: 'ltr',
			live: true,
			main: false,
			rule: 'flag_only',
		}
	);
}

/**
 * Whether a post is linked to translations.
 *
 * @param {Object} detail The post as `GET /content/post/{id}` answers.
 * @return {boolean} Whether it is linked.
 */
export function isLinked( detail ) {
	return Boolean( detail && detail.group && detail.role );
}

/**
 * Whether a role is a version made from another post: a translation, or
 * an adapted version, whose text differs on purpose.
 *
 * @param {string|null} role Role.
 * @return {boolean} Whether it is.
 */
export function isVersion( role ) {
	return role === 'translation' || role === 'adaptation';
}

/**
 * The role that stands next to a version's status: "Adapted version", or
 * nothing for any other.
 *
 * @param {string|null} role Role.
 * @return {string} The role's name, or an empty text.
 */
export function roleName( role ) {
	return role === 'adaptation' ? __( 'Adapted version', 'sitechorus' ) : '';
}

/**
 * The ID of the original the post's translations are made from: the
 * member in the original role, else the post itself.
 *
 * @param {Object} detail The post.
 * @return {number} Post ID.
 */
export function originalIdOf( detail ) {
	const members = Object.values( detail.members || {} );
	const original = members.find( ( member ) => member.role === 'original' );
	if ( original && original.id ) {
		return original.id;
	}
	return isVersion( detail.role ) && detail.source_id
		? detail.source_id
		: detail.id;
}

/**
 * The state of one language of the post, in the words of the chips:
 * `original`, `translating`, `decision`, `missing`, `left_untranslated`
 * (no version there, on purpose), `market_page` (shown there at the
 * language's own address), `not_in_market` (that market does not show it,
 * see `marketReason`), `market_only` (the post is kept only in its
 * own language), `draft`, `up_to_date`, `outdated` or `unknown_baseline`.
 * A run at work comes first, then a part that needs a decision, then the
 * status.
 *
 * @param {Object|undefined} member The language's entry in `members`.
 * @return {string} State.
 */
export function memberState( member ) {
	if ( ! member ) {
		return 'missing';
	}
	if ( member.role === 'original' ) {
		return 'original';
	}
	if ( member.translating ) {
		return 'translating';
	}
	if ( member.conflicts > 0 ) {
		return 'decision';
	}
	if ( member.status === 'left_untranslated' ) {
		if ( member.left_untranslated_by === 'market' ) {
			return 'not_in_market';
		}
		if ( member.left_untranslated_by === 'market_only' ) {
			return 'market_only';
		}
	}
	return member.status || 'missing';
}

/**
 * The chip of a state (`ux.md` 2.5).
 *
 * @param {string}      state        State from memberState(), or a read-only row's status.
 * @param {number|null} changedParts Changed parts of an outdated translation, when known.
 * @param {string}      original     Name of the original's language, for an item left in it on purpose or kept only there.
 * @return {{label: string, tone: string, dashed: boolean, busy: boolean}} Chip.
 */
export function chipOf( state, changedParts = null, original = '' ) {
	const chip = ( label, tone, more = {} ) => ( {
		label,
		tone,
		dashed: false,
		busy: false,
		...more,
	} );
	switch ( state ) {
		case 'original':
			return chip( __( 'Original', 'sitechorus' ), 'muted' );
		case 'translating':
			return chip( __( 'Translating', 'sitechorus' ), 'info', {
				busy: true,
			} );
		case 'decision':
			return chip( __( 'Needs a decision', 'sitechorus' ), 'bad' );
		case 'draft':
			return chip( __( 'Draft', 'sitechorus' ), 'info' );
		case 'up_to_date':
			return chip( __( 'Up to date', 'sitechorus' ), 'ok' );
		case 'outdated':
			return chip(
				changedParts > 0
					? sprintf(
							/* translators: %s: Number of changed parts. */
							_n(
								'Outdated · %s part',
								'Outdated · %s parts',
								changedParts,
								'sitechorus'
							),
							formatNumber( changedParts )
						)
					: __( 'Outdated', 'sitechorus' ),
				'warn'
			);
		case 'unknown_baseline':
			return chip( __( 'Not checked yet', 'sitechorus' ), 'idle', {
				dashed: true,
			} );
		case 'left_untranslated':
			return chip(
				original
					? sprintf(
							/* translators: %s: Language name, such as "English". */
							__( 'Left in %s on purpose', 'sitechorus' ),
							original
						)
					: __( 'Left untranslated', 'sitechorus' ),
				'idle',
				{ dashed: true }
			);
		case 'market_page':
			return chip( __( 'Market page', 'sitechorus' ), 'info' );
		case 'not_in_market':
			return chip( __( 'Not in this market', 'sitechorus' ), 'idle', {
				dashed: true,
			} );
		case 'market_only':
			return chip(
				original
					? sprintf(
							/* translators: %s: Language name, such as "German (Austria)". */
							__( 'Only in %s', 'sitechorus' ),
							original
						)
					: __( 'Left untranslated', 'sitechorus' ),
				'idle',
				{ dashed: true }
			);
		default:
			return chip( __( 'Missing', 'sitechorus' ), 'idle' );
	}
}

/**
 * The page that has the post's address in a market, as sentences name it:
 * its title in quotes, or "post 12" without one.
 *
 * @param {Object} holder The entry's `taken_by`.
 * @return {string} Name.
 */
function holderName( holder ) {
	return holder.title
		? /* translators: %s: Title of a page or post. */
			sprintf( __( '"%s"', 'sitechorus' ), holder.title )
		: /* translators: %d: Post ID. */
			sprintf( __( 'post %d', 'sitechorus' ), holder.id );
}

/**
 * Why a market does not show the post, for the line under its chip
 * (`ux.md` 2.5), or an empty text for any other state.
 *
 * @param {Object} member   The language's entry in `members`.
 * @param {string} kind     The post type as WordPress names it, in plural, such as "Posts".
 * @param {Object} language The market language (`name`).
 * @return {string} Sentence.
 */
export function marketReason( member, kind, language ) {
	switch ( member.market_reason ) {
		case 'type':
			return sprintf(
				/* translators: %s: Kind of content as WordPress names it, in plural, such as "Posts" or "Tags". */
				__( '%s are not chosen for market pages.', 'sitechorus' ),
				kind
			);
		case 'left_out':
			return sprintf(
				/* translators: %s: Language name, such as "German (Austria)". */
				__( 'Left out of %s.', 'sitechorus' ),
				language.name
			);
		case 'address':
			return member.taken_by
				? sprintf(
						/* translators: 1: Title in quotes of the page or term that has the address, such as ""Contact"", 2: Language name, such as "German (Austria)". */
						__( '%1$s has this address in %2$s.', 'sitechorus' ),
						holderName( member.taken_by ),
						language.name
					)
				: sprintf(
						/* translators: %s: Language name, such as "German (Austria)". */
						__(
							'Another page has this address in %s.',
							'sitechorus'
						),
						language.name
					);
		default:
			return '';
	}
}

/**
 * "Leave out of German (Austria)" or "Show in German (Austria)".
 *
 * @param {Object}  language The market language (`id`, `name`).
 * @param {boolean} shown    Whether the page is to be shown there.
 * @return {{market: {edition: string, shown: boolean}, label: string, hint: string}} The action.
 */
export function marketAction( language, shown ) {
	return {
		market: { edition: language.id, shown },
		label: shown
			? sprintf(
					/* translators: %s: Language name, such as "German (Austria)". */
					__( 'Show in %s', 'sitechorus' ),
					language.name
				)
			: sprintf(
					/* translators: %s: Language name, such as "German (Austria)". */
					__( 'Leave out of %s', 'sitechorus' ),
					language.name
				),
		hint: '',
	};
}

/**
 * "Adapt…": makes a version of the post for a market whose text differs on
 * purpose.
 *
 * @param {Object} language The market language (`id`, `name`).
 * @return {{adapt: string, label: string, hint: string}} The action.
 */
export function adaptAction( language ) {
	return {
		adapt: language.id,
		label: __( 'Adapt…', 'sitechorus' ),
		/* translators: %s: Language name, such as "German (Austria)". */
		hint: sprintf( __( 'for %s', 'sitechorus' ), language.name ),
	};
}

/**
 * The action and the secondary links of one language's row. Each carries
 * screen-reader text that names the language. A version the person may not
 * edit opens at its public address, or is plain text without one
 * (`addressOf()`).
 *
 * @param {string} state    State from memberState().
 * @param {Object} member   The language's entry in `members`.
 * @param {Object} context  `edition` (the row's language), `originalId` and `urls`.
 * @param {Object} language The row's language (`id`, `name`, and `market`: whether it has market details, so a page can be adapted for it).
 * @return {{action: Object|null, links: Object[], note: (string|undefined)}} `action` is `{ translate: true, label, hint }` (with `update: true` for a version that exists), `{ url, label, hint }` (plain text when `url` is null) or `{ market: { edition, shown }, label, hint }`, and so is a link, which can also be `{ adapt: edition, label, hint }`; `note` says that an automatic update is queued.
 */
export function rowActions( state, member, context, language ) {
	const { edition, originalId, urls } = context;
	const name = language.name;
	const market = { ...language, id: language.id || edition };
	const adapt = language.market ? [ adaptAction( market ) ] : [];
	const compare = {
		url: fillUrl( urls.compare, { id: originalId, edition } ),
		label: __( 'Side by side', 'sitechorus' ),
		/* translators: %s: Language name. */
		hint: sprintf( __( 'for %s', 'sitechorus' ), name ),
	};
	const changes = {
		url: fillUrl( urls.changes, { id: originalId, edition } ),
		label: __( 'What changed', 'sitechorus' ),
		/* translators: %s: Language name. */
		hint: sprintf( __( 'in %s', 'sitechorus' ), name ),
	};
	const edit = ( label, hint ) => ( {
		url: addressOf( member, member.view, urls ),
		label,
		hint,
	} );

	switch ( state ) {
		// Shown there at the language's own address: the page as visitors see it, and the way to leave it out.
		case 'market_page':
			return {
				action: member.url
					? {
							url: member.url,
							label: __( 'View', 'sitechorus' ),
							/* translators: %s: Language name. */
							hint: sprintf( __( 'in %s', 'sitechorus' ), name ),
						}
					: null,
				links: [ ...adapt, marketAction( market, false ) ],
			};
		// Left out by its mark: showing it again is the way back. Another page has its address: that page is, named by the line above, in its editor or, for a person who may not edit it, at its own address. Otherwise translating it gives it a version of its own, or its kind is chosen for market pages.
		case 'not_in_market': {
			if ( member.market_reason === 'left_out' ) {
				return { action: marketAction( market, true ), links: adapt };
			}
			const holder = member.taken_by
				? addressOf( member.taken_by, member.taken_by.view, urls )
				: null;
			if ( holder ) {
				return {
					action: {
						url: holder,
						label: __( 'Open', 'sitechorus' ),
						hint: holderName( member.taken_by ),
					},
					links: adapt,
				};
			}
			return {
				action: {
					translate: true,
					label: __( 'Translate…', 'sitechorus' ),
					/* translators: %s: Language name. */
					hint: sprintf( __( 'into %s', 'sitechorus' ), name ),
				},
				links: [
					...( member.market_reason === 'type' && urls.marketPages
						? [
								{
									url: urls.marketPages,
									label: __(
										'Choose market pages',
										'sitechorus'
									),
									hint: '',
								},
							]
						: [] ),
					...adapt,
				],
			};
		}
		// Left untranslated on purpose, or kept only in its own language: translating it is still a choice, and ends that.
		case 'missing':
		case 'left_untranslated':
		case 'market_only':
			return {
				action: {
					translate: true,
					label: __( 'Translate…', 'sitechorus' ),
					/* translators: %s: Language name. */
					hint: sprintf( __( 'into %s', 'sitechorus' ), name ),
				},
				links: state === 'missing' ? adapt : [],
			};
		case 'draft':
			return {
				action: edit(
					__( 'Open draft', 'sitechorus' ),
					/* translators: %s: Language name. */
					sprintf( __( 'in %s', 'sitechorus' ), name )
				),
				links: [],
			};
		case 'up_to_date': {
			const open = edit(
				__( 'Open', 'sitechorus' ),
				/* translators: %s: Language name. */
				sprintf( __( 'the %s version', 'sitechorus' ), name )
			);
			return {
				action: open,
				links: [
					compare,
					// A version the person may not edit already opens at its page.
					...( member.view && open.url !== member.view
						? [
								{
									url: member.view,
									label: __( 'View page', 'sitechorus' ),
									hint: sprintf(
										/* translators: %s: Language name. */
										__( 'in %s', 'sitechorus' ),
										name
									),
								},
							]
						: [] ),
				],
			};
		}
		case 'outdated':
			// Runs leave an adapted version to the person, so there is no update to start.
			if ( member.role === 'adaptation' ) {
				return {
					action: changes,
					links: [
						edit(
							__( 'Open', 'sitechorus' ),
							sprintf(
								/* translators: %s: Language name. */
								__( 'the %s version', 'sitechorus' ),
								name
							)
						),
						compare,
					],
				};
			}
			// An automatic update is queued: it comes by itself, and updating now stays possible.
			if ( member.auto_update_queued ) {
				return {
					action: {
						translate: true,
						update: true,
						label: __( 'Update now…', 'sitechorus' ),
						hint: sprintf(
							/* translators: %s: Language name. */
							__( 'the %s version', 'sitechorus' ),
							name
						),
					},
					links: [ changes, compare ],
					note: __(
						'Updates by itself in a few minutes',
						'sitechorus'
					),
				};
			}
			return {
				action: {
					translate: true,
					update: true,
					label: __( 'Update…', 'sitechorus' ),
					/* translators: %s: Language name. */
					hint: sprintf( __( 'the %s version', 'sitechorus' ), name ),
				},
				links: [ changes, compare ],
			};
		case 'decision':
			return {
				action: {
					...compare,
					label: __( 'Resolve', 'sitechorus' ),
					/* translators: %s: Language name. */
					hint: sprintf( __( 'in %s', 'sitechorus' ), name ),
				},
				links: [],
			};
		case 'unknown_baseline':
			return { action: compare, links: [] };
		default:
			// Translating and the original: nothing to do here.
			return { action: null, links: [] };
	}
}

/**
 * The request the Translate dialog opens with, for the original of the
 * post and the given languages.
 *
 * @param {number}   originalId Original post ID.
 * @param {string[]} editions   Target languages.
 * @param {string}   title      The original's title.
 * @return {Object} Request.
 */
export function translateRequest( originalId, editions, title ) {
	return {
		selection: { objects: [ { kind: 'post', id: originalId } ] },
		editions,
		title: title || '',
		from: 'editor',
	};
}

/**
 * The other languages of the site, in display order, each with its
 * member and state.
 *
 * @param {Object} detail The post.
 * @param {Object} config Configuration.
 * @return {Object[]} Rows: `edition` (the language), `member`, `state` and `original` (the post's own language name).
 */
export function otherRows( detail, config ) {
	// The post's own language: an item left untranslated stays in it.
	const own = ( config.editions || [] ).find(
		( edition ) => edition.id === detail.edition
	);
	const ownName = own ? own.name : '';
	return ( config.editions || [] )
		.filter( ( edition ) => edition.id !== detail.edition )
		.map( ( edition ) => {
			const member = ( detail.members || {} )[ edition.id ] || {
				id: null,
				role: null,
				status: 'missing',
			};
			return {
				edition,
				member,
				state: memberState( member ),
				original: ownName,
			};
		} );
}

/**
 * The languages an equivalent counts in, each with the page that stands
 * for the post there: those where the post has neither a version nor a
 * market page, because the language switcher leads to these first.
 *
 * @param {Object} detail The post (`equivalents` by language: `id`, `title`, `status`, `url`).
 * @param {Object} config Configuration.
 * @return {Object[]} Rows: `edition` (the language) and `equivalent`, null when none is set.
 */
export function equivalentRows( detail, config ) {
	return otherRows( detail, config )
		.filter( ( row ) => NOTHING_THERE.includes( row.state ) )
		.map( ( { edition } ) => ( {
			edition,
			equivalent: ( detail.equivalents || {} )[ edition.id ] || null,
		} ) );
}

/**
 * What "More" can make of the post among its versions, on a site with a
 * market: a version made from another post is a translation or an adapted
 * version, and a post without versions can be kept only in its own
 * language.
 *
 * @param {Object} detail The post.
 * @param {Object} config Configuration (`hasMarkets`).
 * @return {{role: string|null, label: string}|null} The role to ask for, null in it to end "only in"; null when nothing can be changed.
 */
export function roleAction( detail, config ) {
	if ( ! config.hasMarkets ) {
		return null;
	}
	if ( isLinked( detail ) ) {
		if ( ! isVersion( detail.role ) || ! detail.source_id ) {
			return null;
		}
		return detail.role === 'adaptation'
			? {
					role: 'translation',
					label: __( 'Make it a translation', 'sitechorus' ),
				}
			: {
					role: 'adaptation',
					label: __( 'Make it an adapted version', 'sitechorus' ),
				};
	}
	return detail.role === 'market_only'
		? {
				role: null,
				label: __( 'Allow other languages again', 'sitechorus' ),
			}
		: {
				role: 'market_only',
				label: sprintf(
					/* translators: %s: Language name, such as "German (Austria)". */
					__( 'Keep only in %s', 'sitechorus' ),
					editionOf( config, detail.edition ).name
				),
			};
}

/**
 * The search results that can be linked to the post: pages in another
 * language that are not linked yet, or whose translations have no page in
 * the post's language (missing, left untranslated, or shown there as a
 * market page).
 *
 * @param {Object[]} items       Items of `GET /content`.
 * @param {string}   postEdition The post's language.
 * @param {number}   postId      The post's ID.
 * @return {Object[]} Items to offer.
 */
export function linkCandidates( items, postEdition, postId ) {
	return ( items || [] ).filter( ( item ) => {
		if ( item.id === postId || item.edition === postEdition ) {
			return false;
		}
		if ( ! item.group ) {
			return true;
		}
		const own = ( item.translations || {} )[ postEdition ];
		return (
			Boolean( own ) &&
			[ 'missing', 'left_untranslated', 'market_page' ].includes(
				own.status
			)
		);
	} );
}

/**
 * Lists of items as one list, each item once (by ID), in their order.
 *
 * @param {Object[][]} lists Lists of items with an `id`.
 * @return {Object[]} Items.
 */
export function mergeById( lists ) {
	const seen = new Set();
	const merged = [];
	for ( const item of lists.flat() ) {
		if ( ! seen.has( item.id ) ) {
			seen.add( item.id );
			merged.push( item );
		}
	}
	return merged;
}

/**
 * Upper-cases the first letter of a sentence.
 *
 * @param {string} text Text.
 * @return {string} Text.
 */
function upperFirst( text ) {
	return text.charAt( 0 ).toLocaleUpperCase() + text.slice( 1 );
}

/**
 * The source that updates a translation by itself, or null: the source in
 * its origin (`machine:<source>`, which hand edits never change), when
 * that source has automatic updates on and the language's rule is not
 * "Only mark as outdated". The same rule as the server's automatic
 * updates (`Jobs\AutoUpdates::updating_source()`), so the sentence and
 * what happens cannot drift apart.
 *
 * @param {Object}   edition     The language (`rule`).
 * @param {Object}   member      The translation (`origin`).
 * @param {string[]} autoUpdates Sources with automatic updates on.
 * @return {string|null} Source ID.
 */
export function updatingSource( edition, member, autoUpdates ) {
	const origin = typeof member.origin === 'string' ? member.origin : '';
	if ( edition.rule === 'flag_only' || ! origin.startsWith( 'machine:' ) ) {
		return null;
	}
	const source = origin.slice( 'machine:'.length );
	return source && ( autoUpdates || [] ).includes( source ) ? source : null;
}

/**
 * The sentences of the pre-publish check (`ux.md` 5.8): which versions get
 * marked outdated, then what each language does about it. Empty unless
 * the post is an original with translations SiteChorus keeps up with.
 *
 * @param {Object|null} detail The post.
 * @param {Object}      config Configuration (`editions`, `sources`, `autoUpdates`).
 * @return {string[]} Sentences.
 */
export function prePublishSentences( detail, config ) {
	if ( ! detail || detail.role !== 'original' ) {
		return [];
	}
	const tracked = otherRows( detail, config ).filter( ( row ) =>
		TRACKED.includes( row.member.status )
	);
	if ( ! tracked.length ) {
		return [];
	}
	const names = tracked.map( ( row ) => row.edition.name );
	const marked = sprintf(
		/* translators: %s: Language names, such as "English and French". */
		_n(
			'The %s version is marked outdated when you publish this.',
			'The %s versions are marked outdated when you publish this.',
			names.length,
			'sitechorus'
		),
		languageList( names )
	);
	const clauses = [];
	const byHand = [];
	const adapted = [];
	tracked.forEach( ( { edition, member } ) => {
		// Nothing updates an adapted version but the person who looks after it.
		if ( member.role === 'adaptation' ) {
			adapted.push( edition.name );
			return;
		}
		const source = updatingSource( edition, member, config.autoUpdates );
		if ( ! source ) {
			byHand.push( edition.name );
			return;
		}
		const label = ( config.sources || {} )[ source ] || source;
		clauses.push(
			edition.rule === 'draft'
				? sprintf(
						/* translators: 1: Language name, 2: Translation source, such as "WordPress AI". */
						__(
							'%1$s updates itself with %2$s as a draft',
							'sitechorus'
						),
						edition.name,
						label
					)
				: sprintf(
						/* translators: 1: Language name, 2: Translation source, such as "WordPress AI". */
						__(
							'%1$s updates itself with %2$s and publishes',
							'sitechorus'
						),
						edition.name,
						label
					)
		);
	} );
	const sentences = [ marked ];
	if ( clauses.length ) {
		const joined = clauses.reduce( ( all, clause ) =>
			sprintf(
				/* translators: 1: What happens in the languages so far, 2: What happens in the next language. */
				__( '%1$s; %2$s', 'sitechorus' ),
				all,
				clause
			)
		);
		sentences.push(
			sprintf(
				/* translators: %s: A sentence without its full stop. */
				__( '%s.', 'sitechorus' ),
				upperFirst( joined )
			)
		);
	}
	if ( byHand.length ) {
		// The next step for the languages nothing updates, with the row's own button.
		sentences.push(
			sprintf(
				/* translators: %s: Language names, such as "English and French". */
				__(
					'Update %s afterwards with "Update…" in the Translations panel.',
					'sitechorus'
				),
				languageList( byHand )
			)
		);
	}
	if ( adapted.length ) {
		sentences.push(
			sprintf(
				/* translators: %s: Language names, such as "German (Austria)". "What changed" is a screen. */
				_n(
					'%s is an adapted version: check What changed afterwards.',
					'%s are adapted versions: check What changed afterwards.',
					adapted.length,
					'sitechorus'
				),
				languageList( adapted )
			)
		);
	}
	return sentences;
}

/**
 * Whether a refusal means the login ended.
 *
 * @param {Object} error The API's error.
 * @return {boolean} Whether to ask for a new login.
 */
export function loginExpired( error ) {
	return Boolean(
		error &&
		( LOGIN_EXPIRED.includes( error.code ) ||
			( error.data && error.data.status === 401 ) )
	);
}

/**
 * The sentence the panel shows for a refusal: the login sentence when the
 * login ended, else the given sentence, else the API's own.
 *
 * @param {Object} error    The API's error (`code`, `message`, `data`).
 * @param {string} sentence Sentence for this kind of refusal, if any.
 * @return {string} Sentence.
 */
export function problemSentence( error, sentence = '' ) {
	if ( loginExpired( error ) ) {
		return __(
			'Your login expired. Reload the page and log in again.',
			'sitechorus'
		);
	}
	return (
		sentence ||
		( error && error.message ) ||
		__( 'SiteChorus did not answer. Try again in a minute.', 'sitechorus' )
	);
}

export { languageList };
