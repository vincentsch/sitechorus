<?php
/**
 * The switcher as a classic menu item.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Compat\Polylang\LanguageSwitcher;
use SiteChorus\Compat\Polylang\Layer as PolylangLayer;
use SiteChorus\Editor\MenuVersionsSection;
use SiteChorus\Seo\Alternates;

/**
 * "Language switcher" in a classic menu: a menu item of its own type
 * (`sitechorus_switcher`) whose fields are the five switcher options
 * (post meta `_sitechorus_switcher`). Appearance → Menus gets a
 * "SiteChorus" box to add it, and each item shows the options' fields.
 *
 * On the front end the item uses the menu's own wrapper instead of `<nav>`
 * and `<details>`, because the theme already provides them: `list` and
 * `links` become one menu item per language; `dropdown` becomes an
 * ordinary parent item (the current language) whose children are the
 * languages, so the theme opens it like its other submenus. Every entry
 * carries the attributes and classes of `ItemRenderer`.
 *
 * While the Polylang layer is active (`Compat\Polylang\Layer`), Polylang's
 * own switcher items (custom links to `#pll_switcher`, their options in
 * `_pll_menu_item`) render the same way, with their options mapped by
 * `Compat\Polylang\LanguageSwitcher`, Polylang's entry classes, and
 * `pll-parent-menu-item` on a dropdown's parent. The item itself is never
 * changed (its ID, position and meta stay), so going back to Polylang
 * still works.
 */
final class MenuItem {

	public const TYPE = 'sitechorus_switcher';
	public const META = '_sitechorus_switcher';

	/**
	 * Address the box gives a new item, so WordPress's own "Add to Menu"
	 * accepts it as a link; saving turns it into a switcher item.
	 */
	public const PLACEHOLDER_URL = '#sitechorus-switcher';

	/**
	 * Field name prefix of the item fields on Appearance → Menus.
	 */
	private const FIELD = 'sitechorus-switcher';

	/**
	 * Address of Polylang's switcher items.
	 */
	public const POLYLANG_URL = '#pll_switcher';

