<?php
/**
 * DynamicContent — server-side merge tags for bar text (Pro).
 *
 * Replaces {token} / {token|fallback} placeholders in bar string fields with
 * live values right before the bars are inlined into the page (after WPML
 * string resolution). Runs in BOTH editions so a token never reaches a visitor
 * raw; only the built-in token VALUES are Pro-gated (NJT_NOFI_IS_PRO) — in Lite
 * every built-in token resolves to its fallback or empty string.
 *
 * Grammar:  {name}  or  {name|fallback}   — name = [a-z0-9_]+
 *   - Registered/built-in name, value present  → value.
 *   - Registered/built-in name, value empty     → fallback (or '' if none).
 *   - Unknown name (not built-in, not filtered)  → left verbatim (so unrelated
 *                                                  "{...}" text is never eaten).
 *
 * Escaping is per field: HTML fields (rendered as innerHTML) get esc_html'd
 * values; plain fields (button labels, escaped client-side at render) get the
 * raw value to avoid double-encoding.
 *
 * Extend with the `njt_nofi_dynamic_tokens` filter: add `name => callable( $ctx )`.
 * Built-in value providers live in the DynamicContentProviders trait.
 *
 * Client-resolved tokens (CLIENT_NAMES + the `njt_nofi_client_tokens` filter)
 * are the exception to server resolution: they are per-visitor values (cart,
 * points balance) that must survive a full-page cache. In Pro they are left
 * VERBATIM here and resolved in the browser (see ClientTokens and
 * src/frontend/token-resolver.js); in Lite they resolve to their fallback.
 *
 * MIRROR: src/customizer-app/components/fields/DynamicTagPicker.jsx
 * DYNAMIC_TAG_GROUPS — keep the built-in token names in sync with the picker.
 * The picker's "Integrations" group is NOT part of that mirror: it is built in
 * PHP from `njt_nofi_dynamic_token_labels` (see pickerLabels()) and handed to
 * the app in boot data, so third-party tokens need no JS change.
 *
 * @package NjtNotificationBar\NotificationBar
 * @since   3.2.0
 */

namespace NjtNotificationBar\NotificationBar;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/DynamicContentProviders.php';

/**
 * Class DynamicContent
 */
class DynamicContent {

	use DynamicContentProviders;

	/**
	 * Bar string fields the resolver runs on, mapped to their escaping context.
	 * true  = HTML field (rendered via innerHTML) → esc_html the resolved value.
	 * false = plain field (escaped client-side at render) → insert value raw.
	 * Keys are dotted paths into a bar array.
	 */
	const FIELDS = [
		'content.text'              => true,
		'content.textMobile'        => true,
		'content.button.text'       => false,
		'content.buttonMobile.text' => false,
		// Copy-action value (e.g. a per-visitor coupon from a 3rd-party token).
		'content.button.copyValue'       => false,
		'content.buttonMobile.copyValue' => false,
	];

	/**
	 * Fields the browser never fills: the copy value is a data attribute, not
	 * a placeholder span. Client tokens there resolve to their fallback on the
	 * server instead of being left verbatim (and copied raw).
	 */
	const SERVER_ONLY_FIELDS = [
		'content.button.copyValue',
		'content.buttonMobile.copyValue',
	];

	/**
	 * Built-in token names. Always "known" (both editions) so they resolve to a
	 * value/fallback and never render as a raw "{token}" — even in Lite, where
	 * the value providers are gated off and every built-in resolves to fallback.
	 */
	const BUILTIN_NAMES = [
		// Visitor / user (per-visitor).
		'user_first_name',
		'user_last_name',
		'user_display_name',
		'user_role',
		'visitor_country',
		// Date / time.
		'current_date',
		'current_time',
		'current_day',
		'current_month',
		'current_year',
		// Site / social proof.
		'site_name',
		'site_tagline',
		'users_count',
		'posts_count',
		// Current post / page context.
		'post_title',
		'post_author',
		'post_category',
		'post_date',
		// WooCommerce.
		'recently_viewed_product',
		// Cart — client-resolved (see CLIENT_NAMES).
		'cart_total',
		'cart_count',
		'free_shipping_remaining',
	];

