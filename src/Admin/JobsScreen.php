<?php
/**
 * The Jobs screen and the Job screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Api\JobsController;
use SiteChorus\Api\NextStep;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\FailedItems;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobErrors;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\JobView;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Term;

/**
 * SiteChorus → Jobs (`ux.md` 5.12): every translation run with its
 * progress, cost and state, newest first, and the Job screen
 * (`sitechorus-jobs&job=<id>`) with its items, "Stop" and the retry of
 * failed items. Server-rendered from `GET /jobs` and `GET /jobs/{id}`;
 * works without JavaScript. While a run works, the admin script follows
 * it (`GET /jobs/{id}` every five seconds, `data-sitechorus-job`) and
 * reloads the parts that changed; the list reloads its runs while one
 * works (`data-sitechorus-refresh`). Without JavaScript, "Refresh"
 * reloads the page.
 *
 * Problems are the plain sentences the run stored with each failed item
 * (from `SourceFailure` and the error catalogue) and the item's next step
 * with its link, never a provider's own text. Next to a Retry button, a
 * next step that only says to retry is left out.
 */
final class JobsScreen {

	public const NONCE_ACTION = 'sitechorus_jobs';
	public const NONCE_FIELD  = 'sitechorus_jobs_nonce';

	/**
	 * Runs per page.
	 */
	public const PAGE_SIZE = 50;

	/**
	 * Chips of the list and the run statuses each one lists.
	 */
	private const CHIPS = array(
		'running'   => array( Job::QUEUED, Job::RUNNING ),
		'done'      => array( Job::DONE ),
		'cancelled' => array( Job::CANCELLED ),
		'failed'    => array( Job::FAILED ),
		'all'       => array(),
	);

