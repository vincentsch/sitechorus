/**
 * The Translations panel of the block editor (`ux.md` 5.8): the post's
 * language, one row per other language with its chip and one action, link
 * and unlink, and "Translate all missing…"; on a site with a market also
 * adapted versions, keeping a post only in its own language, and
 * equivalents in other languages. The panel reads the post from
 * `GET /content/post/{id}` and reads it again after a save, while a run
 * translates one of its languages, and when the Translate dialog changed
 * something. People who may not translate see the rows the page printed,
 * without actions and without requests.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Modal,
	Notice,
	SearchControl,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { select, subscribe, useSelect } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { hasUnsavedChanges, leavingLink, saveBeforeLeaving } from './leave';
import {
	API,
	POLL_MS,
	SEARCH_DELAY_MS,
	SPINNER_DELAY_MS,
	addressOf,
	chipOf,
	editionOf,
	equivalentRows,
	fillUrl,
	isLinked,
	isVersion,
	linkCandidates,
	memberById,
	mergeById,
	memberState,
	originalIdOf,
	otherRows,
	loginExpired,
	marketReason,
	problemSentence,
	roleAction,
	roleName,
	rowActions,
	translateRequest,
} from './logic';

/**
 * The sentence of a first load that did not work.
 *
 * @return {string} Sentence.
 */
function loadSentence() {
	return __(
		'The translations could not be loaded. Reload the page.',
		'sitechorus'
	);
}

/**
 * Opens the Translate dialog, which the page loads next to the editor.
 *
 * @param {Object}      request The dialog's request.
 * @param {HTMLElement} opener  The button that opened it, which gets the focus back.
 */
function openTranslate( request, opener ) {
	const translate = window.sitechorus && window.sitechorus.translate;
	if ( translate && translate.open ) {
		translate.open( request, opener );
	}
}

/**
 * The post as the panel knows it, and when to read it again.
 *
 * @param {Object} config The page's configuration (`window.sitechorusEditorConfig`).
 * @return {Object} `readOnly`, `isNew`, `postId`, `postType`, `detail`, `failure`, `slow`, `reload()`.
 */
export function useTranslations( config ) {
	const readOnly = ! config.canTranslate;
	const editor = useSelect(
		( selectStore ) => {
			const store = selectStore( 'core/editor' );
			return {
				isNew:
					store.isEditedPostNew() ||
					store.getCurrentPostAttribute( 'status' ) === 'auto-draft',
				postId: config.postId || store.getCurrentPostId(),
				postType: config.postType || store.getCurrentPostType(),
			};
		},
		[ config.postId, config.postType ]
	);
	const { isNew, postId, postType } = editor;
	const active = ! readOnly && ! isNew && Boolean( postId );

	const [ detail, setDetail ] = useState( null );
	const [ failure, setFailure ] = useState( null );
	const [ slow, setSlow ] = useState( false );
	// Counts the answers, so polling waits for each one before the next.
	const [ answers, setAnswers ] = useState( 0 );
	const mounted = useRef( true );
	const latest = useRef( 0 );

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	// `quiet` reads again while a run works: a failed read keeps the rows
	// and the next one tries again, unless the login expired.
	const reload = useCallback(
		( quiet = false ) => {
			const request = ++latest.current;
			const current = () => mounted.current && request === latest.current;
			return apiFetch( { path: `${ API }/content/post/${ postId }` } )
				.then(
					( answer ) => {
						if ( current() ) {
							setDetail( answer );
							setFailure( null );
						}
					},
					( error ) => {
						if (
							current() &&
							( ! quiet || loginExpired( error ) )
						) {
							setFailure( error );
						}
					}
				)
				.then( () => {
					if ( current() ) {
						setAnswers( ( count ) => count + 1 );
					}
				} );
		},
		[ postId ]
	);

	// The first load, once the post is saved; a spinner only when it is slow.
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		const timer = window.setTimeout(
			() => mounted.current && setSlow( true ),
			SPINNER_DELAY_MS
		);
		reload().then( () => window.clearTimeout( timer ) );
		return () => window.clearTimeout( timer );
	}, [ active, reload ] );

	// While a run translates one of the languages, ask again every few seconds.
	const translating =
		Boolean( detail ) &&
		Object.values( detail.members || {} ).some(
			( member ) => member.translating
		);
	useEffect( () => {
		if ( ! active || ! translating ) {
			return undefined;
		}
		const timer = window.setTimeout( () => reload( true ), POLL_MS );
		return () => window.clearTimeout( timer );
	}, [ active, translating, answers, reload ] );

	// After a save (not an autosave) the chips change at once: saving an
	// original marks its translations outdated.
	useEffect( () => {
		if ( readOnly ) {
			return undefined;
		}
		let saving = false;
		let autosave = false;
		return subscribe( () => {
			const store = select( 'core/editor' );
			if ( store.isSavingPost() ) {
				autosave = ( saving && autosave ) || store.isAutosavingPost();
				saving = true;
				return;
			}
			if ( saving ) {
				saving = false;
				if (
					! autosave &&
					store.didPostSaveRequestSucceed() &&
					! store.isEditedPostNew()
				) {
					reload();
				}
			}
		}, 'core/editor' );
	}, [ readOnly, reload ] );

	// The Translate dialog says when it copied or started something.
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		const onTranslated = () => reload();
		document.addEventListener( 'sitechorus-translated', onTranslated );
		return () =>
			document.removeEventListener(
				'sitechorus-translated',
				onTranslated
			);
	}, [ active, reload ] );

	return {
		readOnly,
		isNew,
		postId,
		postType,
		detail,
		failure,
		slow,
		reload,
	};
}

/**
 * Text for screen readers after a visible label, naming the language.
 *
 * @param {Object} props      Props.
 * @param {string} props.text Text.
 * @return {Element|null} The text.
 */
