<?php
/**
 * Full-page cache purge after bar data changes.
 *
 * Cached HTML keeps serving stale bars after a publish (known support issue).
 * Whenever njt_nofi_bars / njt_nofi_global change, this class purges every
 * known full-page cache plugin that is active. When a page cache is detected
 * that we cannot purge, the admin is told to clear it manually.
 *
 * Flow:
 *   add_option_/update_option_{njt_nofi_bars,njt_nofi_global} → markDirty()
 *   customize_save_after (prio 100) / REST import / shutdown  → flush()
 *   flush() runs at most once per request (debounce).
 *
 * Unpurged-cache warning: a Customizer publish gets a Customizer notification
 * (flag on the customize_save response); any other save (REST import, cron
 * publish) sets a 10-minute per-user transient shown once as an admin notice.
 *
 * Hooks:
 *   filter njt_nofi_purge_page_cache    (bool $purge)            — return false to disable.
 *   action njt_nofi_cache_purged        (string[] $purged)       — after purge; integrators purge their own cache here.
 *   filter njt_nofi_page_cache_unpurged (bool $unknown, $purged) — whether to warn about an un-purged page cache.
 *
 * Every vendor call is guarded with function_exists / class_exists / has_action,
 * so absent plugins never fatal. Object cache is intentionally NOT flushed.
 *
 * @package NjtNotificationBar\NotificationBar
 * @since   3.2.4
 */

namespace NjtNotificationBar\NotificationBar;

defined( 'ABSPATH' ) || exit;

class CachePurger {

	/** @var string Transient prefix for the manual-purge notice (suffixed with user ID). */
	const NOTICE_TRANSIENT = 'njt_nofi_cache_notice_';

	/** @var string[] Options whose change affects rendered bars. */
	const WATCHED_OPTIONS = [ 'njt_nofi_bars', 'njt_nofi_global' ];

	/** @var CachePurger|null */
	private static $instance = null;

	/** @var bool Bar data changed during this request. */
	private $dirty = false;

	/** @var array|null Result of the flush in this request (null = not flushed yet). */
	private $result = null;

	/** @return CachePurger */
	public static function getInstance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Registers hooks. */
	private function __construct() {
		foreach ( self::WATCHED_OPTIONS as $option ) {
			add_action( 'add_option_' . $option, [ $this, 'markDirty' ] );
			add_action( 'update_option_' . $option, [ $this, 'markDirty' ] );
		}
		add_action( 'customize_save_after', [ $this, 'flush' ], 100 );
		add_filter( 'customize_save_response', [ $this, 'filterCustomizeResponse' ] );
		add_action( 'shutdown', [ $this, 'flush' ] );
		add_action( 'admin_notices', [ $this, 'renderNotice' ] );
		add_action( 'customize_controls_enqueue_scripts', [ $this, 'enqueueCustomizerNotice' ] );
	}

	/** Hook: add_option_* / update_option_* — update_option only fires on real change. */
	public function markDirty(): void {
		$this->dirty = true;
	}

