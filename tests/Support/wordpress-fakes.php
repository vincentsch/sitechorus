<?php
/**
 * In-memory stand-ins for the few WordPress functions unit tests touch.
 *
 * They behave like WordPress for the cases the tests use: options are stored
 * and returned as given, and missing options return the default.
 *
 * @package SiteChorus\Tests
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile, PEAR.NamingConventions.ValidClassName -- Fakes of core functions and classes, under WordPress's names.

$GLOBALS['sitechorus_fake_options'] = array();
$GLOBALS['sitechorus_fake_filters'] = array();
$GLOBALS['sitechorus_fake_caps']    = array();

/**
 * Reset the fake options store, the filters added and the capabilities granted.
 */
function sitechorus_fake_reset(): void {
	$GLOBALS['sitechorus_fake_options'] = array();
	$GLOBALS['sitechorus_fake_filters'] = array();
	$GLOBALS['sitechorus_fake_caps']    = array();
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default_value = false ) {
		return array_key_exists( $name, $GLOBALS['sitechorus_fake_options'] ) ? $GLOBALS['sitechorus_fake_options'][ $name ]['value'] : $default_value;
	}

	function update_option( $name, $value, $autoload = null ) {
		$previous = $GLOBALS['sitechorus_fake_options'][ $name ] ?? null;

		$GLOBALS['sitechorus_fake_options'][ $name ] = array(
			'value'    => $value,
			'autoload' => null === $autoload ? ( $previous['autoload'] ?? null ) : $autoload,
		);

		return true;
	}

	function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
		if ( array_key_exists( $name, $GLOBALS['sitechorus_fake_options'] ) ) {
			return false;
		}

		return update_option( $name, $value, $autoload );
	}

	function delete_option( $name ) {
		unset( $GLOBALS['sitechorus_fake_options'][ $name ] );

		return true;
	}

	function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
		return json_encode( $value, $flags, $depth );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		unset( $domain );

		return $text;
	}

	function _n( $single, $plural, $number, $domain = 'default' ) {
		unset( $domain );

		return 1 === $number ? $single : $plural;
	}
}

if ( ! function_exists( 'esc_sql' ) ) {
	function esc_sql( $data ) {
		return addslashes( (string) $data );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	// Like WordPress's: no tags, no line breaks or tabs, no runs of spaces, trimmed.
	function sanitize_text_field( $str ) {
		$text = strip_tags( (string) $str );
		$text = (string) preg_replace( '/[\r\n\t ]+/', ' ', $text );

		return trim( $text );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text ) ) );
	}
}

if ( ! function_exists( 'wp_html_excerpt' ) ) {
	function wp_html_excerpt( $str, $count, $more = null ) {
		$text  = wp_strip_all_tags( $str );
		$start = mb_substr( $text, 0, $count );

		return $start === $text ? $text : trim( $start ) . $more;
	}
}

if ( ! function_exists( 'wp_basename' ) ) {
	function wp_basename( $path, $suffix = '' ) {
		return urldecode( basename( str_replace( array( '%2F', '%5C' ), '/', urlencode( $path ) ), $suffix ) );
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return rtrim( $GLOBALS['sitechorus_fake_home'] ?? 'https://example.org', '/' ) . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) );
	}

	function untrailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' );
	}

	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The fake of wp_parse_url().
	}

	function wp_cache_delete( $key, $group = '' ) {
		unset( $key, $group );

		return true;
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['sitechorus_fake_filters'][ $hook_name ][] = array( $callback, (int) $accepted_args, (int) $priority );

		return true;
	}

	function remove_filter( $hook_name, $callback, $priority = 10 ) {
		$before = $GLOBALS['sitechorus_fake_filters'][ $hook_name ] ?? array();

		$GLOBALS['sitechorus_fake_filters'][ $hook_name ] = array_values( array_filter( $before, static fn ( array $added ): bool => $added[0] !== $callback || (int) $priority !== $added[2] ) );

		return count( $before ) !== count( $GLOBALS['sitechorus_fake_filters'][ $hook_name ] );
	}

	function has_filter( $hook_name, $callback = false ) {
		foreach ( $GLOBALS['sitechorus_fake_filters'][ $hook_name ] ?? array() as $added ) {
			if ( false === $callback || $added[0] === $callback ) {
				return false === $callback ? true : $added[2];
			}
		}

		return false;
	}

	function apply_filters( $hook_name, $value, ...$args ) {
		foreach ( $GLOBALS['sitechorus_fake_filters'][ $hook_name ] ?? array() as $added ) {
			$value = call_user_func_array( $added[0], array_slice( array_merge( array( $value ), $args ), 0, max( 1, $added[1] ) ) );
		}

		return $value;
	}
}