function Hint( { text } ) {
	return text ? (
		<span className="screen-reader-text">{ ' ' + text }</span>
	) : null;
}

/**
 * A status chip (`ux.md` 2.5); the original's is muted text.
 *
 * @param {Object}      props              Props.
 * @param {string}      props.state        State from memberState().
 * @param {number|null} props.changedParts Changed parts of an outdated translation.
 * @param {string}      props.original     Name of the original's language, for an item left in it on purpose.
 * @return {Element} The chip.
 */
export function Chip( { state, changedParts = null, original = '' } ) {
	const chip = chipOf( state, changedParts, original );
	if ( chip.tone === 'muted' ) {
		return (
			<span className="sitechorus-editor-panel__muted">
				{ chip.label }
			</span>
		);
	}
	const classes = [ 'sc-chip', `sc-chip--${ chip.tone }` ];
	if ( chip.dashed ) {
		classes.push( 'sc-chip--dashed' );
	}
	if ( chip.busy ) {
		classes.push( 'sc-chip--busy' );
	}
	return (
		<span className={ classes.join( ' ' ) }>
			{ chip.busy && <span className="sc-spin" aria-hidden="true" /> }
			{ chip.label }
		</span>
	);
}

/**
 * "Adapted version" next to a status: a role, so muted text and no chip.
 *
 * @param {Object}      props      Props.
 * @param {string|null} props.role The version's role.
 * @return {Element|null} The role, or nothing for a translation.
 */
function Role( { role } ) {
	const name = roleName( role );
	return name ? (
		<span className="sitechorus-editor-panel__role">{ name }</span>
	) : null;
}

/**
 * The language name with a "Hidden" pill for a language visitors do not see.
 *
 * @param {Object} props         Props.
 * @param {Object} props.edition Language.
 * @return {Element} The name.
 */
function LanguageName( { edition } ) {
	return (
		<span className="sitechorus-editor-panel__name">
			{ edition.name }
			{ edition.live === false && (
				<span className="sitechorus-editor-panel__pill">
					{ __( 'Hidden', 'sitechorus' ) }
				</span>
			) }
		</span>
	);
}

/**
 * Why a market does not show the post, under its chip.
 *
 * @param {Object} props      Props.
 * @param {string} props.text Sentence; nothing is drawn for an empty one.
 * @return {Element|null} The line.
 */
function Reason( { text } ) {
	return text ? (
		<span className="sitechorus-editor-panel__reason">{ text }</span>
	) : null;
}

/**
 * One other language: name, chip, links and its one action.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.row         `edition`, `member`, `state`.
 * @param {Object}   props.context     `originalId`, `urls`, `typeName`.
 * @param {Function} props.onTranslate Opens the Translate dialog: ( editions, opener, whether it updates ).
 * @param {Function} props.onMarket    Leaves the page out of a market language or shows it there: ( edition, shown ).
 * @param {Function} props.onAdapt     Asks to make an adapted version: ( edition, event ).
 * @param {boolean}  props.busy        Whether a change of this row is under way.
 * @param {boolean}  props.focus       Whether the row's action takes the focus, after a change of this row.
 * @param {Function} props.onFocused   Called once the focus moved.
 * @return {Element} The row.
 */
