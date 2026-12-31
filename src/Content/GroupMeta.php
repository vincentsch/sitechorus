<?php
/**
 * Translation group and provenance meta.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Sources\AgentSource;
use SiteChorus\Sources\ManualSource;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Terms_Controller;

/**
 * The registered, REST-visible meta that records which group a post or term
 * belongs to and where it came from. Only SiteChorus's services write it, so
 * the group rules always hold; REST requests can read it but not change it.
 */
final class GroupMeta {

	public const GROUP       = '_sitechorus_group';
	public const ROLE        = '_sitechorus_role';
	public const SOURCE_ID   = '_sitechorus_source_id';
	public const ORIGIN      = '_sitechorus_origin';
	public const EQUIVALENTS = '_sitechorus_equivalents';

	/**
	 * The languages an original is left untranslated in on purpose, one
	 * meta row per edition ID (`Content\LeftUntranslated`).
	 */
	public const LEFT_UNTRANSLATED = '_sitechorus_left_untranslated';

	/**
	 * Market languages an original or unlinked post is left out of on
	 * purpose ("Leave out of German (Austria)"), one row per language ID.
	 * It applies to the whole group in that language, and is never copied.
	 * Written only by `Markets\MarketPages` (`set_shown()`), which also
	 * hands it on when a group gets another original or a member leaves.
	 */
	public const NOT_IN_MARKET = '_sitechorus_not_in_market';

	public const ROLE_ORIGINAL    = 'original';
	public const ROLE_TRANSLATION = 'translation';

	/**
	 * A version whose text differs from its source on purpose ("Adapted
	 * version"): it is tracked as a translation is, and no run ever writes
	 * it.
	 */
	public const ROLE_ADAPTATION = 'adaptation';

	/**
	 * A post kept only in its own language ("Only in German (Austria)"):
	 * the one role of a post without a group, and only posts have it.
	 */
	public const ROLE_MARKET_ONLY = 'market_only';

	public const ROLES = array( self::ROLE_ORIGINAL, self::ROLE_TRANSLATION, self::ROLE_ADAPTATION, self::ROLE_MARKET_ONLY );

