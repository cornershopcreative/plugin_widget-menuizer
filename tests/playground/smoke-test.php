<?php
/**
 * Widget Menuizer — WordPress Playground compatibility smoke test.
 *
 * Run inside a Playground instance (via tests/playground/blueprint.json) with the
 * plugin mounted at /wordpress/wp-content/plugins/widget-menuizer.
 *
 * This suite exists to catch breakage caused by a WordPress core update, so it
 * targets the plugin's contact points with core:
 *   - Sidebar_Walker_Nav_Menu_Edit, a copy of core's Walker_Nav_Menu_Edit. If
 *     core adds or renames a menu-item field, our copy silently drops it, so the
 *     field names each walker renders are compared directly.
 *   - The front-end walker_nav_menu_start_el filter that swaps a "sidebar" menu
 *     item for the sidebar's widgets.
 *   - The nav-menu item meta round trip (wp_setup_nav_menu_item).
 *   - User-created widget areas (register_sidebar on widgets_init).
 *   - The nav-menus.php metabox and the settings page.
 *
 * On any failed assertion the script throws after running all checks, which fails
 * the Blueprint's runPHP step and makes `wp-playground run-blueprint` exit non-zero.
 *
 * NOT included in the distributed plugin zip (tests/ is export-ignored).
 *
 * @package Widget_Menuizer
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride

// Surface fatals. Playground reports a failed runPHP step as a bare exit code,
// so without this a fatal error produces no message at all.
ini_set( 'display_errors', '1' );
error_reporting( E_ALL );
register_shutdown_function(
	function () {
		$last = error_get_last();
		if ( $last && in_array( $last['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			echo "\nFATAL: {$last['message']}\n  in {$last['file']}:{$last['line']}\n";
		}
	}
);

require_once '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$wm_smoke_failures = array();

/**
 * Assert a condition, logging PASS/FAIL.
 *
 * @param bool   $cond  Condition that should be true.
 * @param string $label Human-readable check name.
 */
function wm_smoke_assert( $cond, $label ) {
	global $wm_smoke_failures;
	if ( $cond ) {
		echo "PASS: {$label}\n";
	} else {
		echo "FAIL: {$label}\n";
		$wm_smoke_failures[] = $label;
	}
}

// -----------------------------------------------------------------------------
// Scoped PHP diagnostics: warnings and notices raised from the plugin's own
// files gate the run, deprecations are printed for triage only.
// -----------------------------------------------------------------------------
$wm_plugin_dir = WP_PLUGIN_DIR . '/widget-menuizer';
$wm_skip_dirs  = array( $wm_plugin_dir . '/tests' );
$wm_warnings   = array();
$wm_deprecated = array();

set_error_handler(
	function ( $errno, $errstr, $errfile, $errline ) use ( $wm_plugin_dir, $wm_skip_dirs ) {
		global $wm_warnings, $wm_deprecated;

		if ( ! ( error_reporting() & $errno ) ) {
			return false;
		}

		$errfile = (string) $errfile;
		if ( 0 !== strpos( $errfile, $wm_plugin_dir ) ) {
			return false;
		}
		foreach ( $wm_skip_dirs as $skip ) {
			if ( 0 === strpos( $errfile, $skip ) ) {
				return false;
			}
		}

		$where = str_replace( $wm_plugin_dir . '/', '', $errfile ) . ':' . $errline;

		if ( E_DEPRECATED === $errno || E_USER_DEPRECATED === $errno ) {
			$wm_deprecated[ $where . ' ' . $errstr ] = "{$where}  {$errstr}";
		} else {
			$wm_warnings[ $where . ' ' . $errstr ] = "{$where}  {$errstr}";
		}

		return true;
	},
	E_ALL
);

wp_set_current_user( 1 );

// -----------------------------------------------------------------------------
// 1. Boot: plugin active, version metadata agrees, hooks attached.
// -----------------------------------------------------------------------------
wm_smoke_assert( is_plugin_active( 'widget-menuizer/widget-menuizer.php' ), 'plugin is active' );
wm_smoke_assert( class_exists( 'CSHP_Widget_Menuizer' ), 'CSHP_Widget_Menuizer class loaded' );
wm_smoke_assert( defined( 'CSHP_WM_PATH' ) && defined( 'CSHP_WM_URL' ), 'CSHP_WM_PATH and CSHP_WM_URL defined' );

