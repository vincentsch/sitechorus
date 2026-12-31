/**
 * The Translate dialog (`ux.md` 5.4): the one place where every run
 * starts. What, How, Estimate, Then and the primary button; after the
 * click, progress in place with a line per finished item; problems one at
 * a time in a callout.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Spinner } from '@wordpress/components';
import {
	createInterpolateElement,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	MANUAL,
	UNSPAR,
	adaptedSentence,
	againThenLines,
	alreadyTranslated,
	autoTranslateLines,
	autoTranslateOffer,
	balanceCovers,
	canTranslateAgain,
	cancelledProblem,
	collapseTerms,
	lineSentence,
	connectReturn,
	creditsNeeded,
	creditsProblem,
	directPairs,
	estimateStillValid,
	forAgain,
	forMedia,
	forStrings,
	freeRunLabels,
	imagesSentence,
	isUnsparEstimate,
	languageList,
	leftAsIsSentence,
	leftOutSentence,
	mediaThenLines,
	namesMedia,
	notReadyFrom,
	onlyIndirect,
	onlyMedia,
	orderSources,
	overAllowance,
	preselect,
	priceChangeProblem,
	primaryLabel,
	problemFrom,
	progressShares,
	purchaseCallout,
	qualityOf,
	rememberAutoTranslate,
	resumeOptions,
	retryRequest,
	runEditions,
	runSummary,
	isUpdate,
	needsNoSource,
	sentLine,
	sourceHelp,
	sourceLink,
	stringsThenLines,
	thenLines,
	unsparCard,
	unsparEstimate,
	usable,
	whatSentence,
	withLanguages,
	withUnpublished,
	runningPhrase,
	runningSentence,
	runProgress,
	updatesOnly,
} from './logic';
import { formatNumber } from '../number';

const API = '/sitechorus/v1';
export const POLL_MS = 3000;
export const ESTIMATE_LIFETIME_MS = 60 * 60 * 1000;
// How long the dialog waits for a purchase in the other tab.
export const PURCHASE_WAIT_MS = 10 * 60 * 1000;
const ACTIVE = [ 'queued', 'running' ];
const FINISHED_ITEMS = [ 'done', 'kept_for_decision', 'pending_update' ];

/**
 * The address of an item's translation in the editor.
 *
 * @param {Object} urls        Addresses.
 * @param {string} kind        `post` or `term`.
 * @param {number} translation Translation ID.
 * @return {string} Address.
 */
function editUrl( urls, kind, translation ) {
	return kind === 'term'
		? `${ urls.editTerm }?tag_ID=${ translation }`
		: `${ urls.editPost }${ translation }`;
}

/**
 * The address a finished item's line links to: its translation in the
 * editor, or for an image, whose texts live on the attachment, the
 * image's own page, whose Languages box shows them. Empty for a failed
 * item.
 *
 * @param {Object} urls Addresses.
 * @param {Object} item Item as `GET /jobs/{id}` lists it.
 * @return {string} Address.
 */
function resultUrl( urls, item ) {
	if ( item.status === 'failed' ) {
		return '';
	}
	if ( item.object.kind === 'media' ) {
		return item.object.id ? editUrl( urls, 'post', item.object.id ) : '';
	}
	return item.translation
		? editUrl( urls, item.object.kind, item.translation )
		: '';
}

/**
 * A query string of a filter for `GET /content`.
 *
 * @param {Object} filter Filter.
 * @param {number} limit  Page size.
 * @return {string} Query.
 */
function contentQuery( filter, limit ) {
	const params = new window.URLSearchParams();
	Object.keys( filter ).forEach( ( name ) => {
		if ( filter[ name ] !== '' && filter[ name ] !== undefined ) {
			params.set( name, filter[ name ] );
		}
	} );
	params.set( 'limit', String( limit ) );
	return params.toString();
}

/**
 * The callout of a problem.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.problem `tone`, `message`, `retry`, `link` (with `buy` to buy in another tab), `check`.
 * @param {Function} props.onRetry Called for "Try again".
 * @param {Function} props.onBuy   Called with the address for a link that buys credits.
 * @param {Function} props.onCheck Called for "Check again".
 * @return {Element} The callout.
 */
function Problem( { problem, onRetry, onBuy, onCheck } ) {
	// A problem the estimate line already states keeps only its action.
	if ( ! problem.message ) {
		return problem.link || problem.check ? (
			<div className="sc-row" data-sitechorus-problem>
				{ problem.check && (
					<Button variant="secondary" onClick={ onCheck }>
						{ __( 'Check again', 'sitechorus' ) }
					</Button>
				) }
				{ problem.link && problem.link.buy && (
					<Button
						variant="secondary"
						onClick={ () => onBuy( problem.link.url ) }
					>
						{ problem.link.label }
					</Button>
				) }
			</div>
		) : null;
	}
	return (
		<div
			className={ `sc-callout sc-callout--${ problem.tone }` }
			data-sitechorus-problem
		>
			<p>{ problem.message }</p>
			{ problem.code && (
				<p className="sc-muted sc-small" data-sitechorus-error-code>
					{ sprintf(
						/* translators: %s: Error code, such as "sitechorus_invalid_parameter". */
						__( 'Error code for support: %s', 'sitechorus' ),
						problem.code
					) }
				</p>
			) }
			{ ( problem.retry || problem.link || problem.check ) && (
				<div className="sc-row">
					{ problem.retry && (
						<Button variant="secondary" onClick={ onRetry }>
							{ __( 'Try again', 'sitechorus' ) }
						</Button>
					) }
					{ problem.check && (
						<Button variant="secondary" onClick={ onCheck }>
							{ __( 'Check again', 'sitechorus' ) }
						</Button>
					) }
					{ problem.link && problem.link.buy && (
						<Button
							variant="secondary"
							onClick={ () => onBuy( problem.link.url ) }
						>
							{ problem.link.label }
						</Button>
					) }
					{ problem.link && ! problem.link.buy && (
						<a className="button" href={ problem.link.url }>
							{ problem.link.label }
						</a>
					) }
				</div>
			) }
		</div>
	);
}

/**
 * UnSpar's estimate line, with "Change quality".
 *
 * @param {Object}      props          Props.
 * @param {Object}      props.estimate UnSpar's estimate.
 * @param {Object|null} props.source   UnSpar from `GET /sources`, with the free words left.
 * @param {Function}    props.onToggle Called for "Change quality".
 * @return {Element} The line.
 */
function UnSparLine( { estimate, source, onToggle } ) {
	const line = unsparEstimate( estimate, source );
	return (
		<p data-sitechorus-estimate>
			{ line.plain && <>{ line.plain } </> }
			{ createInterpolateElement( line.marked, {
				strong: <strong />,
			} ) }{ ' ' }
			<Button variant="link" onClick={ onToggle }>
				{ __( 'Change quality', 'sitechorus' ) }
			</Button>
		</p>
	);
}