	/**
	 * The refusal of the last form submission.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * Screen load: handle "Stop", then redirect.
	 */
	public static function on_load(): void {
		$redirect = self::handle();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Handle "Stop this run". Checks the nonce and the capability before
	 * reading any input, and calls the service of `POST /jobs/{id}/cancel`.
	 *
	 * @return string|null Address to redirect to, null to render the screen.
	 */
	public static function handle(): ?string {
		self::$error = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to stop runs on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$job = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';

		try {
			( new JobService() )->cancel( Actor::current(), $job, false );
		} catch ( ServiceError $error ) {
			self::$error = $error;
			return null;
		}

		return Screens::url(
			Screens::JOBS,
			array(
				'job'    => $job,
				'notice' => 'stopped',
			)
		);
	}

	/**
	 * Render the list, a run, or the stop confirmation.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the translation runs of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$job = Ui::query_arg( 'job' );

		if ( '' === $job ) {
			self::render_list();
			return;
		}

		try {
			$run = ( new JobService() )->get( Actor::current(), $job );

			// The API shows a stored estimate to whoever made it; the Jobs screen lists runs only.
			if ( Job::ESTIMATED === $run['status'] ) {
				$refusal = JobErrors::not_found( $job );
				throw $refusal;
			}
		} catch ( ServiceError $error ) {
			Ui::page_start(
				__( 'Run', 'sitechorus' ),
				array(
					'back'       => Screens::url( Screens::JOBS ),
					'back_label' => __( 'Jobs', 'sitechorus' ),
				)
			);
			Ui::notice( 'error', $error->getMessage() );
			Ui::page_end();
			return;
		}

		$run['items'] = JobsController::items_with_next_steps( $run );

		if ( 'stop' === Ui::query_arg( 'view' ) ) {
			self::render_stop( $run );
			return;
		}

		self::render_job( $run );
	}

	/**
	 * The list of runs.
	 */
	private static function render_list(): void {
		$chip    = Ui::query_arg( 'status' );
		$chip    = isset( self::CHIPS[ $chip ] ) ? $chip : 'all';
		$before  = Ui::query_arg( 'before' );
		$page    = ( new JobService() )->page( Actor::current(), self::CHIPS[ $chip ], self::PAGE_SIZE, '' === $before ? null : $before );
		$active  = array_filter( $page['items'], static fn ( array $job ): bool => in_array( $job['status'], Job::ACTIVE, true ) );
		$filters = array();
		$labels  = array(
			'running'   => __( 'Running', 'sitechorus' ),
			'done'      => __( 'Done', 'sitechorus' ),
			'cancelled' => __( 'Stopped', 'sitechorus' ),
			'failed'    => __( 'Failed', 'sitechorus' ),
			'all'       => __( 'All', 'sitechorus' ),
		);

		$table  = new JobsTable();
		$counts = $table->counts();

		foreach ( self::CHIPS as $name => $statuses ) {
			$count = array() === $statuses ? array_sum( $counts ) : array_sum( array_intersect_key( $counts, array_flip( $statuses ) ) );

			if ( 'failed' === $name ) {
				// Runs that finished with failed items are listed among the failed runs too.
				$count += $table->done_with_failed_items();
			}

			$filters[] = array(
				'label'   => $labels[ $name ],
				'count'   => $count,
				'url'     => Screens::url( Screens::JOBS, 'all' === $name ? array() : array( 'status' => $name ) ),
				'current' => $name === $chip,
			);
		}

		Ui::page_start( __( 'Jobs', 'sitechorus' ), array( 'intro' => __( 'Translation runs, newest first. A run translates or updates a set of pages in the background.', 'sitechorus' ) ) );
		Ui::chip_filters( '', $filters );

		echo '<section class="sc-card" aria-labelledby="sitechorus-jobs-title"' . ( array() === $active ? '' : ' data-sitechorus-refresh="jobs"' ) . '><h2 id="sitechorus-jobs-title" class="screen-reader-text">' . esc_html__( 'Runs', 'sitechorus' ) . '</h2>';

		if ( array() === $page['items'] ) {
			if ( 'all' === $chip ) {
				Ui::empty_state( __( 'No runs yet.', 'sitechorus' ), __( 'Start one from Translations or from a page\'s editor.', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS ), __( 'Open Translations', 'sitechorus' ), true );
			} else {
				Ui::empty_state( __( 'No runs here.', 'sitechorus' ), __( 'Runs with this state show up here.', 'sitechorus' ), Screens::url( Screens::JOBS ), __( 'Show all runs', 'sitechorus' ) );
			}

			echo '</section>';
			Ui::page_end( array( 'wp sitechorus jobs list' ), array( 'GET /wp-json/sitechorus/v1/jobs' ) );
			return;
		}

		Ui::table_start(
			array(
				array( 'label' => __( 'Run', 'sitechorus' ) ),
				array( 'label' => __( 'Started', 'sitechorus' ) ),
				array( 'label' => __( 'Progress', 'sitechorus' ) ),
				array( 'label' => __( 'Cost', 'sitechorus' ) ),
				array( 'label' => __( 'State', 'sitechorus' ) ),
				array(
					'label'  => __( 'Action', 'sitechorus' ),
					'hidden' => true,
				),
			),
			__( 'Runs', 'sitechorus' )
		);

		foreach ( $page['items'] as $job ) {
			$id              = (string) $job['id'];
			$title           = (string) $job['title'];
			$progress        = JobView::work_progress( $job );
			$failed          = $progress['failed'];
			$url             = Screens::url( Screens::JOBS, array( 'job' => $id ) );
			[ $tone, $word ] = Labels::run_chip( (string) $job['status'], $failed );

			echo '<tr' . ( Job::FAILED === $job['status'] || $failed > 0 ? ' class="sc-attention"' : '' ) . '>';
			Ui::cell_start( __( 'Run', 'sitechorus' ) );
			echo '<a class="sc-strong" href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a></td>';
			Ui::cell_start( __( 'Started', 'sitechorus' ) );
			echo esc_html( self::ago( $job['created_at'] ?? null ) ) . '<div class="sc-muted sc-small">' . esc_html( Labels::run_starter( (array) $job['by'] ) ) . '</div></td>';
			Ui::cell_start( __( 'Progress', 'sitechorus' ), 'sc-progress-cell' );
			Ui::progress( $progress['done'], $progress['total'], $title, (string) $job['summary'], in_array( $job['status'], Job::ACTIVE, true ), $failed );

			if ( null !== $job['paused'] ) {
				echo '<p class="sc-paused">' . esc_html( (string) $job['paused']['sentence'] ) . '</p>';
			}

			echo '</td>';
			Ui::cell( __( 'Cost', 'sitechorus' ), Labels::run_cost( $job ) );
			Ui::cell_start( __( 'State', 'sitechorus' ) );
			Ui::chip( $tone, $word, '', '', Job::RUNNING === $job['status'] );
			echo '</td>';
			Ui::cell_start( '', 'sc-actions' );

			if ( in_array( $job['status'], Job::ACTIVE, true ) && true !== $job['cancel_requested'] ) {
				Ui::link(
					Screens::url(
						Screens::JOBS,
						array(
							'job'  => $id,
							'view' => 'stop',
						)
					),
					__( 'Stop', 'sitechorus' ),
					'secondary',
					$title,
					true
				);
			} else {
				Ui::link( $url, __( 'Open', 'sitechorus' ), 'secondary', $title );
			}

			echo '</td></tr>';
		}//end foreach

		Ui::table_end();

		if ( null !== $page['next'] ) {
			echo '<nav class="sc-actions-bar sc-pages" aria-label="' . esc_attr__( 'Pages', 'sitechorus' ) . '">';
			Ui::link(
				Screens::url(
					Screens::JOBS,
					array_filter(
						array(
							'status' => 'all' === $chip ? '' : $chip,
							'before' => $page['next'],
						)
					)
				),
				/* translators: %d: Runs per page. */
				sprintf( __( 'Next %d', 'sitechorus' ), self::PAGE_SIZE )
			);
			echo '</nav>';
		}

		if ( array() !== $active ) {
			echo '<div class="sc-actions-bar" data-sitechorus-no-js>';
			Ui::link( Screens::url( Screens::JOBS, 'all' === $chip ? array() : array( 'status' => $chip ) ), __( 'Refresh', 'sitechorus' ), 'link' );
			echo '</div>';
		}

		echo '</section>';
		Ui::page_end( array( 'wp sitechorus jobs list' ), array( 'GET /wp-json/sitechorus/v1/jobs?status=running' ) );
	}

	/**
	 * The Job screen.
	 *
	 * @param array<string,mixed> $run Run as `GET /jobs/{id}` describes it, items with their next steps.
	 */
	private static function render_job( array $run ): void {
		$id              = (string) $run['id'];
		$active          = in_array( $run['status'], Job::ACTIVE, true );
		$items           = array_values( array_filter( (array) $run['items'], 'is_array' ) );
		$failed          = array_values( array_filter( $items, static fn ( array $item ): bool => JobItem::FAILED === $item['status'] ) );
		$settled         = ( new FailedItems() )->settled( $id );
		$retryable       = array_values( array_filter( $failed, static fn ( array $item ): bool => ! isset( $settled[ (string) $item['id'] ] ) ) );
		$stopping        = true === $run['cancel_requested'];
		[ $tone, $word ] = Labels::run_chip( (string) $run['status'], count( $failed ) );

		Ui::page_start(
			(string) $run['title'],
			array(
				'back'          => Screens::url( Screens::JOBS ),
				'back_label'    => __( 'Jobs', 'sitechorus' ),
				'chip'          => array( $tone, $stopping && $active ? __( 'Stopping', 'sitechorus' ) : $word ),
				'action'        => $active && ! $stopping ? Screens::url(
					Screens::JOBS,
					array(
						'job'  => $id,
						'view' => 'stop',
					)
				) : '',
				'action_label'  => __( 'Stop', 'sitechorus' ),
				// Stopping is not the next step a person expects of a running run, so it is a secondary button, as in the list.
				'action_class'  => '',
				'action_dialog' => true,
				'intro'         => self::intro( $run ),
			)
		);

		Ui::result_notice(
			array(
				'started' => array( 'success', __( 'The run started. It works in the background, and this page follows it.', 'sitechorus' ) ),
				'stopped' => array( 'success', __( 'Stopped the run. Items already translated stay.', 'sitechorus' ) ),
			)
		);

		// The Translate page without JavaScript could not turn on the automatic translation the person ticked.
		if ( 'started' === Ui::query_arg( 'notice' ) && 'failed' === Ui::query_arg( 'auto_translate' ) ) {
			$language = ( new EditionRegistry() )->find( Ui::query_arg( 'edition' ) );

			Ui::notice(
				'warning',
				__( 'New pages and posts are not translated automatically yet. Turn it on on the language\'s page.', 'sitechorus' ),
				null === $language ? Screens::url( Screens::LANGUAGES ) : Screens::url(
					Screens::LANGUAGES,
					array(
						'view'    => 'edit',
						'edition' => $language->id,
					)
				),
				/* translators: %s: Language name. */
				null === $language ? __( 'Open Languages', 'sitechorus' ) : sprintf( __( 'Edit %s', 'sitechorus' ), $language->name )
			);
		}

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		$progress = (array) $run['progress'];

		echo '<div class="sc-stack" data-sitechorus-job="' . esc_attr( $id ) . '" data-sitechorus-job-status="' . esc_attr( (string) $run['status'] ) . '" data-sitechorus-job-done="' . esc_attr( (string) (int) ( $progress['done'] ?? 0 ) ) . '" data-sitechorus-job-paused="' . esc_attr( (string) ( $run['paused']['next_try_at'] ?? '' ) ) . '">';

		$sentence = (string) $run['summary'];

		if ( $active ) {
			echo '<section class="sc-card sc-card--pad sc-stack" aria-label="' . esc_attr__( 'Progress', 'sitechorus' ) . '">';
			$worked = JobView::work_progress( $run );
			Ui::progress( $worked['done'], $worked['total'], (string) $run['title'], $sentence, true, count( $failed ) );
			echo '<div class="sc-row" data-sitechorus-no-js>';
			Ui::link( Screens::url( Screens::JOBS, array( 'job' => $id ) ), __( 'Refresh', 'sitechorus' ), 'link' );
			echo '</div></section>';
		}

		// Failed items a later run has translated since are not offered again.
		if ( ! $active && array() !== $retryable ) {
			self::render_failed( $run, $retryable );
		}

		TranslatePage::render_indirect( (array) $run['estimate'] );

		self::render_items( $run, $items, $settled );
		echo '</div>';

		Ui::page_end(
			array( 'wp sitechorus jobs show ' . $id, $active ? 'wp sitechorus jobs cancel ' . $id : 'wp sitechorus jobs retry ' . $id . ' --dry-run' ),
			array( 'GET /wp-json/sitechorus/v1/jobs/' . $id, $active ? 'POST /wp-json/sitechorus/v1/jobs/' . $id . '/cancel' : 'POST /wp-json/sitechorus/v1/jobs {"selection":{"job_items_failed_of":"' . $id . '"}}' )
		);
	}

	/**
	 * The sentence under the title: who started the run and with what
	 * source (the progress card says how far it is), with the pause while
	 * its source is down, or how it ended and what it cost (`ux.md` 5.12).
	 *
	 * @param array<string,mixed> $run Run.
	 * @return string
	 */
	public static function intro( array $run ): string {
		$counts  = (array) $run['counts'];
		$source  = ( new Registry() )->find( (string) $run['source'] );
		$label   = null === $source ? (string) $run['source'] : $source->label();
		$quality = ( (array) $run['estimate'] )['quality'] ?? null;

		$by        = (array) $run['by'];
		$automatic = 'automatic' === ( $by['channel'] ?? null );
		$with      = match ( $quality ) {
			/* translators: %s: Source name, such as "UnSpar". */
			'economy'  => sprintf( __( '%s, economy quality', 'sitechorus' ), $label ),
			/* translators: %s: Source name, such as "UnSpar". */
			'standard' => sprintf( __( '%s, standard quality', 'sitechorus' ), $label ),
			default    => $label,
		};

		$paused = is_array( $run['paused'] ?? null ) ? ' ' . (string) $run['paused']['sentence'] : '';

		// An automatic run names the person who turned it on.
		$turned_on_by = $automatic ? Labels::starter_name( $by ) : '';

		// The progress card under the intro says how far the run is.
		if ( in_array( $run['status'], Job::ACTIVE, true ) && $automatic ) {
			return ( '' === $turned_on_by
				? sprintf(
					/* translators: 1: Time span, such as "6 minutes ago", 2: Source name, such as "UnSpar, economy quality". */
					__( 'Started automatically %1$s. %2$s.', 'sitechorus' ),
					self::ago( $run['created_at'] ?? null ),
					$with
				)
				: sprintf(
					/* translators: 1: Time span, such as "6 minutes ago", 2: Name of the person who turned automatic updates or translations on, 3: Source name, such as "UnSpar, economy quality". */
					__( 'Started automatically %1$s (turned on by %2$s). %3$s.', 'sitechorus' ),
					self::ago( $run['created_at'] ?? null ),
					$turned_on_by,
					$with
				) ) . $paused;
		}

		if ( in_array( $run['status'], Job::ACTIVE, true ) ) {
			// A starter who no longer exists leaves only where the run came from ("Started 6 minutes ago, in the admin.").
			return ( '' === Labels::starter_name( $by )
				? sprintf(
					/* translators: 1: Time span, such as "6 minutes ago", 2: Where the run was started, such as "in the admin" or "WP-CLI", 3: Source name, such as "UnSpar, economy quality". */
					__( 'Started %1$s, %2$s. %3$s.', 'sitechorus' ),
					self::ago( $run['created_at'] ?? null ),
					Labels::run_starter( $by ),
					$with
				)
				: sprintf(
					/* translators: 1: Time span, such as "6 minutes ago", 2: Who and from where, such as "Lena Hartmann, in the admin", 3: Source name, such as "UnSpar, economy quality". */
					__( 'Started %1$s by %2$s. %3$s.', 'sitechorus' ),
					self::ago( $run['created_at'] ?? null ),
					Labels::run_starter( $by ),
					$with
				) ) . $paused;
		}

		$start   = strtotime( (string) ( $run['started_at'] ?? $run['created_at'] ?? '' ) );
		$end     = strtotime( (string) ( $run['finished_at'] ?? '' ) );
		$planned = (array) ( $run['estimate']['items'] ?? array() );
		// Items that waited for a person before the run started were not translated.
		$finished = (int) ( $counts[ JobItem::DONE ] ?? 0 ) + (int) ( $counts[ JobItem::PENDING_UPDATE ] ?? 0 ) + max( 0, (int) ( $counts[ JobItem::KEPT_FOR_DECISION ] ?? 0 ) - (int) ( $planned[ JobItem::KEPT_FOR_DECISION ] ?? 0 ) );
		$failed   = (int) ( $counts[ JobItem::FAILED ] ?? 0 );
		$parts    = array();

		if ( $automatic ) {
			$parts[] = '' === $turned_on_by
				? __( 'Started automatically.', 'sitechorus' )
				/* translators: %s: Name of the person who turned automatic updates or translations on. */
				: sprintf( __( 'Started automatically (turned on by %s).', 'sitechorus' ), $turned_on_by );
		}

		$parts[] = false !== $start && false !== $end
			/* translators: %s: Time span, such as "4 minutes". */
			? sprintf( Job::CANCELLED === $run['status'] ? __( 'Stopped after %s.', 'sitechorus' ) : __( 'Done in %s.', 'sitechorus' ), human_time_diff( $start, max( $start, $end ) ) )
			: ( Job::CANCELLED === $run['status'] ? __( 'Stopped.', 'sitechorus' ) : __( 'Done.', 'sitechorus' ) );

		// Each number has its own plural form, as in "1 item translated, 2 failed.".
		$parts[] = $failed > 0
			? sprintf(
				/* translators: 1: Items translated, such as "1 item translated", 2: Items that failed, such as "2 failed". */
				__( '%1$s, %2$s.', 'sitechorus' ),
				/* translators: %s: Number of items translated. */
				sprintf( _n( '%s item translated', '%s items translated', $finished, 'sitechorus' ), number_format_i18n( $finished ) ),
				/* translators: %s: Number of items that failed. */
				sprintf( _n( '%s failed', '%s failed', $failed, 'sitechorus' ), number_format_i18n( $failed ) )
			)
			/* translators: %s: Items translated. */
			: sprintf( _n( '%s item translated.', '%s items translated.', $finished, 'sitechorus' ), number_format_i18n( $finished ) );

		$parts[] = self::money_line( $run, $label );

		return implode( ' ', array_filter( $parts ) );
	}

	/**
	 * What the run was estimated at and what it used, in the source's unit:
	 * "Estimated 24 credits, charged 22. 2 credits were not needed and are
	 * back on your account." Credits are reserved at the provider, so the
	 * ones a run did not need come back, and the line says so only when
	 * some did. Words and characters reserve nothing there, so nothing
	 * comes back: "Estimated 9,800 words, sent 9,500 words." Free sources
	 * have none, and By hand sends nothing anywhere.
	 *
	 * @param array<string,mixed> $run   Run.
	 * @param string              $label Source name.
	 * @return string
	 */
	public static function money_line( array $run, string $label ): string {
		if ( ManualSource::ID === $run['source'] ) {
			return __( 'Nothing was sent anywhere.', 'sitechorus' );
		}

		if ( true !== $run['paid'] ) {
			return '';
		}

		$unit     = (string) $run['unit'];
		$estimate = (array) $run['estimate'];
		$planned  = is_numeric( $estimate['cost'] ?? null ) ? (float) $estimate['cost'] : (float) $run['reserved'];

		if ( 'words' === $unit ) {
			return sprintf(
				/* translators: 1: Words estimated, such as "9,800 words", 2: Words sent, 3: Source name. */
				__( 'Estimated %1$s, sent %2$s. %3$s does not report a price.', 'sitechorus' ),
				Labels::amount( $planned, $unit ),
				Labels::amount( (int) $run['spent'], $unit ),
				$label
			);
		}

		if ( 'credits' !== $unit ) {
			return sprintf(
				/* translators: 1: Amount estimated, such as "12,000 characters", 2: Amount sent. */
				__( 'Estimated %1$s, sent %2$s.', 'sitechorus' ),
				Labels::amount( $planned, $unit ),
				Labels::amount( (int) $run['spent'], $unit )
			);
		}

		$line = sprintf(
			/* translators: 1: Credits estimated, such as "24 credits", 2: Credits charged. */
			__( 'Estimated %1$s, charged %2$s.', 'sitechorus' ),
			Labels::amount( $planned, $unit ),
			number_format_i18n( (int) $run['spent'] )
		);
		$back = (int) $run['released'];

		if ( $back > 0 ) {
			/* translators: %s: Number of credits. */
			$line .= ' ' . sprintf( _n( '%s credit was not needed and is back on your account.', '%s credits were not needed and are back on your account.', $back, 'sitechorus' ), number_format_i18n( $back ) );
		}

		return $line;
	}

	/**
	 * The card above the items when some failed: what went wrong, and
	 * "Retry 2 failed items", a new run of exactly those through the
	 * Translate dialog. The old run stays as it was.
	 *
	 * @param array<string,mixed>       $run    Run.
	 * @param list<array<string,mixed>> $failed Failed items.
	 */
	private static function render_failed( array $run, array $failed ): void {
		$reasons = array();

		foreach ( $failed as $item ) {
			$message = is_array( $item['error'] ?? null ) ? (string) ( $item['error']['message'] ?? '' ) : '';

			if ( '' !== $message ) {
				$reasons[ $message ] = ( $reasons[ $message ] ?? 0 ) + 1;
			}
		}

		$count = count( $failed );
		/* translators: %s: Number of items. */
		$sentence = sprintf( _n( '%s item failed.', '%s items failed.', $count, 'sitechorus' ), number_format_i18n( $count ) );

		foreach ( array_slice( $reasons, 0, 2, true ) as $message => $times ) {
			$sentence .= ' ' . ( $times > 1 && $count > 1 ? sprintf( '%s (%s)', $message, number_format_i18n( $times ) ) : $message );
		}

		echo '<section class="sc-card sc-card--pad sc-stack sc-card--bad" aria-labelledby="sitechorus-failed-title"><h2 id="sitechorus-failed-title">' . esc_html__( 'Failed items', 'sitechorus' ) . '</h2>';
		echo '<p>' . esc_html( $sentence ) . '</p><div class="sc-row">';
		/* translators: %s: Number of items. */
		TranslateButton::render( sprintf( _n( 'Retry %s failed item', 'Retry %s failed items', $count, 'sitechorus' ), number_format_i18n( $count ) ), TranslateRequest::failed_of( (string) $run['id'] ) );
		echo '</div></section>';
	}

	/**
	 * The items table.
	 *
	 * @param array<string,mixed>       $run     Run.
	 * @param list<array<string,mixed>> $items   Items.
	 * @param array<string,string>      $settled Failed items that are settled, by item ID: `later_run` or `in_order` (`FailedItems`).
	 */
	private static function render_items( array $run, array $items, array $settled = array() ): void {
		$registry = new EditionRegistry();

		Ui::card_start( __( 'Items', 'sitechorus' ), 'sitechorus-items-title', '', '', '', sprintf( /* translators: %s: Number of items. */ _n( '%s item', '%s items', count( $items ), 'sitechorus' ), number_format_i18n( count( $items ) ) ) );
		Ui::table_start(
			array(
				array( 'label' => __( 'Item', 'sitechorus' ) ),
				array( 'label' => __( 'Language', 'sitechorus' ) ),
				array( 'label' => __( 'State', 'sitechorus' ) ),
				array( 'label' => __( 'Note', 'sitechorus' ) ),
				array(
					'label'  => __( 'Action', 'sitechorus' ),
					'hidden' => true,
				),
			),
			__( 'Items of the run', 'sitechorus' )
		);

		foreach ( $items as $item ) {
			$object          = (array) $item['object'];
			$hidden          = null === $object['id'];
			$ref             = new ObjectRef( (string) $object['kind'], (int) $object['id'] );
			$title           = is_string( $item['title'] ?? null ) ? $item['title'] : null;
			$edition         = $registry->find( (string) $item['edition'] );
			$name            = null === $edition ? (string) $item['edition'] : $edition->name;
			[ $tone, $word ] = Labels::item_status( (string) $item['status'] );

			echo '<tr' . ( JobItem::FAILED === $item['status'] ? ' class="sc-attention"' : '' ) . '>';
			Ui::cell_start( __( 'Item', 'sitechorus' ) );

			if ( $hidden ) {
				echo '<span class="sc-muted">' . esc_html__( 'An item you may not see', 'sitechorus' ) . '</span>';
			} elseif ( null === $title ) {
				// An object that is gone has no title.
				/* translators: %d: ID. */
				echo '<span class="sc-muted">' . esc_html( sprintf( __( 'Item %d', 'sitechorus' ), $ref->id ) ) . '</span>';
			} else {
				echo '<span class="sc-strong">' . esc_html( '' === $title ? __( '(no title)', 'sitechorus' ) : $title ) . '</span><div class="sc-muted sc-small">' . esc_html( self::type_name( $ref ) ) . '</div>';
			}

			echo '</td>';
			Ui::cell( __( 'Language', 'sitechorus' ), $name );
			Ui::cell_start( __( 'State', 'sitechorus' ) );
			Ui::chip( $tone, $word, '', '', JobItem::RUNNING === $item['status'] );
			echo '</td>';
			$settle = JobItem::FAILED === $item['status'] ? ( $settled[ (string) $item['id'] ] ?? null ) : null;
			$later  = null !== $settle;

			Ui::cell_start( __( 'Note', 'sitechorus' ), 'sc-note' );
			self::render_note( $item, JobItem::FAILED === $item['status'] && ! in_array( $run['status'], Job::ACTIVE, true ) && ! $later, $later );

			if ( ! $hidden && FailedItems::LATER_RUN === $settle ) {
				echo '<div class="sc-muted sc-small">' . esc_html__( 'A later run translated it.', 'sitechorus' ) . '</div>';
			} elseif ( ! $hidden && FailedItems::IN_ORDER === $settle ) {
				echo '<div class="sc-muted sc-small">' . esc_html( self::original_gone( $ref ) ? __( 'Its original is gone or in the trash.', 'sitechorus' ) : __( 'It is up to date now.', 'sitechorus' ) ) . '</div>';
			}

			echo '</td>';
			Ui::cell_start( '', 'sc-actions' );

			if ( ! $later && ! $hidden ) {
				self::render_item_action( $run, $item, $ref, $title ?? '', $name );
			}

			echo '</td></tr>';
		}//end foreach

		Ui::table_end();
		Ui::card_end();
	}

	/**
	 * Whether a failed item's post, term or image is gone, or in the trash:
	 * that puts the item in order, as nothing is left to translate.
	 *
	 * @param ObjectRef $ref The item's object.
	 * @return bool
	 */
	private static function original_gone( ObjectRef $ref ): bool {
		if ( ObjectRef::TERM === $ref->kind ) {
			return ! get_term( $ref->id ) instanceof WP_Term;
		}

		if ( ObjectRef::POST !== $ref->kind && JobItem::KIND_MEDIA !== $ref->kind ) {
			return false;
		}

		$post = get_post( $ref->id );

		return ! $post instanceof WP_Post || 'trash' === $post->post_status;
	}

	/**
	 * An item's note: the sentence the run stored, and for a failure its
	 * next step with its link. Next to a Retry button, a step that only
	 * says to retry is left out, and a failed item that is settled since (a
	 * later run translated it, or it is in order now) needs no next step.
	 *
	 * @param array<string,mixed> $item    Item.
	 * @param bool                $retry   Whether the item offers Retry.
	 * @param bool                $settled Whether the failed item needs nothing more.
	 */
	private static function render_note( array $item, bool $retry = false, bool $settled = false ): void {
		$error = is_array( $item['error'] ?? null ) ? $item['error'] : null;
		$note  = is_string( $item['note'] ?? null ) ? $item['note'] : '';

		if ( null !== $error ) {
			// The note of a translation made from another one names their languages; its message, for tools, names post IDs.
			$indirect = 'sitechorus_tracks_other_source' === ( $error['code'] ?? '' ) && '' !== $note;

			echo '<span>' . esc_html( $indirect ? $note : (string) ( $error['message'] ?? '' ) ) . '</span>';

			if ( $settled ) {
				return;
			}

			$step = is_array( $error['next_step'] ?? null ) ? $error['next_step'] : array();
			$next = $indirect ? '' : (string) ( $step['text'] ?? '' );
			$link = is_array( $step['link'] ?? null ) ? $step['link'] : null;

			if ( $retry && NextStep::only_retries( (string) ( $error['code'] ?? '' ), $step ) ) {
				return;
			}

			if ( '' !== $next || null !== $link ) {
				echo '<div class="sc-muted sc-small">' . esc_html( $next );

				if ( null !== $link ) {
					echo ' ';
					Ui::link( (string) ( $link['url'] ?? '' ), (string) ( $link['label'] ?? '' ), 'link' );
				}

				echo '</div>';
			}

			return;
		}//end if

		if ( '' !== $note ) {
			echo esc_html( $note );
			return;
		}

		if ( (int) $item['parts_updated'] > 0 || (int) $item['parts_kept'] > 0 ) {
			$sentence = sprintf(
				/* translators: %s: Number of parts. */
				_n( '%s part updated', '%s parts updated', (int) $item['parts_updated'], 'sitechorus' ),
				number_format_i18n( (int) $item['parts_updated'] )
			);

			if ( (int) $item['parts_kept'] > 0 ) {
				/* translators: %s: Number of parts. */
				$sentence .= ', ' . sprintf( _n( '%s kept for your decision', '%s kept for your decision', (int) $item['parts_kept'], 'sitechorus' ), number_format_i18n( (int) $item['parts_kept'] ) );
			}

			echo esc_html( $sentence . '.' );
		}
	}

	/**
	 * An item's action: "Open side by side" for a translated post, "Retry"
	 * for a failed item (a new run of that item through the Translate
	 * dialog), the translated term, or for an image, whose texts live on the
	 * attachment, "Open the image".
	 *
	 * @param array<string,mixed> $run   Run.
	 * @param array<string,mixed> $item  Item.
	 * @param ObjectRef           $ref   The item's object.
	 * @param string              $title Title, for screen readers.
	 * @param string              $name  Language name.
	 */
	private static function render_item_action( array $run, array $item, ObjectRef $ref, string $title, string $name ): void {
		/* translators: 1: Title, 2: Language name. */
		$subject = sprintf( __( '%1$s in %2$s', 'sitechorus' ), '' === $title ? sprintf( '#%d', $ref->id ) : $title, $name );

		if ( JobItem::KIND_STRING === $ref->kind ) {
			if ( JobItem::FAILED === $item['status'] && ! in_array( $run['status'], Job::ACTIVE, true ) ) {
				TranslateButton::render( __( 'Retry', 'sitechorus' ), TranslateRequest::strings( array( $ref->id ), array( (string) $item['edition'] ), 'jobs' ), 'secondary', $title, $subject );
			} elseif ( JobItem::DONE === $item['status'] ) {
				Ui::link( Screens::url( Screens::STRINGS, array( 'edition' => (string) $item['edition'] ) ), __( 'Open Strings', 'sitechorus' ), 'link', $subject );
			}

			return;
		}

		if ( JobItem::KIND_MEDIA === $ref->kind ) {
			// An image's texts live on the attachment: retry them, or open the image, whose Languages box shows them.
			if ( JobItem::FAILED === $item['status'] && ! in_array( $run['status'], Job::ACTIVE, true ) ) {
				TranslateButton::render( __( 'Retry', 'sitechorus' ), TranslateRequest::objects( array( $ref ), array( (string) $item['edition'] ), 'jobs' ), 'secondary', $title, $subject );
			} elseif ( JobItem::DONE === $item['status'] && current_user_can( 'edit_post', $ref->id ) ) {
				Ui::link( admin_url( 'post.php?post=' . $ref->id . '&action=edit' ), __( 'Open the image', 'sitechorus' ), 'link', $subject );
			}

			return;
		}

		if ( JobItem::FAILED === $item['status'] && ! in_array( $run['status'], Job::ACTIVE, true ) ) {
			TranslateButton::render( __( 'Retry', 'sitechorus' ), TranslateRequest::objects( array( $ref ), array( (string) $item['edition'] ), 'jobs' ), 'secondary', $title, $subject );
			return;
		}

		$translation = is_int( $item['translation'] ?? null ) ? $item['translation'] : 0;

		if ( $translation < 1 || ! in_array( $item['status'], array( JobItem::DONE, JobItem::KEPT_FOR_DECISION, JobItem::PENDING_UPDATE ), true ) ) {
			return;
		}

		if ( ObjectRef::TERM === $ref->kind ) {
			Ui::link( admin_url( 'term.php?tag_ID=' . $translation ), __( 'Open', 'sitechorus' ), 'link', $subject );
			return;
		}

		Ui::link(
			Screens::url(
				Screens::COMPARE,
				array(
					'kind'    => 'post',
					'id'      => (string) $ref->id,
					'edition' => (string) $item['edition'],
				)
			),
			__( 'Open side by side', 'sitechorus' ),
			'link',
			$subject
		);
	}

	/**
	 * "Stop this run?" (`ux.md` 5.12).
	 *
	 * @param array<string,mixed> $run Run.
	 */
	private static function render_stop( array $run ): void {
		$id    = (string) $run['id'];
		$close = Screens::url( Screens::JOBS, array( 'job' => $id ) );
		$title = __( 'Stop this run?', 'sitechorus' );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => (string) $run['title'],
				'intro'      => __( 'Items that have not started are stopped; the item being translated finishes.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( $title, 'sitechorus-stop-title', $close );
		echo '<div class="sc-dialog-body"><p><strong>' . esc_html( (string) $run['title'] ) . '</strong></p>';

		if ( ! in_array( $run['status'], Job::ACTIVE, true ) ) {
			echo '<p>' . esc_html__( 'This run already ended, so there is nothing to stop.', 'sitechorus' ) . '</p></div>';
			echo '<div class="sc-dialog-foot"><a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Close', 'sitechorus' ) . '</a></div>';
			Ui::dialog_end();
			Ui::page_end();
			return;
		}

		echo '<p>' . esc_html( true === $run['paid'] ? __( 'Items already translated stay. Parts not started are not charged.', 'sitechorus' ) : __( 'Items already translated stay.', 'sitechorus' ) ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( Screens::url( Screens::JOBS, array( 'job' => $id ) ) ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="job" value="' . esc_attr( $id ) . '" />';
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Keep it running', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Stop the run', 'sitechorus' ) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		Ui::page_end( array( 'wp sitechorus jobs cancel ' . $id ), array( 'POST /wp-json/sitechorus/v1/jobs/' . $id . '/cancel' ) );
	}

	/**
	 * A time as "6 minutes ago".
	 *
	 * @param mixed $iso ISO 8601 time.
	 * @return string
	 */
	private static function ago( mixed $iso ): string {
		$time = is_string( $iso ) ? strtotime( $iso ) : false;

		/* translators: %s: Time span, such as "6 minutes". */
		return false === $time ? '' : sprintf( __( '%s ago', 'sitechorus' ), human_time_diff( $time ) );
	}

	/**
	 * Singular name of an item's type: "Page", "Category".
	 *
	 * @param ObjectRef $ref Object.
	 * @return string
	 */
	private static function type_name( ObjectRef $ref ): string {
		if ( JobItem::KIND_STRING === $ref->kind ) {
			return __( 'Theme or plugin text', 'sitechorus' );
		}

		if ( JobItem::KIND_MEDIA === $ref->kind ) {
			// The item translates the image's texts, not a page.
			return __( 'Image texts', 'sitechorus' );
		}

		if ( ObjectRef::TERM === $ref->kind ) {
			$term     = get_term( $ref->id );
			$taxonomy = $term instanceof WP_Term ? get_taxonomy( $term->taxonomy ) : false;

			return false !== $taxonomy && is_string( $taxonomy->labels->singular_name ?? null ) ? $taxonomy->labels->singular_name : '';
		}

		$type = get_post_type_object( (string) get_post_type( $ref->id ) );

		return null !== $type && is_string( $type->labels->singular_name ?? null ) ? $type->labels->singular_name : '';
	}
}
