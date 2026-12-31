<?php
/**
 * Where a person returns after connecting UnSpar.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\TranslationsFilter;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\Selection;
use SiteChorus\Support\ServiceError;

/**
 * The `return` of `POST /sources/unspar/connect`: the screen the person
 * started from (`overview`, `translations`, `editor`, `strings`,
 * `settings`, or `translate`, the Translate dialog's page without
 * JavaScript), with what they selected, their options, the post and the
 * Translations filter (for `translate`, the page's own arguments). The
 * plugin keeps these values under the approval's `state` and builds the
 * address itself when the person comes back; it never redirects to an
 * address it was given.
 */
final class ReturnAddress {

	public const SCREENS = array( 'overview', 'translations', 'editor', 'strings', 'settings', 'translate' );

	/**
	 * Largest stored selection and options, as JSON.
	 */
	private const MAX_JSON = 8192;

	/**
	 * The values to store, checked.
	 *
	 * @param mixed $value `return` as sent.
	 * @return array{screen:string,selection:array<mixed>|null,options:array<mixed>|null,post_id:int|null,filter:array<string,string>}
	 * @throws ServiceError When it is not one of the screens or a value has the wrong shape.
	 */
	public static function check( mixed $value ): array {
		if ( ! is_array( $value ) || ! is_string( $value['screen'] ?? null ) || ! in_array( $value['screen'], self::SCREENS, true ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				/* translators: %s: The screens, such as "overview, translations". */
				sprintf( __( 'Name the screen to come back to in return.screen: one of %s.', 'sitechorus' ), implode( ', ', self::SCREENS ) ),
				array( 'params' => array( 'return.screen' => 'enum' ) )
			);
			throw $refusal;
		}

		$unknown = array_diff( array_keys( $value ), array( 'screen', 'selection', 'options', 'post_id', 'filter' ) );

		if ( array() !== $unknown ) {
			$refusal = ServiceError::invalid(
				'sitechorus_unknown_field',
				/* translators: %s: Field name. */
				sprintf( __( 'The return address has no field called "%s".', 'sitechorus' ), (string) reset( $unknown ) ),
				array( 'field' => 'return.' . (string) reset( $unknown ) )
			);
			throw $refusal;
		}

		$selection = $value['selection'] ?? null;
		$options   = $value['options'] ?? null;
		$post_id   = $value['post_id'] ?? null;
		$filter    = $value['filter'] ?? array();

		foreach ( array(
			'selection' => $selection,
			'options'   => $options,
		) as $name => $part ) {
			if ( null !== $part && ( ! is_array( $part ) || strlen( (string) wp_json_encode( $part ) ) > self::MAX_JSON ) ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: %s: Field name, such as "return.selection". */
					sprintf( __( 'Send %s as an object of at most 8 KB.', 'sitechorus' ), 'return.' . $name ),
					array( 'params' => array( 'return.' . $name => 'object' ) )
				);
				throw $refusal;
			}
		}

