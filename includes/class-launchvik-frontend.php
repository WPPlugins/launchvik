<?php
/**
 * Front-end gate: decides who sees the site and who sees the holding page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LaunchVik_Frontend {

	/** Set when a visitor arrives with a revoked or expired preview link. */
	private static $bad_link = false;

	public static function init() {
		add_action( 'init', 'launchvik_maybe_auto_launch', 0 );
		add_action( 'init', array( __CLASS__, 'handle_preview_link' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_show_page' ), 0 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'maybe_block_rest' ), 99 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
	}

	/**
	 * ?launchvik_preview=TOKEN → set a signed cookie and redirect to the clean URL.
	 */
	public static function handle_preview_link() {
		// No nonce here: the token itself is the secret. Preview links are sent to
		// clients who are not logged in, so a nonce could never be valid for them.
		if ( ! isset( $_GET[ LAUNCHVIK_QUERY_VAR ] ) || is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$token   = sanitize_text_field( wp_unslash( $_GET[ LAUNCHVIK_QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$link_id = launchvik_find_link_id_by_token( $token );
		$links   = launchvik_get_links();

		if ( '' === $link_id || ! launchvik_link_is_valid( $links[ $link_id ] ) ) {
			self::$bad_link = true;
			return;
		}

		$link    = $links[ $link_id ];
		$expires = ! empty( $link['expires'] ) ? (int) $link['expires'] : time() + 30 * DAY_IN_SECONDS;

		setcookie(
			LAUNCHVIK_COOKIE,
			launchvik_cookie_value( $link_id, $link['token'] ),
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		$links[ $link_id ]['views']     = (int) ( $link['views'] ?? 0 ) + 1;
		$links[ $link_id ]['last_used'] = time();
		update_option( LAUNCHVIK_LINKS_OPTION, $links );

		nocache_headers();
		wp_safe_redirect( remove_query_arg( LAUNCHVIK_QUERY_VAR ) );
		exit;
	}

	/**
	 * Whether the preview cookie belongs to a live link.
	 */
	public static function has_valid_preview_cookie() {
		return '' !== self::current_preview_link_id();
	}

	/**
	 * Id of the live preview link in the visitor's cookie, or '' if none.
	 */
	public static function current_preview_link_id() {
		if ( empty( $_COOKIE[ LAUNCHVIK_COOKIE ] ) ) {
			return '';
		}
		$parts = explode( '|', sanitize_text_field( wp_unslash( $_COOKIE[ LAUNCHVIK_COOKIE ] ) ), 2 );
		if ( 2 !== count( $parts ) ) {
			return '';
		}
		list( $link_id, $mac ) = $parts;
		$links                 = launchvik_get_links();
		if ( ! isset( $links[ $link_id ] ) || ! launchvik_link_is_valid( $links[ $link_id ] ) ) {
			return '';
		}
		$ok = hash_equals( launchvik_cookie_value( $link_id, $links[ $link_id ]['token'] ), $link_id . '|' . $mac );
		return $ok ? (string) $link_id : '';
	}

	/**
	 * Whether the current visitor sees the real site.
	 */
	public static function can_bypass() {
		$allowed = false;

		if ( is_user_logged_in() ) {
			if ( current_user_can( 'manage_options' ) ) {
				$allowed = true;
			} else {
				$s     = launchvik_get_settings();
				$roles = (array) wp_get_current_user()->roles;
				$allowed = (bool) array_intersect( $roles, (array) $s['bypass_roles'] );
			}
		}

		if ( ! $allowed ) {
			$allowed = self::has_valid_preview_cookie();
		}

		return (bool) apply_filters( 'launchvik_can_bypass', $allowed );
	}

	/**
	 * Whether the request path is on the excluded list (relative to the home URL).
	 */
	private static function is_excluded_path( $settings ) {
		$lines = array_filter( array_map( 'trim', explode( "\n", (string) $settings['excluded_paths'] ) ) );
		if ( ! $lines || empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$path      = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( $home_path && 0 === strpos( $path, $home_path ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}
		$path = '/' . ltrim( $path, '/' );

		foreach ( $lines as $rule ) {
			if ( '*' === substr( $rule, -1 ) ) {
				if ( 0 === strpos( $path, rtrim( $rule, '*' ) ) ) {
					return true;
				}
			} elseif ( untrailingslashit( $path ) === untrailingslashit( $rule ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Show the holding page to everyone who can't bypass.
	 */
	public static function maybe_show_page() {
		if ( is_robots() || is_favicon() ) {
			return;
		}

		// "Preview holding page" button: admins see the page even though they normally bypass it.
		$preview = isset( $_GET['launchvik_show'] )
			&& current_user_can( 'manage_options' )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['launchvik_show'] ) ), 'launchvik_show' );

		if ( ! $preview ) {
			if ( ! launchvik_is_active() ) {
				return;
			}
			if ( self::can_bypass() ) {
				// A preview visitor sees the real site. Stop page-cache plugins from saving
				// that copy and serving it to everyone else while the site is closed.
				if ( ! defined( 'DONOTCACHEPAGE' ) ) {
					define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard constant read by page-cache plugins.
				}
				nocache_headers();
				return;
			}
		}

		$s = launchvik_get_settings();
		if ( ! $preview && self::is_excluded_path( $s ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard constant read by page-cache plugins; asks them not to store this response.
		}
		nocache_headers();

		$mode      = $s['mode'];
		$launch_ts = launchvik_launch_timestamp( $s );
		$bad_link  = self::$bad_link;

		if ( 'maintenance' === $mode && ! $preview ) {
			$retry = ( $launch_ts > time() ) ? $launch_ts - time() : (int) $s['retry_after_hours'] * HOUR_IN_SECONDS;
			status_header( 503 );
			header( 'Retry-After: ' . max( 60, $retry ) );
		} else {
			status_header( 200 );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );

		// Lets add-ons (LaunchVik Pro) print their own page. Returns true if they did.
		if ( apply_filters( 'launchvik_render_page', false, $s, $launch_ts, $bad_link ) ) {
			exit;
		}

		// Variables the template uses (prefixed, as template files share one scope).
		$launchvik_settings  = $s;
		$launchvik_mode      = $mode;
		$launchvik_launch_ts = $launch_ts;
		$launchvik_bad_link  = $bad_link;

		$template = apply_filters( 'launchvik_template', LAUNCHVIK_DIR . 'templates/page.php' );
		include $template;
		exit;
	}

	/**
	 * Hide REST API content from anonymous visitors while the site is closed.
	 */
	public static function maybe_block_rest( $result ) {
		if ( ! empty( $result ) || ! launchvik_is_active() ) {
			return $result;
		}
		$s = launchvik_get_settings();
		if ( empty( $s['block_rest'] ) || is_user_logged_in() || self::has_valid_preview_cookie() ) {
			return $result;
		}
		return new WP_Error(
			'launchvik_site_closed',
			__( 'This site is currently unavailable.', 'launchvik' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Red admin-bar badge so admins never forget the site is closed.
	 */
	public static function admin_bar( $bar ) {
		if ( ! launchvik_is_active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = launchvik_get_settings();
		$label = 'maintenance' === $s['mode']
			? __( 'Maintenance mode ON', 'launchvik' )
			: __( 'Coming soon mode ON', 'launchvik' );

		$launch = launchvik_scheduled_launch( $s );
		if ( $launch > time() ) {
			/* translators: 1: mode label, 2: time span such as "2 days" */
			$label = sprintf( __( '%1$s · live in %2$s', 'launchvik' ), $label, human_time_diff( time(), $launch ) );
		}

		$bar->add_node(
			array(
				'id'    => 'launchvik-status',
				'title' => '<span style="background:#d63638;color:#fff;padding:2px 8px;border-radius:3px;">' . esc_html( $label ) . '</span>',
				'href'  => admin_url( 'options-general.php?page=launchvik' ),
			)
		);
	}
}