/**
 * The estimate in one line, as the source wrote it. When the run needs more
 * characters than are left on the provider's plan (DeepL), the line is an
 * amber warning, like a reached monthly cap; the run may still start.
 *
 * @param {Object} props          Props.
 * @param {Object} props.estimate Estimate.
 * @return {Element} The line.
 */
function EstimateLine( { estimate } ) {
	if ( overAllowance( estimate ) ) {
		return (
			<div
				className="sc-callout sc-callout--warn"
				data-sitechorus-allowance
			>
				<p data-sitechorus-estimate>{ estimate.sentence }</p>
			</div>
		);
	}
	return <p data-sitechorus-estimate>{ estimate.sentence }</p>;
}

/**
 * The translations a run leaves out because they were made from another
 * translation, in the server's words, with the link that compares and
 * updates them. Nothing when there are none, or on a site older than the
 * count.
 *
 * @param {Object}      props          Props.
 * @param {Object|null} props.estimate Estimate, also the one a run keeps.
 * @return {Element|null} The line.
 */
function IndirectLine( { estimate } ) {
	const left = estimate && estimate.indirect_left_out;
	if ( ! left ) {
		return null;
	}
	return (
		<p data-sitechorus-indirect>
			{ left.sentence }
			{ left.link && (
				<>
					{ ' ' }
					<a href={ left.link.url }>{ left.link.label }</a>
				</>
			) }
		</p>
	);
}

/**
 * UnSpar's card among the sources (`ux.md` 5.4 and 7.1). Greyed, it is no
 * label, so its "Connect UnSpar" button stands on its own.
 *
 * @param {Object}   props            Props.
 * @param {Object}   props.item       UnSpar from `GET /sources`.
 * @param {boolean}  props.off        Whether it cannot be chosen.
 * @param {string}   props.help       Its description.
 * @param {boolean}  props.checked    Whether it is chosen.
 * @param {boolean}  props.canManage  Whether the person may connect it.
 * @param {boolean}  props.connecting Whether the connection is starting.
 * @param {Function} props.onChoose   Called when it is chosen.
 * @param {Function} props.onConnect  Called for "Connect UnSpar".
 * @param {?Object}  props.estimate   UnSpar's estimate of the run, whose balance the card shows.
 * @return {Element} The card.
 */
function UnSparCard( {
	item,
	off,
	help,
	checked,
	canManage,
	connecting,
	onChoose,
	onConnect,
	estimate,
} ) {
	const card = unsparCard( item, canManage, estimate );
	const id = `sitechorus-dialog-source-${ item.id }`;
	const Card = off ? 'div' : 'label';
	return (
		<Card
			className={ `sc-choice${ off ? ' sc-choice--off' : '' }` }
			htmlFor={ off ? undefined : id }
			data-sitechorus-source={ item.id }
		>
			<input
				type="radio"
				id={ id }
				name="sitechorus-dialog-source"
				value={ item.id }
				checked={ checked }
				disabled={ off }
				aria-labelledby={ `${ id }-title` }
				onChange={ onChoose }
			/>
			<span>
				<b id={ `${ id }-title` }>{ item.label }</b>
				<span className="sc-choice-help">{ help }</span>
				{ card.lines.map( ( line ) => (
					<span key={ line } className="sc-choice-help">
						{ line }
					</span>
				) ) }
				{ card.connect && (
					<span className="sc-row">
						<Button
							variant="secondary"
							onClick={ onConnect }
							disabled={ connecting }
							accessibleWhenDisabled
						>
							{ __( 'Connect UnSpar', 'sitechorus' ) }
						</Button>
					</span>
				) }
			</span>
		</Card>
	);
}

/**
 * The Translate dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.request `selection`, `editions`, `title`, `change`, `from`, `source`, `again` and `include_edited` to open with "Translate again" ticked, and `options` (`status`, `quality`) when it reopens after connecting UnSpar.
 * @param {Object}   props.config  The page's configuration (`window.sitechorusTranslateConfig`).
 * @param {Function} props.onClose Called when the dialog closes; gets the run sent to the background (if any), whether anything changed, and the sentence of a finished run or copy.
 * @param {Function} props.onRetry Called with the request of a retry of the run's failed items ("Retry" on a failed line); null for none.
 * @return {Element} The dialog.
 */
