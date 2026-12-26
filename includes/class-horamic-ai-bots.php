<?php
/**
 * Fetches of known AI bots (GPTBot, ChatGPT-User, ClaudeBot, ...) per URL, day and bot, by status class.
 *
 * Bots run no JavaScript, so they are counted on the server whatever the counting method of the visitor
 * statistics is. They stay out of the visitor counts (Horamic_Bot_Filter). Nothing about the request is
 * stored besides the bot's name from the fixed list below, the URL and daily counters: no IP address and
 * no User-Agent.
 *
 * At the start of a request only the User-Agent is compared with the list. Only on a match is the request
 * counted, at its end (shutdown), when the HTTP status is known, so redirects, missing pages (404) and the
 * virtual robots.txt are seen too.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Ai_Bots {

	/**
	 * The `agent` values of AI_BOTS in SEOApp (src/lib/aiBots.ts), exactly. Horamic rejects any other value.
	 * Kept in sync by AiBotsTest when the SEOApp file is at hand.
	 */
	const AGENTS = array(
		'gptbot',
		'claudebot',
		'anthropic-ai',
		'google-extended',
		'meta-externalagent',
		'facebookbot',
		'applebot-extended',
		'amazonbot',
		'bytespider',
		'ccbot',
		'ai2bot',
		'ai2bot-dolma',
		'cohere-ai',
		'cohere-training-data-crawler',
		'deepseekbot',
		'pangubot',
		'webzio-extended',
		'omgili',
		'diffbot',
		'timpibot',
		'youbot',
		'imagesiftbot',
		'chatgpt-user',
		'oai-searchbot',
		'perplexitybot',
		'perplexity-user',
		'claude-user',
		'claude-searchbot',
		'meta-externalfetcher',
	);

	/** New rows stored per day, so a flood of made-up 404 addresses cannot fill the table. Stored rows keep counting. */
	const MAX_ROWS_PER_DAY = 5000;
	/** Longest URL that is counted. A longer one is skipped, not cut: a shortened URL would name another address. */
	const MAX_URL = 2000;

	/** Time of the last frontend request that came through Cloudflare (header CF-Ray). Own option, see note_edge(). */
	const EDGE_OPTION = 'horamic_edge_seen';
	/** A CF-Ray header within this window means the site sits behind Cloudflare. */
	const EDGE_WINDOW = 7 * DAY_IN_SECONDS;
	/** The CF-Ray time is written at most this often. */
	const EDGE_WRITE_INTERVAL = DAY_IN_SECONDS;

	/** The automatic handshake is tried at most this often ... */
	const AUTO_HANDSHAKE_INTERVAL = DAY_IN_SECONDS;
	/** ... and only when site_info() changed or the last successful handshake is older than this. */
	const HANDSHAKE_MAX_AGE = 7 * DAY_IN_SECONDS;

	/** Files the web server or a CDN usually serves; a request for one that reaches WordPress is a missing asset, not a page. */
	const ASSET_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'svgz', 'ico', 'bmp', 'tif', 'tiff', 'heic', 'css', 'js', 'mjs', 'map', 'woff', 'woff2', 'ttf', 'otf', 'eot' );

	/** @var string Bot of the current request, '' when it is none. */
	private static $agent = '';

	// ── Pure helpers (no WordPress calls, unit tested) ──────────────────────

	/**
	 * The bot a User-Agent names. Substring of the lowercase User-Agent, longest name first, so
	 * "ChatGPT-User" is not taken for "GPTBot" and "Ai2Bot-Dolma" not for "Ai2Bot".
	 *
	 * @param string $user_agent Raw User-Agent header.
	 * @return string An entry of AGENTS, or ''.
	 */
	public static function match( $user_agent ) {
		$user_agent = strtolower( (string) $user_agent );
		if ( '' === $user_agent ) {
			return '';
		}
		foreach ( self::agents_by_length() as $agent ) {
			if ( false !== strpos( $user_agent, $agent ) ) {
				return $agent;
			}
		}
		return '';
	}

	/** AGENTS, longest first; equal lengths in list order. */
	public static function agents_by_length() {
		static $sorted = null;
		if ( null === $sorted ) {
			$sorted = self::AGENTS;
			$order  = array_flip( self::AGENTS );
			usort(
				$sorted,
				static function ( $a, $b ) use ( $order ) {
					return ( strlen( $b ) - strlen( $a ) ) ?: $order[ $a ] - $order[ $b ];
				}
			);
		}
		return $sorted;
	}

	/**
	 * The status counters one fetch raises besides `hits`. 2xx (and anything outside 3xx-5xx) only counts in `hits`.
	 *
	 * @param int $status HTTP status code.
	 * @return array{hits_3xx:int,hits_4xx:int,hits_5xx:int}
	 */
	public static function status_counters( $status ) {
		$status = (int) $status;
		return array(
			'hits_3xx' => $status >= 300 && $status < 400 ? 1 : 0,
			'hits_4xx' => $status >= 400 && $status < 500 ? 1 : 0,
			'hits_5xx' => $status >= 500 && $status < 600 ? 1 : 0,
		);
	}

	/**
	 * Scheme and host (with port) of the site, and the requested path. Never a query string or fragment.
	 *
	 * @param string $home_url    home_url() of the site.
	 * @param string $request_uri Raw REQUEST_URI, percent-encoding intact.
	 * @return string The URL, or '' when the request path is unusable or the URL is longer than MAX_URL.
	 */
	public static function request_url( $home_url, $request_uri ) {
		$home = parse_url( (string) $home_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress.
		if ( ! is_array( $home ) || empty( $home['scheme'] ) || empty( $home['host'] ) ) {
			return '';
		}
		$path = self::path_of( $request_uri );
		if ( '' === $path ) {
			return '';
		}
		$url = strtolower( $home['scheme'] ) . '://' . strtolower( $home['host'] ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) . $path;
		return self::finish_url( $url );
	}

	/**
	 * A permalink as it is stored: without query string or fragment, percent-encoding in upper case.
	 *
	 * @param string $url Absolute URL.
	 * @return string The URL, or '' when it is not an absolute http(s) URL or too long.
	 */
	public static function clean_url( $url ) {
		$url = (string) $url;
		$cut = strcspn( $url, '?#' );
		$url = substr( $url, 0, $cut );
		if ( ! preg_match( '#^https?://[^/\s]+#i', $url ) ) {
			return '';
		}
		return self::finish_url( $url );
	}

	/**
	 * The path of a REQUEST_URI, without query string or fragment.
	 *
	 * @param string $request_uri Raw REQUEST_URI.
	 * @return string The path, or '' when it does not start with "/" or carries spaces or control characters.
	 */
	public static function path_of( $request_uri ) {
		$uri  = (string) $request_uri;
		$path = substr( $uri, 0, strcspn( $uri, '?#' ) );
		// Only what RFC 3986 allows in a path: unreserved and sub-delims characters, ":", "@", "/" and
		// complete percent-encoded octets. Anything else (quotes, angle brackets, backslashes, raw bytes
		// beyond ASCII, controls, whitespace) rejects the whole path, so no such character is ever stored.
		if ( '' === $path || ! preg_match( '#^/(?:[A-Za-z0-9\-._~!$&\'()*+,;=:@/]|%[0-9A-Fa-f]{2})*$#', $path ) ) {
			return '';
		}
		return $path;
	}

	/** Browsers send %C3%BC, WordPress permalinks may carry %c3%bc: one form, so both count in the same row. */
	private static function finish_url( $url ) {
		if ( preg_match( '/[\x00-\x20\x7F]/', $url ) ) {
			return '';
		}
		$url = preg_replace_callback(
			'/%[0-9a-f]{2}/i',
			static function ( $m ) {
				return strtoupper( $m[0] );
			},
			$url
		);
		return strlen( $url ) > self::MAX_URL ? '' : $url;
	}

	/** A request for an image, stylesheet, script or font file. */
	public static function is_asset_path( $path ) {
		$name = basename( (string) $path );
		$dot  = strrpos( $name, '.' );
		if ( false === $dot ) {
			return false;
		}
		return in_array( strtolower( substr( $name, $dot + 1 ) ), self::ASSET_EXTENSIONS, true );
	}

	/** XML sitemaps of WordPress and the SEO plugins (wp-sitemap.xml, sitemap_index.xml, post-sitemap.xml, ...) and their stylesheets. */
	public static function is_sitemap_path( $path ) {
		return 1 === preg_match( '/sitemap[^\/]*\.(xml|xsl)(\.gz)?$/i', basename( (string) $path ) );
	}

	/**
	 * One entry per (day, URL, bot) with the full daily totals. Rows without a fetch and unknown bots are left out;
	 * `hits` is never below the sum of the status counters.
	 *
	 * @param array[] $rows Rows from Horamic_Storage::pending_bots().
	 * @return array[] Rows of { url, day, bot, hits, hits_3xx, hits_4xx, hits_5xx }.
	 */
	public static function build_payload( array $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$hits = (int) $row['hits'];
			if ( $hits < 1 || ! in_array( $row['bot'], self::AGENTS, true ) ) {
				continue;
			}
			$parts = array(
				'hits_3xx' => max( 0, (int) $row['hits_3xx'] ),
				'hits_4xx' => max( 0, (int) $row['hits_4xx'] ),
				'hits_5xx' => max( 0, (int) $row['hits_5xx'] ),
			);
			$out[] = array_merge(
				array(
					'url'  => (string) $row['url'],
					'day'  => (string) $row['day'],
					'bot'  => (string) $row['bot'],
					'hits' => max( $hits, array_sum( $parts ) ),
				),
				$parts
			);
		}
		return $out;
	}

	/**
	 * The handshake field `cache`: what answers requests before WordPress does. Requests a cache answers never
	 * reach the plugin, so Horamic reads the bot counts as lower bounds then.
	 *
	 * @param string|null $page_cache Horamic_Site_Health::detect_cache().
	 * @param bool        $kinsta     The site runs on Kinsta (its edge cache sits in front of every site).
	 * @param int         $cf_seen_at Time of the last frontend request with a CF-Ray header, 0 if none.
	 * @param int         $now        Current time.
	 * @return array{page_cache:string|null,edge:string|null}
	 */
	public static function cache_field( $page_cache, $kinsta, $cf_seen_at, $now ) {
		$page_cache = is_string( $page_cache ) && '' !== $page_cache ? substr( $page_cache, 0, 100 ) : null;

		$edge = null;
		if ( $kinsta ) {
			$edge = 'kinsta';
		} elseif ( (int) $cf_seen_at > 0 && (int) $now - (int) $cf_seen_at <= self::EDGE_WINDOW ) {
			$edge = 'cloudflare';
		}

		return array(
			'page_cache' => $page_cache,
			'edge'       => $edge,
		);
	}

	/** Whether the CF-Ray time is written now: at most once per EDGE_WRITE_INTERVAL. */
	public static function should_note_edge( $seen_at, $now ) {
		return (int) $now - (int) $seen_at >= self::EDGE_WRITE_INTERVAL;
	}

	/**
	 * Whether the cron run sends a handshake by itself: at most once per AUTO_HANDSHAKE_INTERVAL, and only when
	 * site_info() changed since the last successful handshake (a plugin update changes it) or that one is older
	 * than HANDSHAKE_MAX_AGE.
	 *
	 * @param string $info_hash Hash of the current site_info().
	 * @param array  $state     Horamic_Settings::state().
	 * @param int    $now       Current time.
	 */
	public static function should_auto_handshake( $info_hash, array $state, $now ) {
		$tried_at = isset( $state['auto_handshake_at'] ) ? (int) $state['auto_handshake_at'] : 0;
		if ( (int) $now - $tried_at < self::AUTO_HANDSHAKE_INTERVAL ) {
			return false;
		}
		$last_hash = isset( $state['site_info_hash'] ) ? (string) $state['site_info_hash'] : '';
		$last_at   = isset( $state['last_handshake_at'] ) ? (int) $state['last_handshake_at'] : 0;
		return (string) $info_hash !== $last_hash || (int) $now - $last_at >= self::HANDSHAKE_MAX_AGE;
	}

	// ── Count: a cheap check at the start, the count at the end ────────────

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'note_edge' ), 1 );

		// Only matched against the fixed bot list; the header itself is never stored or printed.
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$agent      = self::match( $user_agent );
		if ( '' === $agent ) {
			return;
		}
		if ( ! Horamic_Settings::is_tracking_enabled() || ! Horamic_Settings::is_ai_bots_enabled() ) {
			return;
		}
		self::$agent = $agent;
		// WordPress runs `shutdown` from a PHP shutdown function, so it comes after exit() too (redirects, robots.txt).
		add_action( 'shutdown', array( __CLASS__, 'record' ), 1 );
	}

	/**
	 * Counts the fetch of the current request. A failure must never disturb the request: everything is caught
	 * and nothing is printed, database errors included.
	 */
	public static function record() {
		global $wpdb;

		if ( '' === self::$agent ) {
			return;
		}
		$suppress = isset( $wpdb ) ? $wpdb->suppress_errors( true ) : false;
		try {
			$status = http_response_code();
			$status = is_int( $status ) && $status > 0 ? $status : 200;
			$url    = self::countable_url( $status );
			if ( '' !== $url ) {
				Horamic_Storage::increment_bot( $url, self::$agent, self::status_counters( $status ) );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- counting must never break a page.
		} finally {
			if ( isset( $wpdb ) ) {
				$wpdb->suppress_errors( $suppress );
			}
		}
	}

	/**
	 * The URL to count for the current request: a GET of the frontend that WordPress routed, not admin, AJAX,
	 * cron, REST, XML-RPC, a feed, a sitemap or an asset file. Missing pages, redirects and robots.txt count.
	 *
	 * @param int $status HTTP status of the response.
	 * @return string The URL, or '' when the request is not counted.
	 */
	private static function countable_url( $status ) {
		if ( 'GET' !== strtoupper( self::server_var( 'REQUEST_METHOD' ) ) ) {
			return '';
		}
		// Only requests WordPress routed (index.php). A redirect that a plugin sends before that is not seen.
		if ( ! did_action( 'parse_request' ) ) {
			return '';
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return '';
		}
		if ( is_feed() || '' !== (string) get_query_var( 'sitemap' ) || '' !== (string) get_query_var( 'yoast-sitemap-xsl' ) ) {
			return '';
		}

		// esc_url_raw() keeps percent-encoded octets (sanitize_text_field() would drop them); path_of() then
		// rejects every path with a character outside RFC 3986.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path        = self::path_of( $request_uri );
		if ( '' === $path || self::is_asset_path( $path ) || self::is_sitemap_path( $path ) ) {
			return '';
		}

		if ( $status >= 200 && $status < 300 && is_singular() ) {
			$permalink = get_permalink( get_queried_object_id() );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				$url = self::clean_url( $permalink );
				if ( '' !== $url ) {
					return $url;
				}
			}
		}
		return self::request_url( home_url(), $request_uri );
	}

	// ── Edge cache ─────────────────────────────────────────────────────────

	/**
	 * Remembers that a frontend request came through Cloudflare. Own option, not horamic_state: the sync reads and
	 * rewrites the whole state, and an anonymous request must not overwrite it. Written at most once a day.
	 */
	public static function note_edge() {
		if ( is_admin() || '' === self::server_var( 'HTTP_CF_RAY' ) ) {
			return;
		}
		$now = time();
		if ( ! self::should_note_edge( (int) get_option( self::EDGE_OPTION, 0 ), $now ) ) {
			return;
		}
		update_option( self::EDGE_OPTION, $now, true );
	}

	/** The `cache` field of the handshake for this site. */
	public static function site_cache() {
		// Only the constant of Kinsta's must-use plugin: it is the same in cron, admin and frontend requests,
		// so the field does not change with the context of the handshake.
		return self::cache_field( Horamic_Site_Health::detect_cache(), defined( 'KINSTAMU_VERSION' ), (int) get_option( self::EDGE_OPTION, 0 ), time() );
	}

	private static function server_var( $name ) {
		return isset( $_SERVER[ $name ] ) && is_string( $_SERVER[ $name ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) ) : '';
	}
}