function Row( {
	row,
	context,
	onTranslate,
	onMarket = () => {},
	onAdapt = () => {},
	busy = false,
	focus = false,
	onFocused = () => {},
} ) {
	const { edition, member, state, original } = row;
	const { action, links, note } = rowActions(
		state,
		member,
		{ ...context, edition: edition.id },
		edition
	);
	const item = useRef( null );

	// After "Leave out of …" or "Show in …" the row's new action takes the focus.
	useEffect( () => {
		if ( ! focus || ! item.current ) {
			return;
		}
		const target =
			item.current.querySelector(
				'.sitechorus-editor-panel__action a, .sitechorus-editor-panel__action button'
			) ||
			item.current.querySelector(
				'.sitechorus-editor-panel__meta a, .sitechorus-editor-panel__meta button'
			);
		if ( target ) {
			target.focus();
		}
		onFocused();
	}, [ focus, state ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const reason = marketReason( member, context.typeName, edition );
	const items = links.map( ( link ) => {
		if ( link.market ) {
			return (
				<Button
					key={ link.label }
					variant="link"
					onClick={ () =>
						onMarket( link.market.edition, link.market.shown )
					}
					disabled={ busy }
					accessibleWhenDisabled
					data-sitechorus-market={
						link.market.shown ? 'show' : 'leave'
					}
				>
					{ link.label }
				</Button>
			);
		}
		if ( link.adapt ) {
			return (
				<Button
					key={ link.label }
					variant="link"
					onClick={ ( event ) => onAdapt( link.adapt, event ) }
					aria-haspopup="dialog"
					data-sitechorus-adapt
				>
					{ link.label }
					<Hint text={ link.hint } />
				</Button>
			);
		}
		// A version the person may not edit and visitors cannot see yet.
		if ( ! link.url ) {
			return (
				<span key={ link.label }>
					{ link.label }
					<Hint text={ link.hint } />
				</span>
			);
		}
		return (
			<a key={ link.label } href={ link.url }>
				{ link.label }
				<Hint text={ link.hint } />
			</a>
		);
	} );

	return (
		<li
			className="sitechorus-editor-panel__row"
			data-edition={ edition.id }
			ref={ item }
		>
			<LanguageName edition={ edition } />
			<span className="sitechorus-editor-panel__meta">
				<Role role={ member.role } />
				<Chip
					state={ state }
					changedParts={ member.changed_parts }
					original={ original }
				/>
				{ ! reason && items }
			</span>
			<Reason text={ reason } />
			{ reason && items.length > 0 && (
				<span className="sitechorus-editor-panel__meta">{ items }</span>
			) }
			{ note && (
				<span
					className="sitechorus-editor-panel__note"
					data-sitechorus-auto-update-queued
				>
					{ note }
				</span>
			) }
			{ action && (
				<span className="sitechorus-editor-panel__action">
					{ action.market && (
						<Button
							variant="secondary"
							size="small"
							onClick={ () =>
								onMarket(
									action.market.edition,
									action.market.shown
								)
							}
							disabled={ busy }
							accessibleWhenDisabled
							data-sitechorus-market={
								action.market.shown ? 'show' : 'leave'
							}
						>
							{ action.label }
						</Button>
					) }
					{ ! action.market && action.translate && (
						<Button
							variant="secondary"
							size="small"
							onClick={ ( event ) =>
								onTranslate(
									[ edition.id ],
									event.currentTarget,
									Boolean( action.update )
								)
							}
						>
							{ action.label }
							<Hint text={ action.hint } />
						</Button>
					) }
					{ ! action.market && ! action.translate && action.url && (
						<Button
							variant="secondary"
							size="small"
							href={ action.url }
						>
							{ action.label }
							<Hint text={ action.hint } />
						</Button>
					) }
					{ ! action.market && ! action.translate && ! action.url && (
						<span className="sitechorus-editor-panel__muted">
							{ action.label }
							<Hint text={ action.hint } />
						</span>
					) }
				</span>
			) }
		</li>
	);
}

/**
 * "Change" for an unlinked post: a small language select with Save and
 * Cancel.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.config  Configuration.
 * @param {string}   props.edition The post's language.
 * @param {Function} props.onSave  Saves a language; resolves to whether it worked.
 * @return {Element} The control.
 */
function ChangeLanguage( { config, edition, onSave } ) {
	const [ open, setOpen ] = useState( false );
	const [ choice, setChoice ] = useState( edition );
	const [ busy, setBusy ] = useState( false );
	const box = useRef( null );
	const opener = useRef( null );
	const returnFocus = useRef( false );

	// Opening moves the focus to the select; closing gives it back to "Change".
	useEffect( () => {
		if ( open && box.current ) {
			const field = box.current.querySelector( 'select' );
			if ( field ) {
				field.focus();
			}
		} else if ( ! open && returnFocus.current && opener.current ) {
			returnFocus.current = false;
			opener.current.focus();
		}
	}, [ open ] );

	const close = () => {
		returnFocus.current = true;
		setOpen( false );
	};
	const save = () => {
		if ( choice === edition ) {
			close();
			return;
		}
		setBusy( true );
		onSave( choice ).then( ( saved ) => {
			setBusy( false );
			if ( saved ) {
				close();
			}
		} );
	};

	if ( ! open ) {
		return (
			<Button
				ref={ opener }
				variant="link"
				onClick={ () => {
					setChoice( edition );
					setOpen( true );
				} }
			>
				{ __( 'Change', 'sitechorus' ) }
				<Hint
					text={ __( 'the language of this page', 'sitechorus' ) }
				/>
			</Button>
		);
	}
	return (
		<div className="sitechorus-editor-panel__change" ref={ box }>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Language', 'sitechorus' ) }
				value={ choice }
				options={ ( config.editions || [] ).map( ( item ) => ( {
					label: item.name,
					value: item.id,
				} ) ) }
				onChange={ setChoice }
				help={ __(
					'Linked pages cannot change language. Unlink first.',
					'sitechorus'
				) }
			/>
			<div className="sitechorus-editor-panel__buttons">
				<Button
					variant="primary"
					size="small"
					onClick={ save }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Save', 'sitechorus' ) }
				</Button>
				<Button variant="tertiary" size="small" onClick={ close }>
					{ __( 'Cancel', 'sitechorus' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * The first line: the post's language, and for a version the original it
 * was made from with its own role and chip. A post kept only in its own
 * language says so.
 *
 * @param {Object}      props               Props.
 * @param {Object}      props.config        Configuration.
 * @param {Object}      props.detail        The post.
 * @param {string|null} props.originalTitle The original's title, for a translation.
 * @param {number}      props.originalId    The original's ID.
 * @param {Function}    props.onChange      Saves a new language for an unlinked post.
 * @return {Element} The line.
 */
function LanguageLine( {
	config,
	detail,
	originalTitle,
	originalId,
	onChange,
} ) {
	const own = editionOf( config, detail.edition );
	const links = detail.links || {};

	if ( ! isLinked( detail ) ) {
		return (
			<div className="sitechorus-editor-panel__language">
				<b>{ own.name }</b>
				{ detail.role === 'market_only' && (
					<Chip state="market_only" original={ own.name } />
				) }
				<ChangeLanguage
					config={ config }
					edition={ detail.edition }
					onSave={ onChange }
				/>
			</div>
		);
	}

	if ( detail.role === 'original' ) {
		const line = own.main
			? sprintf(
					/* translators: %s: Language name. */
					__( '%s · main language', 'sitechorus' ),
					own.name
				)
			: sprintf(
					/* translators: %s: Language name. */
					__( '%s · original', 'sitechorus' ),
					own.name
				);
		return (
			<div className="sitechorus-editor-panel__language">
				<b>{ line }</b>
				{ links.view && (
					<div className="sitechorus-editor-panel__links">
						<a href={ links.view }>
							{ __( 'View page', 'sitechorus' ) }
						</a>
					</div>
				) }
			</div>
		);
	}

	const member = ( detail.members || {} )[ detail.edition ] || {
		status: detail.status,
	};
	const state = memberState( { ...member, role: 'translation' } );
	const sourceId = detail.source_id || originalId;
	const values = { id: sourceId, edition: detail.edition };
	// An original the person may not edit opens at its page.
	const source = memberById( detail, sourceId );
	const sourceUrl = addressOf( source, source.view, config.urls );
	return (
		<div className="sitechorus-editor-panel__language">
			<b>
				{ originalTitle
					? sprintf(
							/* translators: 1: Language name, 2: Title of the original. */
							__( '%1$s version of "%2$s"', 'sitechorus' ),
							own.name,
							originalTitle
						)
					: sprintf(
							/* translators: %s: Language name. */
							__( '%s version', 'sitechorus' ),
							own.name
						) }
			</b>
			<div className="sitechorus-editor-panel__links">
				{ sourceUrl ? (
					<a href={ sourceUrl }>{ __( 'Original', 'sitechorus' ) }</a>
				) : (
					<span>{ __( 'Original', 'sitechorus' ) }</span>
				) }
				<a href={ fillUrl( config.urls.compare, values ) }>
					{ __( 'Side by side', 'sitechorus' ) }
				</a>
			</div>
			<div className="sitechorus-editor-panel__links">
				<Role role={ detail.role } />
				<Chip state={ state } changedParts={ member.changed_parts } />
				{ state === 'outdated' && (
					<a href={ fillUrl( config.urls.changes, values ) }>
						{ __( 'What changed', 'sitechorus' ) }
					</a>
				) }
			</div>
		</div>
	);
}

/**
 * A search for one page: the field, and the pages found as buttons. Waits
 * a moment after the last key press, and leaves out answers that come
 * after a newer search.
 *
 * @param {Object}   props           Props.
 * @param {Function} props.find      Finds pages: ( query ) to a promise of items; the same function while the search stays the same.
 * @param {Function} props.nameOf    The text of a found page's button: ( item ).
 * @param {string}   props.empty     The sentence when nothing matches.
 * @param {string}   props.problem   The dialog's problem, shown above.
 * @param {Function} props.onProblem Says why a search did not work, or takes that back.
 * @param {boolean}  props.busy      Whether a choice is under way.
 * @param {Function} props.onChoose  Called with the chosen item.
 * @return {Element} The search.
 */
function PageSearch( {
	find,
	nameOf,
	empty,
	problem,
	onProblem,
	busy,
	onChoose,
} ) {
	const [ query, setQuery ] = useState( '' );
	const [ items, setItems ] = useState( null );

	useEffect( () => {
		let current = true;
		const timer = window.setTimeout( () => {
			find( query.trim() ).then(
				( found ) => {
					if ( current ) {
						setItems( found );
						onProblem( '' );
					}
				},
				( error ) => {
					if ( current ) {
						setItems( [] );
						onProblem( problemSentence( error ) );
					}
				}
			);
		}, SEARCH_DELAY_MS );
		return () => {
			current = false;
			window.clearTimeout( timer );
		};
	}, [ query, find, onProblem ] );

	return (
		<>
			<SearchControl
				__nextHasNoMarginBottom
				label={ __( 'Search pages', 'sitechorus' ) }
				value={ query }
				onChange={ setQuery }
			/>
			{ items === null && (
				<div className="sitechorus-editor-dialog__loading">
					<Spinner />
				</div>
			) }
			{ items && items.length > 0 && (
				<ul className="sitechorus-editor-dialog__results">
					{ items.map( ( item ) => (
						<li key={ item.id }>
							<Button
								variant="tertiary"
								onClick={ () => onChoose( item ) }
								disabled={ busy }
								accessibleWhenDisabled
							>
								{ nameOf( item ) }
							</Button>
						</li>
					) ) }
				</ul>
			) }
			{ items && items.length === 0 && ! problem && (
				<p className="sitechorus-editor-dialog__empty">{ empty }</p>
			) }
		</>
	);
}

/**
 * The posts of one type `GET /content` lists, at most 20.
 *
 * @param {string} postType Post type.
 * @param {string} query    Search words, may be empty.
 * @param {Object} filter   `edition` and, for originals without a version there, `status`.
 * @return {Promise<Object[]>} Items.
 */
function findPages( postType, query, filter ) {
	const params = new window.URLSearchParams( {
		kind: 'post',
		post_type: postType,
		...filter,
	} );
	if ( query ) {
		params.set( 'search', query );
	}
	params.set( 'limit', '20' );
	return apiFetch( { path: `${ API }/content?${ params }` } ).then(
		( answer ) => answer.items || []
	);
}

/**
 * "Link to an existing page": a search over posts of the same type in the
 * other languages that can become versions of this one.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.config   Configuration.
 * @param {Object}   props.detail   The post.
 * @param {string}   props.postType Post type.
 * @param {Function} props.onClose  Closes the dialog.
 * @param {Function} props.onLinked Called after linking.
 * @return {Element} The dialog.
 */
export function LinkDialog( { config, detail, postType, onClose, onLinked } ) {
	const inMarket = ( config.markets || [] ).includes( detail.edition );
	const [ problem, setProblem ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	// Everything of the type not yet in the post's language: other
	// languages' originals and unlinked pages, newest IDs included, also
	// those left untranslated there on purpose and, in a language that
	// shows market pages, those shown there.
	const find = useCallback(
		( query ) => {
			const statuses = [ 'missing', 'left_untranslated' ];
			if ( inMarket ) {
				statuses.push( 'market_page' );
			}
			return Promise.all(
				statuses.map( ( status ) =>
					findPages( postType, query, {
						edition: detail.edition,
						status,
					} )
				)
			).then( ( lists ) =>
				linkCandidates( mergeById( lists ), detail.edition, detail.id )
			);
		},
		[ postType, detail.edition, detail.id, inMarket ]
	);

	const choose = ( item ) => {
		setBusy( true );
		apiFetch( {
			path: `${ API }/groups`,
			method: 'POST',
			data: {
				members: [
					{ kind: 'post', id: detail.id },
					{ kind: 'post', id: item.id },
				],
			},
		} ).then( onLinked, ( error ) => {
			setBusy( false );
			setProblem( problemSentence( error ) );
		} );
	};

	return (
		<Modal
			title={ __( 'Link to an existing page', 'sitechorus' ) }
			onRequestClose={ onClose }
			className="sitechorus-editor-dialog"
		>
			<p>
				{ __(
					'Choose the page in another language that this page is a version of.',
					'sitechorus'
				) }
			</p>
			{ problem && (
				<Notice status="error" isDismissible={ false }>
					{ problem }
				</Notice>
			) }
			<PageSearch
				find={ find }
				nameOf={ ( item ) =>
					sprintf(
						/* translators: 1: Title of a page, 2: Language name. */
						__( '%1$s · %2$s', 'sitechorus' ),
						item.title || __( '(no title)', 'sitechorus' ),
						editionOf( config, item.edition ).name
					)
				}
				empty={ __(
					'No pages in other languages match.',
					'sitechorus'
				) }
				problem={ problem }
				onProblem={ setProblem }
				busy={ busy }
				onChoose={ choose }
			/>
		</Modal>
	);
}

/**
 * "Choose the equivalent in German (Austria)": a search over the posts of
 * the same type written in that language.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.config   Configuration.
 * @param {string}   props.postType Post type.
 * @param {string}   props.edition  The language an equivalent is chosen in.
 * @param {Function} props.onClose  Closes the dialog.
 * @param {Function} props.onChoose Sets the equivalent: ( edition, id ) to a promise that rejects with the API's error.
 * @return {Element} The dialog.
 */
export function EquivalentDialog( {
	config,
	postType,
	edition,
	onClose,
	onChoose,
} ) {
	const name = editionOf( config, edition ).name;
	const [ problem, setProblem ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const find = useCallback(
		( query ) => findPages( postType, query, { edition } ),
		[ postType, edition ]
	);
	const choose = ( item ) => {
		setBusy( true );
		onChoose( edition, item.id ).catch( ( error ) => {
			setBusy( false );
			setProblem( problemSentence( error ) );
		} );
	};

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: Language name, such as "German (Austria)". */
				__( 'Choose the equivalent in %s', 'sitechorus' ),
				name
			) }
			onRequestClose={ onClose }
			className="sitechorus-editor-dialog"
		>
			<p>
				{ __(
					'Choose the page that stands for this one there. It does not become a version of it.',
					'sitechorus'
				) }
			</p>
			{ problem && (
				<Notice status="error" isDismissible={ false }>
					{ problem }
				</Notice>
			) }
			<PageSearch
				find={ find }
				nameOf={ ( item ) =>
					item.title || __( '(no title)', 'sitechorus' )
				}
				empty={ sprintf(
					/* translators: %s: Language name, such as "German (Austria)". */
					__( 'No pages in %s match.', 'sitechorus' ),
					name
				) }
				problem={ problem }
				onProblem={ setProblem }
				busy={ busy }
				onChoose={ choose }
			/>
		</Modal>
	);
}

/**
 * "Adapt for German (Austria)?": what the copy will do, from its own
 * preview, then the draft. The post is saved first, so the adapted version
 * starts from what the person sees, and the editor is left for the draft.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.config  Configuration.
 * @param {Object}   props.detail  The post.
 * @param {string}   props.edition The market language.
 * @param {Function} props.onClose Closes the dialog.
 * @return {Element} The dialog.
 */
export function AdaptDialog( { config, detail, edition, onClose } ) {
	const [ summary, setSummary ] = useState( null );
	const [ problem, setProblem ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const copy = useCallback(
		( more = {} ) =>
			apiFetch( {
				path: `${ API }/content/post/${ detail.id }/translations`,
				method: 'POST',
				data: { edition, role: 'adaptation', ...more },
			} ),
		[ detail.id, edition ]
	);

	useEffect( () => {
		let current = true;
		copy( { dry_run: true } ).then(
			( answer ) => current && setSummary( answer.summary || [] ),
			( error ) => {
				if ( current ) {
					setSummary( [] );
					setProblem( problemSentence( error ) );
				}
			}
		);
		return () => {
			current = false;
		};
	}, [ copy ] );

	const make = () => {
		setBusy( true );
		setProblem( '' );
		saveBeforeLeaving()
			.then( () => copy() )
			.then(
				( answer ) =>
					window.location.assign(
						fillUrl( config.urls.edit, { id: answer.post_id } )
					),
				( error ) => {
					setBusy( false );
					setProblem( problemSentence( error ) );
				}
			);
	};
	const known = Boolean( summary && summary.length );

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: Language name, such as "German (Austria)". */
				__( 'Adapt for %s?', 'sitechorus' ),
				editionOf( config, edition ).name
			) }
			onRequestClose={ onClose }
			className="sitechorus-editor-dialog"
		>
			{ problem && (
				<Notice status="error" isDismissible={ false }>
					{ problem }
				</Notice>
			) }
			{ summary === null && (
				<div className="sitechorus-editor-dialog__loading">
					<Spinner />
				</div>
			) }
			<div role="status">{ known && <p>{ summary.join( ' ' ) }</p> }</div>
			<div className="sitechorus-editor-dialog__buttons">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'sitechorus' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ make }
					disabled={ busy || ! known }
					accessibleWhenDisabled
				>
					{ __( 'Make a draft', 'sitechorus' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * "Equivalent in other languages": the languages without a version or a
 * market page, each with the page that stands for this one there.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.config    Configuration.
 * @param {Object[]} props.rows      From equivalentRows().
 * @param {string}   props.said      What the last change did.
 * @param {boolean}  props.busy      Whether a change is under way.
 * @param {string}   props.focus     The language whose action takes the focus, after its equivalent changed.
 * @param {Function} props.onFocused Called once the focus moved.
 * @param {Function} props.onChoose  Opens the search: ( edition, event ).
 * @param {Function} props.onRemove  Removes an equivalent: ( edition ).
 * @return {Element} The section.
 */
function Equivalents( {
	config,
	rows,
	said,
	busy,
	focus,
	onFocused,
	onChoose,
	onRemove,
} ) {
	// Open when one is set; from then on the person opens and closes it.
	const [ open, setOpen ] = useState( () =>
		rows.some( ( row ) => row.equivalent )
	);
	const list = useRef( null );

	// "Choose…", "Change" and "Remove" change places, so the focus goes to the language's first one.
	useEffect( () => {
		if ( ! focus || ! list.current ) {
			return;
		}
		const button = list.current.querySelector(
			`[data-edition="${ focus }"] button`
		);
		if ( button ) {
			button.focus();
		}
		onFocused();
	}, [ focus ] ); // eslint-disable-line react-hooks/exhaustive-deps

	return (
		<details
			className="sitechorus-editor-panel__equivalents"
			open={ open }
			onToggle={ ( event ) => setOpen( event.currentTarget.open ) }
		>
			<summary>
				{ __( 'Equivalent in other languages', 'sitechorus' ) }
			</summary>
			<p className="sitechorus-editor-panel__help">
				{ __(
					'A page that stands for this one without being a version of it, such as the review of another shop. The language switcher leads there, and search engines are not told. Translations do not take it over: each version of this page has its own.',
					'sitechorus'
				) }
			</p>
			<ul className="sitechorus-editor-panel__rows" ref={ list }>
				{ rows.map( ( { edition, equivalent } ) => {
					const hint = sprintf(
						/* translators: %s: Language name, such as "German (Austria)". */
						__( 'the equivalent in %s', 'sitechorus' ),
						edition.name
					);
					return (
						<li
							key={ edition.id }
							className="sitechorus-editor-panel__row"
							data-edition={ edition.id }
						>
							<LanguageName edition={ edition } />
							<span className="sitechorus-editor-panel__meta">
								{ equivalent && (
									<EquivalentName
										config={ config }
										equivalent={ equivalent }
									/>
								) }
								<Button
									variant="link"
									onClick={ ( event ) =>
										onChoose( edition.id, event )
									}
									disabled={ busy }
									accessibleWhenDisabled
									aria-haspopup="dialog"
								>
									{ equivalent
										? __( 'Change', 'sitechorus' )
										: __( 'Choose…', 'sitechorus' ) }
									<Hint text={ hint } />
								</Button>
								{ equivalent && (
									<Button
										variant="link"
										onClick={ () => onRemove( edition.id ) }
										disabled={ busy }
										accessibleWhenDisabled
									>
										{ __( 'Remove', 'sitechorus' ) }
										<Hint text={ hint } />
									</Button>
								) }
							</span>
						</li>
					);
				} ) }
			</ul>
			<p className="sitechorus-editor-panel__said" role="status">
				{ said }
			</p>
		</details>
	);
}

/**
 * An equivalent's title, linked to its editor, or for a page the person
 * may not edit to its public address (plain text without one); only its ID
 * for a page the person may not read. Says when it is not published,
 * because the language switcher leads only to pages visitors can open.
 *
 * @param {Object} props            Props.
 * @param {Object} props.config     Configuration.
 * @param {Object} props.equivalent `id`, `title`, `status`, `url`, `editable`.
 * @return {Element} The title.
 */
function EquivalentName( { config, equivalent } ) {
	if ( equivalent.title === null ) {
		return (
			<span>
				{ sprintf(
					/* translators: %s: ID of a page. */
					__( 'Page %s', 'sitechorus' ),
					String( equivalent.id )
				) }
			</span>
		);
	}
	const title = equivalent.title || __( '(no title)', 'sitechorus' );
	const url = addressOf( equivalent, equivalent.url, config.urls );
	return (
		<>
			{ url ? <a href={ url }>{ title }</a> : <span>{ title }</span> }
			{ equivalent.status !== 'publish' && (
				<span>{ __( 'Not published yet', 'sitechorus' ) }</span>
			) }
		</>
	);
}

/**
 * The confirmation before unlinking.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.detail     The post.
 * @param {Function} props.onClose    Closes the dialog.
 * @param {Function} props.onUnlinked Called after unlinking.
 * @return {Element} The dialog.
 */
export function UnlinkDialog( { detail, onClose, onUnlinked } ) {
	const [ busy, setBusy ] = useState( false );
	const [ problem, setProblem ] = useState( '' );
	const unlink = () => {
		setBusy( true );
		apiFetch( {
			path: `${ API }/groups/${ encodeURIComponent(
				detail.group
			) }/members/post/${ detail.id }`,
			method: 'DELETE',
		} ).then( onUnlinked, ( error ) => {
			setBusy( false );
			setProblem( problemSentence( error ) );
		} );
	};
	return (
		<Modal
			title={ __( 'Unlink from its translations', 'sitechorus' ) }
			onRequestClose={ onClose }
			className="sitechorus-editor-dialog"
		>
			{ problem && (
				<Notice status="error" isDismissible={ false }>
					{ problem }
				</Notice>
			) }
			<p>
				{ __(
					'Unlink this page from its translations? Both stay as they are; they only stop being versions of each other.',
					'sitechorus'
				) }
			</p>
			<div className="sitechorus-editor-dialog__buttons">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'sitechorus' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					onClick={ unlink }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Unlink', 'sitechorus' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * The panel of a saved post for someone who may translate.
 *
 * @param {Object}   props              Props.
 * @param {Object}   props.config       Configuration.
 * @param {Object}   props.translations From useTranslations().
 * @param {Function} props.onEdition    Called with the post's language when it is known or changes.
 * @return {Element} The panel's content.
 */
function PostPanel( { config, translations, onEdition } ) {
	const { detail, failure, reload, postType } = translations;
	const [ problem, setProblem ] = useState( '' );
	const [ originalTitle, setOriginalTitle ] = useState( null );
	const [ dialog, setDialog ] = useState( '' );
	// The language the open dialog is about: the one to adapt for, or to choose an equivalent in.
	const [ dialogEdition, setDialogEdition ] = useState( '' );
	// The market language whose row is changing, then the one whose new action takes the focus.
	const [ changing, setChanging ] = useState( '' );
	const [ focusRow, setFocusRow ] = useState( '' );
	// What the last change of the role or of an equivalent did, said next to its button.
	const [ saving, setSaving ] = useState( false );
	const [ roleSaid, setRoleSaid ] = useState( '' );
	const [ equivalentSaid, setEquivalentSaid ] = useState( '' );
	const [ focusEquivalent, setFocusEquivalent ] = useState( '' );
	const opener = useRef( null );

	useEffect( () => {
		onEdition( detail.edition );
	}, [ detail.edition ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const originalId = originalIdOf( detail );
	const isTranslation = isVersion( detail.role );
	const sourceId = isTranslation ? detail.source_id || originalId : null;

	// A version names its original; its title is read once.
	useEffect( () => {
		if ( ! sourceId ) {
			return undefined;
		}
		let current = true;
		apiFetch( { path: `${ API }/content/post/${ sourceId }` } ).then(
			( answer ) => current && setOriginalTitle( answer.title || '' ),
			() => current && setOriginalTitle( '' )
		);
		return () => {
			current = false;
		};
	}, [ sourceId ] );

	// Closing a dialog gives the focus back to the button that opened it.
	useEffect( () => {
		if ( ! dialog && opener.current ) {
			if ( opener.current.isConnected ) {
				opener.current.focus();
			}
			opener.current = null;
		}
	}, [ dialog ] );

	const title = isTranslation ? originalTitle : detail.title;
	const translate = ( editions, button, update = false ) =>
		openTranslate(
			{
				...translateRequest( originalId, editions, title ),
				...( update ? { update } : {} ),
			},
			button
		);
	const openDialog = ( name, event, edition = '' ) => {
		opener.current = event.currentTarget;
		setProblem( '' );
		setDialogEdition( edition );
		setDialog( name );
	};

	const changeLanguage = ( edition ) => {
		setProblem( '' );
		return apiFetch( {
			path: `${ API }/content/post/${ detail.id }`,
			method: 'PATCH',
			data: { edition },
		} ).then(
			() => {
				onEdition( edition );
				reload();
				return true;
			},
			( error ) => {
				setProblem( problemSentence( error ) );
				return false;
			}
		);
	};
	const afterDialog = () => {
		setDialog( '' );
		reload();
	};

	// "Leave out of German (Austria)" and "Show in German (Austria)", for the group's original.
	const setShown = ( edition, shown ) => {
		setProblem( '' );
		setChanging( edition );
		return apiFetch( {
			path: `${ API }/content/post/${ originalId }/market-page`,
			method: 'POST',
			data: { edition, shown },
		} )
			.then(
				() => reload().then( () => setFocusRow( edition ) ),
				( error ) => setProblem( problemSentence( error ) )
			)
			.then( () => setChanging( '' ) );
	};

	// "Make it an adapted version", "Keep only in German (Austria)" and their ways back, for the open post.
	const role = roleAction( detail, config );
	const changeRole = () => {
		setProblem( '' );
		setRoleSaid( '' );
		setSaving( true );
		return apiFetch( {
			path: `${ API }/content/post/${ detail.id }/role`,
			method: 'POST',
			data: { role: role.role },
		} )
			.then(
				( answer ) =>
					reload().then( () =>
						setRoleSaid( ( answer.summary || [] ).join( ' ' ) )
					),
				( error ) => setProblem( problemSentence( error ) )
			)
			.then( () => setSaving( false ) );
	};

	// The equivalent in one language: another page, or null to remove it. Rejects with the API's error.
	const setEquivalent = ( edition, id ) => {
		setProblem( '' );
		setEquivalentSaid( '' );
		setSaving( true );
		return apiFetch( {
			path: `${ API }/content/post/${ detail.id }/equivalents`,
			method: 'PUT',
			data: { [ edition ]: id },
		} )
			.then( ( answer ) => {
				// Its dialog closes; the language's own line takes the focus, not the button that opened it.
				opener.current = null;
				setDialog( '' );
				return reload().then( () => {
					setEquivalentSaid( ( answer.summary || [] ).join( ' ' ) );
					setFocusEquivalent( edition );
				} );
			} )
			.finally( () => setSaving( false ) );
	};

	// A link of the panel that leaves the editor saves unsaved changes first.
	const leaveAfterSaving = ( event ) => {
		const href = leavingLink( event );
		if ( ! href || ! hasUnsavedChanges() ) {
			return;
		}
		event.preventDefault();
		setProblem( '' );
		saveBeforeLeaving().then(
			() => window.location.assign( href ),
			( error ) => setProblem( error.message )
		);
	};

	const rows = otherRows( detail, config );
	const missing = rows
		.filter( ( row ) => row.state === 'missing' )
		.map( ( row ) => row.edition.id );
	const linked = isLinked( detail );
	const equivalents = config.hasMarkets
		? equivalentRows( detail, config )
		: [];
	const roleButton = role && (
		<div className="sitechorus-editor-panel__change-role">
			<Button
				variant="link"
				onClick={ changeRole }
				disabled={ saving }
				accessibleWhenDisabled
				data-sitechorus-role={ role.role || 'none' }
			>
				{ role.label }
			</Button>
			<p className="sitechorus-editor-panel__said" role="status">
				{ roleSaid }
			</p>
		</div>
	);

	return (
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions -- Only watches the links inside, which keep their own keyboard behaviour (Enter on a link is a click).
		<div
			className="sitechorus-editor-panel__body"
			onClick={ leaveAfterSaving }
		>
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ problemSentence( failure, loadSentence() ) }
				</Notice>
			) }
			{ problem && (
				<Notice status="error" isDismissible={ false }>
					{ problem }
				</Notice>
			) }
			<LanguageLine
				config={ config }
				detail={ detail }
				originalTitle={ originalTitle }
				originalId={ originalId }
				onChange={ changeLanguage }
			/>
			{ rows.length > 0 && (
				<ul className="sitechorus-editor-panel__rows">
					{ rows.map( ( row ) => (
						<Row
							key={ row.edition.id }
							row={ row }
							context={ {
								originalId,
								urls: config.urls || {},
								typeName: config.typeName || detail.type,
							} }
							onTranslate={ translate }
							onMarket={ setShown }
							onAdapt={ ( edition, event ) =>
								openDialog( 'adapt', event, edition )
							}
							busy={ changing === row.edition.id }
							focus={ focusRow === row.edition.id }
							onFocused={ () => setFocusRow( '' ) }
						/>
					) ) }
				</ul>
			) }
			{ linked ? (
				<details className="sitechorus-editor-panel__more">
					<summary>{ __( 'More', 'sitechorus' ) }</summary>
					{ roleButton }
					<Button
						variant="link"
						isDestructive
						onClick={ ( event ) => openDialog( 'unlink', event ) }
					>
						{ __( 'Unlink', 'sitechorus' ) }
						<Hint
							text={ __(
								'this page from its translations',
								'sitechorus'
							) }
						/>
					</Button>
				</details>
			) : (
				<>
					<Button
						variant="secondary"
						className="sitechorus-editor-panel__link"
						onClick={ ( event ) => openDialog( 'link', event ) }
					>
						{ __( 'Link to an existing page…', 'sitechorus' ) }
					</Button>
					{ roleButton && (
						<details className="sitechorus-editor-panel__more">
							<summary>{ __( 'More', 'sitechorus' ) }</summary>
							{ roleButton }
						</details>
					) }
				</>
			) }
			{ missing.length > 1 && (
				<Button
					variant="link"
					className="sitechorus-editor-panel__all"
					onClick={ ( event ) =>
						translate( missing, event.currentTarget )
					}
				>
					{ __( 'Translate all missing…', 'sitechorus' ) }
				</Button>
			) }
			{ equivalents.length > 0 && (
				<Equivalents
					config={ config }
					rows={ equivalents }
					said={ equivalentSaid }
					busy={ saving }
					focus={ focusEquivalent }
					onFocused={ () => setFocusEquivalent( '' ) }
					onChoose={ ( edition, event ) =>
						openDialog( 'equivalent', event, edition )
					}
					onRemove={ ( edition ) =>
						setEquivalent( edition, null ).catch( ( error ) =>
							setProblem( problemSentence( error ) )
						)
					}
				/>
			) }
			{ dialog === 'adapt' && (
				<AdaptDialog
					config={ config }
					detail={ detail }
					edition={ dialogEdition }
					onClose={ () => setDialog( '' ) }
				/>
			) }
			{ dialog === 'equivalent' && (
				<EquivalentDialog
					config={ config }
					postType={ postType }
					edition={ dialogEdition }
					onClose={ () => setDialog( '' ) }
					onChoose={ setEquivalent }
				/>
			) }
			{ dialog === 'link' && (
				<LinkDialog
					config={ config }
					detail={ detail }
					postType={ postType }
					onClose={ () => setDialog( '' ) }
					onLinked={ afterDialog }
				/>
			) }
			{ dialog === 'unlink' && (
				<UnlinkDialog
					detail={ detail }
					onClose={ () => setDialog( '' ) }
					onUnlinked={ afterDialog }
				/>
			) }
		</div>
	);
}

/**
 * The rows the page printed for someone who may not translate.
 *
 * @param {Object} props        Props.
 * @param {Object} props.config Configuration (`readOnly.rows`).
 * @return {Element} The panel's content.
 */
function ReadOnlyPanel( { config } ) {
	const rows = ( config.readOnly && config.readOnly.rows ) || [];
	return (
		<div className="sitechorus-editor-panel__body">
			{ config.postEdition && (
				<div className="sitechorus-editor-panel__language">
					<b>{ editionOf( config, config.postEdition ).name }</b>
				</div>
			) }
			{ rows.length > 0 && (
				<ul className="sitechorus-editor-panel__rows">
					{ rows.map( ( row ) => (
						<li
							key={ row.edition }
							className="sitechorus-editor-panel__row"
							data-edition={ row.edition }
						>
							<LanguageName
								edition={ editionOf( config, row.edition ) }
							/>
							<span className="sitechorus-editor-panel__meta">
								<Role role={ row.role } />
								<Chip
									state={ row.status }
									original={ row.original }
								/>
							</span>
							<Reason text={ row.reason } />
						</li>
					) ) }
				</ul>
			) }
			<p className="sitechorus-editor-panel__help">
				{ __(
					'Ask an administrator to let you translate.',
					'sitechorus'
				) }
			</p>
		</div>
	);
}

/**
 * The content of the Translations panel.
 *
 * @param {Object}   props              Props.
 * @param {Object}   props.config       The page's configuration.
 * @param {Object}   props.translations From useTranslations().
 * @param {Function} props.onEdition    Called with the post's language when it is known or changes.
 * @return {Element} The content.
 */
export function TranslationsPanel( {
	config,
	translations,
	onEdition = () => {},
} ) {
	const { readOnly, isNew, detail, failure, slow } = translations;
	if ( readOnly ) {
		return <ReadOnlyPanel config={ config } />;
	}
	if ( isNew ) {
		return (
			<p className="sitechorus-editor-panel__help">
				{ __( 'Save the post to add translations.', 'sitechorus' ) }
			</p>
		);
	}
	if ( ! detail ) {
		return failure ? (
			<Notice status="error" isDismissible={ false }>
				{ problemSentence( failure, loadSentence() ) }
			</Notice>
		) : (
			<div className="sitechorus-editor-panel__loading" aria-busy="true">
				{ slow && <Spinner /> }
			</div>
		);
	}
	return (
		<PostPanel
			config={ config }
			translations={ translations }
			onEdition={ onEdition }
		/>
	);
}
