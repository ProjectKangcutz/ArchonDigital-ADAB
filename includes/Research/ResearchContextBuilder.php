<?php
/**
 * Validates, normalizes, deduplicates, and sanitizes research provider
 * sources into an untrusted-data ResearchContext (Stage 4).
 *
 * Security invariants:
 * - Never makes direct HTTP requests to result URLs.
 * - Accepts strictly http/https URLs without embedded credentials.
 * - Rejects localhost, .local/.internal, obfuscated numeric IPs, IPv4 private/
 *   loopback/link-local/CGNAT/reserved ranges, and IPv6 loopback/ULA/link-local/
 *   IPv4-mapped private addresses.
 * - Strips URL fragments and tracking parameters (utm_*, fbclid, gclid, etc.).
 * - Deduplicates sources deterministically by SHA-256 of normalized URL.
 * - Strips HTML tags, control chars, and delimiter chars (`<`, `>`) to harden
 *   prompt context boundaries, and clamps per-snippet & total context budgets.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Research;

defined( 'ABSPATH' ) || exit;

final class ResearchContextBuilder {

	public const MAX_SOURCES             = 8;
	public const MAX_TITLE_CHARS         = 255;
	public const MAX_SNIPPET_CHARS       = 500;
	public const MAX_DATE_CHARS          = 64;
	public const MAX_TOTAL_CONTEXT_CHARS = 4000;

	private const TRACKING_PARAMS = array(
		'fbclid',
		'gclid',
		'gbraid',
		'wbraid',
		'mc_cid',
		'mc_eid',
		'igshid',
		'ref_src',
		'_ga',
		'_gl',
	);

	public static function build(
		ResearchResult $result,
		KeywordAnalysisResult $keyword_analysis,
		string $research_token
	): ResearchContext {
		$sources         = array();
		$allowed_urls    = array();
		$seen_hashes     = array();
		$rejected_count  = 0;
		$duplicate_count = 0;
		$total_chars     = 0;

		foreach ( $result->sources as $item ) {
			if ( ! ( $item instanceof ResearchSourceItem ) ) {
				$rejected_count++;
				continue;
			}

			$normalized_url = self::normalize_and_validate_url( $item->url );
			if ( $normalized_url === null ) {
				$rejected_count++;
				continue;
			}

			$url_hash = hash( 'sha256', $normalized_url );
			if ( isset( $seen_hashes[ $url_hash ] ) ) {
				$duplicate_count++;
				continue;
			}

			$title   = self::sanitize_text( $item->title, self::MAX_TITLE_CHARS );
			$snippet = self::sanitize_text( $item->snippet, self::MAX_SNIPPET_CHARS );
			$domain  = self::extract_host( $normalized_url );
			if ( $domain === '' ) {
				$rejected_count++;
				continue;
			}

			if ( $title === '' && $snippet === '' ) {
				$rejected_count++;
				continue;
			}
			if ( $title === '' ) {
				$title = $domain;
			}

			$snippet_len = self::str_len( $snippet );
			$remaining   = self::MAX_TOTAL_CONTEXT_CHARS - $total_chars;
			if ( $remaining <= 0 ) {
				break;
			}
			if ( $snippet_len > $remaining ) {
				if ( $remaining < 80 ) {
					break;
				}
				$snippet     = self::truncate_clean( $snippet, $remaining );
				$snippet_len = self::str_len( $snippet );
			}

			$seen_hashes[ $url_hash ] = true;
			$source_id                = 'S' . ( count( $sources ) + 1 );
			$published_date           = self::sanitize_published_date( $item->published_date );

			$score = $item->relevance_score !== null
				? max( 0.0, min( 1.0, (float) $item->relevance_score ) )
				: null;

			$sources[]      = new ResearchSourceItem(
				$normalized_url,
				$title,
				$snippet,
				$domain,
				$score,
				$published_date,
				null, // No raw content retained.
				$item->provider !== '' ? $item->provider : $result->provider,
				$url_hash,
				$source_id,
				$item->fetched_at
			);
			$allowed_urls[] = $normalized_url;
			$total_chars   += $snippet_len;

			if ( count( $sources ) >= self::MAX_SOURCES ) {
				break;
			}
		}

		return new ResearchContext(
			$result->query,
			$result->provider,
			$research_token,
			$sources,
			$allowed_urls,
			$keyword_analysis,
			$rejected_count,
			$duplicate_count
		);
	}

	/**
	 * Validate and canonicalize a source URL. Returns null if unsafe/invalid.
	 */
	public static function normalize_and_validate_url( string $raw_url ): ?string {
		$trimmed = trim( $raw_url );
		if ( $trimmed === '' || strlen( $trimmed ) > 2048 ) {
			return null;
		}
		if ( preg_match( '/[\x00-\x20\x7F<>"{}|\\\\^`]/', $trimmed ) === 1 ) {
			return null;
		}

		$parts = function_exists( 'wp_parse_url' )
			? wp_parse_url( $trimmed )
			: parse_url( $trimmed );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}

		// Reject embedded credentials (user:pass@host).
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( $scheme !== 'http' && $scheme !== 'https' ) {
			return null;
		}

		$host = self::validate_public_host( (string) $parts['host'] );
		if ( $host === null ) {
			return null;
		}

		$port_suffix = '';
		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
			if ( $port < 1 || $port > 65535 ) {
				return null;
			}
			if ( ! ( $scheme === 'http' && $port === 80 ) && ! ( $scheme === 'https' && $port === 443 ) ) {
				$port_suffix = ':' . $port;
			}
		}

		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		if ( $path === '' ) {
			$path = '/';
		}

		$query_suffix = '';
		if ( isset( $parts['query'] ) && $parts['query'] !== '' ) {
			parse_str( (string) $parts['query'], $query_params );
			if ( is_array( $query_params ) && ! empty( $query_params ) ) {
				$filtered = self::strip_tracking_params( $query_params );
				if ( ! empty( $filtered ) ) {
					ksort( $filtered );
					$built = http_build_query( $filtered, '', '&', PHP_QUERY_RFC3986 );
					if ( $built !== '' ) {
						$query_suffix = '?' . $built;
					}
				}
			}
		}

		// Note: #fragment is deliberately stripped.
		return $scheme . '://' . $host . $port_suffix . $path . $query_suffix;
	}

	/**
	 * Reject localhost, private/loopback/link-local/ULA IPs, and invalid hostnames.
	 */
	public static function validate_public_host( string $raw_host ): ?string {
		$host = strtolower( trim( $raw_host ) );
		if ( $host === '' || strlen( $host ) > 253 ) {
			return null;
		}

		$is_bracketed_v6 = strlen( $host ) >= 2 && $host[0] === '[' && substr( $host, -1 ) === ']';
		$bare_host       = $is_bracketed_v6 ? substr( $host, 1, -1 ) : $host;
		$bare_host       = rtrim( $bare_host, '.' );

		if ( $bare_host === '' ) {
			return null;
		}

		$blocked_names = array( 'localhost', 'ip6-localhost', 'ip6-loopback' );
		if (
			in_array( $bare_host, $blocked_names, true )
			|| substr( $bare_host, -10 ) === '.localhost'
			|| substr( $bare_host, -6 ) === '.local'
			|| substr( $bare_host, -9 ) === '.internal'
			|| substr( $bare_host, -12 ) === '.localdomain'
		) {
			return null;
		}

		// Block obfuscated integer/hex/octal IPv4 forms (e.g., 2130706433, 0x7f000001, 0177.0.0.1).
		if ( ctype_digit( $bare_host ) || preg_match( '/^(?:0x[0-9a-f]+|0[0-7]+)(?:\.|$)/i', $bare_host ) === 1 ) {
			return null;
		}

		if ( filter_var( $bare_host, FILTER_VALIDATE_IP ) !== false ) {
			if ( ! self::is_public_ip( $bare_host ) ) {
				return null;
			}
			return filter_var( $bare_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) !== false
				? '[' . $bare_host . ']'
				: $bare_host;
		}

		if ( $is_bracketed_v6 ) {
			return null;
		}

		// Require valid public-style hostname with at least one dot and valid TLD.
		if ( preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $bare_host ) !== 1 ) {
			return null;
		}

		return $bare_host;
	}

	public static function is_public_ip( string $ip ): bool {
		$packed = @inet_pton( $ip );
		if ( ! is_string( $packed ) ) {
			return false;
		}

		if ( strlen( $packed ) === 4 ) {
			return self::is_public_ipv4_bytes( $packed );
		}

		if ( strlen( $packed ) === 16 ) {
			// Unspecified (::) or Loopback (::1).
			if ( $packed === str_repeat( "\x00", 16 ) || $packed === str_repeat( "\x00", 15 ) . "\x01" ) {
				return false;
			}

			$first_byte = ord( $packed[0] );
			$second_byte = ord( $packed[1] );

			// fc00::/7 Unique Local Address (ULA).
			if ( ( $first_byte & 0xfe ) === 0xfc ) {
				return false;
			}

			// fe80::/10 Link-local.
			if ( $first_byte === 0xfe && ( $second_byte & 0xc0 ) === 0x80 ) {
				return false;
			}

			// ff00::/8 Multicast.
			if ( $first_byte === 0xff ) {
				return false;
			}

			// ::ffff:0:0/96 IPv4-mapped IPv6 — validate embedded IPv4 bytes.
			if ( substr( $packed, 0, 12 ) === str_repeat( "\x00", 10 ) . "\xff\xff" ) {
				return self::is_public_ipv4_bytes( substr( $packed, 12, 4 ) );
			}

			return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) !== false;
		}

		return false;
	}

	private static function is_public_ipv4_bytes( string $bytes ): bool {
		if ( strlen( $bytes ) !== 4 ) {
			return false;
		}
		$b0 = ord( $bytes[0] );
		$b1 = ord( $bytes[1] );

		// 0.0.0.0/8, 10.0.0.0/8, 127.0.0.0/8.
		if ( $b0 === 0 || $b0 === 10 || $b0 === 127 ) {
			return false;
		}
		// 100.64.0.0/10 (Carrier-Grade NAT / shared address space).
		if ( $b0 === 100 && $b1 >= 64 && $b1 <= 127 ) {
			return false;
		}
		// 169.254.0.0/16 (Link-local / cloud metadata).
		if ( $b0 === 169 && $b1 === 254 ) {
			return false;
		}
		// 172.16.0.0/12 (Private).
		if ( $b0 === 172 && $b1 >= 16 && $b1 <= 31 ) {
			return false;
		}
		// 192.168.0.0/16 (Private).
		if ( $b0 === 192 && $b1 === 168 ) {
			return false;
		}
		// 192.0.0.0/24, 192.0.2.0/24, 198.18.0.0/15, 198.51.100.0/24, 203.0.113.0/24, 224.0.0.0/4+.
		if ( $b0 >= 224 ) {
			return false;
		}

		$ip = inet_ntop( $bytes );
		if ( ! is_string( $ip ) ) {
			return false;
		}

		return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) !== false;
	}

	/**
	 * @param array<string|int,mixed> $params
	 * @return array<string|int,mixed>
	 */
	private static function strip_tracking_params( array $params ): array {
		$clean = array();
		foreach ( $params as $key => $val ) {
			$key_str = strtolower( (string) $key );
			if ( strpos( $key_str, 'utm_' ) === 0 || in_array( $key_str, self::TRACKING_PARAMS, true ) ) {
				continue;
			}
			$clean[ $key ] = $val;
		}
		return $clean;
	}

	private static function extract_host( string $normalized_url ): string {
		$host = function_exists( 'wp_parse_url' )
			? (string) wp_parse_url( $normalized_url, PHP_URL_HOST )
			: (string) parse_url( $normalized_url, PHP_URL_HOST );
		return substr( strtolower( trim( $host ) ), 0, 191 );
	}

	public static function sanitize_published_date( ?string $raw_date ): ?string {
		if ( $raw_date === null ) {
			return null;
		}
		$clean = self::sanitize_text( $raw_date, self::MAX_DATE_CHARS );
		if ( $clean === '' ) {
			return null;
		}
		if ( preg_match( '/\d{4}/', $clean ) !== 1 || strtotime( $clean ) === false ) {
			return null;
		}
		return $clean;
	}

	public static function sanitize_text( string $text, int $max_chars ): string {
		$decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain   = function_exists( 'wp_strip_all_tags' )
			? wp_strip_all_tags( $decoded, true )
			: strip_tags( $decoded );
		$plain   = str_replace( array( '<', '>' ), '', $plain );
		$plain   = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $plain );
		$plain   = (string) preg_replace( '/\s+/u', ' ', $plain );
		$plain   = trim( $plain );
		return self::truncate_clean( $plain, $max_chars );
	}

	private static function str_len( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	private static function truncate_clean( string $text, int $max_chars ): string {
		if ( $max_chars <= 0 || $text === '' ) {
			return '';
		}
		if ( self::str_len( $text ) <= $max_chars ) {
			return $text;
		}
		if ( function_exists( 'mb_substr' ) ) {
			return trim( mb_substr( $text, 0, $max_chars, 'UTF-8' ) );
		}
		return trim( substr( $text, 0, $max_chars ) );
	}
}
