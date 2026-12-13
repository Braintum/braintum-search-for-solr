<?php
/**
 * Sends Solr requests through the WordPress HTTP API.
 *
 * @package BraintumSearch
 */

namespace BraintumSearch\Backend\Solr;

use BraintumSearch\Contracts\Result;

/**
 * The default sender, and the one to prefer wherever it is available.
 *
 * Going through `wp_remote_request()` means a site's HTTP filters, proxy
 * settings and transport overrides all apply to Solr traffic, which is what an
 * administrator expects of a plugin's outbound requests.
 *
 * @since 1.0.0
 */
final class WpHttpSender implements Sender {

	/**
	 * Whether this sender can run in the current process.
	 *
	 * False in a process that has not loaded the HTTP API, such as a
	 * `SHORTINIT` boot. Requests then fail with a stable code rather than a
	 * fatal error.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return function_exists( 'wp_remote_request' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string               $method     HTTP method.
	 * @param string               $url        Absolute URL.
	 * @param array<string,string> $headers    Headers as name => value.
	 * @param string|null          $body       Request body, or null.
	 * @param int                  $timeout    Seconds to wait.
	 * @param bool                 $verify_tls Whether to verify TLS.
	 * @param int                  $max_bytes  Largest body to accept.
	 * @param string[]             $addresses  Validated addresses of the host.
	 * @return Result
	 */
	public function send(
		string $method,
		string $url,
		array $headers,
		?string $body,
		int $timeout,
		bool $verify_tls,
		int $max_bytes,
		array $addresses
	): Result {
		if ( ! self::is_available() ) {
			return Result::failure( 'no_transport', 'The WordPress HTTP API is unavailable.' );
		}

		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- See EndpointValidator.
		$host  = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
		$https = is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' );
		$pin   = null;

		// An IP literal needs no lookup, so there is nothing to pin.
		if ( false === filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
			if ( '' === $host || array() === $addresses ) {
				return Result::failure( 'unresolvable', 'The host has no validated address to connect to.' );
			}

			if ( $https && $verify_tls && ! self::has_curl() ) {
				// The streams transport takes the name it checks the certificate
				// against from the address it connects to, so it can honour the
				// pin or the certificate but not both. Refused, not sent unpinned.
				return Result::failure( 'no_transport', 'Connecting to a host name over HTTPS needs the PHP cURL extension.' );
			}

			$pin = new AddressPin( $host, (int) ( $parts['port'] ?? ( $https ? 443 : 80 ) ), $addresses );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => $verify_tls,
			'headers'     => $headers,
		);

		if ( null !== $body ) {
			$args['body'] = $body;
		}

		if ( null !== $pin ) {
			$pin->attach();
		}

		try {
			$response = wp_remote_request( $url, $args );
		} finally {
			if ( null !== $pin ) {
				$pin->detach();
			}
		}

		if ( is_wp_error( $response ) ) {
			// The prototype checked whether the body was false, which it never
			// is, and so reported every network failure as a success.
			$message = $response->get_error_message();

			return Result::failure(
				self::classify( $message ),
				$message
			);
		}

		return Result::success(
			array(
				'status' => (int) wp_remote_retrieve_response_code( $response ),
				'body'   => (string) wp_remote_retrieve_body( $response ),
			)
		);
	}

	/**
	 * Whether WordPress will use cURL for an HTTPS request.
	 *
	 * @return bool
	 */
	private static function has_curl(): bool {
		return \WpOrg\Requests\Transport\Curl::test( array( \WpOrg\Requests\Capability::SSL => true ) );
	}

	/**
	 * Map a WordPress HTTP error message to a stable code.
	 *
	 * The message text varies by transport and by PHP version, so callers must
	 * never branch on it. They branch on these codes instead.
	 *
	 * @param string $message Error message.
	 * @return string
	 */
	private static function classify( string $message ): string {
		$lower = strtolower( $message );

		if ( false !== strpos( $lower, 'timed out' ) || false !== strpos( $lower, 'timeout' ) ) {
			return 'timeout';
		}

		if ( false !== strpos( $lower, 'certificate' ) || false !== strpos( $lower, 'ssl' ) ) {
			return 'tls_failed';
		}

		if ( false !== strpos( $lower, 'resolve' ) ) {
			return 'unresolvable';
		}

		return 'unreachable';
	}
}
