<?php
/**
 * Decides whether a User-Agent is a bot/crawler that must not count as a page view.
 *
 * Pure logic, no WordPress calls. Deliberately errs on the side of excluding
 * automated traffic: a human visitor with an exotic UA is lost, but crawler
 * noise never distorts the numbers that decide which pages matter.
 *
 * @package Horamic_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Horamic_Bot_Filter {

	/**
	 * Case-insensitive fragments. Mirrors the crawler registry in SEOApp
	 * (src/lib/aiBots.ts), plus the usual search, SEO-tool and HTTP-library UAs.
	 */
	const PATTERN = '/bot\b|bot[\/;)\s-]|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|curl\/|wget|python-|go-http-client|java\/|okhttp|libwww|scrapy|httpclient|axios|node-fetch|postman|phantomjs|selenium|wp-cron|wordpress\/|jetpack|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|claude-user|anthropic-ai|chatgpt-user|oai-searchbot|perplexity|ccbot|amazonbot|applebot|ia_archiver|archive\.org|diffbot|omgili|timpibot|youbot|imagesiftbot|cohere-ai|meta-externalagent|facebot|google-extended|googleother|mediapartners|adsbot|bingpreview|yandex(?!browser)|baiduspider|duckduckbot|screaming frog|sitebulb|netcraft/i';

	/**
	 * @param string $user_agent Raw User-Agent header.
	 */
	public static function is_bot( $user_agent ) {
		$user_agent = trim( (string) $user_agent );
		if ( '' === $user_agent ) {
			return true;
		}
		// Every AI bot Horamic counts separately (Horamic_Ai_Bots) stays out of the visitor counts, also one whose
		// name the pattern above does not catch.
		return 1 === preg_match( self::PATTERN, $user_agent ) || '' !== Horamic_Ai_Bots::match( $user_agent );
	}
}