	/**
	 * Built-in tokens resolved in the browser, never on the server, so the
	 * cached page HTML stays visitor-neutral. Subset of BUILTIN_NAMES.
	 */
	const CLIENT_NAMES = [
		'cart_total',
		'cart_count',
		'free_shipping_remaining',
	];

	/** Hard cap on declared client tokens (built-ins + filter). */
	const MAX_CLIENT_TOKENS = 50;

	/**
	 * Per-request memo of clientTokens().
	 *
	 * @var array|null
	 */
	private static $client_tokens = null;

	/**
	 * Hard cap on third-party picker labels, so a misbehaving integration
	 * cannot bloat the inlined Customizer boot JSON.
	 */
	const MAX_PICKER_LABELS = 50;

	/**
	 * Resolve dynamic tokens across all bars' string fields, in place.
	 *
	 * @param  array $bars Bars (post audience/country filter).
	 * @param  array $ctx  Render context from NotificationBarHandle.
	 * @return array Bars with tokens resolved.
	 */
	public static function apply( array $bars, array $ctx ): array {
		foreach ( $bars as &$bar ) {
			if ( ! is_array( $bar ) ) {
				continue;
			}
			foreach ( self::FIELDS as $path => $is_html ) {
				$val = self::getPath( $bar, $path );
				// Skip non-strings and strings that can't contain a token.
				if ( ! is_string( $val ) || false === strpos( $val, '{' ) ) {
					continue;
				}
				$allow_client = ! in_array( $path, self::SERVER_ONLY_FIELDS, true );
				self::setPath( $bar, $path, self::resolve( $val, $ctx, $is_html, $allow_client ) );
			}
		}
		unset( $bar );

		return $bars;
	}

	/**
	 * Replace {token}/{token|fallback} in one string.
	 *
	 * @param  string $text         Source string.
	 * @param  array  $ctx          Render context.
	 * @param  bool   $is_html      Whether the field is HTML (esc_html the value).
	 * @param  bool   $allow_client Leave client tokens for the browser (false
	 *                              for fields it never fills → fallback).
	 * @return string
	 */
	public static function resolve( string $text, array $ctx, bool $is_html, bool $allow_client = true ): string {
		$tokens      = self::tokens( $ctx );
		$client      = self::clientTokens();
		$client_live = $allow_client && self::clientResolutionEnabled();

		return preg_replace_callback(
			'/\{([a-z0-9_]+)(?:\|([^}]*))?\}/',
			static function ( $m ) use ( $tokens, $client, $client_live, $ctx, $is_html ) {
				$name       = $m[1];
				$is_client  = isset( $client[ $name ] );
				$registered = ! $is_client && isset( $tokens[ $name ] );
				$is_builtin = in_array( $name, self::BUILTIN_NAMES, true );

				// Client token (Pro): leave it for the browser. The verbatim
				// "{name|fallback}" is the same for every visitor, so cached
				// HTML stays correct; the renderer shows the fallback until the
				// browser resolves it.
				if ( $is_client && $client_live ) {
					return $m[0];
				}

				// Genuinely unknown token → leave the literal text untouched.
				if ( ! $registered && ! $is_builtin && ! $is_client ) {
					return $m[0];
				}

				// Lite client tokens fall through with no value → fallback.
				$value = $registered ? (string) call_user_func( $tokens[ $name ], $ctx ) : '';
				if ( '' === $value ) {
					// Empty value → fallback when one was given, else nothing.
					$value = isset( $m[2] ) ? $m[2] : '';
				}

				return $is_html ? esc_html( $value ) : $value;
			},
			$text
		);
	}

