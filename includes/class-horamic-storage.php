<?php
/**
 * Local daily counters. One row per (day, URL, source, AI assistant).
 *
 * `views` is incremented on every hit; `synced_views` is the value Horamic
 * last confirmed. A row is pending while the two differ, so a hit that
 * arrives while a sync is running is simply sent with the next one.
 *
 * More tables follow the same scheme: page-to-page steps (`horamic_flows_daily`, one row per day,
 * target and source page), engagement (`horamic_engagement_daily`, one row per day, URL and source)
 * the finer source (`horamic_source_detail_daily`, one row per day, URL, kind and engine, network,
 * referral host or campaign) and the hour of the day (`horamic_hours_daily`, one row per day, UTC hour
 * and source, for the whole site) and the fetches of AI bots (`horamic_bots_daily`, one row per day, URL and bot,
 * with `hits` and the status classes 3xx/4xx/5xx; `synced_hits` tells whether a row is pending).
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Storage {

	const DB_VERSION        = '7';
	const DB_VERSION_OPTION = 'horamic_db_version';
	/** Days a fully synced row stays locally before it is purged. */
	const RETENTION_DAYS = 35;
	/** Days after which every row is purged, sent or not (no key, key rejected, subscription ended). */
	const HARD_RETENTION_DAYS = 90;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'horamic_hits_daily';
	}

	public static function flows_table() {
		global $wpdb;
		return $wpdb->prefix . 'horamic_flows_daily';
	}

	public static function engagement_table() {
		global $wpdb;
		return $wpdb->prefix . 'horamic_engagement_daily';
	}

	public static function detail_table() {
		global $wpdb;
		return $wpdb->prefix . 'horamic_source_detail_daily';
	}

	public static function hours_table() {
		global $wpdb;
		return $wpdb->prefix . 'horamic_hours_daily';
	}

	public static function bots_table() {
		global $wpdb;
		return $wpdb->prefix . 'horamic_bots_daily';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$flows   = self::flows_table();
		$engaged = self::engagement_table();
		$detail  = self::detail_table();
		$hours   = self::hours_table();
		$bots    = self::bots_table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			array(
				"CREATE TABLE {$table} (
				day date NOT NULL,
				url_hash char(32) NOT NULL,
				source varchar(16) NOT NULL,
				ai_source varchar(32) NOT NULL DEFAULT '',
				url text NOT NULL,
				views int(10) unsigned NOT NULL DEFAULT 0,
				synced_views int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,url_hash,source,ai_source),
				KEY pending (views,synced_views)
			) {$charset};",
				"CREATE TABLE {$flows} (
				day date NOT NULL,
				to_hash char(32) NOT NULL,
				from_hash char(32) NOT NULL,
				to_url text NOT NULL,
				from_url text NOT NULL,
				views int(10) unsigned NOT NULL DEFAULT 0,
				synced_views int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,to_hash,from_hash),
				KEY pending (views,synced_views)
			) {$charset};",
				"CREATE TABLE {$engaged} (
				day date NOT NULL,
				url_hash char(32) NOT NULL,
				source varchar(16) NOT NULL,
				url text NOT NULL,
				engaged_views int(10) unsigned NOT NULL DEFAULT 0,
				active_seconds int(10) unsigned NOT NULL DEFAULT 0,
				scroll_50 int(10) unsigned NOT NULL DEFAULT 0,
				scroll_90 int(10) unsigned NOT NULL DEFAULT 0,
				synced_engaged_views int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,url_hash,source),
				KEY pending (engaged_views,synced_engaged_views)
			) {$charset};",
				"CREATE TABLE {$detail} (
				day date NOT NULL,
				url_hash char(32) NOT NULL,
				kind varchar(10) NOT NULL,
				detail varchar(100) NOT NULL,
				url text NOT NULL,
				views int(10) unsigned NOT NULL DEFAULT 0,
				synced_views int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,url_hash,kind,detail),
				KEY pending (views,synced_views)
			) {$charset};",
				"CREATE TABLE {$hours} (
				day date NOT NULL,
				hour tinyint(3) unsigned NOT NULL,
				source varchar(16) NOT NULL,
				views int(10) unsigned NOT NULL DEFAULT 0,
				synced_views int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,hour,source),
				KEY pending (views,synced_views)
			) {$charset};",
				"CREATE TABLE {$bots} (
				day date NOT NULL,
				url_hash char(32) NOT NULL,
				bot varchar(32) NOT NULL,
				url text NOT NULL,
				hits int(10) unsigned NOT NULL DEFAULT 0,
				hits_3xx int(10) unsigned NOT NULL DEFAULT 0,
				hits_4xx int(10) unsigned NOT NULL DEFAULT 0,
				hits_5xx int(10) unsigned NOT NULL DEFAULT 0,
				synced_hits int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,url_hash,bot),
				KEY pending (hits,synced_hits)
			) {$charset};",
			)
		);

		// Page paths (kept the visitor's trail in the browser tab) are gone; the table held page URLs per path.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'horamic_paths_daily' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function drop() {
		global $wpdb;
		foreach ( array( self::table(), self::flows_table(), self::engagement_table(), self::detail_table(), self::hours_table(), self::bots_table() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
	}

	/**
	 * Counts one view. Single atomic upsert, safe under concurrent requests.
	 *
	 * @param string $url       Absolute page URL without query string.
	 * @param string $source    One of Horamic_Source_Classifier::SOURCES.
	 * @param string $ai_source Assistant key or ''.
	 */
	public static function increment( $url, $source, $ai_source ) {
		global $wpdb;

		$table = self::table();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO %i (day, url_hash, source, ai_source, url, views) VALUES (%s, %s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1",
				$table,
				gmdate( 'Y-m-d' ),
				md5( $url ),
				$source,
				$ai_source,
				$url
			)
		);
	}

	public static function count_pending() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE views <> synced_views', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Next batch of pending (day, URL) pairs with all their source rows.
	 *
	 * @param int $limit Max number of (day, URL) pairs.
	 * @return array[] Raw rows.
	 */
	public static function pending_rows( $limit ) {
		global $wpdb;
		$table = self::table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.day, t.url_hash, t.source, t.ai_source, t.url, t.views
				FROM %i t
				INNER JOIN (
					SELECT day, url_hash FROM %i WHERE views <> synced_views GROUP BY day, url_hash ORDER BY day ASC LIMIT %d
				) d ON d.day = t.day AND d.url_hash = t.url_hash",
				$table,
				$table,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Marks rows as confirmed with exactly the value that was sent, so hits
	 * counted in the meantime stay pending.
	 *
	 * @param array[] $rows Rows as returned by pending_rows().
	 */
	public static function mark_synced( array $rows ) {
		global $wpdb;
		$table = self::table();

		foreach ( $rows as $row ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET synced_views = %d WHERE day = %s AND url_hash = %s AND source = %s AND ai_source = %s",
					$table,
					(int) $row['views'],
					$row['day'],
					$row['url_hash'],
					$row['source'],
					$row['ai_source']
				)
			);
		}
	}

	// ── Page-to-page steps ──────────────────────────────────────────────────

	/**
	 * Counts one step from $from to $to. Once MAX_ROWS_PER_DAY edges exist for today, only
	 * edges that are already stored are counted, so spoofed referrers cannot grow the table.
	 *
	 * @param string $from Absolute URL of the page the visitor came from.
	 * @param string $to   Absolute URL of the viewed page.
	 */
	public static function increment_flow( $from, $to ) {
		global $wpdb;

		$table = self::flows_table();
		$day   = gmdate( 'Y-m-d' );

		if ( self::flow_rows_today( $day ) >= Horamic_Flow::MAX_ROWS_PER_DAY ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET views = views + 1 WHERE day = %s AND to_hash = %s AND from_hash = %s",
					$table,
					$day,
					md5( $to ),
					md5( $from )
				)
			);
			return;
		}

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO %i (day, to_hash, from_hash, to_url, from_url, views) VALUES (%s, %s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1",
				$table,
				$day,
				md5( $to ),
				md5( $from ),
				$to,
				$from
			)
		);

		// MySQL reports 1 for a new row and 2 for an updated one.
		if ( 1 === $affected ) {
			set_transient( 'horamic_flow_rows_' . $day, self::flow_rows_today( $day ) + 1, DAY_IN_SECONDS );
		}
	}

	/** Edge rows stored for $day. Cached, so a view does not need a COUNT query. */
	private static function flow_rows_today( $day ) {
		global $wpdb;

		$table = self::flows_table();
		return self::cached_count( 'horamic_flow_rows_' . $day, $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE day = %s", $table, $day ) );
	}

	/**
	 * Result of a COUNT query for today's rows, kept in a transient. The writers raise it by one
	 * when they add a row, and it expires with the day, so the query runs rarely.
	 *
	 * @param string $key   Transient name.
	 * @param string $query Prepared COUNT query.
	 */
	private static function cached_count( $key, $query ) {
		global $wpdb;

		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$count = (int) $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query comes from $wpdb->prepare() in every caller.
		set_transient( $key, $count, DAY_IN_SECONDS );
		return $count;
	}

	/**
	 * Next batch of pending (day, target URL) pairs with all their edges.
	 *
	 * @param int $limit Max number of (day, target) pairs.
	 * @return array[] Raw rows.
	 */
	public static function pending_flows( $limit ) {
		global $wpdb;
		$table = self::flows_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.day, t.to_hash, t.from_hash, t.to_url, t.from_url, t.views
				FROM %i t
				INNER JOIN (
					SELECT day, to_hash FROM %i WHERE views <> synced_views GROUP BY day, to_hash ORDER BY day ASC LIMIT %d
				) d ON d.day = t.day AND d.to_hash = t.to_hash",
				$table,
				$table,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Marks edges as handled with exactly the value that was read. Edges below the top list of
	 * their target are marked too, otherwise they would block the sync; they come back when they grow.
	 *
	 * @param array[] $rows Rows as returned by pending_flows().
	 */
	public static function mark_flows_synced( array $rows ) {
		global $wpdb;
		$table = self::flows_table();

		foreach ( $rows as $row ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET synced_views = %d WHERE day = %s AND to_hash = %s AND from_hash = %s",
					$table,
					(int) $row['views'],
					$row['day'],
					$row['to_hash'],
					$row['from_hash']
				)
			);
		}
	}

	// ── Source detail (engine, network, referral host, campaign) ────────────

	/**
	 * Counts one view for a finer source. Search engines and social networks are a short fixed list, so they are
	 * always counted. Referral hosts and campaigns are free text: once MAX_FREE_ROWS_PER_DAY of them exist for
	 * today, only the ones that are already stored are counted, so spoofed referrers cannot grow the table.
	 *
	 * @param string $url    Absolute page URL without query string.
	 * @param string $kind   One of Horamic_Source_Detail::KINDS.
	 * @param string $detail Engine or network key, referral host or campaign name.
	 */
	public static function increment_detail( $url, $kind, $detail ) {
		global $wpdb;

		$table = self::detail_table();
		$day   = gmdate( 'Y-m-d' );
		$free  = Horamic_Source_Detail::is_free_text( $kind );

		if ( $free && self::detail_free_rows_today( $day ) >= Horamic_Source_Detail::MAX_FREE_ROWS_PER_DAY ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET views = views + 1 WHERE day = %s AND url_hash = %s AND kind = %s AND detail = %s",
					$table,
					$day,
					md5( $url ),
					$kind,
					$detail
				)
			);
			return;
		}

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO %i (day, url_hash, kind, detail, url, views) VALUES (%s, %s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1",
				$table,
				$day,
				md5( $url ),
				$kind,
				$detail,
				$url
			)
		);

		// MySQL reports 1 for a new row and 2 for an updated one.
		if ( $free && 1 === $affected ) {
			set_transient( 'horamic_detail_rows_' . $day, self::detail_free_rows_today( $day ) + 1, DAY_IN_SECONDS );
		}
	}

	/** Free-text rows (referral hosts, campaigns) stored for $day. */
	private static function detail_free_rows_today( $day ) {
		global $wpdb;

		$table = self::detail_table();
		return self::cached_count( 'horamic_detail_rows_' . $day, $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE day = %s AND kind IN ('referral', 'campaign')", $table, $day ) );
	}

	/**
	 * Next batch of pending (day, URL) pairs with all their detail rows.
	 *
	 * @param int $limit Max number of (day, URL) pairs.
	 * @return array[] Raw rows.
	 */
	public static function pending_detail( $limit ) {
		global $wpdb;
		$table = self::detail_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.day, t.url_hash, t.kind, t.detail, t.url, t.views
				FROM %i t
				INNER JOIN (
					SELECT day, url_hash FROM %i WHERE views <> synced_views GROUP BY day, url_hash ORDER BY day ASC LIMIT %d
				) d ON d.day = t.day AND d.url_hash = t.url_hash",
				$table,
				$table,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Marks rows as handled with exactly the value that was read. Rows below the top list of their
	 * (day, URL) are marked too, otherwise they would block the sync; they come back when they grow.
	 *
	 * @param array[] $rows Rows as returned by pending_detail().
	 */
	public static function mark_detail_synced( array $rows ) {
		global $wpdb;
		$table = self::detail_table();

		foreach ( $rows as $row ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET synced_views = %d WHERE day = %s AND url_hash = %s AND kind = %s AND detail = %s",
					$table,
					(int) $row['views'],
					$row['day'],
					$row['url_hash'],
					$row['kind'],
					$row['detail']
				)
			);
		}
	}

	// ── Hour of the day ─────────────────────────────────────────────────────

	/**
	 * Counts one view in its hour. Single atomic upsert, safe under concurrent requests.
	 *
	 * @param string $day    UTC day, Y-m-d.
	 * @param int    $hour   UTC hour, 0-23.
	 * @param string $source One of Horamic_Source_Classifier::SOURCES.
	 */
	public static function increment_hour( $day, $hour, $source ) {
		global $wpdb;

		$table = self::hours_table();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO %i (day, hour, source, views) VALUES (%s, %d, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1",
				$table,
				$day,
				(int) $hour,
				$source
			)
		);
	}

	/**
	 * Next batch of pending (day, hour) pairs with all their source rows.
	 *
	 * @param int $limit Max number of (day, hour) pairs.
	 * @return array[] Raw rows.
	 */
	public static function pending_hours( $limit ) {
		global $wpdb;
		$table = self::hours_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.day, t.hour, t.source, t.views
				FROM %i t
				INNER JOIN (
					SELECT day, hour FROM %i WHERE views <> synced_views GROUP BY day, hour ORDER BY day ASC, hour ASC LIMIT %d
				) d ON d.day = t.day AND d.hour = t.hour",
				$table,
				$table,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Marks rows as confirmed with exactly the value that was sent, so views counted in the meantime stay pending.
	 *
	 * @param array[] $rows Rows as returned by pending_hours().
	 */
	public static function mark_hours_synced( array $rows ) {
		global $wpdb;
		$table = self::hours_table();

		foreach ( $rows as $row ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET synced_views = %d WHERE day = %s AND hour = %d AND source = %s",
					$table,
					(int) $row['views'],
					$row['day'],
					(int) $row['hour'],
					$row['source']
				)
			);
		}
	}

	// ── AI bots ─────────────────────────────────────────────────────────────

	/**
	 * Counts one fetch by an AI bot. Single atomic upsert, safe under concurrent requests. Once
	 * Horamic_Ai_Bots::MAX_ROWS_PER_DAY rows exist for today, only rows that are already stored are counted,
	 * so a flood of made-up addresses cannot grow the table.
	 *
	 * @param string $url   Absolute URL without query string.
	 * @param string $bot   One of Horamic_Ai_Bots::AGENTS.
	 * @param array  $parts Horamic_Ai_Bots::status_counters() of the response.
	 */
	public static function increment_bot( $url, $bot, array $parts ) {
		global $wpdb;

		$table = self::bots_table();
		$day   = gmdate( 'Y-m-d' );
		$h3    = (int) $parts['hits_3xx'];
		$h4    = (int) $parts['hits_4xx'];
		$h5    = (int) $parts['hits_5xx'];

		if ( self::bot_rows_today( $day ) >= Horamic_Ai_Bots::MAX_ROWS_PER_DAY ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET hits = hits + 1, hits_3xx = hits_3xx + %d, hits_4xx = hits_4xx + %d, hits_5xx = hits_5xx + %d WHERE day = %s AND url_hash = %s AND bot = %s",
					$table,
					$h3,
					$h4,
					$h5,
					$day,
					md5( $url ),
					$bot
				)
			);
			return;
		}

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO %i (day, url_hash, bot, url, hits, hits_3xx, hits_4xx, hits_5xx) VALUES (%s, %s, %s, %s, 1, %d, %d, %d)
				ON DUPLICATE KEY UPDATE hits = hits + 1, hits_3xx = hits_3xx + %d, hits_4xx = hits_4xx + %d, hits_5xx = hits_5xx + %d",
				$table,
				$day,
				md5( $url ),
				$bot,
				$url,
				$h3,
				$h4,
				$h5,
				$h3,
				$h4,
				$h5
			)
		);

		// MySQL reports 1 for a new row and 2 for an updated one.
		if ( 1 === $affected ) {
			set_transient( 'horamic_bot_rows_' . $day, self::bot_rows_today( $day ) + 1, DAY_IN_SECONDS );
		}
	}

	/** Bot rows stored for $day. Cached, so a fetch does not need a COUNT query. */
	private static function bot_rows_today( $day ) {
		global $wpdb;

		$table = self::bots_table();
		return self::cached_count( 'horamic_bot_rows_' . $day, $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE day = %s", $table, $day ) );
	}

	/**
	 * Next pending rows. Each row carries its own full day totals, so rows are sent one by one, not grouped.
	 *
	 * @param int $limit Max number of rows.
	 * @return array[] Raw rows.
	 */
	public static function pending_bots( $limit ) {
		global $wpdb;
		$table = self::bots_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT day, url_hash, bot, url, hits, hits_3xx, hits_4xx, hits_5xx FROM %i WHERE hits <> synced_hits ORDER BY day ASC LIMIT %d",
				$table,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Every fetch raises `hits` (the status counters only grow together with it), so that one counter is enough
	 * to tell whether a row is pending. Marked with exactly the value that was sent.
	 *
	 * @param array[] $rows Rows as returned by pending_bots().
	 */
	public static function mark_bots_synced( array $rows ) {
		global $wpdb;
		$table = self::bots_table();

		foreach ( $rows as $row ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET synced_hits = %d WHERE day = %s AND url_hash = %s AND bot = %s",
					$table,
					(int) $row['hits'],
					$row['day'],
					$row['url_hash'],
					$row['bot']
				)
			);
		}
	}

	// ── Engagement ──────────────────────────────────────────────────────────

	/**
	 * Counts one engaged view. Single atomic upsert, safe under concurrent requests.
	 *
	 * @param string $url    Absolute page URL without query string.
	 * @param string $source One of Horamic_Source_Classifier::SOURCES.
	 * @param array  $ping   Increments from Horamic_Engagement::normalize_ping().
	 */
	public static function increment_engagement( $url, $source, array $ping ) {
		global $wpdb;

		$table = self::engagement_table();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO %i (day, url_hash, source, url, engaged_views, active_seconds, scroll_50, scroll_90) VALUES (%s, %s, %s, %s, 1, %d, %d, %d)
				ON DUPLICATE KEY UPDATE engaged_views = engaged_views + 1, active_seconds = active_seconds + %d, scroll_50 = scroll_50 + %d, scroll_90 = scroll_90 + %d",
				$table,
				gmdate( 'Y-m-d' ),
				md5( $url ),
				$source,
				$url,
				(int) $ping['active'],
				(int) $ping['scroll_50'],
				(int) $ping['scroll_90'],
				(int) $ping['active'],
				(int) $ping['scroll_50'],
				(int) $ping['scroll_90']
			)
		);
	}

	/**
	 * Next batch of pending (day, URL) pairs with all their source rows.
	 *
	 * @param int $limit Max number of (day, URL) pairs.
	 * @return array[] Raw rows.
	 */
	public static function pending_engagement( $limit ) {
		global $wpdb;
		$table = self::engagement_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.day, t.url_hash, t.source, t.url, t.engaged_views, t.active_seconds, t.scroll_50, t.scroll_90
				FROM %i t
				INNER JOIN (
					SELECT day, url_hash FROM %i WHERE engaged_views <> synced_engaged_views GROUP BY day, url_hash ORDER BY day ASC LIMIT %d
				) d ON d.day = t.day AND d.url_hash = t.url_hash",
				$table,
				$table,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Every change to a row raises engaged_views (scroll and active time only grow together with it),
	 * so that one counter is enough to tell whether a row is pending.
	 *
	 * @param array[] $rows Rows as returned by pending_engagement().
	 */
	public static function mark_engagement_synced( array $rows ) {
		global $wpdb;
		$table = self::engagement_table();

		foreach ( $rows as $row ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE %i SET synced_engaged_views = %d WHERE day = %s AND url_hash = %s AND source = %s",
					$table,
					(int) $row['engaged_views'],
					$row['day'],
					$row['url_hash'],
					$row['source']
				)
			);
		}
	}

	/** Deletes old rows that Horamic has fully received, and every row older than HARD_RETENTION_DAYS. */
	public static function purge() {
		global $wpdb;

		$before = gmdate( 'Y-m-d', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );
		$hard   = gmdate( 'Y-m-d', time() - self::HARD_RETENTION_DAYS * DAY_IN_SECONDS );

		// Table => array( counter column, column with the value Horamic confirmed ).
		foreach ( array(
			self::table()            => array( 'views', 'synced_views' ),
			self::flows_table()      => array( 'views', 'synced_views' ),
			self::engagement_table() => array( 'engaged_views', 'synced_engaged_views' ),
			self::detail_table()     => array( 'views', 'synced_views' ),
			self::hours_table()      => array( 'views', 'synced_views' ),
			self::bots_table()       => array( 'hits', 'synced_hits' ),
		) as $table => $columns ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'DELETE FROM %i WHERE day < %s AND ( %i = %i OR day < %s )',
					$table,
					$before,
					$columns[0],
					$columns[1],
					$hard
				)
			);
		}
	}
}
