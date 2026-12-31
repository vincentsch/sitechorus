<?php
/**
 * One SiteChorus ability.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Abilities;

/**
 * What the table says about an ability: its name, label and description,
 * the route it runs, how it is annotated and which extra safety rules it
 * has. Reads run a GET route; writes change the site; destructive writes
 * replace or hide something, or make a language visible, and change the
 * site only with `confirm: true`.
 */
final class AbilityDefinition {

	public const READ        = 'read';
	public const WRITE       = 'write';
	public const DESTRUCTIVE = 'destructive';

	/**
	 * A run with a paid source starts only with `confirm_estimate`.
	 */
	public const ESTIMATE_FOR_RUN = 'run';

	/**
	 * A take with a paid source starts its one-part run only with `confirm_estimate`.
	 */
	public const ESTIMATE_FOR_TAKE = 'take';

	/**
	 * Create the definition.
	 *
	 * @param string      $name        Ability name, such as `sitechorus/get-status`.
	 * @phpstan-param lowercase-string&non-falsy-string $name
	 * @param string      $label       Label, the CLI tool's title.
	 * @param string      $description Description, the CLI tool's description.
	 * @param string      $method      HTTP method of the route.
	 * @param string      $path        Path of the route, such as `/editions/{id}/launch`.
	 * @param string      $kind        `read`, `write` or `destructive`.
	 * @param bool        $every_page  Whether the ability reads every page of the route and joins them.
	 * @param string|null $estimate    `run` or `take` when a paid source needs `confirm_estimate`.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $label,
		public readonly string $description,
		public readonly string $method,
		public readonly string $path,
		public readonly string $kind,
		public readonly bool $every_page = false,
		public readonly ?string $estimate = null
	) {
	}

	/**
	 * Whether the ability only reads.
	 *
	 * @return bool
	 */
	public function is_read(): bool {
		return self::READ === $this->kind;
	}

	/**
	 * Whether the ability changes the site only with `confirm: true`.
	 *
	 * @return bool
	 */
	public function needs_confirm(): bool {
		return self::DESTRUCTIVE === $this->kind;
	}

	/**
	 * Annotations for the ability's meta: reads are read-only and
	 * idempotent, destructive writes are destructive, other writes neither.
	 *
	 * @return array{readonly:bool,destructive:bool,idempotent:bool}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => $this->is_read(),
			'destructive' => $this->needs_confirm(),
			'idempotent'  => $this->is_read(),
		);
	}
}