export function TranslateDialog( {
	request,
	config,
	onClose,
	onRetry = null,
} ) {
	const editions = ( request.editions || [] ).map( ( id ) => ( {
		id,
		...( config.editions[ id ] || { name: id, live: false, rule: '' } ),
	} ) );
	const names = languageList( editions.map( ( edition ) => edition.name ) );
	// One part that needs a decision, taken with a one-part run (`POST …/conflicts`).
	const take = ( request.selection && request.selection.take ) || null;
	const strings = Boolean( request.selection && request.selection.strings );
	// Images go only to sources that translate their texts; a run of images alone makes no page.
	const media = namesMedia( request.selection );
	const images = onlyMedia( request.selection );
	const remembered = ( config.choices && config.choices.status ) || {};
	// Reopened after connecting UnSpar: the options chosen before.
	const resumed = request.options || {};
	const initialStatus =
		resumed.status ||
		( editions.some( ( edition ) => remembered[ edition.id ] === 'draft' )
			? 'draft'
			: 'publish' );

	const [ sources, setSources ] = useState( null );
	const [ source, setSource ] = useState( '' );
	const [ status, setStatus ] = useState( initialStatus );
	const [ changingStatus, setChangingStatus ] = useState( false );
	const [ estimate, setEstimate ] = useState( null );
	const [ estimating, setEstimating ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	// Back from UnSpar's consent page after "Cancel" (`ux.md` 7.7).
	const [ notice, setNotice ] = useState(
		request.cancelled ? cancelledProblem() : null
	);
	const [ phase, setPhase ] = useState( 'choose' );
	const [ job, setJob ] = useState( null );
	const [ lines, setLines ] = useState( [] );
	const [ result, setResult ] = useState( '' );
	const [ estimateTick, setEstimateTick ] = useState( 0 );
	// "Include": the originals a filter left out because they are not published.
	const [ includeUnpublished, setIncludeUnpublished ] = useState( false );
	// "Also translate new pages and posts automatically", and what refused it.
	const [ autoTranslate, setAutoTranslate ] = useState( false );
	const [ autoTranslateRefusal, setAutoTranslateRefusal ] = useState( '' );
	// "Translate again" and "Also translate parts edited by hand again"; never for a retry, which keeps its run's operation.
	const againable = canTranslateAgain( request.selection );
	const [ again, setAgain ] = useState(
		againable && Boolean( request.again )
	);
	const [ includeEdited, setIncludeEdited ] = useState(
		againable && Boolean( request.again && request.include_edited )
	);
	const selection = withUnpublished( request.selection, includeUnpublished );
	const [ chosenQuality, setChosenQuality ] = useState(
		resumed.quality || ''
	);
	// A purchase in the other tab: `status`, `started`, `needed`, `credits`.
	const [ purchase, setPurchase ] = useState( null );
	const [ connecting, setConnecting ] = useState( false );
	// The estimate of the run that started (the free part, or all of it).
	const [ started, setStarted ] = useState( null );
	// The run confirmed with "Buy … and translate all …", started once its credits arrive.
	const confirmedRun = useRef( null );
	// The last UnSpar estimate, so a new one can say why the price changed.
	const previousEstimate = useRef( '' );
	const mounted = useRef( true );
	// Whether the dialog copied or started anything, so the screen redraws.
	const changed = useRef( false );
	const foot = useRef( null );
	// "Run in the background" pressed while the run starts: the dialog
	// closes with the run as soon as the start answers.
	const toBackground = useRef( false );
	const wasUpdating = useRef( false );
	// Whether the source on screen is the dialog's own pick, from the moment
	// its sources arrive until an estimate of it answers. Nobody started
	// such an estimate, so a refusal that finds the source not ready marks
	// its card and moves on to the next source instead of showing a
	// problem. A source the person chose shows every refusal.
	const byItself = useRef( false );

	/**
	 * Preselects a source from the sources on screen, as the dialog's own
	 * pick.
	 *
	 * @param {Object[]} list Sources.
	 */
	const pick = ( list ) => {
		byItself.current = true;
		setSource(
			preselect(
				list,
				( config.choices && config.choices.source ) || '',
				request.source || ''
			)
		);
	};

	/**
	 * The person chose a source.
	 *
	 * @param {string} id Source ID.
	 */
	const choose = ( id ) => {
		byItself.current = false;
		setSource( id );
	};

	useEffect(
		() => () => {
			mounted.current = false;
		},
		[]
	);

	// When the buttons change under the focus (the start, the end of a
	// run), the focus moves to the footer's first button, so keyboard and
	// screen reader users stay in the dialog. Not when the dialog opens:
	// then the focus goes to the first choice (below).
	const opened = useRef( false );
	useEffect( () => {
		const footer = foot.current;
		if ( ! opened.current ) {
			opened.current = true;
			return;
		}
		if ( ! footer ) {
			return;
		}
		const active = footer.ownerDocument.activeElement;
		const frame = footer.closest( '.components-modal__frame' ) || footer;
		if (
			! active ||
			active === footer.ownerDocument.body ||
			! frame.contains( active )
		) {
			const button = footer.querySelector( 'button:not([disabled])' );
			if ( button ) {
				button.focus();
			}
		}
	}, [ phase ] );

	// Once the sources are listed, the focus starts on the chosen source
	// (else the first one that can run), unless the person already moved it
	// into the dialog's content. When the dialog's own estimate found the
	// source not ready and moved on, the focus follows from its card,
	// which can no longer be chosen.
	useEffect( () => {
		const footer = foot.current;
		if ( sources === null || phase !== 'choose' || ! footer ) {
			return;
		}
		const frame = footer.closest(
			'.components-modal__frame, [role="dialog"]'
		);
		const active = footer.ownerDocument.activeElement;
		const inContent =
			active &&
			frame &&
			frame.contains( active ) &&
			! active.disabled &&
			active.matches(
				'.sc-dialog-body input, .sc-dialog-body a, .sc-dialog-body button, .sc-dialog-foot button'
			);
		if ( ! frame || inContent ) {
			return;
		}
		const radio =
			frame.querySelector(
				'input[name="sitechorus-dialog-source"]:checked:not(:disabled)'
			) ||
			frame.querySelector(
				'input[name="sitechorus-dialog-source"]:not(:disabled)'
			);
		if ( radio ) {
			radio.focus();
		}
	}, [ sources ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// How: the sources, once.
	useEffect( () => {
		apiFetch( { path: `${ API }/sources` } )
			.then( ( answer ) => {
				if ( ! mounted.current ) {
					return;
				}
				// By hand cannot write a new translation of one part; UnSpar
				// is greyed for a language it does not translate into.
				const all = orderSources(
					withLanguages( answer.items || [], editions )
				).filter( ( item ) => ! take || item.id !== MANUAL );
				// Theme and plugin texts, and images, go only to sources that translate them.
				let ordered = all;
				if ( strings ) {
					ordered = forStrings( all );
				} else if ( media ) {
					ordered = forMedia( all );
				}
				setSources( ordered );
				if ( strings && ! ordered.length ) {
					setProblem( {
						tone: 'bad',
						message: __(
							'No translation source of this site translates theme and plugin texts. Translate them on this screen, or set up WordPress AI.',
							'sitechorus'
						),
						retry: false,
					} );
				}
				if ( media && ! ordered.length ) {
					setProblem( {
						tone: 'bad',
						message: __(
							'No translation source of this site translates the texts of images. Write them in the Languages box of each image in the media library, or set up WordPress AI.',
							'sitechorus'
						),
						retry: false,
					} );
				}
				pick( ordered );
			} )
			.catch( ( error ) => {
				if ( mounted.current ) {
					setSources( [] );
					setProblem( problemFrom( error, config.urls, false ) );
				}
			} );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Translating again: By hand is greyed, since it copies pages.
	const listed = again ? forAgain( sources || [] ) : sources;
	const chosen = ( listed || [] ).find( ( item ) => item.id === source );
	const paid = Boolean( chosen && chosen.paid );
	// Translating again creates no translation, so there is nothing to publish or keep as a draft.
	const creation =
		source === MANUAL || take || strings || images || again ? '' : status;
	const unspar = ( sources || [] ).find( ( item ) => item.id === UNSPAR );
	const quality = qualityOf( chosenQuality, unspar || null );
	// The languages the run covers: UnSpar leaves out those it does not translate into.
	const covered = runEditions( editions, chosen || null );
	const runNames = languageList( covered.map( ( edition ) => edition.name ) );
	// A run that creates translations with a source that translates in runs: what happens with the next new post.
	const newPostLines = creation
		? autoTranslateLines( covered, config.main )
		: [];
	const newPostOffer =
		creation && chosen
			? autoTranslateOffer( covered, config, chosen.label || source )
			: null;

	/**
	 * The body of an estimate or a start.
	 *
	 * @return {Object} Body.
	 */
	const body = useCallback( () => {
		const data = { selection, source };
		if ( ! selection.job_items_failed_of ) {
			// UnSpar's run leaves out the languages it does not translate into.
			const out = ( chosen && chosen.left_out ) || [];
			data.editions = ( request.editions || [] ).filter(
				( id ) => ! out.includes( id )
			);
		}
		if ( creation ) {
			data.status = creation;
		}
		if ( source === UNSPAR ) {
			data.source_options = { quality };
		}
		if ( again ) {
			data.again = true;
			data.include_edited = includeEdited;
		}
		return data;
	}, [
		request,
		selection,
		source,
		creation,
		quality,
		chosen,
		again,
		includeEdited,
	] );

	/**
	 * The body of a take's estimate or start.
	 *
	 * @return {Object} Body.
	 */
	const takeBody = () => ( {
		edition: take.edition,
		key: take.key,
		resolution: 'take',
		source,
		...( source === UNSPAR ? { source_options: { quality } } : {} ),
	} );

	/**
	 * The body of an estimate: a refreshed UnSpar estimate names the one
	 * before, so the answer can say why the price changed.
	 *
	 * @return {Object} Body.
	 */
	const estimateBody = () => {
		const data = body();
		if ( source === UNSPAR && previousEstimate.current ) {
			data.previous_estimate = previousEstimate.current;
		}
		return data;
	};

	// Estimate: on open and whenever the source or the publish choice
	// changes, and again before it expires.
	useEffect( () => {
		if ( ! chosen || ! usable( chosen ) || phase !== 'choose' ) {
			return undefined;
		}
		let current = true;
		// Asked for by the dialog itself, for a source it preselected.
		const quiet = byItself.current;
		setEstimating( true );
		setProblem( null );
		apiFetch(
			take
				? {
						// The dry run of a take stores a paid source's estimate.
						path: `${ API }/content/post/${ take.id }/conflicts?dry_run=true`,
						method: 'POST',
						data: takeBody(),
					}
				: {
						// A free source needs no stored estimate: a dry run computes it.
						path: `${ API }/jobs/estimate${
							paid ? '' : '?dry_run=true'
						}`,
						method: 'POST',
						data: estimateBody(),
					}
		)
			.then( ( answer ) => {
				if ( current && mounted.current ) {
					byItself.current = false;
					const next = take ? answer.estimate || null : answer;
					if ( source === UNSPAR && next && next.id ) {
						previousEstimate.current = next.id;
					}
					setEstimate( next );
					setEstimating( false );
				}
			} )
			.catch( ( error ) => {
				if ( current && mounted.current ) {
					setEstimate( null );
					setEstimating( false );
					const off = quiet ? notReadyFrom( chosen, error ) : null;
					if ( off ) {
						// Nothing was started: the card says what to do, and the next source is chosen.
						const marked = sources.map( ( item ) =>
							item.id === off.id ? off : item
						);
						setSources( marked );
						pick( marked );
						return;
					}
					byItself.current = false;
					setProblem( problemFrom( error, config.urls, false ) );
				}
			} );
		const timer = window.setTimeout(
			() => setEstimateTick( ( tick ) => tick + 1 ),
			ESTIMATE_LIFETIME_MS
		);
		return () => {
			current = false;
			window.clearTimeout( timer );
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		source,
		creation,
		quality,
		estimateTick,
		sources,
		includeUnpublished,
		again,
		includeEdited,
	] );

	// Translating again with By hand chosen (remembered, or chosen before ticking) moves on to a source that translates.
	useEffect( () => {
		if ( again && source === MANUAL && sources ) {
			pick( forAgain( sources ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ again, sources, source ] );

	/**
	 * Reads the team's credits once; when they cover the run, the waiting
	 * ends and a new estimate is asked for.
	 *
	 * @param {number|null} needed Credits the run needs.
	 */
	const checkBalance = ( needed ) => {
		apiFetch( { path: `${ API }/sources/unspar/balance` } )
			.then( ( balance ) => {
				if ( ! mounted.current || ! balanceCovers( balance, needed ) ) {
					return;
				}
				setPurchase( ( before ) =>
					before && before.status !== 'covered'
						? {
								...before,
								status: 'covered',
								credits: balance.credits,
							}
						: before
				);
				// A purchase for a confirmed run starts it (below); any other asks again.
				if ( ! confirmedRun.current ) {
					setEstimateTick( ( tick ) => tick + 1 );
				}
			} )
			.catch( () => {
				// The next check tries again.
			} );
	};

	// A purchase in the other tab: read the balance every three seconds for
	// up to ten minutes.
	useEffect( () => {
		if ( ! purchase || purchase.status !== 'waiting' ) {
			return undefined;
		}
		const timer = window.setInterval( () => {
			if ( Date.now() - purchase.started >= PURCHASE_WAIT_MS ) {
				setPurchase( ( before ) =>
					before && before.status === 'waiting'
						? { ...before, status: 'stopped' }
						: before
				);
				return;
			}
			checkBalance( purchase.needed );
		}, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ purchase ] );

	/**
	 * Opens UnSpar's purchase page in a new tab and waits for the credits.
	 * "Buy 1 credit and translate all 22" confirms the whole run with its
	 * estimate: once the credits arrive, the run starts by itself.
	 *
	 * @param {string}      url       Purchase address.
	 * @param {Object|null} confirmed The estimate of the run the person confirmed with the purchase.
	 */
	const buy = ( url, confirmed = null ) => {
		window.open( url, '_blank', 'noopener' );
		confirmedRun.current = confirmed && confirmed.id ? confirmed : null;
		setPurchase( {
			status: 'waiting',
			started: Date.now(),
			needed: estimate ? creditsNeeded( estimate ) : null,
			credits: null,
		} );
	};

	// "Check again": read the balance now and wait ten more minutes.
	const checkAgain = () => {
		const needed = purchase ? purchase.needed : null;
		setPurchase( ( before ) =>
			before
				? { ...before, status: 'waiting', started: Date.now() }
				: before
		);
		checkBalance( needed );
	};

	// "Connect UnSpar": remember the dialog under the approval and go to
	// UnSpar in the same tab. In the block editor, unsaved changes are
	// saved first with the editor's own save; if that fails, the page
	// stays and the dialog says why.
	const connect = async () => {
		setProblem( null );
		setNotice( null );
		setConnecting( true );
		const saveFirst =
			window.sitechorus && window.sitechorus.saveBeforeLeaving;
		if ( config.screen === 'editor' && saveFirst ) {
			try {
				await saveFirst();
			} catch ( error ) {
				if ( mounted.current ) {
					setConnecting( false );
					setProblem( {
						tone: 'bad',
						message:
							( error && error.message ) ||
							__(
								'Your changes could not be saved, so you are still on this page. Save the post, then try again.',
								'sitechorus'
							),
					} );
				}
				return;
			}
		}
		try {
			const answer = await apiFetch( {
				path: `${ API }/sources/unspar/connect`,
				method: 'POST',
				data: {
					return: connectReturn(
						config,
						request,
						resumeOptions(
							request,
							creation || status,
							quality,
							again,
							includeEdited
						)
					),
				},
			} );
			window.location.assign( answer.authorization_url );
		} catch ( error ) {
			if ( mounted.current ) {
				setConnecting( false );
				setProblem( {
					...problemFrom( error, config.urls, false ),
					connect: true,
				} );
			}
		}
	};

	/**
	 * Shows how far a run got: its counts, and one line per finished or
	 * failed item.
	 *
	 * @param {Object} run The run, with its items once they were read.
	 */
	const showRun = ( run ) => {
		setJob( run );
		setLines(
			( run.items || [] )
				.filter(
					( item ) =>
						item.status === 'failed' ||
						// Not the items that waited for a person before the run started: it left them as they are.
						( FINISHED_ITEMS.includes( item.status ) &&
							item.action !== 'none' )
				)
				.map( ( item ) => ( {
					key: item.id,
					kind: item.object.kind,
					title:
						item.title ||
						( item.object.id
							? sprintf(
									/* translators: %d: ID. */
									__( 'Item %d', 'sitechorus' ),
									item.object.id
								)
							: __( 'An item you may not see', 'sitechorus' ) ),
					failed: item.status === 'failed',
					message:
						item.status === 'failed' && item.error
							? item.error.message
							: '',
					url: resultUrl( config.urls, item ),
				} ) )
		);
		setPhase( ACTIVE.includes( run.status ) ? 'running' : 'done' );
	};

	// Progress: follow the run every three seconds.
	useEffect( () => {
		if ( phase !== 'running' || ! job ) {
			return undefined;
		}
		const timer = window.setInterval( () => {
			apiFetch( { path: `${ API }/jobs/${ job.id }` } )
				.then( ( answer ) => {
					if ( mounted.current ) {
						showRun( answer );
					}
				} )
				.catch( () => {
					// The next poll tries again; the run goes on regardless.
				} );
		}, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ phase, job ] ); // eslint-disable-line react-hooks/exhaustive-deps

	/**
	 * Turns on the automatic translation of new pages and posts with the
	 * run's source for each language that had it off, one change each,
	 * after the run started. A refusal does not stop the run.
	 *
	 * @param {string[]} ids Language IDs.
	 * @return {Promise<string>} The first refusal's sentence, empty when none.
	 */
	const turnOnAutoTranslation = async ( ids ) => {
		let refusal = '';
		for ( const id of ids ) {
			try {
				const answer = await apiFetch( {
					path: `${ API }/editions/${ id }`,
					method: 'PATCH',
					data: { auto_translate_new: source },
				} );
				rememberAutoTranslate( config, id, answer );
			} catch ( error ) {
				refusal =
					refusal ||
					( error && error.message ) ||
					__(
						"New pages and posts are not translated automatically yet. Turn it on on the language's page.",
						'sitechorus'
					);
			}
		}
		return refusal;
	};

	const copyDirectly = async ( pairs ) => {
		setPhase( 'copying' );
		let copied = 0;
		let skipped = 0;
		const done = [];
		for ( const pair of pairs ) {
			// Closing the dialog stops the copies that have not started.
			if ( ! mounted.current ) {
				return;
			}
			try {
				const answer = await apiFetch( {
					path: `${ API }/content/${ pair.kind }/${ pair.id }/translations`,
					method: 'POST',
					data: { edition: pair.edition, method: 'copy' },
				} );
				copied++;
				changed.current = true;
				const translation =
					pair.kind === 'term' ? answer.term_id : answer.post_id;
				done.push( {
					key: `${ pair.kind }:${ pair.id }|${ pair.edition }`,
					kind: pair.kind,
					title:
						pair.title ||
						( answer.post && answer.post.title ) ||
						( answer.term && answer.term.title ) ||
						'',
					url: editUrl( config.urls, pair.kind, translation ),
					message: answer.html_removed
						? answer.html_removed.message
						: '',
				} );
			} catch ( error ) {
				if ( alreadyTranslated( error ) ) {
					skipped++;
				} else {
					done.push( {
						key: `${ pair.kind }:${ pair.id }|${ pair.edition }`,
						kind: pair.kind,
						title: pair.title || `#${ pair.id }`,
						failed: true,
						message: error && error.message ? error.message : '',
					} );
				}
			}
			if ( mounted.current ) {
				setLines( done.slice() );
			}
		}
		if ( ! mounted.current ) {
			return;
		}
		let sentence = sprintf(
			/* translators: 1: Number of items, 2: Language names. */
			_n(
				'Copied %1$s item into %2$s as a draft.',
				'Copied %1$s items into %2$s as drafts.',
				copied,
				'sitechorus'
			),
			formatNumber( copied ),
			names
		);
		if ( skipped ) {
			sentence +=
				' ' +
				sprintf(
					/* translators: %s: Number of items. */
					_n(
						'%s already had a version and was left as it is.',
						'%s already had a version and were left as they are.',
						skipped,
						'sitechorus'
					),
					formatNumber( skipped )
				);
		}
		setResult( sentence );
		setPhase( 'done' );
	};

	const start = async ( free = null, confirmed = null ) => {
		setProblem( null );
		setNotice( null );
		// Updates that need no new text are a run also by hand.
		if ( source === MANUAL && ! updates ) {
			let pairs = null;
			try {
				pairs = await directPairs(
					{ ...request, selection },
					( filter, limit ) =>
						apiFetch( {
							path: `${ API }/content?${ contentQuery(
								filter,
								limit
							) }`,
						} ).then( ( answer ) => answer.items || [] ),
					config.directCopies
				);
			} catch ( error ) {
				setProblem( problemFrom( error, config.urls, true ) );
				return;
			}
			if ( pairs ) {
				await copyDirectly( pairs );
				return;
			}
		}
		const data = take ? takeBody() : body();
		if ( free ) {
			// The free part: its own selection and its own stored estimate.
			data.selection = free.selection;
			data.confirm_estimate = free.estimate.id;
		} else if ( confirmed ) {
			// The run the person confirmed with "Buy … and translate all …".
			data.confirm_estimate = confirmed.id;
		} else if ( paid && estimate && estimate.id ) {
			data.confirm_estimate = estimate.id;
		}
		setStarted( free ? free.estimate : confirmed || estimate );
		setPhase( 'starting' );
		try {
			const answer = await apiFetch( {
				path: take
					? `${ API }/content/post/${ take.id }/conflicts`
					: `${ API }/jobs`,
				method: 'POST',
				data,
			} );
			if ( ! mounted.current ) {
				return;
			}
			if ( ! answer.job ) {
				setPhase( 'choose' );
				setProblem( {
					tone: 'warn',
					message:
						answer.note ||
						__(
							'Nothing matches the selection, so no run was started.',
							'sitechorus'
						),
				} );
				return;
			}
			changed.current = true;
			if ( autoTranslate && newPostOffer && ! take ) {
				const refusal = await turnOnAutoTranslation(
					newPostOffer.editions
				);
				if ( ! mounted.current ) {
					return;
				}
				setAutoTranslateRefusal( refusal );
			}
			let run = answer.job;
			if ( ! ACTIVE.includes( run.status ) && ! toBackground.current ) {
				// A run that only applies texts it already has can end before its start is answered. That answer names no items, so read them once.
				run = await apiFetch( {
					path: `${ API }/jobs/${ run.id }`,
				} ).catch( () => answer.job );
				if ( ! mounted.current ) {
					return;
				}
			}
			if ( toBackground.current ) {
				onClose( run, true );
				return;
			}
			showRun( run );
		} catch ( error ) {
			if ( ! mounted.current ) {
				return;
			}
			const found = problemFrom( error, config.urls, true );
			// A start that failed keeps the dialog open to say why.
			toBackground.current = false;
			setPhase( 'choose' );
			if ( found.estimate ) {
				setEstimate( found.estimate );
			}
			if ( found.refresh ) {
				setEstimateTick( ( tick ) => tick + 1 );
			}
			setProblem( found );
		}
	};

	// The credits of a purchase for a confirmed run arrived: start that run,
	// within its estimate and the monthly cap, as long as the dialog still
	// shows that estimate and it has not expired; otherwise make a new
	// estimate and ask again.
	useEffect( () => {
		if (
			! purchase ||
			purchase.status !== 'covered' ||
			! confirmedRun.current ||
			phase !== 'choose'
		) {
			return;
		}
		const confirmed = confirmedRun.current;
		confirmedRun.current = null;
		if (
			estimate &&
			estimate.id === confirmed.id &&
			estimateStillValid( confirmed, Date.now() )
		) {
			start( null, confirmed );
		} else {
			setEstimateTick( ( tick ) => tick + 1 );
		}
	}, [ purchase ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// What the finished run or copy did, for the notice of the screen behind it once it is current again.
	const finished = () => {
		if ( phase !== 'done' ) {
			return '';
		}
		if ( job ) {
			return sprintf(
				/* translators: 1: What the run translated, 2: How far it got, such as "1 of 2 done, 1 failed." */
				__( '%1$s: %2$s', 'sitechorus' ),
				job.title,
				runSummary( job )
			);
		}
		return result || '';
	};

	const close = ( background = false ) =>
		onClose(
			background && job ? job : null,
			changed.current,
			background ? '' : finished()
		);

	const free = source === UNSPAR && ! take ? freeRunLabels( estimate ) : null;
	// The free start's two actions stay together on the right, Cancel on the left.
	const split = Boolean( free && free.secondary && ! estimating );
	const label = free
		? free.primary
		: primaryLabel( source, estimate, Boolean( take ), again );
	const credits = creditsProblem( estimate );
	const waiting = source === UNSPAR ? purchaseCallout( purchase ) : null;
	// One callout at a time: a refusal, a changed price, the purchase in
	// the other tab (green once it arrived and the run is covered), or the
	// missing credits.
	const shown =
		problem ||
		notice ||
		priceChangeProblem( estimate ) ||
		( waiting && ( waiting.check || ! credits ) ? waiting : null ) ||
		credits;
	const blocked =
		! label ||
		estimating ||
		connecting ||
		! chosen ||
		! usable( chosen ) ||
		Boolean( credits ) ||
		Boolean( shown && ( shown.blocks || shown.retry ) );
	const updates = Boolean(
		estimate && estimate.items && estimate.items.update > 0
	);
	// A run that only updates makes no new translations to publish or save as drafts.
	const creates = ! updatesOnly( estimate );
	// Until the estimate answers, what the dialog said last, or its opener knows, keeps the words from changing.
	const updating =
		! take &&
		! again &&
		! strings &&
		! images &&
		( estimate
			? isUpdate( estimate )
			: wasUpdating.current || Boolean( request.update ) );
	wasUpdating.current = updating;
	// None of the texts changed, so no source has anything to do.
	const bare = updating && ! estimating && needsNoSource( estimate );
	const progress = job ? runProgress( job ) : null;
	const running = runningPhrase(
		started || estimate,
		progress ? progress.total : 0
	);

	return (
		<Modal
			title={
				updating
					? __( 'Update', 'sitechorus' )
					: __( 'Translate', 'sitechorus' )
			}
			className="sitechorus-admin sitechorus-translate"
			onRequestClose={ () => close( phase === 'running' ) }
			shouldCloseOnClickOutside={ false }
		>
			<div className="sc-dialog-body">
				<p className="sc-translate-what">
					<strong>
						{ whatSentence(
							request,
							runNames,
							estimate,
							updating
						) }
					</strong>
					{ request.change && phase === 'choose' && (
						<>
							{ ' ' }
							<a href={ request.change }>
								{ __( 'Change', 'sitechorus' ) }
								<span className="screen-reader-text">
									{ ' ' }
									{ __( 'what to translate', 'sitechorus' ) }
								</span>
							</a>
						</>
					) }
				</p>
				{ phase === 'choose' &&
					! take &&
					imagesSentence( estimate ) && (
						<p
							className="sc-translate-images sc-muted"
							data-sitechorus-images
						>
							{ imagesSentence( estimate ) }
						</p>
					) }
				{ phase === 'choose' &&
					! take &&
					! estimating &&
					! selection.job_items_failed_of &&
					leftAsIsSentence( estimate ) && (
						<p
							className="sc-translate-others sc-muted"
							data-sitechorus-left-as-is
						>
							{ leftAsIsSentence( estimate ) }
						</p>
					) }
				{ phase === 'choose' &&
					! estimating &&
					! includeUnpublished &&
					leftOutSentence( estimate ) && (
						<p
							className="sc-translate-left-out"
							data-sitechorus-left-out
						>
							{ leftOutSentence( estimate ) }{ ' ' }
							<Button
								variant="link"
								onClick={ () => setIncludeUnpublished( true ) }
							>
								{ __( 'Include', 'sitechorus' ) }
							</Button>
						</p>
					) }
				{ phase === 'choose' && includeUnpublished && (
					<p className="sc-translate-left-out sc-muted">
						{ __(
							'Unpublished items are included. Their translations stay as unpublished as their originals.',
							'sitechorus'
						) }
					</p>
				) }
				{ phase === 'choose' &&
					! estimating &&
					adaptedSentence( estimate ) && (
						<p
							className="sc-translate-left-out sc-muted"
							data-sitechorus-adapted
						>
							{ adaptedSentence( estimate ) }
						</p>
					) }
				{ phase === 'choose' &&
					againable &&
					( again || ( estimate && estimate.existing > 0 ) ) && (
						<div className="sc-translate-again">
							<div className="sc-field sc-check">
								<label htmlFor="sitechorus-dialog-again">
									<input
										type="checkbox"
										id="sitechorus-dialog-again"
										checked={ again }
										aria-describedby="sitechorus-dialog-again-help"
										onChange={ ( event ) => {
											setAgain( event.target.checked );
											if ( ! event.target.checked ) {
												setIncludeEdited( false );
											}
										} }
									/>{ ' ' }
									{ __( 'Translate again', 'sitechorus' ) }
								</label>
								<p
									className="sc-help"
									id="sitechorus-dialog-again-help"
								>
									{ __(
										"Translate the versions that already exist again, every part, with today's notes and glossary.",
										'sitechorus'
									) }
								</p>
							</div>
							{ again && (
								<div className="sc-field sc-check">
									<label htmlFor="sitechorus-dialog-include-edited">
										<input
											type="checkbox"
											id="sitechorus-dialog-include-edited"
											checked={ includeEdited }
											aria-describedby="sitechorus-dialog-include-edited-help"
											onChange={ ( event ) =>
												setIncludeEdited(
													event.target.checked
												)
											}
										/>{ ' ' }
										{ __(
											'Also translate parts edited by hand again',
											'sitechorus'
										) }
									</label>
									<p
										className="sc-help"
										id="sitechorus-dialog-include-edited-help"
									>
										{ __(
											'Parts you changed in a translation stay as they are unless you tick this.',
											'sitechorus'
										) }
									</p>
								</div>
							) }
						</div>
					) }

				{ phase === 'choose' && (
					<>
						<fieldset
							className="sc-choices sc-choices--stack"
							hidden={ bare }
						>
							<legend className="sc-label">
								{ __(
									'How do you want to translate?',
									'sitechorus'
								) }
							</legend>
							{ sources === null && (
								<div
									className="sc-skeleton"
									aria-hidden="true"
								/>
							) }
							{ ( listed || [] ).map( ( item ) => {
								const off = ! usable( item );
								const help = sourceHelp(
									item,
									names,
									Boolean( config.canManage ),
									updating
								);
								const link = sourceLink( item, config.urls );
								if ( item.id === UNSPAR ) {
									return (
										<UnSparCard
											key={ item.id }
											item={ item }
											off={ off }
											help={ help }
											checked={ source === item.id }
											canManage={ Boolean(
												config.canManage
											) }
											connecting={ connecting }
											estimate={
												source === item.id &&
												isUnsparEstimate( estimate )
													? estimate
													: null
											}
											onChoose={ () => choose( item.id ) }
											onConnect={ connect }
										/>
									);
								}
								return (
									<label
										key={ item.id }
										className={ `sc-choice${
											off ? ' sc-choice--off' : ''
										}` }
										htmlFor={ `sitechorus-dialog-source-${ item.id }` }
									>
										<input
											type="radio"
											id={ `sitechorus-dialog-source-${ item.id }` }
											name="sitechorus-dialog-source"
											value={ item.id }
											checked={ source === item.id }
											disabled={ off }
											onChange={ () => choose( item.id ) }
										/>
										<span>
											<b>{ item.label }</b>
											{ help && (
												<span className="sc-choice-help">
													{ help }
													{ link && (
														<>
															{ ' ' }
															<a
																href={
																	link.url
																}
															>
																{ link.label }
															</a>
														</>
													) }
												</span>
											) }
										</span>
									</label>
								);
							} ) }
						</fieldset>

						<div
							className="sc-translate-estimate"
							aria-live="polite"
							aria-busy={ estimating }
						>
							{ estimating && (
								<>
									<div
										className="sc-skeleton"
										aria-hidden="true"
									/>
									<p className="screen-reader-text">
										{ __( 'Estimating…', 'sitechorus' ) }
									</p>
								</>
							) }
							{ ! estimating &&
								estimate &&
								! onlyIndirect( estimate ) &&
								( source === UNSPAR &&
								isUnsparEstimate( estimate ) ? (
									<UnSparLine
										estimate={ estimate }
										source={ unspar || null }
										onToggle={ () =>
											setChosenQuality(
												quality === 'standard'
													? 'economy'
													: 'standard'
											)
										}
									/>
								) : (
									<EstimateLine estimate={ estimate } />
								) ) }
							{ ! estimating && (
								<IndirectLine estimate={ estimate } />
							) }
							{ ! estimating &&
								estimate &&
								! label &&
								! onlyIndirect( estimate ) && (
									<p className="sc-muted">
										{ source === MANUAL &&
											! updating &&
											__(
												'Nothing to copy: every item already has a version in these languages.',
												'sitechorus'
											) }
										{ source === MANUAL &&
											updating &&
											__(
												'There is nothing to start here. Open the translation in the editor or side by side.',
												'sitechorus'
											) }
										{ source !== MANUAL &&
											again &&
											__(
												'Nothing to translate again: none of these items has a version that can be translated again.',
												'sitechorus'
											) }
										{ source !== MANUAL &&
											! again &&
											( estimate.indirect_left_out
												? __(
														'Nothing to translate: every other item is up to date or waits for you.',
														'sitechorus'
													)
												: __(
														'Nothing to translate: every item is up to date or waits for you.',
														'sitechorus'
													) ) }
									</p>
								) }
							{ shown && (
								<Problem
									problem={ shown }
									onRetry={ () => {
										if ( shown.connect ) {
											connect();
											return;
										}
										setProblem( null );
										setEstimateTick( ( tick ) => tick + 1 );
									} }
									onBuy={ buy }
									onCheck={ checkAgain }
								/>
							) }
						</div>

						<div className="sc-translate-then">
							{ take && (
								<p>
									{ __(
										'The new translation replaces your text in this part. The other parts stay as they are.',
										'sitechorus'
									) }
								</p>
							) }
							{ ! take &&
								(
									( strings && stringsThenLines() ) ||
									( images && mediaThenLines() ) ||
									( again && againThenLines( covered ) ) ||
									thenLines(
										covered,
										creation,
										updates,
										creates
									)
								).map( ( line ) => (
									<p key={ line }>{ line }</p>
								) ) }
							{ creation && creates && ! changingStatus && (
								<Button
									variant="link"
									onClick={ () => setChangingStatus( true ) }
								>
									{ __( 'Change', 'sitechorus' ) }
									<span className="screen-reader-text">
										{ ' ' }
										{ __(
											'what happens with new translations',
											'sitechorus'
										) }
									</span>
								</Button>
							) }
							{ creation && creates && changingStatus && (
								<fieldset className="sc-choices">
									<legend className="screen-reader-text">
										{ __(
											'New translations',
											'sitechorus'
										) }
									</legend>
									{ [
										[
											'publish',
											__(
												'Publish right away',
												'sitechorus'
											),
										],
										[
											'draft',
											__(
												'Save as drafts',
												'sitechorus'
											),
										],
									].map( ( [ value, title ] ) => (
										<label
											key={ value }
											className="sc-choice"
											htmlFor={ `sitechorus-dialog-publish-${ value }` }
										>
											<input
												type="radio"
												id={ `sitechorus-dialog-publish-${ value }` }
												name="sitechorus-dialog-publish"
												value={ value }
												checked={ status === value }
												onChange={ () =>
													setStatus( value )
												}
											/>
											{ title }
										</label>
									) ) }
								</fieldset>
							) }
							{ ! take &&
								! updating &&
								newPostLines.map( ( line ) => (
									<p
										key={ line }
										data-sitechorus-auto-translate-line
									>
										{ line }
									</p>
								) ) }
							{ ! take && ! updating && newPostOffer && (
								<div className="sc-field sc-check">
									<label htmlFor="sitechorus-dialog-auto-translate-new">
										<input
											type="checkbox"
											id="sitechorus-dialog-auto-translate-new"
											checked={ autoTranslate }
											aria-describedby="sitechorus-dialog-auto-translate-new-help"
											onChange={ ( event ) =>
												setAutoTranslate(
													event.target.checked
												)
											}
										/>{ ' ' }
										{ __(
											'Also translate new pages and posts automatically',
											'sitechorus'
										) }
									</label>
									<p
										className="sc-help"
										id="sitechorus-dialog-auto-translate-new-help"
									>
										{ newPostOffer.help }
									</p>
								</div>
							) }
						</div>
					</>
				) }

				{ phase !== 'choose' && (
					<div
						className="sc-translate-progress"
						aria-live="polite"
						data-sitechorus-progress
					>
						{ phase === 'starting' && (
							<p>
								<Spinner />{ ' ' }
								{ __( 'Starting the run…', 'sitechorus' ) }
							</p>
						) }
						{ autoTranslateRefusal && (
							<div
								className="sc-callout sc-callout--warn"
								data-sitechorus-auto-translate-refusal
							>
								<p>{ autoTranslateRefusal }</p>
							</div>
						) }
						{ progress && (
							<>
								<div
									className="sc-progress sc-progress--accent"
									role="progressbar"
									aria-valuemin={ 0 }
									aria-valuemax={ progress.total }
									aria-valuenow={ progress.done }
									aria-label={ job.title }
								>
									<i
										style={ {
											width: progressShares( progress )
												.worked,
										} }
									/>
									{ progressShares( progress ).failed && (
										<i
											className="sc-progress-failed"
											style={ {
												width: progressShares(
													progress
												).failed,
											} }
										/>
									) }
								</div>
								<p>
									{ phase === 'done'
										? sprintf(
												/* translators: 1: What the run translated, 2: How far it got, such as "1 of 2 done, 1 failed." */
												__(
													'%1$s: %2$s',
													'sitechorus'
												),
												job.title,
												runSummary( job )
											)
										: runningSentence(
												running,
												runNames,
												progress,
												updating
											) }
								</p>
								{ job.paused && (
									<p data-sitechorus-paused>
										{ job.paused.sentence }
									</p>
								) }
							</>
						) }
						{ phase === 'copying' && (
							<p>
								<Spinner />{ ' ' }
								{ sprintf(
									/* translators: %s: Language names. */
									__( 'Copying into %s…', 'sitechorus' ),
									names
								) }
							</p>
						) }
						{ lines.length > 0 && (
							<ul className="sc-translate-lines">
								{ collapseTerms( lines ).map( ( line ) => (
									<li
										key={ line.key }
										className={
											line.failed
												? 'sc-translate-failed'
												: ''
										}
									>
										{ lineSentence( line ) }
										{ line.failed &&
											phase === 'done' &&
											job &&
											onRetry && (
												<>
													{ ' ' }
													<Button
														variant="secondary"
														size="small"
														onClick={ () =>
															onRetry(
																retryRequest(
																	job
																)
															)
														}
													>
														{ __(
															'Retry',
															'sitechorus'
														) }
														<span className="screen-reader-text">
															{ ' ' }
															{ line.title }
														</span>
													</Button>
												</>
											) }
										{ line.url && (
											<>
												{ ' · ' }
												<a href={ line.url }>
													{ __(
														'Open',
														'sitechorus'
													) }
													<span className="screen-reader-text">
														{ ' ' }
														{ line.title }
													</span>
												</a>
											</>
										) }
									</li>
								) ) }
							</ul>
						) }
						{ result && (
							<p data-sitechorus-result>
								<strong>{ result }</strong>{ ' ' }
								<a href={ config.urls.translations }>
									{ __( 'Open Translations', 'sitechorus' ) }
								</a>
							</p>
						) }
						{ phase === 'done' && job && (
							<IndirectLine estimate={ job.estimate } />
						) }
						{ phase === 'done' && job && job.cost_sentence && (
							<p data-sitechorus-cost>{ job.cost_sentence }</p>
						) }
						{ phase === 'done' && job && (
							<p>
								<a href={ config.urls.job + job.id }>
									{ __( 'Open the run', 'sitechorus' ) }
								</a>
							</p>
						) }
					</div>
				) }
			</div>
			<div
				className={
					phase === 'choose' && split
						? 'sc-dialog-foot sc-dialog-foot--split'
						: 'sc-dialog-foot'
				}
				ref={ foot }
			>
				{ phase === 'choose' && paid && ! bare && (
					<span className="sc-grow">
						{ sentLine( source, updating ) }
					</span>
				) }
				{ phase === 'choose' && (
					<>
						<Button variant="secondary" onClick={ () => close() }>
							{ __( 'Cancel', 'sitechorus' ) }
						</Button>
						<span
							className={
								split ? 'sc-dialog-actions' : 'sc-contents'
							}
						>
							{ split && (
								<Button
									variant="secondary"
									onClick={ () =>
										buy( estimate.purchase_url, estimate )
									}
								>
									{ free.secondary }
								</Button>
							) }
							<Button
								variant="primary"
								disabled={ blocked }
								accessibleWhenDisabled
								onClick={ () =>
									start( free ? estimate.free_run : null )
								}
							>
								{ estimating || ! sources
									? __( 'Estimating…', 'sitechorus' )
									: label ||
										( updating
											? __( 'Update', 'sitechorus' )
											: __(
													'Translate',
													'sitechorus'
												) ) }
							</Button>
						</span>
					</>
				) }
				{ ( phase === 'running' || phase === 'starting' ) && (
					<Button
						variant="secondary"
						onClick={ () => {
							// While the run starts, the dialog closes with it once the start answers.
							if ( phase === 'starting' ) {
								toBackground.current = true;
								return;
							}
							close( true );
						} }
					>
						{ __( 'Run in the background', 'sitechorus' ) }
					</Button>
				) }
				{ phase === 'done' && (
					<Button variant="primary" onClick={ () => close() }>
						{ __( 'Close', 'sitechorus' ) }
					</Button>
				) }
			</div>
		</Modal>
	);
}
