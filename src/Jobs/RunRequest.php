<?php
/**
 * A request to estimate or start a run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Support\ServiceError;

/**
 * What a run is asked to do: the selection and editions, the source, the
 * creation status for new translations, the estimate that confirms it,
 * the operation (`run`, `take` of one decided part, or `again` and
 * `again_all`, which translate existing translations again, from the
 * body's `again` and `include_edited`), the source's run
 * options (`source_options`, such as UnSpar's `quality`) and, for a new
 * estimate, the one it replaces (`previous_estimate`), so the estimate can
 * say why the price changed.
 *
 * `automatic` marks an automatic run and says which kind it is: `update`
 * for an automatic update (`Jobs\AutoUpdates`), which only updates existing
 * translations, and `new` for the automatic translation of new pages and
 * posts (`Jobs\AutoTranslations`), which only creates them. Both need no
 * confirmed estimate (turning the feature on is the standing approval) and
 * refuse to start when the provider reports missing credits. Empty for a
 * run a person or a tool starts. Only SiteChorus sets it; no request body
 * can (`from_body()` never does).
 */
final class RunRequest {

	public const STATUSES = array( 'draft', 'publish' );

	/**
	 * A run a person or a tool starts.
	 */
	public const STARTED = '';

	/**
	 * An automatic update of existing translations.
	 */
	public const AUTOMATIC_UPDATE = 'update';

	/**
	 * An automatic translation of new pages and posts.
	 */
	public const AUTOMATIC_NEW = 'new';

	/**
	 * Create a request.
	 *
	 * @param Selection   $selection        Selection.
	 * @param array       $editions         Target editions (empty for a retry).
	 * @phpstan-param list<string> $editions
	 * @param string      $source           Source ID, empty to keep a retried run's.
	 * @param string|null $status           `draft` or `publish`, null for the default.
	 * @param string|null $confirm_estimate Estimate ID.
	 * @param string      $operation        `run`, `take`, `again` or `again_all`.
	 * @param string      $key              Decision key of a `take`.
	 * @param array       $source_options   The source's run options.
	 * @phpstan-param array<string,string> $source_options
	 * @param string|null $previous_estimate The estimate a new estimate replaces.
	 * @param string      $automatic        `update` or `new` for an automatic run, empty otherwise.
	 */
	public function __construct(
		public readonly Selection $selection,
		public readonly array $editions,
		public readonly string $source,
		public readonly ?string $status = null,
		public readonly ?string $confirm_estimate = null,
		public readonly string $operation = Job::OPERATION_RUN,
		public readonly string $key = '',
		public readonly array $source_options = array(),
		public readonly ?string $previous_estimate = null,
		public readonly string $automatic = self::STARTED
	) {
	}

	/**
	 * Whether SiteChorus starts the run by itself.
	 *
	 * @return bool
	 */
	public function is_automatic(): bool {
		return self::STARTED !== $this->automatic;
	}

	/**
	 * Whether the request translates again.
	 *
	 * @return bool
	 */
	public function is_again(): bool {
		return Job::translates_again( $this->operation );
	}

	/**
	 * The same request for another selection, with the same editions,
	 * source, status, operation and options and no estimate.
	 *
	 * @param Selection $selection Selection.
	 * @return self
	 */
	public function for_selection( Selection $selection ): self {
		return new self( $selection, $this->editions, $this->source, $this->status, null, $this->operation, $this->key, $this->source_options, null, $this->automatic );
	}

	/**
	 * The same request with another operation: a retry takes the operation
	 * of the run it retries.
	 *
	 * @param string $operation Operation.
	 * @return self
	 */
	public function with_operation( string $operation ): self {
		return new self( $this->selection, $this->editions, $this->source, $this->status, $this->confirm_estimate, $operation, $this->key, $this->source_options, $this->previous_estimate, $this->automatic );
	}

	/**
	 * The operation a body asks for: `again` when it sets `again`,
	 * `again_all` with `include_edited` too, else `run`. Translate again
	 * works on pages and posts, so a selection of theme and plugin texts or
	 * of images refuses it, and `include_edited` needs `again`.
	 *
	 * @param array<string,mixed> $body      Body.
	 * @param Selection           $selection The body's selection, checked.
	 * @return string
	 * @throws ServiceError `sitechorus_invalid_parameter`.
	 */
	public static function operation( array $body, Selection $selection ): string {
		$again    = $body['again'] ?? false;
		$included = $body['include_edited'] ?? false;

		foreach ( array(
			'again'          => $again,
			'include_edited' => $included,
		) as $name => $value ) {
			if ( ! is_bool( $value ) ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: %s: Field name. */
					sprintf( __( 'Send %s as true or false.', 'sitechorus' ), $name ),
					array( 'params' => array( $name => __( 'True or false.', 'sitechorus' ) ) )
				);
				throw $refusal;
			}
		}