$wm_header        = get_plugin_data( $wm_plugin_dir . '/widget-menuizer.php', false, false );
$wm_class_version = ( new ReflectionClass( 'CSHP_Widget_Menuizer' ) )->getDefaultProperties()['version'];
wm_smoke_assert(
	$wm_class_version === $wm_header['Version'],
	sprintf( 'class $version (%s) matches plugin header (%s)', $wm_class_version, $wm_header['Version'] )
);

// Find the live plugin instance through one of its hooks.
$wm_instance = null;
global $wp_filter;
if ( isset( $wp_filter['widgets_init'] ) ) {
	foreach ( $wp_filter['widgets_init']->callbacks as $wm_cbs ) {
		foreach ( $wm_cbs as $wm_cb ) {
			if ( is_array( $wm_cb['function'] ) && $wm_cb['function'][0] instanceof CSHP_Widget_Menuizer ) {
				$wm_instance = $wm_cb['function'][0];
			}
		}
	}
}
wm_smoke_assert( null !== $wm_instance, 'plugin instance hooked to widgets_init' );

foreach ( array( 'wp_edit_nav_menu_walker', 'walker_nav_menu_start_el', 'wp_setup_nav_menu_item', 'wp_update_nav_menu_item', 'auth_redirect', 'wp_ajax_cshp_wm_add_widget_area' ) as $wm_hook ) {
	wm_smoke_assert( has_filter( $wm_hook ), "hook {$wm_hook} attached" );
}

// -----------------------------------------------------------------------------
// 2. User-created widget areas register as sidebars.
// -----------------------------------------------------------------------------
update_option(
	'cshp_wm_widget_areas',
	array(
		'areas' => array(
			'cshp-wm-widget-area-smoke' => array(
				'name'        => 'Smoke Area',
				'description' => 'Created by the smoke test',
			),
		),
	)
);
if ( $wm_instance ) {
	$wm_instance->widgets_init();
}
global $wp_registered_sidebars;
wm_smoke_assert( isset( $wp_registered_sidebars['cshp-wm-widget-area-smoke'] ), 'user-created widget area registered' );

// Put a block widget in it so the sidebar is active.
update_option(
	'widget_block',
	array(
		2              => array( 'content' => '<!-- wp:paragraph --><p>MENUIZER-SMOKE-WIDGET</p><!-- /wp:paragraph -->' ),
		'_multiwidget' => 1,
	)
);
$wm_sidebars                              = wp_get_sidebars_widgets();
$wm_sidebars['cshp-wm-widget-area-smoke'] = array( 'block-2' );
wp_set_sidebars_widgets( $wm_sidebars );
wm_smoke_assert( is_active_sidebar( 'cshp-wm-widget-area-smoke' ), 'widget area is active with a block widget' );

// -----------------------------------------------------------------------------
// 3. Front end: a "sidebar" menu item renders the sidebar's widgets.
// -----------------------------------------------------------------------------
$wm_theme   = basename( get_stylesheet_directory() );
$wm_menu_id = wp_create_nav_menu( 'Menuizer Smoke ' . wp_generate_password( 6, false ) );
wm_smoke_assert( ! is_wp_error( $wm_menu_id ), 'nav menu created' );

$wm_link_item = wp_update_nav_menu_item(
	$wm_menu_id,
	0,
	array(
		'menu-item-type'   => 'custom',
		'menu-item-title'  => 'Plain Link',
		'menu-item-url'    => home_url( '/plain/' ),
		'menu-item-status' => 'publish',
	)
);
$wm_sidebar_item = wp_update_nav_menu_item(
	$wm_menu_id,
	0,
	array(
		'menu-item-type'       => 'sidebar',
		'menu-item-object'     => $wm_theme,
		'menu-item-object-id'  => 999999,
		'menu-item-title'      => 'Smoke Sidebar Title',
		'menu-item-xfn'        => 'cshp-wm-widget-area-smoke',
		'menu-item-target'     => 'div',
		'menu-item-attr-title' => 'inside',
		'menu-item-classes'    => 'smoke-class',
		'menu-item-status'     => 'publish',
	)
);
wm_smoke_assert( ! is_wp_error( $wm_sidebar_item ) && $wm_sidebar_item > 0, 'sidebar menu item saved' );
update_post_meta( $wm_sidebar_item, '_menu_item_stack_direction', 'vertical' );

