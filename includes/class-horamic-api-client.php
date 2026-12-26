<?php
/**
 * The only place that talks to Horamic. Outbound only: the plugin calls
 * Horamic, Horamic never calls this site.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Api_Client {

	const API_PREFIX = '/api/ingest/v1';

	const DEV_SUFFIXES = array( '.test', '.local', '.localhost' );

	/**
	 * HTTPS only. Plain HTTP to a local development host (localhost, *.test, *.local, *.localhost)
	 * is accepted only while this site itself is in development, so the API key never travels
	 * unencrypted from a live site.
	 *
	 * @param string    $endpoint       Base URL.
	 * @param bool|null $allow_dev_http Null: decided by is_development_site().
	 */
	public static function is_allowed_endpoint( $endpoint, $allow_dev_http = null ) {
		$parts = wp_parse_url( (string) $endpoint );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		if ( 'http' !== $parts['scheme'] ) {
			return false;
		}
		if ( null === $allow_dev_http ) {
			$allow_dev_http = self::is_development_site();
		}
		return $allow_dev_http && self::is_dev_host( $parts['host'] );
	}

	/** localhost, 127.0.0.1 or a reserved local suffix. */
	public static function is_dev_host( $host ) {
		$host = strtolower( (string) $host );
		if ( 'localhost' === $host || '127.0.0.1' === $host ) {
			return true;
		}
		foreach ( self::DEV_SUFFIXES as $suffix ) {
			if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	/** WP_ENVIRONMENT_TYPE local/development, or the site itself runs on a local host. */
	private static function is_development_site() {
		if ( function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return true;
		}
		return self::is_dev_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * @param string     $method GET or POST.
	 * @param string     $path   Path below /api/ingest/v1, e.g. "/handshake".
	 * @param array|null $body   JSON body for POST.
	 * @return array{ok:bool,status:int,data:array,error:string}
	 */
	public static function request( $method, $path, $body = null ) {
		$key      = Horamic_Settings::api_key();
		$endpoint = Horamic_Settings::endpoint();

		if ( '' === $key || '' === $endpoint ) {
			return self::failure( 0, __( 'API key or URL missing.', 'horamic-connector' ) );
		}
		if ( ! self::is_allowed_endpoint( $endpoint ) ) {
			return self::failure( 0, __( 'The Horamic URL must use HTTPS.', 'horamic-connector' ) );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 10,
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => 'HoramicConnector/' . HORAMIC_CONNECTOR_VERSION . '; ' . home_url( '/' ),
			'headers'     => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $endpoint . self::API_PREFIX . $path, $args );
		if ( is_wp_error( $response ) ) {
			return self::failure( 0, $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$json   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status >= 200 && $status < 300 ) {
			$data = ( is_array( $json ) && isset( $json['data'] ) && is_array( $json['data'] ) ) ? $json['data'] : array();
			return array(
				'ok'     => true,
				'status' => $status,
				'data'   => $data,
				'error'  => '',
			);
		}

		$message = ( is_array( $json ) && isset( $json['error']['message'] ) && is_string( $json['error']['message'] ) )
			? $json['error']['message']
			/* translators: %d: HTTP status code */
			: sprintf( __( 'Unexpected response (HTTP %d).', 'horamic-connector' ), $status );

		return self::failure( $status, $message );
	}

	private static function failure( $status, $message ) {
		return array(
			'ok'     => false,
			'status' => (int) $status,
			'data'   => array(),
			'error'  => (string) $message,
		);
	}
}