	public const ORIGIN_HUMAN    = 'human';
	public const ORIGIN_AGENT    = 'agent';
	public const ORIGIN_IMPORTED = 'imported';
	public const MACHINE_PREFIX  = 'machine:';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 10, 0 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'ignore_empty_rest_values' ), 10, 3 );
	}

	/**
	 * Editor scripts often send every registered meta key back when they save
	 * their own. For an object that has no SiteChorus meta, that is the empty
	 * default, which core would treat as a write and refuse, failing the whole
	 * save. Such values change nothing, so they are dropped from the request.
	 * Any other value for these keys is still refused.
	 *
	 * @param mixed           $response Response so far.
	 * @param array<mixed>    $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public static function ignore_empty_rest_values( mixed $response, array $handler, WP_REST_Request $request ): mixed {
		$meta = $request->get_param( 'meta' );

		if ( ! is_array( $meta ) || array() === array_intersect_key( $meta, array_flip( self::keys() ) ) ) {
			return $response;
		}

		$controller = is_array( $handler['callback'] ?? null ) ? ( $handler['callback'][0] ?? null ) : null;
		$meta_type  = match ( true ) {
			$controller instanceof WP_REST_Posts_Controller => 'post',
			$controller instanceof WP_REST_Terms_Controller => 'term',
			default                                          => null,
		};

		if ( null === $meta_type ) {
			return $response;
		}

		$object_id = (int) $request->get_param( 'id' );

		foreach ( self::keys() as $key ) {
			if ( ! array_key_exists( $key, $meta ) || ! self::is_empty_value( $meta[ $key ] ) ) {
				continue;
			}

			$stored = $object_id > 0 ? get_metadata_raw( $meta_type, $object_id, $key, false ) : null;

			if ( null === $stored || array() === $stored ) {
				unset( $meta[ $key ] );
			}
		}

		$request->set_param( 'meta', $meta );

		return $response;
	}

	/**
	 * Every SiteChorus group and provenance meta key.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array( self::GROUP, self::ROLE, self::SOURCE_ID, self::ORIGIN, self::EQUIVALENTS, self::LEFT_UNTRANSLATED, self::NOT_IN_MARKET );
	}

	/**
	 * Register the meta for posts and terms.
	 */
	public static function register(): void {
		foreach ( array( 'post', 'term' ) as $meta_type ) {
			$string = array(
				'type'          => 'string',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => '__return_false',
			);

			register_meta( $meta_type, self::GROUP, $string + array( 'description' => __( 'Translation group ID.', 'sitechorus' ) ) );
			register_meta( $meta_type, self::ROLE, $string + array( 'description' => __( 'Role in the translation group.', 'sitechorus' ) ) );
			register_meta( $meta_type, self::ORIGIN, $string + array( 'description' => __( 'How this translation was made.', 'sitechorus' ) ) );
			register_meta(
				$meta_type,
				self::SOURCE_ID,
				array(
					'type'          => 'integer',
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => '__return_false',
					'description'   => __( 'ID of the object this translation was made from.', 'sitechorus' ),
				)
			);
			register_meta(
				$meta_type,
				self::LEFT_UNTRANSLATED,
				array(
					'type'          => 'string',
					'single'        => false,
					'show_in_rest'  => true,
					'auth_callback' => '__return_false',
					'description'   => __( 'Languages this original is left untranslated in on purpose, by language ID.', 'sitechorus' ),
				)
			);
			register_meta(
				$meta_type,
				self::EQUIVALENTS,
				array(
					'type'          => 'object',
					'single'        => true,
					'auth_callback' => '__return_false',
					'description'   => __( 'Equivalent objects in other languages, by language ID.', 'sitechorus' ),
					'show_in_rest'  => array(
						'schema' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'integer' ),
						),
					),
				)
			);
		}//end foreach

		register_post_meta(
			'',
			self::NOT_IN_MARKET,
			array(
				'type'          => 'string',
				'single'        => false,
				'show_in_rest'  => true,
				'auth_callback' => '__return_false',
				'description'   => __( 'Market languages this original is left out of on purpose, by language ID.', 'sitechorus' ),
			)
		);
	}

	/**
	 * Group meta of an object.
	 *
	 * @param ObjectRef $ref Object.
	 * @return array{group:?string,role:?string,source_id:?int,origin:?string}
	 */
	public static function read( ObjectRef $ref ): array {
		$value = static function ( string $key ) use ( $ref ): ?string {
			$stored = get_metadata( $ref->kind, $ref->id, $key, true );

			return is_scalar( $stored ) && '' !== (string) $stored ? (string) $stored : null;
		};

		$source = $value( self::SOURCE_ID );

		return array(
			'group'     => $value( self::GROUP ),
			'role'      => $value( self::ROLE ),
			'source_id' => null !== $source && ctype_digit( $source ) ? (int) $source : null,
			'origin'    => $value( self::ORIGIN ),
		);
	}

	/**
	 * The origin of a translation a translation source makes: `human` for
	 * a person (`manual`), `agent` for an agent, `machine:<source id>` for
	 * a source that translates by itself. An origin passes unchanged.
	 *
	 * @param string $source Source ID, or an origin.
	 * @return string
	 */
	public static function origin_of( string $source ): string {
		if ( '' === $source || ManualSource::ID === $source || self::ORIGIN_HUMAN === $source ) {
			return self::ORIGIN_HUMAN;
		}

		if ( AgentSource::ID === $source || self::ORIGIN_IMPORTED === $source || str_starts_with( $source, self::MACHINE_PREFIX ) ) {
			return $source;
		}

		return self::MACHINE_PREFIX . $source;
	}

	/**
	 * The translation source an origin names: `manual` for a person,
	 * `agent`, the source ID of `machine:<source id>`, and `imported`.
	 * Origins stored before they had a prefix are a source ID already.
	 *
	 * @param string|null $origin Stored origin.
	 * @return string Empty when unknown.
	 */
	public static function source_of( ?string $origin ): string {
		return match ( true ) {
			null === $origin, '' === $origin               => '',
			self::ORIGIN_HUMAN === $origin                  => ManualSource::ID,
			str_starts_with( $origin, self::MACHINE_PREFIX ) => substr( $origin, strlen( self::MACHINE_PREFIX ) ),
			default                                         => $origin,
		};
	}

	/**
	 * Put an object in a group.
	 *
	 * @param ObjectRef   $ref       Object.
	 * @param string      $group     Group ID.
	 * @param string      $role      Role.
	 * @param int|null    $source_id Object it was made from, null for none.
	 * @param string|null $origin    How it was made, null to keep the current value.
	 */
	public static function write( ObjectRef $ref, string $group, string $role, ?int $source_id, ?string $origin = null ): void {
		update_metadata( $ref->kind, $ref->id, self::GROUP, $group );
		update_metadata( $ref->kind, $ref->id, self::ROLE, $role );

		if ( null === $source_id ) {
			delete_metadata( $ref->kind, $ref->id, self::SOURCE_ID );
		} else {
			update_metadata( $ref->kind, $ref->id, self::SOURCE_ID, $source_id );
		}

		if ( null !== $origin ) {
			update_metadata( $ref->kind, $ref->id, self::ORIGIN, $origin );
		}
	}

	/**
	 * Change the role of an object without touching its group, its source or
	 * its origin.
	 *
	 * @param ObjectRef   $ref  Object.
	 * @param string|null $role Role, null for none.
	 */
	public static function write_role( ObjectRef $ref, ?string $role ): void {
		if ( null === $role ) {
			delete_metadata( $ref->kind, $ref->id, self::ROLE );
			return;
		}

		update_metadata( $ref->kind, $ref->id, self::ROLE, $role );
	}

	/**
	 * Whether a role is a version made from another object: a translation
	 * or an adapted version.
	 *
	 * @param string|null $role Role.
	 * @return bool
	 */
	public static function is_version( ?string $role ): bool {
		return self::ROLE_TRANSLATION === $role || self::ROLE_ADAPTATION === $role;
	}

	/**
	 * Whether a post is an adapted version of the post it tracks.
	 *
	 * @param ObjectRef $ref Object.
	 * @return bool
	 */
	public static function is_adaptation( ObjectRef $ref ): bool {
		return $ref->is_post() && self::ROLE_ADAPTATION === get_metadata( $ref->kind, $ref->id, self::ROLE, true );
	}

	/**
	 * Whether a post is kept only in its own language.
	 *
	 * @param ObjectRef $ref Object.
	 * @return bool
	 */
	public static function is_market_only( ObjectRef $ref ): bool {
		return $ref->is_post() && self::ROLE_MARKET_ONLY === get_metadata( $ref->kind, $ref->id, self::ROLE, true );
	}

	/**
	 * Remove an object's group and provenance meta. Equivalents stay.
	 *
	 * @param ObjectRef $ref Object.
	 */
	public static function clear( ObjectRef $ref ): void {
		foreach ( array( self::GROUP, self::ROLE, self::SOURCE_ID, self::ORIGIN ) as $key ) {
			delete_metadata( $ref->kind, $ref->id, $key );
		}
	}

	/**
	 * Whether a value is the empty default a REST client sends for unset meta.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_empty_value( mixed $value ): bool {
		return null === $value || '' === $value || 0 === $value || '0' === $value || array() === $value;
	}

	/**
	 * IDs of the objects of one kind in a group, in ID order.
	 *
	 * @param string $kind  `post` or `term`.
	 * @param string $group Group ID.
	 * @return list<int>
	 */
	public static function member_ids( string $kind, string $group ): array {
		global $wpdb;

		$post = ObjectRef::POST === $kind;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative group lookup for writes; meta_key is indexed.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY 1', $post ? 'post_id' : 'term_id', $post ? $wpdb->postmeta : $wpdb->termmeta, self::GROUP, $group ) );

		return array_values( array_map( 'intval', $ids ) );
	}
}
