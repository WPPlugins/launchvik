<?php
/**
 * Settings screen (Settings → LaunchVik) and preview-link management.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LaunchVik_Admin {

	const PAGE  = 'launchvik';
	const GROUP = 'launchvik_settings_group';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_launchvik_create_link', array( __CLASS__, 'create_link' ) );
		add_action( 'admin_post_launchvik_revoke_link', array( __CLASS__, 'revoke_link' ) );
		add_action( 'admin_post_launchvik_dismiss_launched', array( __CLASS__, 'dismiss_launched' ) );
		add_action( 'admin_notices', array( __CLASS__, 'launched_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LAUNCHVIK_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_options_page(
			__( 'LaunchVik', 'launchvik' ),
			apply_filters( 'launchvik_menu_title', __( 'LaunchVik', 'launchvik' ) ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function register() {
		register_setting(
			self::GROUP,
			LAUNCHVIK_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'launchvik' ) . '</a>'
		);
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'launchvik-admin', LAUNCHVIK_URL . 'assets/admin.css', array(), launchvik_asset_version( 'assets/admin.css' ) );
		wp_enqueue_script( 'launchvik-admin', LAUNCHVIK_URL . 'assets/admin.js', array( 'jquery', 'wp-color-picker' ), launchvik_asset_version( 'assets/admin.js' ), true );
		wp_localize_script(
			'launchvik-admin',
			'launchvikAdmin',
			array(
				'useImage'   => __( 'Use this image', 'launchvik' ),
				'copied'     => __( 'Copied!', 'launchvik' ),
				'copy'       => __( 'Copy', 'launchvik' ),
			)
		);
		do_action( 'launchvik_admin_enqueue' );
	}

	/**
	 * Validate everything posted from the settings form.
	 */
	public static function sanitize( $in ) {
		$d   = launchvik_defaults();
		$in  = is_array( $in ) ? $in : array();
		$out = array();

		$out['mode'] = in_array( $in['mode'] ?? '', array( 'off', 'coming_soon', 'maintenance' ), true ) ? $in['mode'] : 'off';

		$roles               = array_keys( wp_roles()->roles );
		$posted_roles        = isset( $in['bypass_roles'] ) && is_array( $in['bypass_roles'] ) ? array_map( 'sanitize_key', $in['bypass_roles'] ) : array();
		$out['bypass_roles'] = array_values( array_intersect( $posted_roles, $roles ) );

		$out['headline'] = sanitize_text_field( $in['headline'] ?? '' );
		$out['message']  = wp_kses_post( $in['message'] ?? '' );
		$out['logo_url'] = esc_url_raw( $in['logo_url'] ?? '' );
		$out['bg_image']   = esc_url_raw( $in['bg_image'] ?? '' );
		$out['bg_overlay'] = min( 90, max( 0, absint( $in['bg_overlay'] ?? $d['bg_overlay'] ) ) );

		foreach ( array( 'bg_color', 'text_color', 'accent_color' ) as $key ) {
			$color       = sanitize_hex_color( $in[ $key ] ?? '' );
			$out[ $key ] = $color ? $color : $d[ $key ];
		}

		$launch             = sanitize_text_field( $in['launch_date'] ?? '' );
		$out['launch_date'] = preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $launch ) ? $launch : '';

		$out['auto_launch']  = empty( $in['auto_launch'] ) ? 0 : 1;
		$out['launch_email'] = empty( $in['launch_email'] ) ? 0 : 1;
		if ( $out['auto_launch'] && 'off' !== $out['mode'] ) {
			$launch_ts = launchvik_launch_timestamp( $out );
			if ( ! $launch_ts ) {
				$out['auto_launch'] = 0;
				add_settings_error( LAUNCHVIK_OPTION, 'launchvik_no_date', __( 'Automatic launch needs a launch date, so it was left off.', 'launchvik' ), 'error' );
			} elseif ( $launch_ts <= time() ) {
				$out['auto_launch'] = 0;
				add_settings_error( LAUNCHVIK_OPTION, 'launchvik_past_date', __( 'The launch date has already passed, so automatic launch was left off. Pick a future date.', 'launchvik' ), 'warning' );
			}
		}

		$out['show_countdown']    = empty( $in['show_countdown'] ) ? 0 : 1;
		$out['show_login_link']   = empty( $in['show_login_link'] ) ? 0 : 1;
		$out['block_rest']        = empty( $in['block_rest'] ) ? 0 : 1;
		$out['retry_after_hours'] = min( 168, max( 1, absint( $in['retry_after_hours'] ?? 1 ) ) );

		$paths = array();
		foreach ( explode( "\n", sanitize_textarea_field( $in['excluded_paths'] ?? '' ) ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && '/' === $line[0] ) {
				$paths[] = $line;
			}
		}
		$out['excluded_paths'] = implode( "\n", array_unique( $paths ) );

		// Add-ons (LaunchVik Pro) validate their own fields here.
		return apply_filters( 'launchvik_sanitize_settings', $out, $in );
	}

	/* ---------- Preview link actions ---------- */

	/**
	 * Stops the request unless the user can manage options.
	 */
	public static function require_manager() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'launchvik' ), 403 );
		}
	}

	/**
	 * Capability check plus nonce check, for form handlers.
	 */
	public static function guard( $action ) {
		self::require_manager();
		check_admin_referer( $action );
	}

	public static function back( $notice ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PAGE,
					'launchvik_notice' => $notice,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	public static function create_link() {
		self::require_manager();
		check_admin_referer( 'launchvik_create_link' );

		$links = launchvik_get_links();
		if ( count( $links ) >= 100 ) {
			self::back( 'limit' );
		}

		$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$days  = min( 365, absint( $_POST['days'] ?? 7 ) );

		$id           = strtolower( wp_generate_password( 12, false ) );
		$links[ $id ] = array(
			'label'     => '' !== $label ? $label : __( 'Client preview', 'launchvik' ),
			'token'     => wp_generate_password( 32, false ),
			'created'   => time(),
			'expires'   => $days ? time() + $days * DAY_IN_SECONDS : 0,
			'views'     => 0,
			'last_used' => 0,
		);

		update_option( LAUNCHVIK_LINKS_OPTION, $links );
		self::back( 'created' );
	}

	public static function revoke_link() {
		self::require_manager();
		check_admin_referer( 'launchvik_revoke_link' );

		$id    = sanitize_key( wp_unslash( $_POST['link_id'] ?? '' ) );
		$links = launchvik_get_links();
		if ( isset( $links[ $id ] ) ) {
			unset( $links[ $id ] );
			update_option( LAUNCHVIK_LINKS_OPTION, $links );
		}
		self::back( 'revoked' );
	}

	/* ---------- Screen ---------- */

	private static function notice() {
		// Read-only: picks which fixed message to show after a redirect from our own handlers, which check nonces.
		$key      = isset( $_GET['launchvik_notice'] ) ? sanitize_key( wp_unslash( $_GET['launchvik_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$messages = array(
			'created' => array( 'success', __( 'Preview link created. Copy it and send it to your client.', 'launchvik' ) ),
			'revoked' => array( 'success', __( 'Preview link turned off. Anyone using it now sees the holding page.', 'launchvik' ) ),
			'limit'   => array( 'error', __( 'You have 100 links. Turn some off before making more.', 'launchvik' ) ),
		);
		$messages = apply_filters( 'launchvik_admin_notices', $messages );
		if ( isset( $messages[ $key ] ) ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $messages[ $key ][0] ),
				esc_html( $messages[ $key ][1] )
			);
		}
	}

	/**
	 * "Your site went live" notice, shown on every admin screen until dismissed.
	 */
	public static function launched_notice() {
		$info = get_option( 'launchvik_auto_launched' );
		if ( ! is_array( $info ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=launchvik_dismiss_launched' ), 'launchvik_dismiss_launched' );
		printf(
			'<div class="notice notice-success"><p>🚀 %1$s <a href="%2$s">%3$s</a> · <a href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'LaunchVik: your site went live automatically on %s.', 'launchvik' ),
					self::format_time( $info['time'] ?? 0 )
				)
			),
			esc_url( home_url( '/' ) ),
			esc_html__( 'View site', 'launchvik' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'launchvik' )
		);
	}

	public static function dismiss_launched() {
		self::require_manager();
		check_admin_referer( 'launchvik_dismiss_launched' );
		delete_option( 'launchvik_auto_launched' );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	public static function format_time( $ts ) {
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ts ) : '—';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = launchvik_get_settings();
		$name  = LAUNCHVIK_OPTION;
		$links = launchvik_get_links();
		?>
		<div class="wrap launchvik-wrap">
			<h1><?php esc_html_e( 'LaunchVik', 'launchvik' ); ?></h1>
			<?php self::notice(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<h2><?php esc_html_e( 'Status', 'launchvik' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Mode', 'launchvik' ); ?></th>
						<td>
							<fieldset class="launchvik-modes">
								<?php
								$modes = array(
									'off'         => array( __( 'Off', 'launchvik' ), __( 'Site is live for everyone.', 'launchvik' ) ),
									'coming_soon' => array( __( 'Coming soon', 'launchvik' ), __( 'For new sites. Sends a normal 200 response with "noindex".', 'launchvik' ) ),
									'maintenance' => array( __( 'Maintenance', 'launchvik' ), __( 'For live sites that are temporarily down. Sends 503 so search engines keep your rankings.', 'launchvik' ) ),
								);
								foreach ( $modes as $value => $info ) :
									?>
									<label>
										<input type="radio" name="<?php echo esc_attr( $name ); ?>[mode]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $s['mode'], $value ); ?>>
										<strong><?php echo esc_html( $info[0] ); ?></strong>
										<span class="description"><?php echo esc_html( $info[1] ); ?></span>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<?php
							$scheduled = launchvik_scheduled_launch( $s );
							if ( $scheduled > time() ) :
								?>
								<p class="launchvik-scheduled">
									<?php
									/* translators: 1: date and time, 2: time span such as "2 days" */
									printf( esc_html__( 'Goes live automatically on %1$s (in %2$s).', 'launchvik' ), esc_html( self::format_time( $scheduled ) ), esc_html( human_time_diff( time(), $scheduled ) ) );
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can see the real site', 'launchvik' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( wp_roles()->get_names() as $role => $role_name ) : ?>
									<label class="launchvik-inline">
										<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[bypass_roles][]" value="<?php echo esc_attr( $role ); ?>"
											<?php checked( 'administrator' === $role || in_array( $role, (array) $s['bypass_roles'], true ) ); ?>
											<?php disabled( 'administrator', $role ); ?>>
										<?php echo esc_html( translate_user_role( $role_name ) ); ?>
									</label>
								<?php endforeach; ?>
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>[bypass_roles][]" value="administrator">
								<p class="description"><?php esc_html_e( 'Logged-in users with these roles see the site normally. Administrators always can. Everyone else needs a preview link.', 'launchvik' ); ?></p>
							</fieldset>
						</td>
					</tr>
				</table>

				<h2 class="launchvik-h2-actions">
					<?php esc_html_e( 'Holding page', 'launchvik' ); ?>
					<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( home_url( '/' ), 'launchvik_show', 'launchvik_show' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview holding page', 'launchvik' ); ?></a>
				</h2>
				<p class="description"><?php esc_html_e( 'Preview shows the last saved version. Save your changes first.', 'launchvik' ); ?></p>
				<table class="form-table" role="presentation">
					<?php do_action( 'launchvik_admin_holding_page_rows', $s, $name ); ?>
					<tr class="launchvik-builtin">
						<th scope="row"><label for="launchvik-headline"><?php esc_html_e( 'Headline', 'launchvik' ); ?></label></th>
						<td><input type="text" id="launchvik-headline" class="regular-text" name="<?php echo esc_attr( $name ); ?>[headline]" value="<?php echo esc_attr( $s['headline'] ); ?>"></td>
					</tr>
					<tr class="launchvik-builtin">
						<th scope="row"><label for="launchvik-message"><?php esc_html_e( 'Message', 'launchvik' ); ?></label></th>
						<td>
							<textarea id="launchvik-message" class="large-text" rows="4" name="<?php echo esc_attr( $name ); ?>[message]"><?php echo esc_textarea( $s['message'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Basic HTML such as links and bold text is allowed.', 'launchvik' ); ?></p>
						</td>
					</tr>
					<tr class="launchvik-builtin">
						<th scope="row"><label for="launchvik-logo-url"><?php esc_html_e( 'Logo', 'launchvik' ); ?></label></th>
						<td>
							<input type="url" id="launchvik-logo-url" class="regular-text" name="<?php echo esc_attr( $name ); ?>[logo_url]" value="<?php echo esc_attr( $s['logo_url'] ); ?>">
							<button type="button" class="button launchvik-media" data-target="#launchvik-logo-url" data-title="<?php esc_attr_e( 'Choose a logo', 'launchvik' ); ?>"><?php esc_html_e( 'Choose image', 'launchvik' ); ?></button>
						</td>
					</tr>
					<tr class="launchvik-builtin">
						<th scope="row"><label for="launchvik-bg-image"><?php esc_html_e( 'Background image', 'launchvik' ); ?></label></th>
						<td>
							<input type="url" id="launchvik-bg-image" class="regular-text" name="<?php echo esc_attr( $name ); ?>[bg_image]" value="<?php echo esc_attr( $s['bg_image'] ); ?>" data-preview="#launchvik-bg-preview">
							<button type="button" class="button launchvik-media" data-target="#launchvik-bg-image" data-title="<?php esc_attr_e( 'Choose a background image', 'launchvik' ); ?>"><?php esc_html_e( 'Choose image', 'launchvik' ); ?></button>
							<button type="button" class="button-link launchvik-clear" data-target="#launchvik-bg-image"><?php esc_html_e( 'Remove', 'launchvik' ); ?></button>
							<img id="launchvik-bg-preview" class="launchvik-bg-preview" src="<?php echo esc_url( $s['bg_image'] ); ?>" alt="" <?php echo $s['bg_image'] ? '' : 'hidden'; ?>>
							<p class="launchvik-overlay">
								<label for="launchvik-bg-overlay"><?php esc_html_e( 'Darken image', 'launchvik' ); ?></label>
								<input type="range" id="launchvik-bg-overlay" min="0" max="90" step="5" name="<?php echo esc_attr( $name ); ?>[bg_overlay]" value="<?php echo esc_attr( $s['bg_overlay'] ); ?>">
								<output id="launchvik-bg-overlay-value" for="launchvik-bg-overlay"><?php echo absint( $s['bg_overlay'] ); ?>%</output>
							</p>
							<p class="description"><?php esc_html_e( 'The background color is laid over the image at this strength so your text stays readable. Use a wide image, at least 1920 pixels across.', 'launchvik' ); ?></p>
						</td>
					</tr>
					<tr class="launchvik-builtin">
						<th scope="row"><?php esc_html_e( 'Colors', 'launchvik' ); ?></th>
						<td>
							<div class="launchvik-colors">
								<?php
								$colors = array(
									'bg_color'     => __( 'Background', 'launchvik' ),
									'text_color'   => __( 'Text', 'launchvik' ),
									'accent_color' => __( 'Accent', 'launchvik' ),
								);
								foreach ( $colors as $key => $label ) :
									?>
									<div class="launchvik-color-field">
										<span class="launchvik-color-label"><?php echo esc_html( $label ); ?></span>
										<input type="text" class="launchvik-color" name="<?php echo esc_attr( $name . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $s[ $key ] ); ?>" data-default-color="<?php echo esc_attr( launchvik_defaults()[ $key ] ); ?>">
									</div>
								<?php endforeach; ?>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="launchvik-launch"><?php esc_html_e( 'Launch / back online', 'launchvik' ); ?></label></th>
						<td>
							<input type="datetime-local" id="launchvik-launch" name="<?php echo esc_attr( $name ); ?>[launch_date]" value="<?php echo esc_attr( $s['launch_date'] ); ?>">
							<label class="launchvik-inline"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[show_countdown]" value="1" <?php checked( $s['show_countdown'], 1 ); ?>> <?php esc_html_e( 'Show a countdown', 'launchvik' ); ?></label>
							<p class="description">
								<?php
								/* translators: %s: site timezone */
								printf( esc_html__( 'Uses the site timezone (%s). Optional.', 'launchvik' ), esc_html( wp_timezone_string() ) );
								?>
							</p>
							<p class="launchvik-auto">
								<label class="launchvik-inline"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_launch]" value="1" <?php checked( $s['auto_launch'], 1 ); ?>> <strong><?php esc_html_e( 'Go live automatically at this time', 'launchvik' ); ?></strong></label>
								<label class="launchvik-inline"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[launch_email]" value="1" <?php checked( $s['launch_email'], 1 ); ?>> <?php esc_html_e( 'Email me when it goes live', 'launchvik' ); ?></label>
							</p>
							<p class="description"><?php esc_html_e( 'Turns off Coming soon or Maintenance mode at the launch time. Visitors already on the holding page are reloaded onto the live site.', 'launchvik' ); ?></p>
						</td>
					</tr>
					<tr class="launchvik-builtin">
						<th scope="row"><?php esc_html_e( 'Login link', 'launchvik' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[show_login_link]" value="1" <?php checked( $s['show_login_link'], 1 ); ?>> <?php esc_html_e( 'Show a small "Log in" link in the corner', 'launchvik' ); ?></label></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Advanced', 'launchvik' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="launchvik-excluded"><?php esc_html_e( 'Always-public pages', 'launchvik' ); ?></label></th>
						<td>
							<textarea id="launchvik-excluded" class="large-text code" rows="3" name="<?php echo esc_attr( $name ); ?>[excluded_paths]" placeholder="/privacy-policy&#10;/landing/*"><?php echo esc_textarea( $s['excluded_paths'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One path per line. End with * to include everything under it.', 'launchvik' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="launchvik-retry"><?php esc_html_e( 'Retry-After (maintenance)', 'launchvik' ); ?></label></th>
						<td>
							<input type="number" id="launchvik-retry" min="1" max="168" class="small-text" name="<?php echo esc_attr( $name ); ?>[retry_after_hours]" value="<?php echo esc_attr( $s['retry_after_hours'] ); ?>"> <?php esc_html_e( 'hours', 'launchvik' ); ?>
							<p class="description"><?php esc_html_e( 'Tells search engines when to check back. The launch date is used instead if it is set.', 'launchvik' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'REST API', 'launchvik' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[block_rest]" value="1" <?php checked( $s['block_rest'], 1 ); ?>> <?php esc_html_e( 'Block the REST API for anonymous visitors (stops content leaking via /wp-json/)', 'launchvik' ); ?></label></td>
					</tr>
				</table>

				<?php if ( ! LAUNCHVIK_PRO ) : ?>
					<div class="launchvik-pro-note">
						<strong><?php esc_html_e( 'LaunchVik Pro', 'launchvik' ); ?></strong>
						<?php esc_html_e( 'adds client feedback pins, one-click launch approval from clients, and landing pages built from your own HTML.', 'launchvik' ); ?>
						<a href="<?php echo esc_url( launchvik_fs()->get_upgrade_url() ); ?>"><?php esc_html_e( 'See plans and pricing', 'launchvik' ); ?></a>
					</div>
				<?php endif; ?>

				<?php do_action( 'launchvik_admin_settings_sections', $s, $name ); ?>

				<?php submit_button(); ?>
			</form>

			<hr>

			<h2><?php esc_html_e( 'Client preview links', 'launchvik' ); ?></h2>
			<p><?php esc_html_e( 'Anyone with one of these links can browse the real site without an account. Turn a link off at any time.', 'launchvik' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="launchvik-new-link">
				<input type="hidden" name="action" value="launchvik_create_link">
				<?php wp_nonce_field( 'launchvik_create_link' ); ?>
				<label><?php esc_html_e( 'Label', 'launchvik' ); ?>
					<input type="text" name="label" placeholder="<?php esc_attr_e( 'e.g. Acme Co. review', 'launchvik' ); ?>">
				</label>
				<label><?php esc_html_e( 'Expires after', 'launchvik' ); ?>
					<select name="days">
						<option value="1"><?php esc_html_e( '1 day', 'launchvik' ); ?></option>
						<option value="7" selected><?php esc_html_e( '7 days', 'launchvik' ); ?></option>
						<option value="30"><?php esc_html_e( '30 days', 'launchvik' ); ?></option>
						<option value="90"><?php esc_html_e( '90 days', 'launchvik' ); ?></option>
						<option value="0"><?php esc_html_e( 'Never', 'launchvik' ); ?></option>
					</select>
				</label>
				<?php submit_button( __( 'Create link', 'launchvik' ), 'secondary', 'submit', false ); ?>
			</form>

			<?php if ( $links ) : ?>
				<table class="widefat striped launchvik-links">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Label', 'launchvik' ); ?></th>
							<th><?php esc_html_e( 'Link', 'launchvik' ); ?></th>
							<th><?php esc_html_e( 'Expires', 'launchvik' ); ?></th>
							<th><?php esc_html_e( 'Opened', 'launchvik' ); ?></th>
							<th><?php esc_html_e( 'Last opened', 'launchvik' ); ?></th>
						<?php do_action( 'launchvik_admin_link_columns_head' ); ?>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php
						uasort(
							$links,
							function ( $a, $b ) {
								return (int) ( $b['created'] ?? 0 ) - (int) ( $a['created'] ?? 0 );
							}
						);
						foreach ( $links as $id => $link ) :
							$valid = launchvik_link_is_valid( $link );
							?>
							<tr class="<?php echo esc_attr( $valid ? '' : 'launchvik-expired' ); ?>">
								<td><strong><?php echo esc_html( $link['label'] ?? '' ); ?></strong></td>
								<td class="launchvik-link-cell">
									<input type="text" readonly value="<?php echo esc_attr( launchvik_preview_url( $link['token'] ) ); ?>" onfocus="this.select()">
									<button type="button" class="button launchvik-copy"><?php esc_html_e( 'Copy', 'launchvik' ); ?></button>
								</td>
								<td>
									<?php
									if ( ! $valid ) {
										esc_html_e( 'Expired', 'launchvik' );
									} elseif ( empty( $link['expires'] ) ) {
										esc_html_e( 'Never', 'launchvik' );
									} else {
										echo esc_html( self::format_time( $link['expires'] ) );
									}
									?>
								</td>
								<td><?php echo esc_html( number_format_i18n( (int) ( $link['views'] ?? 0 ) ) ); ?></td>
								<td><?php echo esc_html( self::format_time( $link['last_used'] ?? 0 ) ); ?></td>
								<?php do_action( 'launchvik_admin_link_columns', $link ); ?>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="launchvik_revoke_link">
										<input type="hidden" name="link_id" value="<?php echo esc_attr( $id ); ?>">
										<?php wp_nonce_field( 'launchvik_revoke_link' ); ?>
										<button type="submit" class="button-link launchvik-revoke"><?php echo $valid ? esc_html__( 'Turn off', 'launchvik' ) : esc_html__( 'Delete', 'launchvik' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p><em><?php esc_html_e( 'No preview links yet.', 'launchvik' ); ?></em></p>
			<?php endif; ?>

			<?php do_action( 'launchvik_admin_after_links', $links ); ?>
		</div>
		<?php
	}
}
