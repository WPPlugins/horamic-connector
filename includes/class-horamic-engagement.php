<?php
/**
 * Engagement per page and day, measured in the browser, stored as counters only.
 *
 * A tiny inline script measures how long the visitor was active on the page and how far they
 * scrolled, and reports it once when they leave. It runs with both counting methods, because
 * the server cannot see what happens in the browser. Nothing per visit is stored: a view that
 * counts as engaged only raises the daily counters of its (URL, source).
 *
 * A view is engaged after ENGAGED_SECONDS of active time (page visible, visitor interacting)
 * or after scrolling halfway. So scroll_90 <= scroll_50 <= engaged_views, and a view that is
 * not engaged is a bounce (views minus engaged views).
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Engagement {

	const ACTION             = 'horamic_engaged';
	const ENGAGED_SECONDS    = 10;
	const SCROLL_HALF        = 50;
	const SCROLL_DEEP        = 90;
	/** Longest active time counted for one view, so a tab left open does not skew the average. */
	const MAX_ACTIVE_SECONDS = 600;

	/**
	 * Runs in the browser. `c` is the config object prepended in print_script().
	 * Active = page visible and the visitor did something in the last 10 seconds.
	 * Sent once, when the page is hidden or left. Coming back to the tab is not counted again.
	 */
	const SCRIPT = '(function(){if(!window.URLSearchParams||navigator.webdriver){return;}'
		. 'if(c.dnt&&(navigator.doNotTrack==="1"||window.doNotTrack==="1"||navigator.globalPrivacyControl)){return;}'
		. 'var active=0,scroll=0,last=Date.now(),sent=false;'
		. 'function touch(){last=Date.now();}'
		. 'function depth(){var d=document.documentElement,max=d.scrollHeight-window.innerHeight;'
		. 'return max>0?Math.min(100,Math.round((window.pageYOffset||d.scrollTop||0)/max*100)):0;}'
		. 'function moved(){touch();var p=depth();if(p>scroll){scroll=p;}}'
		. 'function send(){if(sent||(active<c.min&&scroll<c.half)){return;}sent=true;'
		. 'var q=new URLSearchParams(location.search),b=new URLSearchParams();'
		. 'b.set("action",c.action);b.set("url",c.url);b.set("token",c.token);b.set("ref",document.referrer||"");'
		. 'b.set("utm_source",q.get("utm_source")||"");b.set("utm_medium",q.get("utm_medium")||"");'
		. 'b.set("active",active);b.set("scroll",scroll);'
		. 'if(navigator.sendBeacon&&navigator.sendBeacon(c.ajax,b)){return;}'
		. 'try{fetch(c.ajax,{method:"POST",body:b,keepalive:true,credentials:"same-origin"});}catch(e){}}'
		. '["pointerdown","keydown","touchstart","mousemove"].forEach(function(n){window.addEventListener(n,touch,{passive:true});});'
		. 'window.addEventListener("scroll",moved,{passive:true});'
		. 'setInterval(function(){if(document.visibilityState==="visible"&&Date.now()-last<10000){active++;}},1000);'
		. 'document.addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden"){send();}});'
		. 'window.addEventListener("pagehide",send);})();';

	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'print_script' ), 99 );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( __CLASS__, 'handle_ping' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle_ping' ) );
	}

	// ── Pure helpers (no WordPress calls, unit tested) ──────────────────────

	/**
	 * Turns the browser's numbers into counter increments.
	 *
	 * @param mixed $active Seconds of active time reported by the browser.
	 * @param mixed $scroll Deepest scroll position in percent, 0-100.
	 * @return array{engaged:bool,active:int,scroll_50:int,scroll_90:int} Increments; all 0 when not engaged.
	 */
	public static function normalize_ping( $active, $scroll ) {
		$active  = max( 0, min( self::MAX_ACTIVE_SECONDS, (int) $active ) );
		$scroll  = max( 0, min( 100, (int) $scroll ) );
		$engaged = $active >= self::ENGAGED_SECONDS || $scroll >= self::SCROLL_HALF;

		return array(
			'engaged'   => $engaged,
			'active'    => $engaged ? $active : 0,
			'scroll_50' => $engaged && $scroll >= self::SCROLL_HALF ? 1 : 0,
			'scroll_90' => $engaged && $scroll >= self::SCROLL_DEEP ? 1 : 0,
		);
	}

	/**
	 * One entry per (day, URL) with full daily totals, so Horamic can replace instead of add.
	 *
	 * @param array[] $rows Rows from Horamic_Storage::pending_engagement().
	 * @return array[]
	 */
	public static function build_payload( array $rows ) {
		$grouped = array();

		foreach ( $rows as $row ) {
			$id = $row['day'] . '|' . $row['url_hash'];
			if ( ! isset( $grouped[ $id ] ) ) {
				$grouped[ $id ] = array(
					'url'            => $row['url'],
					'day'            => $row['day'],
					'engaged_views'  => 0,
					'active_seconds' => 0,
					'scroll_50'      => 0,
					'scroll_90'      => 0,
					'engaged'        => array_fill_keys( Horamic_Source_Classifier::SOURCES, 0 ),
				);
			}

			$source = in_array( $row['source'], Horamic_Source_Classifier::SOURCES, true ) ? $row['source'] : Horamic_Source_Classifier::OTHER;

			$grouped[ $id ]['engaged_views']        += (int) $row['engaged_views'];
			$grouped[ $id ]['active_seconds']       += (int) $row['active_seconds'];
			$grouped[ $id ]['scroll_50']            += (int) $row['scroll_50'];
			$grouped[ $id ]['scroll_90']            += (int) $row['scroll_90'];
			$grouped[ $id ]['engaged'][ $source ]   += (int) $row['engaged_views'];
		}

		return array_values( $grouped );
	}

	// ── Render: runs on a cache miss, the output is cached with the page ────

	public static function print_script() {
		if ( ! Horamic_Settings::is_tracking_enabled() || ! Horamic_Settings::is_engagement_enabled() ) {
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
			'token'  => Horamic_Beacon::make_token( $url, Horamic_Beacon::secret() ),
			'dnt'    => Horamic_Settings::respects_dnt(),
			'min'    => self::ENGAGED_SECONDS,
			'half'   => self::SCROLL_HALF,
		);

		wp_print_inline_script_tag(
			'var c=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';' . self::SCRIPT,
			Horamic_Beacon::script_attributes()
		);
	}

	// ── Receive ─────────────────────────────────────────────────────────────

	/** Always answers 204 without a body, so a visitor never sees an error and nothing is cached. */
	public static function handle_ping() {
		self::process_ping();
		nocache_headers();
		status_header( 204 );
		exit;
	}

	/** Counts the posted engagement when it passes every check. Silent otherwise. */
	public static function process_ping() {
		if ( ! Horamic_Settings::is_tracking_enabled() || ! Horamic_Settings::is_engagement_enabled() ) {
			return;
		}

		if ( ! Horamic_Beacon::passes_request_guard( 'e' ) ) {
			return;
		}

		// Same as the beacon: public endpoint, also on cached pages, where a nonce would go stale. The page
		// URL is signed instead (Horamic_Beacon::make_token()), and the request guard ran above.
		$url   = isset( $_POST['url'] ) ? Horamic_Beacon::posted_string( esc_url_raw( wp_unslash( $_POST['url'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$token = isset( $_POST['token'] ) ? Horamic_Beacon::posted_string( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$own_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$url      = Horamic_Beacon::sanitize_beacon_url( $url, $own_host );
		if ( '' === $url || ! Horamic_Beacon::verify_token( $token, $url, Horamic_Beacon::secret() ) ) {
			return;
		}

		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return;
		}
		if ( ! Horamic_Tracker::is_countable_visitor() ) {
			return;
		}

		$active = isset( $_POST['active'] ) && is_scalar( $_POST['active'] ) ? absint( wp_unslash( $_POST['active'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$scroll = isset( $_POST['scroll'] ) && is_scalar( $_POST['scroll'] ) ? absint( wp_unslash( $_POST['scroll'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ping   = self::normalize_ping( $active, $scroll );
		if ( ! $ping['engaged'] ) {
			return;
		}

		$query = array(
			'utm_source' => isset( $_POST['utm_source'] ) ? sanitize_text_field( wp_unslash( $_POST['utm_source'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'utm_medium' => isset( $_POST['utm_medium'] ) ? sanitize_text_field( wp_unslash( $_POST['utm_medium'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		$ref   = isset( $_POST['ref'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['ref'] ) ), 0, Horamic_Beacon::MAX_URL ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Classified again like the view, so engagement can be compared per traffic source.
		$class = Horamic_Source_Classifier::classify( $ref, $own_host, $query );
		Horamic_Storage::increment_engagement( $url, $class['source'], $ping );
	}
}