	/**
	 * Purge known page caches once per request, if bar data changed.
	 *
	 * @return array{purged: string[], notice: bool}
	 */
	public function flush(): array {
		if ( null !== $this->result ) {
			return $this->result;
		}
		if ( ! $this->dirty ) {
			return [ 'purged' => [], 'notice' => false ];
		}
		$this->result = [ 'purged' => [], 'notice' => false ];

		if ( ! apply_filters( 'njt_nofi_purge_page_cache', true ) ) {
			return $this->result;
		}

		$purged = $this->purgeKnownCaches();
		do_action( 'njt_nofi_cache_purged', $purged );

		$unpurged = empty( $purged ) && $this->pageCacheDetected();
		if ( apply_filters( 'njt_nofi_page_cache_unpurged', $unpurged, $purged ) ) {
			set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), 1, 10 * MINUTE_IN_SECONDS );
			$this->result['notice'] = true;
		}
		$this->result['purged'] = $purged;
		return $this->result;
	}

	/**
	 * Hook: customize_save_response — expose the flush result to the Customizer JS.
	 *
	 * @param array $response Customizer save response.
	 * @return array
	 */
	public function filterCustomizeResponse( $response ) {
		if ( is_array( $response ) ) {
			$result                     = $this->flush();
			$response['njt_nofi_cache'] = $result;
			if ( $result['notice'] ) {
				// Delivered as a Customizer notification; skip the duplicate admin notice.
				delete_transient( self::NOTICE_TRANSIENT . get_current_user_id() );
			}
		}
		return $response;
	}

	/** Hook: admin_notices — one-shot dismissible notice after an un-purged save. */
	public function renderNotice(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		$key = self::NOTICE_TRANSIENT . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			// Saves from cron (scheduled Customizer publish) are stored under user 0.
			$key = self::NOTICE_TRANSIENT . '0';
			if ( ! get_transient( $key ) ) {
				return;
			}
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html( self::noticeMessage() )
		);
	}

	/** Hook: customize_controls_enqueue_scripts — show a Customizer notification after publish. */
	public function enqueueCustomizerNotice(): void {
		$message = wp_json_encode( self::noticeMessage() );
		$script  = '(function(api){if(!api||!api.Notification){return;}'
			. 'api.bind("saved",function(r){if(!r||!r.njt_nofi_cache||!r.njt_nofi_cache.notice){return;}'
			. 'api.notifications.add(new api.Notification("njt_nofi_cache_notice",{type:"warning",dismissible:true,message:' . $message . '}));'
			. '});})(window.wp&&window.wp.customize);';
		wp_add_inline_script( 'customize-controls', $script );
	}

	/** @return string Translated manual-purge message. */
	public static function noticeMessage(): string {
		return __( 'Notibar: your bars were saved, but a page cache was detected that Notibar cannot clear automatically. Please clear your page cache (or ask your host) so visitors see the updated bars.', 'notibar' );
	}

	/**
	 * Call each active vendor's purge-all API.
	 *
	 * @return string[] Slugs of caches purged.
	 */
	private function purgeKnownCaches(): array {
		$purged = [];

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$purged[] = 'wp-rocket';
		}
		if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' );
			$purged[] = 'litespeed-cache';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$purged[] = 'w3-total-cache';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache( is_multisite() ? get_current_blog_id() : 0 );
			$purged[] = 'wp-super-cache';
		}
		if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			sg_cachepress_purge_everything();
			$purged[] = 'sg-optimizer';
		} elseif ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
			$purged[] = 'sg-optimizer';
		}
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache( true );
			$purged[] = 'wp-fastest-cache';
		} elseif ( isset( $GLOBALS['wp_fastest_cache'] ) && is_object( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) ) {
			$GLOBALS['wp_fastest_cache']->deleteCache( true );
			$purged[] = 'wp-fastest-cache';
		}
		if ( class_exists( '\CF\WordPress\Hooks' ) && method_exists( '\CF\WordPress\Hooks', 'purgeCacheEverything' ) ) {
			try {
				$cf = new \CF\WordPress\Hooks();
				$cf->purgeCacheEverything();
				$purged[] = 'cloudflare';
			} catch ( \Throwable $e ) {
				// Misconfigured Cloudflare plugin (no API creds) must never break a save.
				unset( $e );
			}
		}

		return $purged;
	}

	/**
	 * Heuristic: is some full-page cache in front of WordPress?
	 *
	 * @return bool
	 */
	private function pageCacheDetected(): bool {
		$detected = ( defined( 'WP_CACHE' ) && WP_CACHE )
			|| file_exists( WP_CONTENT_DIR . '/advanced-cache.php' )
			|| class_exists( '\WpeCommon' )                // WP Engine.
			|| defined( 'KINSTAMU_VERSION' )               // Kinsta.
			|| defined( 'PANTHEON_ENVIRONMENT' )           // Pantheon.
			|| class_exists( '\WPaaS\Plugin' );            // GoDaddy Managed WP.
		return (bool) $detected;
	}
}
