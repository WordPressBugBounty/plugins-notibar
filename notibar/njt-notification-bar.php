<?php
/**
 * Plugin Name: Notibar - WordPress Notification Bar
 * Plugin URI: https://ninjateam.org/notibar-wordpress-notification-bar
 * Description: Multiple notification bars with React-powered Customizer editor, live preview, rotation mode, and per-bar display rules.
 * Version: 3.2.5
 * Requires PHP: 7.4
 * Author: Ninja Team
 * Author URI: https://ninjateam.org
 * Text Domain: notibar
 * Domain Path: /i18n/languages/
 *
 * @package NjtNotificationBar
 */

namespace NjtNotificationBar;

defined('ABSPATH') || exit;


// One Notibar per request. When Pro and Lite are both active, the copy that
// loads second stops here before defining anything, so there are no
// "constant already defined" warnings, duplicate hooks or REST routes. Lite
// (always the notibar/ slug) also steps aside when Pro is active but has not
// loaded yet, e.g. Lite network-activated, so Pro runs the request instead.
if ( defined( 'NJT_NOFI_VERSION' ) ) {
  return;
}
if ( 'notibar/njt-notification-bar.php' === plugin_basename( __FILE__ ) && ( static function () {
  $pro    = 'notibar-pro/njt-notification-bar.php';
  $active = in_array( $pro, (array) get_option( 'active_plugins', array() ), true )
    || ( is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $pro ] ) );
  return $active && file_exists( WP_PLUGIN_DIR . '/' . $pro );
} )() ) {
  return;
}

define('NJT_NOFI_PREFIX', 'njt_nofi');
define('NJT_NOFI_VERSION', '3.2.5');

