<?php
/**
 * Talks to the hosted alt-text service. Sends the image bytes (downscaled to 768px), the product name and attributes.
 *
 * @package altquill-alt-text
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Catalt_Client {

	const MAX_EDGE = 768;

	/**
	 * Read an attachment's image, downscaled, as raw bytes. Returns WP_Error on failure.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return string|WP_Error
	 */
	public static function image_bytes( $attachment_id ) {
		$path = get_attached_file( $attachment_id );
		if ( ! $path || ! file_exists( $path ) ) {
			return new WP_Error( 'catalt_no_file', __( 'Image file not found.', 'altquill-alt-text' ) );
		}
		$editor = wp_get_image_editor( $path );
		if ( ! is_wp_error( $editor ) ) {
			$size = $editor->get_size();
			if ( $size['width'] > self::MAX_EDGE || $size['height'] > self::MAX_EDGE ) {
				$editor->resize( self::MAX_EDGE, self::MAX_EDGE, false );
			}
			$tmp   = wp_tempnam( 'catalt' ) . '.jpg';
			$saved = $editor->save( $tmp, 'image/jpeg' );
			if ( ! is_wp_error( $saved ) && file_exists( $saved['path'] ) ) {
				$bytes = file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				wp_delete_file( $saved['path'] );
				wp_delete_file( preg_replace( '/\.jpg$/', '', $tmp ) );
				if ( false !== $bytes ) {
					return $bytes;
				}
			}
		}
		if ( filesize( $path ) > 8 * 1024 * 1024 ) {
			return new WP_Error( 'catalt_too_large', __( 'Image is too large to send.', 'altquill-alt-text' ) );
		}
		return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Request alt text. Returns the decoded response array or WP_Error.
	 *
	 * @param string $bytes   Image bytes.
	 * @param array  $context product_name, attributes.
	 * @param array  $settings Plugin settings.
	 * @return array|WP_Error
	 */
	public static function generate( $bytes, $context, $settings ) {
		$body = array(
			'image_base64' => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'product_name' => (string) $context['product_name'],
			'attributes'   => (object) $context['attributes'],
			'lang'         => Catalt_Plugin::language( $settings ),
			'want_title'   => ! empty( $settings['want_title'] ),
			'want_caption' => ! empty( $settings['want_caption'] ),
		);
		return self::request( 'POST', '/v1/alt-text', $settings, wp_json_encode( $body ) );
	}

	/**
	 * One-click free signup. Sends only the email the administrator confirmed and their acceptance of the terms.
	 * Returns array( api_key, plan, limit ) or WP_Error with a message the administrator can act on.
	 *
	 * @param string $email    Account email.
	 * @param array  $settings Plugin settings (service URL).
	 * @return array|WP_Error
	 */
	public static function signup( $email, $settings ) {
		$base_url = untrailingslashit( empty( $settings['service_url'] ) ? 'https://api.altquill.com' : $settings['service_url'] );
		if ( ! self::is_secure_or_local( $base_url ) ) {
			return new WP_Error( 'catalt_insecure_transport', __( 'Service URL must use HTTPS for remote endpoints. Plain HTTP is only permitted for local development.', 'altquill-alt-text' ) );
		}
		$response = wp_remote_post(
			$base_url . '/v1/keys/plugin',
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'      => 'application/json',
					'X-AltQuill-Client' => 'wordpress-plugin/' . CATALT_VERSION,
				),
				'body'        => wp_json_encode(
					array(
						'email'        => $email,
						'accept_terms' => true,
					)
				),
			)
		);
		$manual = __( 'You can also get a free key at altquill.com/get-key and paste it in Settings.', 'altquill-alt-text' );
		if ( is_wp_error( $response ) ) {
			/* translators: 1: error detail, 2: fallback instruction */
			return new WP_Error( 'catalt_unreachable', sprintf( __( 'Could not reach the AltQuill service (%1$s). %2$s', 'altquill-alt-text' ), $response->get_error_message(), $manual ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 201 === $code && is_array( $data ) && ! empty( $data['api_key'] ) && is_string( $data['api_key'] ) ) {
			return $data;
		}
		$error    = is_array( $data ) && isset( $data['error'] ) ? (string) $data['error'] : '';
		$messages = array(
			'key_already_issued'   => __( 'This email already has an AltQuill key. Paste that key in Settings, or start free with a different email address.', 'altquill-alt-text' ),
			'signup_rate_limited'  => __( 'Too many sign-ups from this network in the last hour. Please try again later.', 'altquill-alt-text' ) . ' ' . $manual,
			'valid_email_required' => __( 'Please enter a valid email address.', 'altquill-alt-text' ),
			'terms_required'       => __( 'Please tick the box to accept the Terms and Privacy policy.', 'altquill-alt-text' ),
		);
		if ( isset( $messages[ $error ] ) ) {
			return new WP_Error( 'catalt_signup_' . $error, $messages[ $error ] );
		}
		/* translators: 1: HTTP status, 2: fallback instruction */
		return new WP_Error( 'catalt_signup_failed', sprintf( __( 'Free sign-up is not available right now (HTTP %1$d). %2$s', 'altquill-alt-text' ), $code, $manual ) );
	}

	/**
	 * Current month's usage for this site's key.
	 *
	 * @param array $settings Plugin settings.
	 * @return array|WP_Error
	 */
	public static function usage( $settings ) {
		return self::request( 'GET', '/v1/usage', $settings, null );
	}

	/**
	 * Check whether a service URL uses secure HTTPS or is an explicit local-development endpoint.
	 *
	 * @param string $url URL to validate.
	 * @return bool
	 */
	public static function is_secure_or_local( $url ) {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		$scheme = strtolower( $parsed['scheme'] );
		$host   = strtolower( $parsed['host'] );

		if ( 'https' === $scheme ) {
			return true;
		}

		if ( 'http' === $scheme && self::is_local_host( $host ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Check whether a host is an explicit local-development host.
	 *
	 * @param string $host Hostname or IP.
	 * @return bool
	 */
	public static function is_local_host( $host ) {
		$host = trim( $host, '[]' );
		if ( 'localhost' === $host || '127.0.0.1' === $host || '::1' === $host ) {
			return true;
		}
		if ( 0 === strpos( $host, '127.' ) && false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Resolve a redirect Location header relative to the request URL.
	 *
	 * @param string $location Location header value.
	 * @param string $base_url Request URL.
	 * @return string
	 */
	private static function make_absolute_url( $location, $base_url ) {
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$base_parts = wp_parse_url( $base_url );
		$scheme     = isset( $base_parts['scheme'] ) ? $base_parts['scheme'] : 'https';
		$host       = isset( $base_parts['host'] ) ? $base_parts['host'] : '';
		$port       = isset( $base_parts['port'] ) ? ':' . $base_parts['port'] : '';
		$prefix     = $scheme . '://' . $host . $port;

		if ( 0 === strpos( $location, '/' ) ) {
			return $prefix . $location;
		}
		$path = isset( $base_parts['path'] ) ? dirname( $base_parts['path'] ) : '';
		$path = '/' === $path ? '/' : trailingslashit( $path );
		return $prefix . $path . $location;
	}

	private static function request( $method, $path, $settings, $body ) {
		if ( empty( $settings['api_key'] ) || empty( $settings['service_url'] ) ) {
			return new WP_Error( 'catalt_not_configured', __( 'Add your API key in Settings > AltQuill Alt Text.', 'altquill-alt-text' ) );
		}
		$base_url = untrailingslashit( $settings['service_url'] );
		if ( ! self::is_secure_or_local( $base_url ) ) {
			return new WP_Error(
				'catalt_insecure_transport',
				__( 'Service URL must use HTTPS for remote endpoints. Plain HTTP is only permitted for local development.', 'altquill-alt-text' )
			);
		}

		$url        = $base_url . $path;
		$orig_parts = wp_parse_url( $url );
		$redirects  = 0;
		$max_redir  = 3;

		while ( true ) {
			$args = array(
				'method'      => $method,
				'timeout'     => 100,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $settings['api_key'],
					'Content-Type'  => 'application/json',
				),
			);
			if ( null !== $body ) {
				$args['body'] = $body;
			}
			$response = wp_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'catalt_unreachable',
					/* translators: %s: error detail from WordPress HTTP */
					sprintf( __( 'Could not reach the AltQuill service: %s. It will be tried again next time.', 'altquill-alt-text' ), $response->get_error_message() )
				);
			}
			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( $code >= 300 && $code < 400 ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				if ( ! empty( $location ) && $redirects < $max_redir ) {
					++$redirects;
					$target_url   = self::make_absolute_url( $location, $url );
					$target_parts = wp_parse_url( $target_url );

					if ( ! self::is_secure_or_local( $target_url ) ) {
						return new WP_Error(
							'catalt_insecure_redirect',
							__( 'Refusing to follow redirect to insecure HTTP transport.', 'altquill-alt-text' )
						);
					}

					$orig_host   = isset( $orig_parts['host'] ) ? strtolower( $orig_parts['host'] ) : '';
					$target_host = isset( $target_parts['host'] ) ? strtolower( $target_parts['host'] ) : '';
					$orig_port   = isset( $orig_parts['port'] ) ? (int) $orig_parts['port'] : ( 'https' === strtolower( $orig_parts['scheme'] ) ? 443 : 80 );
					$target_port = isset( $target_parts['port'] ) ? (int) $target_parts['port'] : ( 'https' === strtolower( $target_parts['scheme'] ) ? 443 : 80 );

					if ( $orig_host !== $target_host || $orig_port !== $target_port ) {
						return new WP_Error(
							'catalt_cross_origin_redirect',
							__( 'Refusing to follow cross-origin redirect with bearer credentials.', 'altquill-alt-text' )
						);
					}

					if ( in_array( $code, array( 302, 303 ), true ) && 'POST' === $method ) {
						$method = 'GET';
						$body   = null;
					}
					$url = $target_url;
					continue;
				}
			}
			break;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'catalt_bad_response', __( 'The service returned an unreadable response.', 'altquill-alt-text' ) );
		}
		if ( 200 !== $code ) {
			$messages = array(
				401 => __( 'The API key was not accepted. Check it in Settings > AltQuill Alt Text.', 'altquill-alt-text' ),
				402 => __( 'This month\'s image allowance is used up. Generation is paused and nothing was charged.', 'altquill-alt-text' ),
				413 => __( 'This image is too large to send.', 'altquill-alt-text' ),
				415 => __( 'This file type cannot be read as an image (JPEG, PNG, GIF or WebP are supported).', 'altquill-alt-text' ),
				429 => __( 'Too many requests at once; it will be tried again shortly.', 'altquill-alt-text' ),
				502 => __( 'The service could not write a suggestion for this image. It will be tried again next time.', 'altquill-alt-text' ),
				503 => __( 'The service is busy right now. It will be tried again shortly.', 'altquill-alt-text' ),
			);
			$msg = isset( $messages[ $code ] ) ? $messages[ $code ] : sprintf(
				/* translators: %d: HTTP status code */
				__( 'The service returned an error (HTTP %d).', 'altquill-alt-text' ),
				$code
			);
			return new WP_Error( 'catalt_http_' . $code, $msg, $data );
		}
		return $data;
	}
}
