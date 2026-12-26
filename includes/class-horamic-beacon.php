<?php
/**
 * Counts page views from the browser, so pages served from a full-page cache are seen too.
 *
 * A page that WordPress renders carries a tiny inline script. The script reports the
 * view to admin-ajax.php, which is a POST and therefore never cached. The count ends in
 * the same Horamic_Storage::increment() as the PHP tracker; only one of the two is
 * active at a time (Horamic_Settings::tracking_method()), so nothing is counted twice.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Beacon {

	const ACTION     = 'horamic_hit';
	const TOKEN_SIZE = 20;
	const MAX_URL    = 2048;

	/**
	 * Raise it whenever the beacon or the engagement script changes. Cached pages keep the script they were
	 * built with, so a new version clears the page cache once (see Horamic_Plugin::boot()).
	 */
	const SCRIPT_VERSION        = '6';
	const SCRIPT_VERSION_OPTION = 'horamic_script_version';

	/** wp_salt() scheme of the token key. Own key, so rotating the login salts and the tokens stay independent. */
	const SECRET_SCHEME = 'horamic_beacon';

	/** Requests per visitor (salted IP hash) and RATE_WINDOW. Only enforced with a persistent object cache. */
	const RATE_LIMIT  = 120;
	const RATE_WINDOW = 600;

	/** Rejected tokens: own option, written at most once per REJECT_WRITE_INTERVAL, so junk requests cannot flood the database. */
	const REJECT_OPTION         = 'horamic_beacon_rejected';
	const REJECT_WRITE_INTERVAL = 60;

	/** Runs in the browser. `c` is the config object prepended in print_script(). */
	const SCRIPT = '(function(){if(!window.URLSearchParams||navigator.webdriver){return;}'
		. 'if(c.dnt&&(navigator.doNotTrack==="1"||window.doNotTrack==="1"||navigator.globalPrivacyControl)){return;}'
		. 'var sent=false;'
		. 'function send(){if(sent){return;}sent=true;'
		. 'var q=new URLSearchParams(location.search),b=new URLSearchParams();'
		. 'b.set("action",c.action);b.set("url",c.url);b.set("token",c.token);b.set("ref",document.referrer||"");'
		. 'b.set("utm_source",q.get("utm_source")||"");b.set("utm_medium",q.get("utm_medium")||"");'
		. 'b.set("utm_campaign",q.get("utm_campaign")||"");'
		. 'if(navigator.sendBeacon&&navigator.sendBeacon(c.ajax,b)){return;}'
		. 'try{fetch(c.ajax,{method:"POST",body:b,keepalive:true,credentials:"same-origin"});}catch(e){}}'
		. 'function ready(){'
		. 'if(document.prerendering){document.addEventListener("prerenderingchange",ready,{once:true});return;}'
		. 'if(document.visibilityState==="hidden"){document.addEventListener("visibilitychange",function f(){'
		. 'if(document.visibilityState==="visible"){document.removeEventListener("visibilitychange",f);send();}});return;}'
		. 'send();}'
		. 'ready();})();';

	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'print_script' ), 99 );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( __CLASS__, 'handle_hit' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle_hit' ) );
		add_action( 'update_option_' . Horamic_Settings::OPTION, array( __CLASS__, 'maybe_purge_page_cache' ), 10, 2 );
	}

	// ── Pure helpers (no WordPress calls, unit tested) ──────────────────────

	/** True when the scripts in cached pages are older than the ones this version prints. */
	public static function needs_cache_purge( $stored_version ) {
		return (string) $stored_version !== self::SCRIPT_VERSION;
	}

	/** Resolves the stored setting (auto|server|beacon) to the method that is actually used. */
	public static function resolve_method( $setting, $cache ) {
		if ( 'server' === $setting || 'beacon' === $setting ) {
			return $setting;
		}
		return null !== $cache ? 'beacon' : 'server';
	}

	/**
	 * Per-URL token. It does not expire, so it stays valid inside cached HTML, and it
	 * proves that WordPress itself rendered this exact URL.
	 */
	public static function make_token( $url, $secret ) {
		return substr( hash_hmac( 'sha256', (string) $url, (string) $secret ), 0, self::TOKEN_SIZE );
	}

	public static function verify_token( $token, $url, $secret ) {
		return is_string( $token ) && hash_equals( self::make_token( $url, $secret ), $token );
	}

	/** Key of the tokens. wp_salt() derives it for this scheme from SECRET_KEY or WordPress' own secret_key option. */
	public static function secret() {
		return wp_salt( self::SECRET_SCHEME );
	}

	/**
	 * The posted URL as it was sent. Not sanitize_text_field(): it drops percent-encoded octets,
	 * so a permalink like /gr%c3%bc%c3%9fe/ would no longer match its token. The token check
	 * is the validation; a URL that passes it is exactly the one WordPress rendered.
	 *
	 * @param mixed $raw Unslashed POST value.
	 */
	public static function posted_string( $raw ) {
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_URL || preg_match( '/[\x00-\x20\x7F]/', $raw ) ) {
			return '';
		}
		return $raw;
	}

	/**
	 * True when the browser says the request comes from another site. Browsers send Sec-Fetch-Site
	 * and Origin with a POST; a script on the page itself sends same-origin. Requests without the
	 * headers (old browsers) pass.
	 *
	 * @param string   $sec_fetch_site Sec-Fetch-Site header.
	 * @param string   $origin         Origin header.
	 * @param string[] $own_hosts      Lowercase hosts of this site.
	 */
	public static function is_cross_site( $sec_fetch_site, $origin, array $own_hosts ) {
		if ( 'cross-site' === strtolower( trim( (string) $sec_fetch_site ) ) ) {
			return true;
		}
		$origin = trim( (string) $origin );
		if ( '' === $origin ) {
			return false;
		}
		$host = parse_url( $origin, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress.
		return ! is_string( $host ) || ! in_array( strtolower( $host ), $own_hosts, true );
	}

	/**
	 * Whether a rejected token is written now. Writes are spaced, so the stored count is the number
	 * of minutes with rejections, not of requests.
	 *
	 * @param int $last_written_at Time of the last write.
	 * @param int $now             Current time.
	 */
	public static function should_write_rejection( $last_written_at, $now ) {
		return (int) $now - (int) $last_written_at >= self::REJECT_WRITE_INTERVAL;
	}

	/**
	 * Accepts only an absolute http(s) URL on the site's own host, without query or fragment.
	 *
	 * @return string The URL, or '' when it is not acceptable.
	 */
	public static function sanitize_beacon_url( $url, $own_host ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > self::MAX_URL ) {
			return '';
		}
		if ( false !== strpos( $url, '?' ) || false !== strpos( $url, '#' ) ) {
			return '';
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress.
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		if ( strtolower( $parts['host'] ) !== strtolower( (string) $own_host ) ) {
			return '';
		}
		return $url;
	}

	// ── Render: runs on a cache miss, the output is cached with the page ────

	public static function print_script() {
		if ( 'beacon' !== Horamic_Settings::tracking_method() || ! Horamic_Settings::is_tracking_enabled() ) {
			return;
		}
		if ( ! Horamic_Tracker::is_countable_request() ) {
			return;
		}
		$url = Horamic_Tracker::current_url();
		if ( '' === $url ) {
			return;
		}

		$config = array(
			'action' => self::ACTION,
			'ajax'   => (string) wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH ),
			'url'    => $url,
			'token'  => self::make_token( $url, self::secret() ),
			'dnt'    => Horamic_Settings::respects_dnt(),
		);

		// The attributes keep optimizers (WP Rocket delay JS, Rocket Loader, Autoptimize, ...)
		// from deferring or removing the script. A deferred script would miss most views.
		wp_print_inline_script_tag(
			'var c=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';' . self::SCRIPT,
			self::script_attributes()
		);
	}

	/** Also used by Horamic_Engagement, whose script needs the same protection from optimizers. */
	public static function script_attributes() {
		return array(
			'data-no-optimize'        => '1',
			'data-no-defer'           => '1',
			'data-cfasync'            => 'false',
			'data-pagespeed-no-defer' => true,
			'nowprocket'              => true,
		);
	}

	// ── Receive ─────────────────────────────────────────────────────────────

	/** Always answers 204 without a body, so a visitor never sees an error and nothing is cached. */
	public static function handle_hit() {
		self::process_hit();
		nocache_headers();
		status_header( 204 );
		exit;
	}

	/** Counts the posted view when it passes every check. Silent otherwise. */
	public static function process_hit() {
		if ( 'beacon' !== Horamic_Settings::tracking_method() || ! Horamic_Settings::is_tracking_enabled() ) {
			return;
		}

		if ( ! self::passes_request_guard( 'h' ) ) {
			return;
		}

		// Public endpoint for anonymous visitors, also on cached pages: a nonce would go stale inside the
		// cached HTML. Instead the page URL is signed (HMAC token, see make_token()), the request must come
		// from this site and is rate limited (passes_request_guard()). It only adds one to a counter.
		$url   = isset( $_POST['url'] ) ? self::posted_string( esc_url_raw( wp_unslash( $_POST['url'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$token = isset( $_POST['token'] ) ? self::posted_string( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$own_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$url      = self::sanitize_beacon_url( $url, $own_host );
		if ( '' === $url || ! self::verify_token( $token, $url, self::secret() ) ) {
			self::record_rejected();
			return;
		}

		// admin-ajax reads the login cookie even without a nonce, so editors can be told apart here.
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return;
		}
		if ( ! Horamic_Tracker::is_countable_visitor() ) {
			return;
		}

		$query = array(
			'utm_source' => isset( $_POST['utm_source'] ) ? sanitize_text_field( wp_unslash( $_POST['utm_source'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'utm_medium' => isset( $_POST['utm_medium'] ) ? sanitize_text_field( wp_unslash( $_POST['utm_medium'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		$ref   = isset( $_POST['ref'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['ref'] ) ), 0, self::MAX_URL ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$campaign = isset( $_POST['utm_campaign'] ) ? sanitize_text_field( wp_unslash( $_POST['utm_campaign'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$class = Horamic_Source_Classifier::classify( $ref, $own_host, $query );
		Horamic_Storage::increment( $url, $class['source'], $class['ai'] );
		Horamic_Source_Detail::record( $url, $class, $campaign );
		Horamic_Hours::record( $class['source'] );

		if ( Horamic_Source_Classifier::INTERNAL === $class['source'] ) {
			// The raw value: sanitize_text_field() above would drop percent-encoded octets from the path.
			$raw_ref = isset( $_POST['ref'] ) ? substr( esc_url_raw( wp_unslash( $_POST['ref'] ) ), 0, self::MAX_URL ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			Horamic_Flow::record( $raw_ref, $url, $own_host );
		}
	}

	/**
	 * Checks that run before anything is read or written: no request from another site, and no flood
	 * from one visitor. Shared with Horamic_Engagement.
	 *
	 * @param string $bucket Short name of the endpoint, keeps the rate counters apart.
	 */
	public static function passes_request_guard( $bucket ) {
		if ( self::is_cross_site( self::header( 'HTTP_SEC_FETCH_SITE' ), self::header( 'HTTP_ORIGIN' ), self::own_hosts() ) ) {
			return false;
		}
		return ! self::is_rate_limited( $bucket );
	}

	/** Hosts this site answers on, with and without www. */
	public static function own_hosts() {
		$hosts = array();
		foreach ( array( home_url(), site_url(), admin_url() ) as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' === $host ) {
				continue;
			}
			$bare    = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
			$hosts[] = $bare;
			$hosts[] = 'www.' . $bare;
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Counts the request per visitor and window in the object cache. The visitor is a salted hash of the IP
	 * address and the day; it lives only in memory for RATE_WINDOW seconds, is never written to the database
	 * and never sent. Without a persistent object cache there is no shared memory, so no limit (a database
	 * write per view would cost more than it protects). Filter `horamic_beacon_rate_limit`, 0 switches it off.
	 *
	 * @param string $bucket Short name of the endpoint.
	 */
	private static function is_rate_limited( $bucket ) {
		if ( ! wp_using_ext_object_cache() ) {
			return false;
		}
		$limit = (int) apply_filters( 'horamic_beacon_rate_limit', self::RATE_LIMIT );
		$ip    = self::header( 'REMOTE_ADDR' );
		if ( $limit <= 0 || '' === $ip ) {
			return false;
		}
		$visitor = substr( hash_hmac( 'sha256', $ip . '|' . gmdate( 'Y-m-d' ), self::secret() ), 0, 16 );
		$key     = $bucket . '_' . $visitor . '_' . (int) floor( time() / self::RATE_WINDOW );

		wp_cache_add( $key, 0, 'horamic', self::RATE_WINDOW );
		$count = wp_cache_incr( $key, 1, 'horamic' );
		return false !== $count && $count > $limit;
	}

	private static function header( $name ) {
		return isset( $_SERVER[ $name ] ) && is_string( $_SERVER[ $name ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) ) : '';
	}

	/** @return array{count:int,at:int} Minutes with rejected tokens and the last one. */
	public static function rejected() {
		$stored = get_option( self::REJECT_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'count' => isset( $stored['count'] ) ? (int) $stored['count'] : 0,
			'at'    => isset( $stored['at'] ) ? (int) $stored['at'] : 0,
		);
	}

	/**
	 * A wrong token usually means a stale cache (changed salts) and is shown in Site Health. Its own option and
	 * spaced writes: an anonymous request can neither flood the database nor overwrite the sync state.
	 */
	public static function record_rejected() {
		$rejected = self::rejected();
		if ( ! self::should_write_rejection( $rejected['at'], time() ) ) {
			return;
		}
		update_option(
			self::REJECT_OPTION,
			array(
				'count' => $rejected['count'] + 1,
				'at'    => time(),
			),
			false
		);
	}

	// ── Cache ───────────────────────────────────────────────────────────────

	/**
	 * Cached pages keep the old script (or none), so they have to be rebuilt when the
	 * way of counting changes.
	 *
	 * @param mixed $old Previous settings.
	 * @param mixed $new Saved settings.
	 */
	public static function maybe_purge_page_cache( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		foreach ( array( 'tracking_method', 'tracking', 'respect_dnt', 'engagement' ) as $key ) {
			$before = isset( $old[ $key ] ) ? $old[ $key ] : null;
			$after  = isset( $new[ $key ] ) ? $new[ $key ] : null;
			if ( $before !== $after ) {
				self::purge_page_cache();
				return;
			}
		}
	}

	/** Asks the known cache plugins to drop their pages. Unknown caches have to be cleared by hand. */
	public static function purge_page_cache() {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( defined( 'LSCWP_V' ) ) {
			do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge hook.
		}
		global $kinsta_cache;
		if ( isset( $kinsta_cache->kinsta_cache_purge ) && method_exists( $kinsta_cache->kinsta_cache_purge, 'purge_complete_caches' ) ) {
			$kinsta_cache->kinsta_cache_purge->purge_complete_caches();
		}
	}
}