	/**
	 * Post meta with the options of Polylang's switcher items.
	 */
	public const POLYLANG_META = '_pll_menu_item';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'wp_update_nav_menu_item', array( self::class, 'saved' ), 10, 2 );
		add_filter( 'wp_setup_nav_menu_item', array( self::class, 'setup' ) );
		add_filter( 'wp_nav_menu_objects', array( self::class, 'expand' ), 20 );
		add_filter( 'nav_menu_link_attributes', array( self::class, 'link_attributes' ), 10, 2 );

		if ( is_admin() ) {
			add_action( 'admin_head-nav-menus.php', array( self::class, 'add_box' ), 10, 0 );
			add_action( 'wp_nav_menu_item_custom_fields', array( self::class, 'fields' ), 10, 2 );
		}
	}

	/**
	 * Whether a menu item is a switcher item.
	 *
	 * @param mixed $item Menu item.
	 * @return bool
	 */
	public static function is_switcher( mixed $item ): bool {
		return is_object( $item ) && isset( $item->type ) && self::TYPE === $item->type;
	}

	/**
	 * Whether a menu item is one of Polylang's switcher items SiteChorus
	 * renders: a custom link to `#pll_switcher` while the Polylang layer is
	 * active.
	 *
	 * @param mixed $item Menu item.
	 * @return bool
	 */
	public static function is_polylang_switcher( mixed $item ): bool {
		return is_object( $item ) && isset( $item->type, $item->url ) && 'custom' === $item->type && self::POLYLANG_URL === $item->url && PolylangLayer::is_active();
	}

	/**
	 * Whether a menu item renders as a switcher: SiteChorus's own or Polylang's.
	 *
	 * @param mixed $item Menu item.
	 * @return bool
	 */
	public static function renders_switcher( mixed $item ): bool {
		return self::is_switcher( $item ) || self::is_polylang_switcher( $item );
	}

	/**
	 * The options of a switcher item.
	 *
	 * @param int $item_id Menu item ID.
	 * @return Options
	 */
	public static function options( int $item_id ): Options {
		$stored = get_post_meta( $item_id, self::META, true );

		return Options::from_array( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * The item's fields WordPress sets up: a switcher's type label, no address.
	 *
	 * @param mixed $item Menu item.
	 * @return mixed
	 */
	public static function setup( mixed $item ): mixed {
		if ( is_object( $item ) && self::is_switcher( $item ) ) {
			self::set(
				$item,
				array(
					'type_label' => __( 'Language switcher', 'sitechorus' ),
					'url'        => '',
				)
			);
		} elseif ( is_object( $item ) && self::is_polylang_switcher( $item ) ) {
			// The item stays as Polylang saved it; only its label on Appearance → Menus says what it is.
			self::set( $item, array( 'type_label' => __( 'Language switcher (from Polylang)', 'sitechorus' ) ) );
		}

		return $item;
	}

	/**
	 * After WordPress saved a menu item: turn an item added from the box
	 * into a switcher item, give a new switcher item the default options,
	 * and store the options from the menu screen's fields.
	 *
	 * @param int $menu_id Menu term ID.
	 * @param int $item_id Menu item ID.
	 */
	public static function saved( int $menu_id, int $item_id ): void {
		unset( $menu_id );

		if ( 'custom' === get_post_meta( $item_id, '_menu_item_type', true ) && self::PLACEHOLDER_URL === get_post_meta( $item_id, '_menu_item_url', true ) ) {
			update_post_meta( $item_id, '_menu_item_type', self::TYPE );
			update_post_meta( $item_id, '_menu_item_object', self::TYPE );
			update_post_meta( $item_id, '_menu_item_url', '' );
		}

		if ( self::TYPE !== get_post_meta( $item_id, '_menu_item_type', true ) ) {
			return;
		}

		$options = self::posted_options( $item_id );

		if ( null !== $options ) {
			update_post_meta( $item_id, self::META, $options->to_array() );
		} elseif ( ! is_array( get_post_meta( $item_id, self::META, true ) ) ) {
			update_post_meta( $item_id, self::META, ( new Options() )->to_array() );
		}
	}

	/**
	 * Copy a switcher item's options to another item, as when a menu
	 * version is made.
	 *
	 * @param int $from Source menu item ID.
	 * @param int $to   New menu item ID.
	 */
	public static function copy_options( int $from, int $to ): void {
		if ( 'custom' === get_post_meta( $from, '_menu_item_type', true ) && self::POLYLANG_URL === get_post_meta( $from, '_menu_item_url', true ) ) {
			$settings = get_post_meta( $from, self::POLYLANG_META, true );

			if ( is_array( $settings ) ) {
				update_post_meta( $to, self::POLYLANG_META, $settings );
			}

			return;
		}

		if ( self::TYPE !== get_post_meta( $from, '_menu_item_type', true ) ) {
			return;
		}

		update_post_meta( $to, self::META, self::options( $from )->to_array() );
	}

	/**
	 * Replace switcher items with their language entries, before the theme's
	 * walker renders the menu.
	 *
	 * @param mixed $items Sorted menu items.
	 * @return mixed
	 */
	public static function expand( mixed $items ): mixed {
		if ( ! is_array( $items ) || array() === array_filter( $items, array( self::class, 'renders_switcher' ) ) ) {
			return $items;
		}

		$expanded = array();
		$order    = 0;

		foreach ( $items as $item ) {
			$entries = self::renders_switcher( $item ) ? self::entries( $item ) : array( $item );

			foreach ( $entries as $entry ) {
				self::set( $entry, array( 'menu_order' => ++$order ) );
				$expanded[] = $entry;
			}
		}

		return $expanded;
	}

	/**
	 * The link attributes of a language entry: `lang`, `hreflang`, `dir`
	 * and `aria-current`, as `ItemRenderer` gives them.
	 *
	 * @param mixed $attributes Link attributes.
	 * @param mixed $item       Menu item.
	 * @return mixed
	 */
	public static function link_attributes( mixed $attributes, mixed $item ): mixed {
		$fields = is_object( $item ) ? get_object_vars( $item ) : array();

		if ( ! is_array( $attributes ) || ! is_array( $fields['sitechorus_attributes'] ?? null ) ) {
			return $attributes;
		}

		unset( $attributes['aria-current'] );

		if ( '' === ( $fields['url'] ?? '' ) ) {
			unset( $attributes['href'] );
		}

		return array_merge( $attributes, $fields['sitechorus_attributes'] );
	}

	/**
	 * The menu items a switcher item becomes.
	 *
	 * @param object $item Switcher menu item.
	 * @return list<object>
	 */
	private static function entries( object $item ): array {
		$fields   = get_object_vars( $item );
		$item_id  = (int) ( $fields['ID'] ?? 0 );
		$polylang = self::is_polylang_switcher( $item );

		if ( $polylang ) {
			$settings = get_post_meta( $item_id, self::POLYLANG_META, true );
			$settings = is_array( $settings ) ? $settings : array();
			$options  = LanguageSwitcher::options( $settings );
			$targets  = LanguageSwitcher::targets( $options, ! empty( $settings['force_home'] ), false );
		} else {
			$options = self::options( $item_id );
			$targets = Targets::current( $options );
		}

		$current = Targets::current_of( $targets );
		$items   = new ItemRenderer( $options, Alternates::current()->edition, $polylang );
		$parent  = (string) ( $fields['menu_item_parent'] ?? '0' );
		$listed  = Switcher::listed( $targets, $options );
		$extra   = static fn ( Target $target, int $position ): array => $polylang ? LanguageSwitcher::classes( $target, $position ) : array();

		if ( null === $current || count( $targets ) < 2 || array() === $listed ) {
			return array();
		}

		Assets::switcher( false );

		if ( 'dropdown' !== $options->layout ) {
			$entries = array();

			foreach ( $listed as $position => $target ) {
				$entries[] = self::entry( $item, $items, $target, $parent, $item_id . '-' . $target->edition->id, $extra( $target, $position ) );
			}

			return $entries;
		}

		$toggle     = self::entry( $item, $items, new Target( $current->edition, Target::VERSION, $current->url, $current->hidden ), $parent, (string) $item_id );
		$fields     = get_object_vars( $toggle );
		$attributes = is_array( $fields['sitechorus_attributes'] ?? null ) ? $fields['sitechorus_attributes'] : array();

		// The parent opens the submenu; the current language is marked among its children.
		unset( $attributes['hreflang'] );

		if ( $polylang ) {
			// As Polylang prints it: its name is in the page's language anyway.
			unset( $attributes['lang'] );
		}

		self::set(
			$toggle,
			array(
				// Themes and filters written for Polylang look for `pll-parent-menu-item` and the language's number.
				'classes'               => array_values( array_unique( array_merge( (array) ( $fields['classes'] ?? array() ), $items->classes( $current ), array( 'menu-item-has-children' ), $polylang ? array_merge( self::polylang_number_class( $current ), array( 'pll-parent-menu-item' ) ) : array() ) ) ),
				'sitechorus_attributes' => $attributes,
			)
		);

		$children = array();

		foreach ( $listed as $position => $target ) {
			$children[] = self::entry( $item, $items, $target, (string) $item_id, $item_id . '-' . $target->edition->id, $extra( $target, $position ) );
		}

		return array_merge( array( $toggle ), $children );
	}

	/**
	 * One language entry as a menu item.
	 *
	 * @param object       $item   Switcher menu item.
	 * @param ItemRenderer $items  Entry renderer.
	 * @param Target       $target Target.
	 * @param string       $parent_id Parent item ID.
	 * @param string       $id        Item ID.
	 * @param string[]     $extra     More classes, such as Polylang's.
	 * @phpstan-param list<string> $extra
	 * @return object
	 */
	private static function entry( object $item, ItemRenderer $items, Target $target, string $parent_id, string $id, array $extra = array() ): object {
		$entry      = clone $item;
		$attributes = $items->attributes( $target );
		$fields     = get_object_vars( $item );
		$classes    = array_values( array_filter( (array) ( $fields['classes'] ?? array() ), static fn ( $name ): bool => is_string( $name ) && '' !== $name ) );

		// The walker reads these fields; the ID is a string, as several
		// entries come from one item.
		self::set(
			$entry,
			array(
				'ID'                    => $id,
				'db_id'                 => $id,
				'menu_item_parent'      => $parent_id,
				'title'                 => $items->label( $target ),
				'attr_title'            => '',
				'url'                   => $items->links( $target ) ? (string) $target->url : '',
				'classes'               => array_values( array_unique( array_merge( $classes, $items->classes( $target ), $extra ) ) ),
				'current'               => false,
				'current_item_parent'   => false,
				'current_item_ancestor' => false,
				'sitechorus_attributes' => array_diff_key( $attributes, array( 'href' => true ) ),
			)
		);

		return $entry;
	}

	/**
	 * Polylang's `lang-item-{number}` class of an entry's language, when
	 * the import kept Polylang's numbers.
	 *
	 * @param Target $target Target.
	 * @return list<string>
	 */
	private static function polylang_number_class( Target $target ): array {
		return array_values( array_filter( LanguageSwitcher::classes( $target, 1 ), static fn ( string $name ): bool => 'lang-item-first' !== $name ) );
	}

	/**
	 * Set fields of a menu item object.
	 *
	 * @param object              $item   Menu item.
	 * @param array<string,mixed> $fields Fields.
	 */
	private static function set( object $item, array $fields ): void {
		foreach ( $fields as $name => $value ) {
			$item->$name = $value;
		}
	}

	/**
	 * Add the "SiteChorus" box to Appearance → Menus.
	 */
	public static function add_box(): void {
		add_meta_box( 'sitechorus-switcher-box', __( 'SiteChorus', 'sitechorus' ), array( self::class, 'box' ), 'nav-menus', 'side', 'low' );
	}

	/**
	 * The box: "Language switcher" with WordPress's own "Add to Menu".
	 */
	public static function box(): void {
		?>
		<div id="posttype-sitechorus-switcher" class="posttypediv">
			<div id="tabs-panel-sitechorus-switcher" class="tabs-panel tabs-panel-active">
				<ul id="sitechorus-switcher-checklist" class="categorychecklist form-no-clear">
					<li>
						<label class="menu-item-title">
							<input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1">
							<?php esc_html_e( 'Language switcher', 'sitechorus' ); ?>
						</label>
						<input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom">
						<input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="<?php esc_attr_e( 'Language switcher', 'sitechorus' ); ?>">
						<input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="<?php echo esc_attr( self::PLACEHOLDER_URL ); ?>">
					</li>
				</ul>
			</div>
			<p class="description"><?php esc_html_e( 'Links to the current page in your other languages. Choose how it looks in the item\'s settings after adding it.', 'sitechorus' ); ?></p>
			<p class="button-controls wp-clearfix">
				<span class="add-to-menu">
					<input type="submit" class="button submit-add-to-menu right" value="<?php esc_attr_e( 'Add to Menu', 'sitechorus' ); ?>" name="add-sitechorus-switcher-menu-item" id="submit-posttype-sitechorus-switcher">
					<span class="spinner"></span>
				</span>
			</p>
		</div>
		<?php
		// The selected menu's versions in the other languages join this box.
		MenuVersionsSection::render();
	}

	/**
	 * The option fields of a switcher item on Appearance → Menus.
	 *
	 * @param int   $item_id Menu item ID.
	 * @param mixed $item    Menu item.
	 */
	public static function fields( int $item_id, mixed $item ): void {
		if ( self::is_polylang_switcher( $item ) ) {
			?>
			<p class="field-sitechorus-switcher-polylang description description-wide"><?php esc_html_e( 'This language switcher was added with Polylang. It keeps working as it is and shows your SiteChorus languages.', 'sitechorus' ); ?></p>
			<?php
			return;
		}

		if ( ! self::is_switcher( $item ) ) {
			return;
		}

		$options = self::options( $item_id )->to_array();

		foreach ( self::field_labels() as $name => $field ) {
			$id = 'edit-' . self::FIELD . '-' . $name . '-' . $item_id;
			?>
			<p class="field-sitechorus-switcher-<?php echo esc_attr( $name ); ?> description description-wide">
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?><br>
					<select id="<?php echo esc_attr( $id ); ?>" class="widefat" name="<?php echo esc_attr( self::FIELD . '[' . $item_id . '][' . $name . ']' ); ?>">
						<?php foreach ( $field['choices'] as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $options[ $name ], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</p>
			<?php
		}
	}

	/**
	 * Labels of the option fields and their choices.
	 *
	 * @return array<string,array{label:string,choices:array<string,string>}>
	 */
	public static function field_labels(): array {
		return array(
			'layout'  => array(
				'label'   => __( 'Layout', 'sitechorus' ),
				'choices' => array(
					'list'     => __( 'List', 'sitechorus' ),
					'dropdown' => __( 'Dropdown', 'sitechorus' ),
					'links'    => __( 'Other languages only', 'sitechorus' ),
				),
			),
			'names'   => array(
				'label'   => __( 'Names', 'sitechorus' ),
				'choices' => array(
					'native'     => __( 'In their own language', 'sitechorus' ),
					'translated' => __( 'In the page\'s language', 'sitechorus' ),
					'code'       => __( 'Language codes', 'sitechorus' ),
					'title'      => __( 'Title of the page in that language', 'sitechorus' ),
				),
			),
			'flags'   => array(
				'label'   => __( 'Flags', 'sitechorus' ),
				'choices' => array(
					'off' => __( 'Hide flags', 'sitechorus' ),
					'on'  => __( 'Show flags', 'sitechorus' ),
				),
			),
			'current' => array(
				'label'   => __( 'Current language', 'sitechorus' ),
				'choices' => array(
					'show' => __( 'Show it', 'sitechorus' ),
					'hide' => __( 'Hide it', 'sitechorus' ),
				),
			),
			'missing' => array(
				'label'   => __( 'When a page is not translated', 'sitechorus' ),
				'choices' => array(
					'home'     => __( 'Link to that language\'s home page', 'sitechorus' ),
					'disabled' => __( 'Show the language greyed out', 'sitechorus' ),
					'hide'     => __( 'Leave the language out', 'sitechorus' ),
				),
			),
		);
	}

	/**
	 * The options posted for an item from Appearance → Menus, or null when
	 * the request did not come from that screen with a valid nonce.
	 *
	 * @param int $item_id Menu item ID.
	 * @return Options|null
	 */
	private static function posted_options( int $item_id ): ?Options {
		if ( ! isset( $_POST[ self::FIELD ], $_POST['update-nav-menu-nonce'] ) ) {
			return null;
		}

		if ( false === wp_verify_nonce( sanitize_key( wp_unslash( $_POST['update-nav-menu-nonce'] ) ), 'update-nav_menu' ) || ! current_user_can( 'edit_theme_options' ) ) {
			return null;
		}

		$posted = wp_unslash( $_POST[ self::FIELD ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is checked against the option's fixed choices.

		if ( ! is_array( $posted ) || ! is_array( $posted[ $item_id ] ?? null ) ) {
			return null;
		}

		return Options::from_array( array_map( static fn ( $value ): string => is_string( $value ) ? sanitize_key( $value ) : '', $posted[ $item_id ] ) );
	}
}
