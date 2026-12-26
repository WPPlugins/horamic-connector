<?php
/**
 * Options, connection state and the admin settings page.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Settings {

	const OPTION = 'horamic_settings';
	const STATE  = 'horamic_state';
	const GROUP  = 'horamic_settings_group';
	const PAGE   = 'horamic-connector';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_horamic_test_connection', array( __CLASS__, 'handle_test_connection' ) );
		add_action( 'admin_post_horamic_sync_now', array( __CLASS__, 'handle_sync_now' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( HORAMIC_CONNECTOR_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
	}

	/** Suggested text for the site's privacy policy (Settings > Privacy). */
	public static function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Horamic Connector', 'horamic-connector' ),
			'<p>' . esc_html__( 'This site counts page views with the Horamic Connector plugin. No cookies are set and nothing is stored on your device. No IP addresses, user IDs or full referrer addresses are stored. Only daily counters per page are kept: the traffic source, the name of the search engine or social network, the host of the referring website, the campaign name, how long the page was active and how far it was scrolled. To fend off automated floods, a salted hash of the IP address may be kept in the server memory for up to 10 minutes; it is never written to the database or passed on. Fetches by known AI bots (such as ChatGPT or Perplexity) are counted per page and day, without the IP address and without storing the user agent. The daily counters are sent to Horamic, the service the site owner uses to analyse the website.', 'horamic-connector' ) . '</p>'
		);
	}

	// ── Options ─────────────────────────────────────────────────────────────

	public static function defaults() {
		return array(
			'api_key'         => '',
			'tracking'        => 1,
			'respect_dnt'     => 1,
			'tracking_method' => 'auto',
			'track_flows'     => 1,
			'engagement'      => 1,
			'source_detail'   => 1,
			'ai_bots'         => 1,
		);
	}

	public static function all() {
		$stored = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	/** wp-config.php constant HORAMIC_API_KEY wins over the stored option. */
	public static function api_key() {
		if ( defined( 'HORAMIC_API_KEY' ) && is_string( HORAMIC_API_KEY ) && '' !== HORAMIC_API_KEY ) {
			return HORAMIC_API_KEY;
		}
		return (string) self::all()['api_key'];
	}

	public static function api_key_from_constant() {
		return defined( 'HORAMIC_API_KEY' ) && is_string( HORAMIC_API_KEY ) && '' !== HORAMIC_API_KEY;
	}

	/**
	 * Base URL without trailing slash. Only from wp-config.php (HORAMIC_ENDPOINT), never from the database:
	 * an option could be changed through a flaw in another plugin and send the API key to a foreign host.
	 */
	public static function endpoint() {
		if ( defined( 'HORAMIC_ENDPOINT' ) && is_string( HORAMIC_ENDPOINT ) && '' !== HORAMIC_ENDPOINT ) {
			return untrailingslashit( HORAMIC_ENDPOINT );
		}
		return untrailingslashit( HORAMIC_DEFAULT_ENDPOINT );
	}

	public static function is_configured() {
		return '' !== self::api_key() && '' !== self::endpoint();
	}

	public static function is_tracking_enabled() {
		return (bool) self::all()['tracking'];
	}

	public static function respects_dnt() {
		return (bool) self::all()['respect_dnt'];
	}

	/** Steps between pages of this site (which page a visitor came from). */
	public static function tracks_flows() {
		return (bool) self::all()['track_flows'];
	}

	/** Engaged views, active time and scroll depth, measured by a small script in the browser. */
	public static function is_engagement_enabled() {
		return (bool) self::all()['engagement'];
	}

	/** Search engine, social network, referring site and campaign of a view, not just the traffic source. */
	public static function is_source_detail_enabled() {
		return (bool) self::all()['source_detail'];
	}

	/** Fetches of known AI bots per URL, day and bot, counted on the server. Off when page views are not counted at all. */
	public static function is_ai_bots_enabled() {
		return (bool) self::all()['ai_bots'];
	}

	/** @return string 'server' (counted in PHP) or 'beacon' (counted by a script in the browser). */
	public static function tracking_method() {
		return Horamic_Beacon::resolve_method( (string) self::all()['tracking_method'], Horamic_Site_Health::detect_cache() );
	}

	// ── Connection state (written by Horamic_Sync, shown on the settings page) ──

	public static function state() {
		$state = get_option( self::STATE, array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'connected'          => false,
				'project_name'       => '',
				'last_handshake_at'  => 0,
				'last_sync_at'       => 0,
				'last_error'         => '',
				'auth_failed'        => false,
				'failures'           => 0,
				'backoff_until'      => 0,
				// Written by Horamic_Sync: site_info() of the last successful handshake, last automatic attempt.
				'site_info_hash'     => '',
				'auto_handshake_at'  => 0,
			)
		);
	}

	public static function update_state( array $patch ) {
		update_option( self::STATE, array_merge( self::state(), $patch ), false );
	}

	// ── Settings API ────────────────────────────────────────────────────────

	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * A blank key field keeps the stored key, so the key is never echoed back into the form.
	 * options.php has already unslashed the input.
	 *
	 * @param mixed $input Raw submitted values.
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::all();

		if ( ! empty( $input['clear_api_key'] ) ) {
			$out['api_key'] = '';
			self::update_state( array( 'connected' => false, 'project_name' => '' ) );
		}

		$key = isset( $input['api_key'] ) ? trim( sanitize_text_field( $input['api_key'] ) ) : '';
		if ( '' !== $key ) {
			$out['api_key'] = $key;
			self::update_state( array( 'auth_failed' => false, 'failures' => 0, 'backoff_until' => 0, 'last_error' => '' ) );
		}

		// The endpoint is no setting any more (see endpoint()); a value stored by an older version is dropped.
		unset( $out['endpoint'] );

		$out['tracking']    = empty( $input['tracking'] ) ? 0 : 1;
		$out['respect_dnt'] = empty( $input['respect_dnt'] ) ? 0 : 1;
		$out['track_flows'] = empty( $input['track_flows'] ) ? 0 : 1;
		$out['engagement']  = empty( $input['engagement'] ) ? 0 : 1;
		$out['source_detail'] = empty( $input['source_detail'] ) ? 0 : 1;
		$out['ai_bots']       = empty( $input['ai_bots'] ) ? 0 : 1;

		$method                 = isset( $input['tracking_method'] ) ? sanitize_key( $input['tracking_method'] ) : '';
		$out['tracking_method'] = in_array( $method, array( 'auto', 'server', 'beacon' ), true ) ? $method : 'auto';

		return $out;
	}

	// ── Admin page ──────────────────────────────────────────────────────────

	public static function add_menu() {
		add_options_page(
			__( 'Horamic', 'horamic-connector' ),
			__( 'Horamic', 'horamic-connector' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'horamic-connector' ) . '</a>' );
		return $links;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = self::all();
		$state    = self::state();
		$notice   = isset( $_GET['horamic_notice'] ) ? sanitize_key( wp_unslash( $_GET['horamic_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$key      = self::api_key();
		$pending  = Horamic_Storage::count_pending();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Horamic Connector', 'horamic-connector' ); ?></h1>

			<?php if ( 'connected' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Connected to Horamic.', 'horamic-connector' ); ?></p></div>
			<?php elseif ( 'failed' === $notice ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: %s: error message */ __( 'Connection failed: %s', 'horamic-connector' ), $state['last_error'] ) ); ?></p></div>
			<?php elseif ( 'synced' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Sync finished.', 'horamic-connector' ); ?></p></div>
			<?php elseif ( 'sync_failed' === $notice ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: %s: error message */ __( 'Sync failed: %s', 'horamic-connector' ), $state['last_error'] ) ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Status', 'horamic-connector' ); ?></h2>
			<table class="widefat striped" style="max-width:640px">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connection', 'horamic-connector' ); ?></th>
						<td>
							<?php
							if ( $state['connected'] ) {
								echo esc_html( sprintf( /* translators: %s: project name */ __( 'Connected to project "%s"', 'horamic-connector' ), $state['project_name'] ) );
							} elseif ( $state['auth_failed'] ) {
								esc_html_e( 'API key rejected', 'horamic-connector' );
							} else {
								esc_html_e( 'Not connected', 'horamic-connector' );
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last sync', 'horamic-connector' ); ?></th>
						<td><?php echo $state['last_sync_at'] ? esc_html( human_time_diff( (int) $state['last_sync_at'] ) . ' ' . __( 'ago', 'horamic-connector' ) ) : esc_html__( 'Never', 'horamic-connector' ); ?></td>
					</tr>
					<!-- <tr>
						<th scope="row"><?php esc_html_e( 'Waiting to be sent', 'horamic-connector' ); ?></th>
						<td><?php echo esc_html( number_format_i18n( $pending ) ); ?></td>
					</tr> -->
					<?php if ( '' !== $state['last_error'] ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last error', 'horamic-connector' ); ?></th>
						<td><?php echo esc_html( $state['last_error'] ); ?></td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<h2><?php esc_html_e( 'Connection', 'horamic-connector' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="horamic_api_key"><?php esc_html_e( 'API key', 'horamic-connector' ); ?></label></th>
						<td>
							<?php if ( self::api_key_from_constant() ) : ?>
								<p><?php esc_html_e( 'The key is set via HORAMIC_API_KEY in wp-config.php.', 'horamic-connector' ); ?></p>
							<?php else : ?>
								<input type="password" id="horamic_api_key" name="<?php echo esc_attr( self::OPTION ); ?>[api_key]" value="" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( '' !== $key ? self::key_hint( $key ) : 'hmc_live_…' ); ?>" />
								<p class="description"><?php esc_html_e( 'Create the key in your Horamic project under Configuration. Leave empty to keep the saved key.', 'horamic-connector' ); ?></p>
								<?php if ( '' !== $key ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[clear_api_key]" value="1" /> <?php esc_html_e( 'Remove saved key', 'horamic-connector' ); ?></label>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Statistics', 'horamic-connector' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Count page views', 'horamic-connector' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[tracking]" value="1" <?php checked( $settings['tracking'] ); ?> /> <?php esc_html_e( 'Count views per page and day, grouped by traffic source.', 'horamic-connector' ); ?></label>
							<p class="description"><?php esc_html_e( 'No cookies, no IP addresses, no user IDs. Only daily counters per URL are stored and sent. Logged-in editors and bots are not counted.', 'horamic-connector' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="horamic_tracking_method"><?php esc_html_e( 'Counting method', 'horamic-connector' ); ?></label></th>
						<td>
							<select id="horamic_tracking_method" name="<?php echo esc_attr( self::OPTION ); ?>[tracking_method]">
								<option value="auto" <?php selected( $settings['tracking_method'], 'auto' ); ?>><?php esc_html_e( 'Automatic', 'horamic-connector' ); ?></option>
								<option value="server" <?php selected( $settings['tracking_method'], 'server' ); ?>><?php esc_html_e( 'Server (PHP)', 'horamic-connector' ); ?></option>
								<option value="beacon" <?php selected( $settings['tracking_method'], 'beacon' ); ?>><?php esc_html_e( 'Browser (works with page caches)', 'horamic-connector' ); ?></option>
							</select>
							<p class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: counting method in use, "server" or "browser" */
										__( 'Currently counting in the %s.', 'horamic-connector' ),
										'beacon' === self::tracking_method() ? __( 'browser', 'horamic-connector' ) : __( 'server', 'horamic-connector' )
									)
								);
								?>
								<?php esc_html_e( 'Pages served from a page cache never reach PHP, so the server cannot count them. In the browser method a tiny script on each page reports the view instead. Automatic picks the browser method when a page cache plugin is detected. Choose it by hand if your host or CDN caches whole pages. Visitors who block JavaScript are not counted then. The page cache is cleared when you change this, if the plugin is known.', 'horamic-connector' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Navigation', 'horamic-connector' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[track_flows]" value="1" <?php checked( $settings['track_flows'] ); ?> /> <?php esc_html_e( 'Count how often visitors go from one page to another.', 'horamic-connector' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only daily counters per pair of pages of your site, taken from the page the visitor came from. No cookies, no way to follow a single visitor.', 'horamic-connector' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Engagement', 'horamic-connector' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[engagement]" value="1" <?php checked( $settings['engagement'] ); ?> /> <?php esc_html_e( 'Measure how long visitors stay active and how far they scroll.', 'horamic-connector' ); ?></label>
							<p class="description"><?php esc_html_e( 'A small script reports this once when a visitor leaves a page. Only daily counters per page are stored and sent, nothing per visitor. It runs with both counting methods. The page cache is cleared when you change this, if the plugin is known.', 'horamic-connector' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sources in detail', 'horamic-connector' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[source_detail]" value="1" <?php checked( $settings['source_detail'] ); ?> /> <?php esc_html_e( 'Count which search engine, social network, website and campaign visitors come from.', 'horamic-connector' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only the name of the search engine or network, the host of the referring website and the campaign name (utm_campaign) are stored, as daily counters per page. Never the full referrer address, and no campaign that looks like an e-mail address or an ID.', 'horamic-connector' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Do Not Track', 'horamic-connector' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[respect_dnt]" value="1" <?php checked( $settings['respect_dnt'] ); ?> /> <?php esc_html_e( 'Do not count visitors who send a Do Not Track or Global Privacy Control signal.', 'horamic-connector' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'AI bots', 'horamic-connector' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[ai_bots]" value="1" <?php checked( $settings['ai_bots'] ); ?> /> <?php esc_html_e( 'Count how often known AI bots (such as ChatGPT-User or GPTBot) fetch each page.', 'horamic-connector' ); ?></label>
							<p class="description"><?php esc_html_e( 'Daily counters per page and bot, including redirects, missing pages and robots.txt. Counted on the server with both counting methods, because bots run no JavaScript. No IP addresses, and the user agent is not stored. Bots never count as visitors. Pages served from a page cache are not seen.', 'horamic-connector' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Actions', 'horamic-connector' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="horamic_test_connection" />
				<?php wp_nonce_field( 'horamic_test_connection' ); ?>
				<?php submit_button( __( 'Test connection', 'horamic-connector' ), 'secondary', 'submit', false, self::disabled_attributes() ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="horamic_sync_now" />
				<?php wp_nonce_field( 'horamic_sync_now' ); ?>
				<?php submit_button( __( 'Sync now', 'horamic-connector' ), 'secondary', 'submit', false, self::disabled_attributes() ); ?>
			</form>
		</div>
		<?php
	}

	/** Prefix plus 4 characters, the same hint the key list in Horamic shows. */
	private static function key_hint( $key ) {
		return substr( $key, 0, strlen( 'hmc_live_' ) + 4 ) . '…';
	}

	/**
	 * Attributes for the action buttons. submit_button() prints every attribute it is given,
	 * so `disabled => false` would still render `disabled=""` — it must be absent when configured.
	 */
	private static function disabled_attributes() {
		return self::is_configured() ? array() : array( 'disabled' => 'disabled' );
	}

	public static function handle_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'horamic-connector' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'horamic_test_connection' );

		$ok = Horamic_Sync::handshake();
		self::redirect_back( $ok ? 'connected' : 'failed' );
	}

	public static function handle_sync_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'horamic-connector' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'horamic_sync_now' );

		$ok = Horamic_Sync::run( true );
		self::redirect_back( $ok ? 'synced' : 'sync_failed' );
	}

	private static function redirect_back( $notice ) {
		wp_safe_redirect( add_query_arg( 'horamic_notice', $notice, admin_url( 'options-general.php?page=' . self::PAGE ) ) );
		exit;
	}
}