		if ( null !== $post_id && ( ! is_int( $post_id ) || $post_id < 1 ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Send return.post_id as the ID of a post.', 'sitechorus' ), array( 'params' => array( 'return.post_id' => 'integer' ) ) );
			throw $refusal;
		}

		if ( ! is_array( $filter ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Send return.filter as the filters of Translations, such as {"edition": "de", "status": "missing"}.', 'sitechorus' ), array( 'params' => array( 'return.filter' => 'object' ) ) );
			throw $refusal;
		}

		$strings = array();

		foreach ( $filter as $key => $filter_value ) {
			if ( is_string( $key ) && is_scalar( $filter_value ) ) {
				$strings[ sanitize_key( $key ) ] = sanitize_text_field( (string) $filter_value );
			}
		}

		return array(
			'screen'    => $value['screen'],
			'selection' => is_array( $selection ) ? $selection : null,
			'options'   => is_array( $options ) ? $options : null,
			'post_id'   => is_int( $post_id ) ? $post_id : null,
			'filter'    => $strings,
		);
	}

	/**
	 * The address of the stored screen, always a SiteChorus or WordPress
	 * admin screen of this site. The Translations filter is read again as
	 * the screen reads its own address, so only its known filters pass.
	 *
	 * @param array<string,mixed>  $stored Stored values.
	 * @param array<string,string> $extra  Query arguments to add, such as the notice.
	 * @return string
	 */
	public static function url( array $stored, array $extra = array() ): string {
		$screen = is_string( $stored['screen'] ?? null ) ? $stored['screen'] : 'settings';

		switch ( $screen ) {
			case 'overview':
				return Screens::url( Screens::OVERVIEW, $extra );

			case 'translations':
				$filter = is_array( $stored['filter'] ?? null ) ? $stored['filter'] : array();

				return Screens::url( Screens::TRANSLATIONS, TranslationsFilter::from_args( $filter, new EditionRegistry() )->args() + $extra );

			case 'strings':
				return Screens::url( Screens::STRINGS, $extra );

			case 'translate':
				$args = is_array( $stored['filter'] ?? null ) && array() !== $stored['filter'] ? $stored['filter'] : self::request_args( $stored );

				// Read again as the page reads its own address, so only its known arguments pass.
				return TranslateRequest::from_args( array_filter( $args, 'is_string' ), new EditionRegistry(), get_current_user_id() )->url( $extra );

			case 'editor':
				$post_id = is_int( $stored['post_id'] ?? null ) ? $stored['post_id'] : 0;
				$link    = $post_id > 0 && current_user_can( 'edit_post', $post_id ) ? get_edit_post_link( $post_id, 'url' ) : null;

				return is_string( $link ) && '' !== $link ? add_query_arg( array_map( 'rawurlencode', $extra ), $link ) : Screens::url( Screens::OVERVIEW, $extra );

			default:
				return SettingsScreen::url( array( 'tab' => 'sources' ) + $extra );
		}//end switch
	}

	/**
	 * The arguments of the Translate dialog's page for a stored selection
	 * and the languages of its options, with `again` and `include_edited`
	 * when the dialog translated again.
	 *
	 * @param array<string,mixed> $stored Stored values.
	 * @return array<string,string>
	 */
	private static function request_args( array $stored ): array {
		$selection = is_array( $stored['selection'] ?? null ) ? $stored['selection'] : array();
		$options   = is_array( $stored['options'] ?? null ) ? $stored['options'] : array();
		$editions  = implode( ',', array_filter( is_array( $options['editions'] ?? null ) ? $options['editions'] : array(), 'is_string' ) );
		$args      = '' === $editions ? array() : array( 'editions' => $editions );

		// A dialog that translated again reopens with "Translate again" ticked; the request keeps it only for posts and pages.
		if ( true === ( $options['again'] ?? null ) ) {
			$args['again'] = '1';

			if ( true === ( $options['include_edited'] ?? null ) ) {
				$args['include_edited'] = '1';
			}
		}
		$keys = static fn ( mixed $objects ): string => implode(
			',',
			array_filter(
				array_map(
					static fn ( mixed $ref ): string => is_array( $ref ) && is_string( $ref['kind'] ?? null ) && is_int( $ref['id'] ?? null ) ? $ref['kind'] . ':' . $ref['id'] : '',
					is_array( $objects ) ? $objects : array()
				)
			)
		);

		if ( is_scalar( $selection[ Selection::FAILED_OF ] ?? null ) ) {
			return array( 'failed_of' => (string) $selection[ Selection::FAILED_OF ] );
		}

		if ( is_array( $selection[ TranslateRequest::TAKE ] ?? null ) ) {
			$take = $selection[ TranslateRequest::TAKE ];

			return array(
				'objects'  => 'post:' . ( is_int( $take['id'] ?? null ) ? $take['id'] : 0 ),
				'editions' => is_string( $take['edition'] ?? null ) ? $take['edition'] : '',
				'take'     => is_string( $take['key'] ?? null ) ? $take['key'] : '',
			);
		}

		if ( is_array( $selection[ Selection::STRINGS ][ Selection::IDS ] ?? null ) ) {
			return $args + array( 'strings' => implode( ',', array_map( 'intval', $selection[ Selection::STRINGS ][ Selection::IDS ] ) ) );
		}

		if ( is_array( $selection[ Selection::OBJECTS ] ?? null ) ) {
			return $args + array( 'objects' => $keys( $selection[ Selection::OBJECTS ] ) );
		}

		$filter = is_array( $selection[ Selection::FILTER ] ?? null ) ? $selection[ Selection::FILTER ] : array();
		$string = static fn ( string $name ): string => is_scalar( $filter[ $name ] ?? null ) ? (string) $filter[ $name ] : '';

		foreach ( array(
			'edition' => $string( 'edition' ),
			'status'  => 'true' === $string( 'conflicts' ) ? 'decision' : ( 'any' === $string( 'status' ) ? '' : $string( 'status' ) ),
			'type'    => '' !== $string( 'post_type' ) ? 'post:' . $string( 'post_type' ) : ( '' !== $string( 'taxonomy' ) ? 'term:' . $string( 'taxonomy' ) : '' ),
			'search'  => $string( 'search' ),
			'author'  => $string( 'author' ),
		) as $name => $value ) {
			if ( '' !== $value ) {
				$args[ $name ] = $value;
			}
		}

		return $args;
	}
}