	/**
	 * Client-resolved token registry: name => normalized declaration.
	 *
	 * Runs in both editions so declared names are always "known" (Lite
	 * resolves them to their fallback instead of printing a raw "{name}").
	 * Each declaration, after normalization:
	 *   - callback (optional): callable( array $ctx ): string, served by the
	 *     uncached REST route (Pro). $ctx = [ 'userId' => int ].
	 *   - cart (bool): re-resolve whenever the cart changes.
	 *   - sample (string): value shown in the Customizer preview.
	 * Filter values may be a bare callable (= callback), true (browser-only
	 * token, filled by a JS resolver) or an array with the keys above.
	 *
	 * @return array
	 */
	public static function clientTokens(): array {
		if ( null !== self::$client_tokens ) {
			return self::$client_tokens;
		}

		$builtins = array_fill_keys( self::CLIENT_NAMES, [ 'cart' => true ] );

		/**
		 * Filter the client-resolved (cache-safe) token registry.
		 *
		 * @since 3.2.4
		 *
		 * @param array $tokens name => callable|true|array{callback?:callable,cart?:bool,sample?:string}.
		 */
		$declared = apply_filters( 'njt_nofi_client_tokens', $builtins );

		$out = [];
		if ( is_array( $declared ) ) {
			foreach ( $declared as $name => $def ) {
				if ( count( $out ) >= self::MAX_CLIENT_TOKENS ) {
					break;
				}
				$name = is_int( $name ) ? (string) $name : $name;
				if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9_]+$/', $name ) ) {
					continue;
				}
				$out[ $name ] = self::normalizeClientToken( $def );
			}
		}

		self::$client_tokens = $out;
		return $out;
	}

	/**
	 * Normalize one `njt_nofi_client_tokens` value.
	 *
	 * @param  mixed $def Declaration.
	 * @return array
	 */
	private static function normalizeClientToken( $def ): array {
		// Bare callable shorthand (closures, 'fn_name', [ $obj, 'method' ]).
		if ( is_callable( $def ) && ! ( is_array( $def ) && isset( $def['callback'] ) ) ) {
			return [
				'callback' => $def,
				'cart'     => false,
			];
		}
		$def  = is_array( $def ) ? $def : [];
		$norm = [ 'cart' => ! empty( $def['cart'] ) ];
		if ( isset( $def['callback'] ) && is_callable( $def['callback'] ) ) {
			$norm['callback'] = $def['callback'];
		}
		if ( isset( $def['sample'] ) && is_scalar( $def['sample'] ) ) {
			$norm['sample'] = sanitize_text_field( (string) $def['sample'] );
		}
		return $norm;
	}

	/**
	 * Whether client tokens are resolved in the browser on this request.
	 * Pro only: the resolver class is removed from the Lite build.
	 *
	 * @return bool
	 */
	public static function clientResolutionEnabled(): bool {
		return defined( 'NJT_NOFI_IS_PRO' ) && NJT_NOFI_IS_PRO
			&& class_exists( __NAMESPACE__ . '\\ClientTokens' );
	}

	/**
	 * Labels for third-party {token}s shown in the "Insert variable" picker.
	 *
	 * UI only: a label here does NOT make a token resolve. Pair it with
	 * `njt_nofi_dynamic_tokens`, which is what actually fills the value.
	 * Runs in both editions — unlike the built-in groups, a labelled
	 * third-party token resolves in Lite too.
	 *
	 * Entries are skipped (never fatal) when the name is not [a-z0-9_]+, is a
	 * built-in name, or the label is empty. Filter order is preserved.
	 *
	 * @return array List of [ 'token' => '{name}', 'label' => string ].
	 */
	public static function pickerLabels(): array {
		/**
		 * Filter the label map for third-party dynamic tokens.
		 *
		 * @param array $labels name => label. Name must match [a-z0-9_]+.
		 */
		$labels = apply_filters( 'njt_nofi_dynamic_token_labels', [] );

		if ( ! is_array( $labels ) ) {
			return [];
		}

		$out = [];
		foreach ( $labels as $name => $label ) {
			if ( count( $out ) >= self::MAX_PICKER_LABELS ) {
				break;
			}
			// PHP casts all-digit array keys to int; keep those usable.
			if ( is_int( $name ) ) {
				$name = (string) $name;
			}
			// Same character class the resolver accepts, so an unusable name
			// can never reach the menu.
			if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9_]+$/', $name ) ) {
				continue;
			}
			// Built-ins already have their own groups; never shadow them.
			if ( in_array( $name, self::BUILTIN_NAMES, true ) ) {
				continue;
			}
			if ( ! is_scalar( $label ) ) {
				continue;
			}
			$label = sanitize_text_field( (string) $label );
			if ( '' === $label ) {
				continue;
			}
			$out[] = [
				'token' => '{' . $name . '}',
				'label' => $label,
			];
		}

		return $out;
	}

	/**
	 * Token registry: name => callable( array $ctx ): string.
	 *
	 * Built-ins are only registered in Pro (NJT_NOFI_IS_PRO). The
	 * `njt_nofi_dynamic_tokens` filter lets 3rd parties add tokens in any edition.
	 *
	 * @param  array $ctx Render context.
	 * @return array
	 */
	private static function tokens( array $ctx ): array {
		$builtins = [];

		if ( defined( 'NJT_NOFI_IS_PRO' ) && NJT_NOFI_IS_PRO ) {
			$builtins = [
				'user_first_name'         => [ self::class, 'tokenUserFirstName' ],
				'user_last_name'          => [ self::class, 'tokenUserLastName' ],
				'user_display_name'       => [ self::class, 'tokenUserDisplayName' ],
				'user_role'               => [ self::class, 'tokenUserRole' ],
				'visitor_country'         => [ self::class, 'tokenVisitorCountry' ],
				'current_date'            => [ self::class, 'tokenCurrentDate' ],
				'current_time'            => [ self::class, 'tokenCurrentTime' ],
				'current_day'             => [ self::class, 'tokenCurrentDay' ],
				'current_month'           => [ self::class, 'tokenCurrentMonth' ],
				'current_year'            => [ self::class, 'tokenCurrentYear' ],
				'site_name'               => [ self::class, 'tokenSiteName' ],
				'site_tagline'            => [ self::class, 'tokenSiteTagline' ],
				'users_count'             => [ self::class, 'tokenUsersCount' ],
				'posts_count'             => [ self::class, 'tokenPostsCount' ],
				'post_title'              => [ self::class, 'tokenPostTitle' ],
				'post_author'             => [ self::class, 'tokenPostAuthor' ],
				'post_category'           => [ self::class, 'tokenPostCategory' ],
				'post_date'               => [ self::class, 'tokenPostDate' ],
				'recently_viewed_product' => [ self::class, 'tokenRecentlyViewedProduct' ],
			];
		}

		/**
		 * Filter the dynamic-token registry.
		 *
		 * @param array $builtins name => callable( array $ctx ): string.
		 * @param array $ctx      Render context.
		 */
		return apply_filters( 'njt_nofi_dynamic_tokens', $builtins, $ctx );
	}

	// -------------------------------------------------------------------------
	// Dotted-path helpers (read/write nested bar fields without creating keys).
	// -------------------------------------------------------------------------

	/**
	 * Read a dotted path from a bar array. Returns null when any segment is absent.
	 *
	 * @param  array  $bar  Bar array.
	 * @param  string $path Dotted path (e.g. "content.button.text").
	 * @return mixed|null
	 */
	public static function readPath( array $bar, string $path ) {
		return self::getPath( $bar, $path );
	}

	/**
	 * Internal reader behind readPath().
	 *
	 * @param  array  $bar  Bar array.
	 * @param  string $path Dotted path.
	 * @return mixed|null
	 */
	private static function getPath( array $bar, string $path ) {
		$ref = $bar;
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $ref ) || ! array_key_exists( $key, $ref ) ) {
				return null;
			}
			$ref = $ref[ $key ];
		}
		return $ref;
	}

	/**
	 * Write a value at a dotted path, only when the full path already exists
	 * (never fabricates structure). Caller reads via getPath() first.
	 *
	 * @param  array  $bar   Bar array (by reference).
	 * @param  string $path  Dotted path.
	 * @param  mixed  $value Value to set.
	 * @return void
	 */
	private static function setPath( array &$bar, string $path, $value ): void {
		$ref = &$bar;
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $ref ) || ! array_key_exists( $key, $ref ) ) {
				return;
			}
			$ref = &$ref[ $key ];
		}
		$ref = $value;
	}
}
