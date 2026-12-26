<?php
/**
 * Handshake and page-view sync. Always initiated by this plugin.
 *
 * Contract: SEOApp `POST /api/ingest/v1/handshake`, `/pageviews`, `/flows`, `/engagement`, `/sources`, `/hours` and `/bots`.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Sync {

	const CRON_SYNC    = 'horamic_sync';
	const CRON_PURGE   = 'horamic_purge';
	const LOCK         = 'horamic_sync_lock';
	/** Rows (day + URL pairs) per request. */
	const BATCH_SIZE   = 500;
	/** Pairs of (day, URL) per request of the source details. */
	const DETAIL_BATCH_SIZE = 200;
	/**
	 * Rows of the AI bot feed per request. Each carries a URL of up to 2000 characters, which JSON can grow (escaped
	 * slashes), so 200 rows stay under the 1 MB Horamic accepts.
	 */
	const BOTS_BATCH_SIZE = 200;
	/** Requests per run, so one run cannot hog a request/cron worker. */
	const MAX_BATCHES  = 5;
	const MAX_BACKOFF  = 6 * HOUR_IN_SECONDS;

	public static function init() {
		add_action( self::CRON_SYNC, array( __CLASS__, 'cron_sync' ) );
		add_action( self::CRON_PURGE, array( 'Horamic_Storage', 'purge' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_SYNC ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON_SYNC );
		}
		if ( ! wp_next_scheduled( self::CRON_PURGE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PURGE );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_SYNC );
		wp_clear_scheduled_hook( self::CRON_PURGE );
	}

	public static function cron_sync() {
		self::maybe_auto_handshake();
		self::run( false );
	}

	// ── Handshake ───────────────────────────────────────────────────────────

	/**
	 * Verifies key and domain and tells Horamic about this installation.
	 *
	 * @return bool True when connected.
	 */
	public static function handshake( $info = null ) {
		$info   = is_array( $info ) ? $info : self::site_info();
		$result = Horamic_Api_Client::request( 'POST', '/handshake', $info );

		if ( $result['ok'] ) {
			$project = isset( $result['data']['project']['name'] ) && is_string( $result['data']['project']['name'] ) ? $result['data']['project']['name'] : '';
			Horamic_Settings::update_state(
				array(
					'connected'         => true,
					'project_name'      => $project,
					'last_handshake_at' => time(),
					'last_error'        => '',
					'auth_failed'       => false,
					'failures'          => 0,
					'backoff_until'     => 0,
					'site_info_hash'    => self::info_hash( $info ),
				)
			);
			return true;
		}

		Horamic_Settings::update_state(
			array(
				'connected'   => false,
				'last_error'  => $result['error'],
				'auth_failed' => in_array( $result['status'], array( 401, 403 ), true ),
			)
		);
		return false;
	}

	/**
	 * Sends a handshake from the cron run when site_info() changed since the last successful one (after an update
	 * of the plugin, for instance) or that one is older than a week. Tried at most once a day, and not while the key
	 * is rejected or the sync backs off. So new fields reach Horamic without a click on "Test connection".
	 *
	 * @return bool True when a handshake was sent and accepted.
	 */
	public static function maybe_auto_handshake() {
		if ( ! Horamic_Settings::is_configured() ) {
			return false;
		}
		$state = Horamic_Settings::state();
		if ( $state['auth_failed'] || time() < (int) $state['backoff_until'] ) {
			return false;
		}
		$info = self::site_info();
		if ( ! Horamic_Ai_Bots::should_auto_handshake( self::info_hash( $info ), $state, time() ) ) {
			return false;
		}
		Horamic_Settings::update_state( array( 'auto_handshake_at' => time() ) );
		return self::handshake( $info );
	}

	/** Fingerprint of site_info(), stored with a successful handshake. */
	public static function info_hash( array $info ) {
		return md5( (string) wp_json_encode( $info ) );
	}

	/** Facts Horamic cannot see from outside. */
	public static function site_info() {
		return array(
			'site_url'        => site_url(),
			'home_url'        => home_url(),
			'plugin_version'  => HORAMIC_CONNECTOR_VERSION,
			'wp_version'      => get_bloginfo( 'version' ),
			'php_version'     => PHP_VERSION,
			'locale'          => get_locale(),
			'multisite'       => is_multisite(),
			'blog_public'     => (bool) get_option( 'blog_public' ),
			'seo_plugin'      => Horamic_Site_Health::detect_seo_plugin(),
			'cache_plugin'    => Horamic_Site_Health::detect_cache(),
			'tracking'        => Horamic_Settings::is_tracking_enabled(),
			'tracking_method' => Horamic_Settings::tracking_method(),
			'flows'           => Horamic_Settings::tracks_flows(),
			'engagement'      => Horamic_Settings::is_engagement_enabled(),
			'source_detail'   => Horamic_Settings::is_source_detail_enabled(),
			'timezone'        => wp_timezone_string(),
			// What answers requests before WordPress: Horamic reads the bot counts as lower bounds then.
			'cache'           => Horamic_Ai_Bots::site_cache(),
			'bots'            => Horamic_Settings::is_ai_bots_enabled(),
		);
	}

	// ── Page views ──────────────────────────────────────────────────────────

	/**
	 * Sends pending counters.
	 *
	 * @param bool $force Ignore back-off and a stored "key rejected" state (manual "Sync now").
	 * @return bool True when nothing is left to send or everything was accepted.
	 */
	public static function run( $force = false ) {
		if ( ! Horamic_Settings::is_configured() ) {
			return false;
		}

		$state = Horamic_Settings::state();
		if ( ! $force ) {
			if ( $state['auth_failed'] || time() < (int) $state['backoff_until'] ) {
				return false;
			}
		}

		if ( get_transient( self::LOCK ) ) {
			return false;
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );

		try {
			$ok = self::sync_feed(
				'/pageviews',
				array( 'Horamic_Storage', 'pending_rows' ),
				array( __CLASS__, 'build_payload' ),
				array( 'Horamic_Storage', 'mark_synced' ),
				self::BATCH_SIZE,
				false
			)
			// Pairs of (day, target) with up to TOP_PER_TARGET edges each stay within the 1000 rows Horamic accepts.
			&& self::sync_feed(
				'/flows',
				array( 'Horamic_Storage', 'pending_flows' ),
				array( 'Horamic_Flow', 'build_payload' ),
				array( 'Horamic_Storage', 'mark_flows_synced' ),
				(int) floor( 1000 / Horamic_Flow::TOP_PER_TARGET ),
				true
			)
			&& self::sync_feed(
				'/engagement',
				array( 'Horamic_Storage', 'pending_engagement' ),
				array( 'Horamic_Engagement', 'build_payload' ),
				array( 'Horamic_Storage', 'mark_engagement_synced' ),
				self::BATCH_SIZE,
				true
			)
			// Each (day, URL) pair carries up to 35 names, so fewer pairs per request keep the body well under 1 MB.
			&& self::sync_feed(
				'/sources',
				array( 'Horamic_Storage', 'pending_detail' ),
				array( 'Horamic_Source_Detail', 'build_payload' ),
				array( 'Horamic_Storage', 'mark_detail_synced' ),
				self::DETAIL_BATCH_SIZE,
				true
			)
			&& self::sync_feed(
				'/hours',
				array( 'Horamic_Storage', 'pending_hours' ),
				array( 'Horamic_Hours', 'build_payload' ),
				array( 'Horamic_Storage', 'mark_hours_synced' ),
				self::BATCH_SIZE,
				true
			)
			&& self::sync_feed(
				'/bots',
				array( 'Horamic_Storage', 'pending_bots' ),
				array( 'Horamic_Ai_Bots', 'build_payload' ),
				array( 'Horamic_Storage', 'mark_bots_synced' ),
				self::BOTS_BATCH_SIZE,
				true
			);
		} finally {
			delete_transient( self::LOCK );
		}

		return $ok;
	}

	/**
	 * Sends one kind of pending counters in batches. Rows are marked as synced only after Horamic accepted them.
	 *
	 * @param string   $path     Path below /api/ingest/v1.
	 * @param callable $fetch    Returns the next pending rows for a limit.
	 * @param callable $build    Turns those rows into the payload rows.
	 * @param callable $mark     Marks the rows as sent.
	 * @param int      $limit    Pairs per request.
	 * @param bool     $optional An older Horamic may not know this endpoint yet: the rows stay local
	 *                           and the page view sync is not backed off because of it.
	 * @return bool False when the request failed and a back-off was set.
	 */
	private static function sync_feed( $path, $fetch, $build, $mark, $limit, $optional ) {
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$rows = call_user_func( $fetch, $limit );
			if ( empty( $rows ) ) {
				break;
			}

			$payload = call_user_func( $build, $rows );
			if ( ! empty( $payload ) ) {
				$result = Horamic_Api_Client::request( 'POST', $path, array( 'rows' => $payload ) );
				if ( ! $result['ok'] ) {
					if ( $optional && in_array( $result['status'], array( 404, 405, 410 ), true ) ) {
						return true;
					}
					self::record_failure( $result );
					return false;
				}
			}

			call_user_func( $mark, $rows );
			Horamic_Settings::update_state(
				array(
					'connected'     => true,
					'last_sync_at'  => time(),
					'last_error'    => '',
					'auth_failed'   => false,
					'failures'      => 0,
					'backoff_until' => 0,
				)
			);
		}

		return true;
	}

	/**
	 * Groups source rows into one entry per (day, URL) with full daily totals,
	 * so Horamic can replace instead of add (a resend never double counts).
	 *
	 * @param array[] $rows Rows from Horamic_Storage::pending_rows().
	 * @return array[]
	 */
	public static function build_payload( array $rows ) {
		$grouped = array();

		foreach ( $rows as $row ) {
			$id = $row['day'] . '|' . $row['url_hash'];
			if ( ! isset( $grouped[ $id ] ) ) {
				$grouped[ $id ] = array(
					'url'     => $row['url'],
					'day'     => $row['day'],
					'views'   => 0,
					'sources' => array_fill_keys( Horamic_Source_Classifier::SOURCES, 0 ),
					'ai'      => array(),
				);
			}

			$views  = (int) $row['views'];
			$source = in_array( $row['source'], Horamic_Source_Classifier::SOURCES, true ) ? $row['source'] : Horamic_Source_Classifier::OTHER;

			$grouped[ $id ]['views']            += $views;
			$grouped[ $id ]['sources'][ $source ] += $views;

			// The contract requires sum(ai) <= sources.ai, so only rows counted as "ai" may contribute.
			if ( Horamic_Source_Classifier::AI === $source && '' !== $row['ai_source'] ) {
				$ai = $row['ai_source'];
				$grouped[ $id ]['ai'][ $ai ] = ( isset( $grouped[ $id ]['ai'][ $ai ] ) ? $grouped[ $id ]['ai'][ $ai ] : 0 ) + $views;
			}
		}

		return array_values( $grouped );
	}

	/** Exponential back-off (15 min, 30 min, … up to 6 h). A rejected key stops syncing until a new key is saved. */
	private static function record_failure( array $result ) {
		$state    = Horamic_Settings::state();
		$failures = (int) $state['failures'] + 1;
		$delay    = min( self::MAX_BACKOFF, 15 * MINUTE_IN_SECONDS * ( 2 ** ( $failures - 1 ) ) );

		Horamic_Settings::update_state(
			array(
				'last_error'    => $result['error'],
				'failures'      => $failures,
				'backoff_until' => time() + $delay,
				'auth_failed'   => in_array( $result['status'], array( 401, 403 ), true ),
				'connected'     => false,
			)
		);
	}
}