if ( ! function_exists( 'wp_filter_post_kses' ) ) {
	function wp_slash( $value ) {
		return addslashes( (string) $value );
	}

	function wp_unslash( $value ) {
		return stripslashes( (string) $value );
	}

	function wp_filter_global_styles_post( $data ) {
		return $data;
	}

	/**
	 * WordPress's filter for people who may not publish any HTML. Of all it
	 * takes away, this only takes the tags of `<iframe>` and `<script>`.
	 *
	 * @param string $data Text, slashed.
	 * @return string
	 */
	function wp_filter_post_kses( $data ) {
		return (string) preg_replace( '~</?(?:iframe|script)\b[^>]*>~i', '', $data );
	}
}

if ( ! function_exists( 'wp_remote_request' ) ) {
	/**
	 * WordPress's HTTP API, for code that calls a service. As in the
	 * integration tests, a request is answered by a `pre_http_request`
	 * filter only (a fake service); without one it fails the test, so no
	 * unit test ever reaches the network. A redirect is followed as
	 * WordPress follows it: while `redirection` (5 by default) allows it,
	 * with the same arguments, the headers included.
	 *
	 * @param string $url  Address.
	 * @param array  $args Request arguments.
	 * @return array
	 */
	function wp_remote_request( $url, $args = array() ) {
		$answer = apply_filters( 'pre_http_request', false, $args, $url );

		if ( ! is_array( $answer ) ) {
			throw new LogicException( 'No fake service answered ' . $url . '.' );
		}

		$code     = (int) ( $answer['response']['code'] ?? 0 );
		$location = wp_remote_retrieve_header( $answer, 'location' );
		$left     = (int) ( $args['redirection'] ?? 5 );

		if ( $code >= 300 && $code < 400 && '' !== $location && $left > 0 ) {
			return wp_remote_request( $location, array_merge( $args, array( 'redirection' => $left - 1 ) ) );
		}

		return $answer;
	}

	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}

	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : '';
	}

	function wp_remote_retrieve_header( $response, $header ) {
		$headers = is_array( $response ) && is_array( $response['headers'] ?? null ) ? array_change_key_case( $response['headers'] ) : array();

		return $headers[ strtolower( (string) $header ) ] ?? '';
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * WordPress's database class, for named locks: `GET_LOCK` always
	 * succeeds, and every query is kept, so a test can read the lock names.
	 */
	#[AllowDynamicProperties]
	class wpdb {

		/**
		 * Table prefix.
		 *
		 * @var string
		 */
		public $prefix = 'wp_';

		/**
		 * Queries run so far.
		 *
		 * @var list<string>
		 */
		public $queries = array();

		/**
		 * A query with its values in it, as WordPress's `prepare()` makes it.
		 *
		 * @param string $query   Query with `%s` and `%d`.
		 * @param mixed  ...$args Values.
		 * @return string
		 */
		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
		}

		/**
		 * One value: `1` for every lock.
		 *
		 * @param string $query Query.
		 * @return string
		 */
		public function get_var( $query ) {
			$this->queries[] = $query;

			return '1';
		}

		/**
		 * A query.
		 *
		 * @param string $query Query.
		 * @return int
		 */
		public function query( $query ) {
			$this->queries[] = $query;

			return 1;
		}
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user, $capability, ...$args ) {
		unset( $args );

		return ! empty( $GLOBALS['sitechorus_fake_caps'][ (int) $user ][ $capability ] );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	/**
	 * WordPress's post object: the fields as public properties, with
	 * WordPress's defaults, filled from an object as `new WP_Post( $row )`
	 * fills them.
	 */
	#[AllowDynamicProperties]
	final class WP_Post {

		/**
		 * Post ID.
		 *
		 * @var int
		 */
		public $ID;

		/**
		 * Post status.
		 *
		 * @var string
		 */
		public $post_status = 'publish';

		/**
		 * Post password, empty for none.
		 *
		 * @var string
		 */
		public $post_password = '';

		/**
		 * Fill the post from an object.
		 *
		 * @param object $post Post fields.
		 */
		public function __construct( $post ) {
			foreach ( get_object_vars( $post ) as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

foreach ( array(
	'MINUTE_IN_SECONDS' => 60,
	'HOUR_IN_SECONDS'   => 3600,
	'DAY_IN_SECONDS'    => 86400,
) as $sitechorus_fake_constant => $sitechorus_fake_seconds ) {
	if ( ! defined( $sitechorus_fake_constant ) ) {
		define( $sitechorus_fake_constant, $sitechorus_fake_seconds );
	}
}