		if ( $included && ! $again ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'include_edited goes with again: it includes the parts edited by hand when pages are translated again.', 'sitechorus' ),
				array( 'params' => array( 'include_edited' => __( 'Only with "again": true.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		if ( $again && ( $selection->is_strings() || $selection->names_media() ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Translate again works on pages and posts.', 'sitechorus' ),
				array( 'params' => array( 'again' => __( 'Only with posts and pages in the selection.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		if ( ! $again ) {
			return Job::OPERATION_RUN;
		}

		return $included ? Job::OPERATION_AGAIN_ALL : Job::OPERATION_AGAIN;
	}

	/**
	 * Checked run options of a source: an object of text values.
	 *
	 * @param mixed $options `source_options` as sent.
	 * @return array<string,string>
	 * @throws ServiceError `sitechorus_invalid_parameter`.
	 */
	public static function source_options( mixed $options ): array {
		if ( null === $options ) {
			return array();
		}

		if ( ! is_array( $options ) || ( array() !== $options && array_is_list( $options ) ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Send source_options as an object, such as { "quality": "standard" }.', 'sitechorus' ),
				array( 'params' => array( 'source_options' => __( 'An object of options.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		$checked = array();

		foreach ( $options as $name => $value ) {
			if ( ! is_string( $value ) ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: %s: Option name, such as "quality". */
					sprintf( __( 'Send source_options.%s as text.', 'sitechorus' ), (string) $name ),
					array( 'params' => array( 'source_options.' . $name => __( 'Text.', 'sitechorus' ) ) )
				);
				throw $refusal;
			}

			$checked[ (string) $name ] = $value;
		}

		return $checked;
	}

	/**
	 * A request from the body of `POST /jobs` or `POST /jobs/estimate`.
	 *
	 * @param array<string,mixed> $body Body.
	 * @return self
	 * @throws ServiceError When a field is missing or wrong.
	 */
	public static function from_body( array $body ): self {
		$parsed = Selection::parse( $body['selection'] ?? null, $body['editions'] ?? null );
		$source = $body['source'] ?? null;

		if ( Selection::FAILED_OF !== $parsed['selection']->kind && ( ! is_string( $source ) || '' === $source ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Name the translation source with "source", for example "wordpress-ai".', 'sitechorus' ),
				array( 'params' => array( 'source' => __( 'This parameter is required.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		$previous = $body['previous_estimate'] ?? null;

		return new self(
			$parsed['selection'],
			$parsed['editions'],
			is_string( $source ) ? $source : '',
			self::status( $body['status'] ?? null ),
			self::confirmation( $body['confirm_estimate'] ?? null ),
			// A retry takes the operation of the run it retries (`JobService`), so `again` sent with it is ignored.
			Selection::FAILED_OF === $parsed['selection']->kind ? Job::OPERATION_RUN : self::operation( $body, $parsed['selection'] ),
			'',
			self::source_options( $body['source_options'] ?? null ),
			is_string( $previous ) && '' !== $previous ? $previous : null
		);
	}

	/**
	 * A checked creation status.
	 *
	 * @param mixed $status Status sent.
	 * @return string|null
	 * @throws ServiceError `sitechorus_invalid_status`.
	 */
	public static function status( mixed $status ): ?string {
		if ( null === $status ) {
			return null;
		}

		if ( ! is_string( $status ) || ! in_array( $status, self::STATUSES, true ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_status', __( 'New translations are saved as "draft" or "publish".', 'sitechorus' ), array( 'status' => $status ) );
			throw $refusal;
		}

		return $status;
	}

	/**
	 * A checked estimate ID.
	 *
	 * @param mixed $estimate Estimate ID sent.
	 * @return string|null
	 * @throws ServiceError `sitechorus_invalid_parameter`.
	 */
	public static function confirmation( mixed $estimate ): ?string {
		if ( null === $estimate || '' === $estimate ) {
			return null;
		}

		if ( ! is_string( $estimate ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Pass the estimate ID as text in "confirm_estimate".', 'sitechorus' ),
				array( 'params' => array( 'confirm_estimate' => __( 'An estimate ID.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		return $estimate;
	}
}
