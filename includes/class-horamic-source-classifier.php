<?php
/**
 * Maps a referrer (plus campaign parameters) to a traffic source.
 *
 * Pure logic, no WordPress calls, so it can be unit tested on its own.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Source_Classifier {

	const SEARCH   = 'search';
	const DIRECT   = 'direct';
	const SOCIAL   = 'social';
	const AI       = 'ai';
	const REFERRAL = 'referral';
	const INTERNAL = 'internal';
	const OTHER    = 'other';

	/** @var string[] Every value classify() can return in 'source'. */
	const SOURCES = array( self::SEARCH, self::DIRECT, self::SOCIAL, self::AI, self::REFERRAL, self::INTERNAL, self::OTHER );

	/** AI assistants by host (suffix match). Checked before search so gemini.google.com is not "google". */
	const AI_HOSTS = array(
		'chatgpt.com'          => 'chatgpt',
		'chat.openai.com'      => 'chatgpt',
		'perplexity.ai'        => 'perplexity',
		'gemini.google.com'    => 'gemini',
		'bard.google.com'      => 'gemini',
		'claude.ai'            => 'claude',
		'copilot.microsoft.com' => 'copilot',
		'copilot.cloud.microsoft' => 'copilot',
		'you.com'              => 'you',
		'phind.com'            => 'phind',
		'meta.ai'              => 'meta',
		'chat.deepseek.com'    => 'deepseek',
		'grok.com'             => 'grok',
		'chat.mistral.ai'      => 'mistral',
		'poe.com'              => 'poe',
	);

	/** utm_source values that identify an AI assistant (ChatGPT appends utm_source=chatgpt.com to links). */
	const AI_UTM = array(
		'chatgpt.com' => 'chatgpt',
		'chatgpt'     => 'chatgpt',
		'perplexity'  => 'perplexity',
		'perplexity.ai' => 'perplexity',
		'gemini'      => 'gemini',
		'claude'      => 'claude',
		'claude.ai'   => 'claude',
		'copilot'     => 'copilot',
	);

	/** Host patterns for search engines, by engine key. The key is what Horamic shows ("google", "bing", ...). */
	const SEARCH_PATTERNS = array(
		'google'     => '/^(www\.)?google\.[a-z]{2,3}(\.[a-z]{2})?$/',
		'bing'       => '/(^|\.)bing\.com$/',
		'duckduckgo' => '/(^|\.)duckduckgo\.com$/',
		'ecosia'     => '/(^|\.)ecosia\.org$/',
		'yahoo'      => '/(^|\.)yahoo\.[a-z.]{2,6}$/',
		'startpage'  => '/(^|\.)startpage\.com$/',
		'qwant'      => '/(^|\.)qwant\.com$/',
		'brave'      => '/^search\.brave\.com$/',
		'yandex'     => '/(^|\.)yandex\.[a-z.]{2,6}$/',
		'baidu'      => '/(^|\.)baidu\.com$/',
		'naver'      => '/(^|\.)naver\.com$/',
		'seznam'     => '/(^|\.)seznam\.cz$/',
		'ask'        => '/(^|\.)ask\.com$/',
		'metager'    => '/(^|\.)metager\.(org|de)$/',
	);

	/** Host patterns for social networks, by network key. */
	const SOCIAL_PATTERNS = array(
		'facebook'  => '/(^|\.)(facebook|fb)\.com$/',
		'instagram' => '/(^|\.)instagram\.com$/',
		'x'         => '/^(t\.co|x\.com)$|(^|\.)twitter\.com$/',
		'linkedin'  => '/(^|\.)linkedin\.com$|^lnkd\.in$/',
		'pinterest' => '/(^|\.)pinterest\.[a-z.]{2,6}$/',
		'reddit'    => '/(^|\.)reddit\.com$/',
		'youtube'   => '/(^|\.)youtube\.com$|^youtu\.be$/',
		'tiktok'    => '/(^|\.)tiktok\.com$/',
		'xing'      => '/(^|\.)xing\.com$/',
		'threads'   => '/(^|\.)threads\.net$/',
		'bluesky'   => '/(^|\.)bsky\.app$/',
		'mastodon'  => '/(^|\.)mastodon\.[a-z.]{2,6}$/',
	);

	/** Longest value kept for a referral host or a campaign (storage column is varchar(100)). */
	const MAX_DETAIL = 64;

	/** utm_medium values that mean "not organic, not referral". */
	const OTHER_MEDIUMS = array( 'email', 'e-mail', 'newsletter', 'cpc', 'ppc', 'paid', 'paidsearch', 'display', 'banner' );

	/**
	 * @param string $referrer  Raw Referer header (may be empty).
	 * @param string $own_host  Host of this site, without "www.".
	 * @param array  $query     Request query parameters (only utm_source / utm_medium are read).
	 * @return array{source:string,ai:string,detail:string} 'ai' is the assistant key (e.g. "chatgpt") or ''.
	 *         'detail' is the finer source: the assistant for AI, the engine ("google") for search, the network
	 *         ("linkedin") for social, the host for referrals, '' for everything else.
	 */
	public static function classify( $referrer, $own_host, array $query = array() ) {
		$utm_source = isset( $query['utm_source'] ) && is_string( $query['utm_source'] ) ? strtolower( trim( $query['utm_source'] ) ) : '';
		$utm_medium = isset( $query['utm_medium'] ) && is_string( $query['utm_medium'] ) ? strtolower( trim( $query['utm_medium'] ) ) : '';

		$host = self::host_of( $referrer );

		if ( '' !== $host && self::same_host( $host, $own_host ) ) {
			return self::result( self::INTERNAL );
		}

		foreach ( self::AI_HOSTS as $ai_host => $key ) {
			if ( self::host_is( $host, $ai_host ) ) {
				return self::result( self::AI, $key );
			}
		}

		// utm_source only counts without a referrer (apps, privacy settings). A link that carries
		// utm_source=chatgpt.com but comes from another site is that site's traffic, otherwise any
		// copied link, or anyone on purpose, could raise the AI numbers.
		if ( '' === $host && isset( self::AI_UTM[ $utm_source ] ) ) {
			return self::result( self::AI, self::AI_UTM[ $utm_source ] );
		}

		if ( in_array( $utm_medium, self::OTHER_MEDIUMS, true ) ) {
			return self::result( self::OTHER );
		}

		if ( '' === $host ) {
			return self::result( self::DIRECT );
		}

		if ( 0 === strpos( strtolower( (string) $referrer ), 'android-app://com.google.android.googlequicksearchbox' ) ) {
			return self::result( self::SEARCH, '', 'google' );
		}

		$engine = self::key_matching( $host, self::SEARCH_PATTERNS );
		if ( '' !== $engine ) {
			return self::result( self::SEARCH, '', $engine );
		}

		$network = self::key_matching( $host, self::SOCIAL_PATTERNS );
		if ( '' !== $network ) {
			return self::result( self::SOCIAL, '', $network );
		}

		return self::result( self::REFERRAL, '', substr( $host, 0, self::MAX_DETAIL ) );
	}

	/**
	 * A campaign name from utm_campaign, ready to be stored: lowercase, no control characters, at most
	 * MAX_DETAIL characters. '' when there is none or when it looks like an e-mail address or an ID
	 * (long digit run, long mixed hex run, UUID), because newsletter and CRM tools sometimes put the
	 * recipient into the parameter.
	 */
	public static function campaign( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$clean = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		if ( ! is_string( $clean ) ) {
			return ''; // not valid UTF-8
		}
		$value = trim( $clean );
		if ( '' === $value || false !== strpos( $value, '@' ) || self::looks_like_id( $value ) ) {
			return '';
		}
		return function_exists( 'mb_substr' )
			? mb_substr( mb_strtolower( $value, 'UTF-8' ), 0, self::MAX_DETAIL, 'UTF-8' )
			: substr( strtolower( $value ), 0, self::MAX_DETAIL );
	}

	/** Six or more digits in a row, a hex run of 16+ with digits and letters, or a UUID. */
	public static function looks_like_id( $value ) {
		return 1 === preg_match( '/\d{6,}|(?=[0-9a-f]*\d)(?=[0-9a-f]*[a-f])\b[0-9a-f]{16,}\b|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', (string) $value );
	}

	/** Lowercase host without "www.", or '' when the referrer is empty or unparsable. */
	public static function host_of( $referrer ) {
		$referrer = trim( (string) $referrer );
		if ( '' === $referrer ) {
			return '';
		}
		$host = parse_url( $referrer, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, also used outside WordPress in tests.
		if ( ! is_string( $host ) || '' === $host ) {
			// android-app://com.example has the package name as host; anything else is junk.
			return '';
		}
		$host = strtolower( $host );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	public static function same_host( $host, $own_host ) {
		$own_host = strtolower( (string) $own_host );
		$own_host = 0 === strpos( $own_host, 'www.' ) ? substr( $own_host, 4 ) : $own_host;
		return '' !== $own_host && $host === $own_host;
	}

	private static function host_is( $host, $needle ) {
		if ( '' === $host ) {
			return false;
		}
		if ( $host === $needle ) {
			return true;
		}
		$suffix = '.' . $needle;
		return strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix;
	}

	/** Key of the first pattern that matches the host, or ''. */
	private static function key_matching( $host, array $patterns ) {
		foreach ( $patterns as $key => $pattern ) {
			if ( preg_match( $pattern, $host ) ) {
				return $key;
			}
		}
		return '';
	}

	private static function result( $source, $ai = '', $detail = '' ) {
		return array(
			'source' => $source,
			'ai'     => $ai,
			'detail' => '' !== $detail ? $detail : $ai,
		);
	}
}