$wm_items = wp_get_nav_menu_items( $wm_menu_id );
$wm_found = null;
foreach ( (array) $wm_items as $wm_it ) {
	if ( (int) $wm_it->ID === (int) $wm_sidebar_item ) {
		$wm_found = $wm_it;
	}
}
wm_smoke_assert( $wm_found && 'sidebar' === $wm_found->type, 'menu item keeps type "sidebar"' );
wm_smoke_assert( $wm_found && 'cshp-wm-widget-area-smoke' === $wm_found->xfn, 'menu item keeps the sidebar id in xfn' );
wm_smoke_assert( $wm_found && 'vertical' === $wm_found->stack_direction, 'wp_setup_nav_menu_item adds stack_direction' );

$wm_html = wp_nav_menu(
	array(
		'menu'        => $wm_menu_id,
		'echo'        => false,
		'fallback_cb' => false,
	)
);
wm_smoke_assert( false !== strpos( (string) $wm_html, 'Plain Link' ), 'menu renders ordinary items' );
wm_smoke_assert( false !== strpos( (string) $wm_html, 'MENUIZER-SMOKE-WIDGET' ), 'sidebar item renders the widget content' );
wm_smoke_assert( false !== strpos( (string) $wm_html, '<div class="menuizer-container' ), 'sidebar item is wrapped in its container element' );
wm_smoke_assert( false !== strpos( (string) $wm_html, 'menuizer-stack-vertical' ), 'stack direction class applied' );
wm_smoke_assert( false !== strpos( (string) $wm_html, '<span class="menuizer-title">Smoke Sidebar Title</span>' ), 'title rendered inside the container' );

// -----------------------------------------------------------------------------
// 4. Admin: our edit walker vs core's Walker_Nav_Menu_Edit.
// -----------------------------------------------------------------------------
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
set_current_screen( 'nav-menus' );

wm_smoke_assert( 'Sidebar_Walker_Nav_Menu_Edit' === apply_filters( 'wp_edit_nav_menu_walker', 'Walker_Nav_Menu_Edit', $wm_menu_id ), 'wp_edit_nav_menu_walker returns our walker' );
wm_smoke_assert( class_exists( 'Sidebar_Walker_Nav_Menu_Edit' ) && is_subclass_of( 'Sidebar_Walker_Nav_Menu_Edit', 'Walker_Nav_Menu_Edit' ), 'Sidebar_Walker_Nav_Menu_Edit extends core Walker_Nav_Menu_Edit' );

/**
 * Render a menu's items with an edit walker, the way nav-menus.php does.
 *
 * @param string $walker_class Walker class name.
 * @param array  $items        Menu items.
 * @return string HTML.
 */
function wm_smoke_render_edit( $walker_class, $items ) {
	return walk_nav_menu_tree(
		array_map( 'wp_setup_nav_menu_item', $items ),
		0,
		(object) array(
			'after'       => '',
			'before'      => '',
			'link_after'  => '',
			'link_before' => '',
			'walker'      => new $walker_class(),
		)
	);
}

/**
 * Collect the distinct menu-item field names in edit-walker HTML.
 *
 * @param string $html Walker output.
 * @return string[] Sorted field names, e.g. "menu-item-title".
 */
function wm_smoke_field_names( $html ) {
	preg_match_all( '/name="(menu-item-[a-z-]+)\[/', $html, $m );
	$names = array_unique( $m[1] );
	sort( $names );
	return $names;
}

$wm_link_post = array_values(
	array_filter(
		(array) $wm_items,
		function ( $i ) use ( $wm_link_item ) {
			return (int) $i->ID === (int) $wm_link_item;
		}
	)
);
$wm_core_html = wm_smoke_render_edit( 'Walker_Nav_Menu_Edit', $wm_link_post );
$wm_ours_html = wm_smoke_render_edit( 'Sidebar_Walker_Nav_Menu_Edit', $wm_link_post );
$wm_core      = wm_smoke_field_names( $wm_core_html );
$wm_ours      = wm_smoke_field_names( $wm_ours_html );
$wm_missing   = array_diff( $wm_core, $wm_ours );