define('NJT_NOFI_PLUGIN_URL', plugin_dir_url(__FILE__));
define('NJT_NOFI_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('NJT_NOFI_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('NJT_NOFI_SITE_URL', site_url());

// Single source for the Pro upgrade destination (Go Pro page, badges, notices).
// Mirrored to the React apps via boot data (AssetLoader).
define('NJT_NOFI_UPGRADE_URL', 'https://ninjateam.org/notibar-wordpress-notification-bar/');

// Edition flag (Pro vs Lite). Defines NJT_NOFI_IS_PRO; Lite build swaps this
// file via build-tools/pro-manifest.json. Drives locked/badged Pro UI in Lite.
require_once __DIR__ . '/includes/edition.php';

spl_autoload_register(function ($class) {
  $prefix = __NAMESPACE__; // project-specific namespace prefix
  $base_dir = __DIR__ . '/includes'; // base directory for the namespace prefix

  $len = strlen($prefix);
  if (strncmp($prefix, $class, $len) !== 0) { // does the class use the namespace prefix?
    return; // no, move to the next registered autoloader
  }

  $relative_class_name = substr($class, $len);

  // replace the namespace prefix with the base directory, replace namespace
  // separators with directory separators in the relative class name, append
  // with .php
  $file = $base_dir . str_replace('\\', '/', $relative_class_name) . '.php';

  if (file_exists($file)) {
    require $file;
  }
});

// Public procedural API for 3rd-party bar registration (njt_nofi_register_bar).
// Required after the autoloader so the helper can resolve BarRegistry lazily.
require_once __DIR__ . '/includes/bar-registry-api.php';

// Recommeneded-modules module loader (gracefully no-op if recommeneded-modules/ hasn't been synced yet).
if ( file_exists( __DIR__ . '/recommended-modules/loader.php' ) ) {
	require_once __DIR__ . '/recommended-modules/loader.php';
}

// Register this plugin as the ads-toggle "consumer" for every ad module it bundles above (see
// modules.json), so the single toggle rendered on the Settings page (AssetLoader::enqueue_ads_toggle())
// controls all of them together. Must run after the loader.php require above (Registry class must
// already exist), and before plugins_loaded:0 (Registry::load_winners()) so the registration isn't
// dropped as "late". 'notibar' (this plugin's own slug, matching its text domain) is reused as the
// consumer_slug everywhere else this toggle is wired up (AssetLoader.php).
//
// method_exists(), not class_exists(): the Registry class is shared across every Yay plugin on the
// site and the FIRST copy to load wins (recommended-modules/registry.php bails rather than
// redeclare). A sibling plugin shipping an older registry — e.g. FileBird's 1.1.0, which predates
// the ads-consumer API added in 1.3.0 — therefore leaves the class defined but this method missing,
// which fatals the activation. The ads toggle just degrades to "always on" in that case.
if ( method_exists( '\YayRecommendedModules\Registry', 'register_ads_consumer' ) ) {
	foreach (
		[
			'filebird-dashboard-widget',
			'filebird-plugins-page-notification',
			'filebird-sidebar-popup',
		] as $njt_nofi_ad_slug
	) {
		\YayRecommendedModules\Registry::register_ads_consumer( 'notibar', $njt_nofi_ad_slug );
	}
	unset( $njt_nofi_ad_slug );
}

$GLOBALS['yay_reviews_plugins'][] = [
	'slug' => 'notibar',
	'name' => 'Notibar - WordPress Notification Bar',
	'option_name' => 'notibar_review',
	'textdomain' => 'notibar',
	'display_time' => 1, // after 1 day
	'review_link' => 'https://wordpress.org/support/plugin/notibar/reviews/#new-post',
	'display_pages' => function (){
    if ( ! function_exists('get_current_screen') ) {
      return false;
    }
		$include_pages = ["notibar_page_notibar-settings", 'notibar_page_notibar-customize'];
		$current_screen_id = get_current_screen()->id;
		
		return in_array($current_screen_id, $include_pages);
	},
];


if ( ! function_exists( 'NjtNotificationBar\\init' ) ) {
  function init() {
    Plugin::getInstance();
    I18n::loadPluginTextdomain();


    // v3.0 asset enqueue helper.
    NotificationBar\AssetLoader::get_instance();

    // v3.0 Customizer panel/section/settings/control registration.
    NotificationBar\WpCustomNotification::getInstance();

    // v3.0 front-end render gating + admin menu.
    NotificationBar\NotificationBarHandle::getInstance();

    // Phase 08: WPML String Translation bridge — registers/unregisters per-bar
    // strings on save and resolves translations at render via filter hooks.
    // Silent no-op when WPML + ST addon are not active (resolved decision #4).
    // Note: WpmlBridge instantiation point — do not remove this line (phase-08 marker).
    NotificationBar\WpmlBridge::getInstance();

    // v3.1.4 — Polylang String Translation bridge. Registers per-bar strings on
    // each admin load (Polylang rebuilds its registry per request) and resolves
    // translations at render via the njt_nofi_resolve_strings filter. Silent
    // no-op when Polylang is not active.
    NotificationBar\PolylangBridge::getInstance();

    // v3.2.4 — purge full-page caches (WP Rocket, LiteSpeed, W3TC, ...) when bar
    // data changes so visitors don't see stale bars. Registered after the
    // plugins_loaded:5 migrations so upgrade-time option copies don't purge.
    NotificationBar\CachePurger::getInstance();
  }
}
add_action('plugins_loaded', 'NjtNotificationBar\\init');

// v3.0 REST API — posts/page search endpoint for Customizer SPA.
add_action( 'rest_api_init', function () {
  ( new NotificationBar\RestPostsController() )->register();
} );

// REST API — user search for the per-bar audience picker (Pro UI; admin-only).
add_action( 'rest_api_init', function () {
  ( new NotificationBar\RestUsersController() )->register();
} );


// v3.1.2 REST API — Settings page Export/Import (GET /export, POST /import).
add_action( 'rest_api_init', function () {
  ( new NotificationBar\RestSettingsController() )->register();
} );


// Migrations — runs at priority 5, BEFORE the main init at priority 10.
// ORDER MATTERS: maybeRun() (v2→v3 legacy) must execute BEFORE
// maybeMigrateThemeModToOption() (v3.1→v3.1.2 storage flip) so v2 data lands
// in theme_mod first and is then copied into wp_options. maybeBackfillCptLogic()
// (v3.0→v3.1 CPT field backfill) runs last so it sees settled storage, though
// it independently checks both theme_mod and options either way.
add_action('plugins_loaded', function () {
  $migration = NotificationBar\Migration::getInstance();
  $migration->maybeRun();
  $migration->maybeMigrateThemeModToOption();
  $migration->maybeBackfillCptLogic();
}, 5);

register_activation_hook(__FILE__, array('NjtNotificationBar\\Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('NjtNotificationBar\\Plugin', 'deactivate'));

if ( ! function_exists( 'notibar_license_usable' ) ) {
  function notibar_license_usable() {
    if ( ! function_exists( 'njt_edd_license_usable' ) ) {
      return true;
    }
    return njt_edd_license_usable( 'notibar' );
  }
}