<?php
/**
 * Counts page views on the server, without cookies or personal data.
 *
 * Runs in PHP, so a page served from a full-page cache is not seen. For such
 * sites the beacon method counts in the browser instead (see Horamic_Beacon).
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Tracker {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_track' ), 99 );
	}

	public static function maybe_track() {
		if ( ! Horamic_Settings::is_tracking_enabled() ) {
			return;
		}
		// With the beacon method the browser reports the view (see Horamic_Beacon), so PHP must not count it too.
		if ( 'beacon' === Horamic_Settings::tracking_method() ) {
			return;
		}
		if ( ! self::is_countable_request() ) {
			return;
		}
		if ( ! self::is_countable_visitor() ) {
			return;
		}

		$url = self::current_url();
		if ( '' === $url ) {
			return;
		}

		// Read-only campaign parameters, nothing is acted on, so no nonce.
		$query = array(
			'utm_source' => isset( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'utm_medium' => isset( $_GET['utm_medium'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_medium'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);

		$campaign = isset( $_GET['utm_campaign'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_campaign'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$own_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$class    = Horamic_Source_Classifier::classify( self::server_var( 'HTTP_REFERER' ), $own_host, $query );

		Horamic_Storage::increment( $url, $class['source'], $class['ai'] );
		Horamic_Source_Detail::record( $url, $class, $campaign );
		Horamic_Hours::record( $class['source'] );

		if ( Horamic_Source_Classifier::INTERNAL === $class['source'] ) {
			// Not server_var(): sanitize_text_field() would drop percent-encoded octets from the path.
			$raw_ref = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			Horamic_Flow::record( $raw_ref, $url, $own_host );
		}
	}

	/**
	 * Request headers only: no bots, no Do Not Track / Global Privacy Control, no prefetch.
	 * Shared by the PHP tracker and the beacon, whose request carries the visitor's headers.
	 */
	public static function is_countable_visitor() {
		if ( Horamic_Bot_Filter::is_bot( self::server_var( 'HTTP_USER_AGENT' ) ) ) {
			return false;
		}
		if ( Horamic_Settings::respects_dnt() && ( '1' === self::server_var( 'HTTP_DNT' ) || '1' === self::server_var( 'HTTP_SEC_GPC' ) ) ) {
			return false;
		}
		// Browser prefetch/prerender is not a view.
		$purpose = strtolower( self::server_var( 'HTTP_SEC_PURPOSE' ) . ' ' . self::server_var( 'HTTP_PURPOSE' ) );
		return false === strpos( $purpose, 'prefetch' ) && false === strpos( $purpose, 'prerender' );
	}

	/**
	 * Real page requests by visitors only: no admin, editors, feeds, previews,
	 * REST/AJAX/cron, errors or search result pages.
	 */
	public static function is_countable_request() {
		if ( 'GET' !== strtoupper( self::server_var( 'REQUEST_METHOD' ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( is_feed() || is_robots() || is_trackback() || is_embed() || is_preview() || is_customize_preview() || is_404() || is_search() ) {
			return false;
		}
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return false;
		}
		return is_singular() || is_front_page() || is_home() || is_archive();
	}

	/** Canonical URL of the current page, without query string or fragment. */
	public static function current_url() {
		global $wp;

		if ( is_singular() ) {
			$url = get_permalink( get_queried_object_id() );
			if ( is_string( $url ) && '' !== $url ) {
				return self::strip_query( $url );
			}
		}

		$request = isset( $wp->request ) ? (string) $wp->request : '';
		return user_trailingslashit( home_url( '/' . ltrim( $request, '/' ) ) );
	}

	private static function strip_query( $url ) {
		$pos = strpos( $url, '?' );
		return false === $pos ? $url : substr( $url, 0, $pos );
	}

	private static function server_var( $name ) {
		return isset( $_SERVER[ $name ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
}