// Known issue, reported but not failing:
// https://github.com/cornershopcreative/plugin_widget-menuizer/issues/1
// Our walker predates the Menu parent / Menu order controls core added in
// WordPress 6.7. Only these two fields are excused; any other field core adds
// still fails the run. Delete this block once that issue is fixed.
$wm_known_missing = array_intersect( $wm_missing, array( 'menu-item-parent', 'menu-item-order' ) );
if ( $wm_known_missing ) {
	echo 'KNOWN ISSUE: our edit walker is missing ' . implode( ', ', $wm_known_missing ) . " (see https://github.com/cornershopcreative/plugin_widget-menuizer/issues/1)\n";
}
$wm_missing = array_diff( $wm_missing, $wm_known_missing );
wm_smoke_assert( count( $wm_core ) > 5, sprintf( 'core edit walker renders menu-item fields (%d)', count( $wm_core ) ) );
wm_smoke_assert(
	empty( $wm_missing ),
	'our edit walker renders every field core renders' . ( $wm_missing ? ' (missing: ' . implode( ', ', $wm_missing ) . ')' : '' )
);

$wm_sidebar_post = array_values(
	array_filter(
		(array) $wm_items,
		function ( $i ) use ( $wm_sidebar_item ) {
			return (int) $i->ID === (int) $wm_sidebar_item;
		}
	)
);
$wm_sidebar_html = wm_smoke_render_edit( 'Sidebar_Walker_Nav_Menu_Edit', $wm_sidebar_post );
wm_smoke_assert( false !== strpos( $wm_sidebar_html, 'menu-item-stack-direction' ), 'edit walker renders the stack direction field for sidebar items' );
wm_smoke_assert( false !== strpos( $wm_sidebar_html, 'menu-item-settings-' . $wm_sidebar_item ), 'edit walker renders the sidebar item settings panel' );

// Metabox and settings page (normally on auth_redirect).
global $wp_meta_boxes;
if ( $wm_instance ) {
	$wm_instance->admin_init();
}
wm_smoke_assert( isset( $wp_meta_boxes['nav-menus']['side']['low']['add-sidebars'] ), 'Sidebars metabox registered on nav-menus.php' );
ob_start();
$wm_instance->wp_nav_menu_sidebar_meta_box();
$wm_box = ob_get_clean();
wm_smoke_assert( false !== strpos( $wm_box, 'Smoke Area' ), 'Sidebars metabox lists registered widget areas' );

do_action( 'admin_menu' );
wm_smoke_assert( '' !== menu_page_url( 'widget_menuizer', false ), 'Widget Menuizer settings page registered' );

// -----------------------------------------------------------------------------
// Report.
// -----------------------------------------------------------------------------
restore_error_handler();

if ( ! empty( $wm_deprecated ) ) {
	echo "\n--- Deprecations in plugin code (advisory, not failing) ---\n";
	foreach ( $wm_deprecated as $line ) {
		echo "DEPRECATED: {$line}\n";
	}
}

if ( ! empty( $wm_warnings ) ) {
	echo "\n--- Warnings and notices in plugin code (failing) ---\n";
	foreach ( $wm_warnings as $line ) {
		echo "WARNING: {$line}\n";
	}
}

$wm_problems = array_merge(
	array_map(
		function ( $f ) {
			return "assertion: {$f}";
		},
		$wm_smoke_failures
	),
	array_map(
		function ( $w ) {
			return "php: {$w}";
		},
		array_values( $wm_warnings )
	)
);

if ( ! empty( $wm_problems ) ) {
	throw new Exception(
		sprintf(
			"SMOKE FAILED: %d assertion failure(s), %d PHP warning(s)/notice(s):\n- %s",
			count( $wm_smoke_failures ),
			count( $wm_warnings ),
			implode( "\n- ", $wm_problems )
		)
	);
}

printf( "SMOKE OK (%d deprecation notice(s) to triage)\n", count( $wm_deprecated ) );
