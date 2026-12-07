<?php
/**
 * Core: settings, the upload hook, generation, the hold-for-approval queue, and applying approved text.
 *
 * Suggestion state lives in attachment meta:
 *   _catalt_suggestion  array( alt, title, caption, lang, created )
 *   _catalt_status      pending | published | rejected | failed
 *   _catalt_error       last error message (failed only)
 * Nothing is written to _wp_attachment_image_alt until the merchant approves, unless auto-publish is switched on.
 *
 * @package altquill-alt-text
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Catalt_Plugin {

	const OPTION     = 'catalt_settings';
	const USAGE      = 'catalt_usage';
	const SKIP_LOG   = 'catalt_skip_log';
	const CRON_HOOK  = 'catalt_generate';
	const STATUS_KEY = '_catalt_status';
	const SUGG_KEY   = '_catalt_suggestion';
	const ERROR_KEY  = '_catalt_error';
	const REQUEST_KEY = '_catalt_request_id';

	public static function init() {
		add_action( 'add_attachment', array( __CLASS__, 'on_upload' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'generate_for' ) );
		if ( is_admin() ) {
			Catalt_Admin::init();
		}
	}

	public static function defaults() {
		return array(
			'api_key'      => '',
			'service_url'  => 'https://api.altquill.com',
			'lang'         => 'auto',
			'auto_publish' => 0,
			'want_title'   => 0,
			'want_caption' => 0,
			'overwrite'    => 0,
			'on_upload'    => 1,
		);
	}

	public static function settings() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	/** True once the site has an API key (from the one-click start or pasted in Settings). */
	public static function has_key() {
		$settings = self::settings();
		return '' !== trim( (string) $settings['api_key'] );
	}

	/** Language sent to the service: the explicit setting, else the site locale (es_* -> es, anything else -> en). */
	public static function language( $settings ) {
		if ( in_array( $settings['lang'], array( 'en', 'es' ), true ) ) {
			return $settings['lang'];
		}
		return 0 === strpos( get_locale(), 'es' ) ? 'es' : 'en';
	}

	public static function on_upload( $attachment_id ) {
		$settings = self::settings();
		// Without a key a background job can only fail and mark the image failed, so nothing is queued until the
		// merchant starts; images uploaded before that are picked up by "Fill missing alt text".
		if ( empty( $settings['on_upload'] ) || '' === trim( (string) $settings['api_key'] ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}
		// Generate in the background so the upload itself is never slowed by the model.
		wp_schedule_single_event( time(), self::CRON_HOOK, array( (int) $attachment_id ) );
	}

	/** Product name and attributes for an image, when it belongs to a WooCommerce product. */
	public static function context_for( $attachment_id ) {
		$context = array(
			'product_name' => '',
			'attributes'   => array(),
		);
		$product_id = self::product_for( $attachment_id );
		if ( $product_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$context['product_name'] = $product->get_name();
				foreach ( $product->get_attributes() as $key => $attribute ) {
					$label = wc_attribute_label( is_object( $attribute ) ? $attribute->get_name() : $key, $product );
					$value = $product->get_attribute( $key );
					if ( '' !== $value ) {
						$context['attributes'][ $label ] = $value;
					}
				}
			}
		} elseif ( ! $product_id ) {
			$context['product_name'] = self::meaningful_title( $attachment_id );
		}
		return $context;
	}

	/**
	 * The image title, unless WordPress simply copied it from the file name ("IMG_1234", "007-coffee mug"):
	 * a file name tells the model nothing true and leaks into the suggestion.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return string
	 */
	public static function meaningful_title( $attachment_id ) {
		$title = trim( (string) get_the_title( $attachment_id ) );
		$file  = (string) get_attached_file( $attachment_id );
		$stem  = '' === $file ? '' : pathinfo( $file, PATHINFO_FILENAME );
		$norm  = function ( $text ) {
			return preg_replace( '/[^a-z0-9]+/', '', strtolower( remove_accents( (string) $text ) ) );
		};
		$t = $norm( $title );
		$f = $norm( preg_replace( '/-(scaled|rotated|e\d+|\d+x\d+)$/', '', $stem ) );
		if ( '' === $t || ( '' !== $f && 0 === strpos( $f, $t ) ) ) {
			return '';
		}
		return $title;
	}

	public static function product_for( $attachment_id ) {
		$parent = (int) wp_get_post_parent_id( $attachment_id );
		if ( $parent && 'product' === get_post_type( $parent ) ) {
			return $parent;
		}
		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1",
				(string) $attachment_id
			)
		);
		if ( $found && 'product' === get_post_type( (int) $found ) ) {
			return (int) $found;
		}
		// Gallery ids are a comma list; match in PHP so the query stays portable (no FIND_IN_SET).
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_image_gallery' AND meta_value LIKE %s",
				'%' . $wpdb->esc_like( (string) $attachment_id ) . '%'
			)
		);
		$found = 0;
		foreach ( (array) $rows as $row ) {
			if ( in_array( (string) $attachment_id, array_map( 'trim', explode( ',', $row->meta_value ) ), true ) ) {
				$found = (int) $row->post_id;
				break;
			}
		}
		return $found ? (int) $found : 0;
	}

	/**
	 * Generate and store a suggestion for one image. Returns true, or WP_Error.
	 *
	 * @param int      $attachment_id Attachment id.
	 * @param int|null $user_id       Optional initiating user id for authorization.
	 */
	public static function generate_for( $attachment_id, $user_id = null ) {
		$attachment_id = (int) $attachment_id;
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'catalt_not_image', __( 'Not an image.', 'altquill-alt-text' ) );
		}
		if ( $user_id && ! user_can( $user_id, 'edit_post', $attachment_id ) ) {
			return new WP_Error( 'catalt_forbidden', __( 'Not allowed to edit this image.', 'altquill-alt-text' ) );
		}
		$settings = self::settings();
		$bytes    = Catalt_Client::image_bytes( $attachment_id );
		$result   = is_wp_error( $bytes ) ? $bytes : Catalt_Client::generate( $bytes, self::context_for( $attachment_id ), $settings );
		$request_data = is_wp_error( $result ) ? $result->get_error_data() : $result;
		if ( is_array( $request_data ) && isset( $request_data['request_id'] ) && is_string( $request_data['request_id'] ) ) {
			update_post_meta( $attachment_id, self::REQUEST_KEY, substr( sanitize_text_field( $request_data['request_id'] ), 0, 128 ) );
		} else {
			// A local failure or older API response must not retain a previous request's ID.
			delete_post_meta( $attachment_id, self::REQUEST_KEY );
		}
		if ( is_wp_error( $result ) ) {
			update_post_meta( $attachment_id, self::STATUS_KEY, 'failed' );
			update_post_meta( $attachment_id, self::ERROR_KEY, $result->get_error_message() );
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['used'], $data['limit'] ) ) {
				self::store_usage( $data );
			}
			return $result;
		}
		if ( isset( $result['usage'] ) ) {
			self::store_usage( $result['usage'] );
		}
		$suggestion = array(
			'alt'     => sanitize_text_field( $result['alt'] ),
			'title'   => isset( $result['title'] ) ? sanitize_text_field( $result['title'] ) : '',
			'caption' => isset( $result['caption'] ) ? sanitize_text_field( $result['caption'] ) : '',
			'lang'    => sanitize_key( $result['lang'] ),
			'created' => time(),
		);
		update_post_meta( $attachment_id, self::SUGG_KEY, $suggestion );
		delete_post_meta( $attachment_id, self::ERROR_KEY );
		update_post_meta( $attachment_id, self::STATUS_KEY, 'pending' );
		if ( ! empty( $settings['auto_publish'] ) ) {
			self::approve( $attachment_id, null, $user_id );
		}
		return true;
	}

	/** Write the held suggestion to the image. Existing alt text is kept unless "overwrite" is on. */
	public static function approve( $attachment_id, $edited_alt = null, $user_id = null ) {
		$attachment_id = (int) $attachment_id;
		if ( $user_id && ! user_can( $user_id, 'edit_post', $attachment_id ) ) {
			return new WP_Error( 'catalt_forbidden', __( 'Not allowed to edit this image.', 'altquill-alt-text' ) );
		}
		$suggestion = get_post_meta( $attachment_id, self::SUGG_KEY, true );
		if ( ! is_array( $suggestion ) || empty( $suggestion['alt'] ) ) {
			return new WP_Error( 'catalt_no_suggestion', __( 'No suggestion to approve.', 'altquill-alt-text' ) );
		}
		$settings = self::settings();
		$alt      = null === $edited_alt ? $suggestion['alt'] : sanitize_text_field( $edited_alt );
		$alt      = mb_substr( $alt, 0, 125 );
		$existing = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		if ( '' === trim( $existing ) || ! empty( $settings['overwrite'] ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		}
		$post_update = array( 'ID' => $attachment_id );
		if ( ! empty( $settings['want_title'] ) && ! empty( $suggestion['title'] ) ) {
			$post_update['post_title'] = $suggestion['title'];
		}
		if ( ! empty( $settings['want_caption'] ) && ! empty( $suggestion['caption'] ) ) {
			$post_update['post_excerpt'] = $suggestion['caption'];
		}
		if ( count( $post_update ) > 1 ) {
			wp_update_post( $post_update );
		}
		update_post_meta( $attachment_id, self::STATUS_KEY, 'published' );
		return true;
	}

	public static function reject( $attachment_id ) {
		update_post_meta( $attachment_id, self::STATUS_KEY, 'rejected' );
		return true;
	}

	/** Images that have no alt text and no suggestion waiting, newest first. */
	public static function missing_alt_ids( $limit, $user_id = null ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => (int) $limit,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'AND',
				array(
					'relation' => 'OR',
					array(
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => '_wp_attachment_image_alt',
						'value' => '',
					),
				),
				array(
					'relation' => 'OR',
					array(
						'key'     => self::STATUS_KEY,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => self::STATUS_KEY,
						'value' => 'failed',
					),
				),
			),
		);
		if ( $user_id && ! user_can( $user_id, 'edit_others_posts' ) ) {
			$args['author'] = (int) $user_id;
		}
		$query = new WP_Query( $args );
		return array_map( 'intval', $query->posts );
	}

	public static function ids_with_status( $status, $limit = 100 ) {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => (int) $limit,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::STATUS_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $status, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return array_map( 'intval', $query->posts );
	}

	/** Run one bulk batch. Returns array( processed, failed ). */
	public static function bulk_batch( $limit = 5, $user_id = null ) {
		$done   = 0;
		$failed = 0;
		if ( null === $user_id && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) && is_user_logged_in() ) {
			$user_id = get_current_user_id();
		}
		foreach ( self::missing_alt_ids( $limit, $user_id ) as $id ) {
			if ( $user_id && ! self::user_may_edit_attachment( $user_id, $id ) ) {
				self::log_skip( $id, $user_id );
				continue;
			}
			$r = self::generate_for( $id, $user_id );
			if ( is_wp_error( $r ) ) {
				++$failed;
				if ( in_array( $r->get_error_code(), array( 'catalt_http_402', 'catalt_http_401', 'catalt_not_configured' ), true ) ) {
					break; // no point continuing until the merchant acts.
				}
			} else {
				++$done;
			}
		}
		return array( $done, $failed );
	}

	/**
	 * Interactive bulk checks the current user. user_can covers a passed id that is not current.
	 *
	 * @param int $user_id       Initiating user.
	 * @param int $attachment_id Attachment id.
	 * @return bool
	 */
	private static function user_may_edit_attachment( $user_id, $attachment_id ) {
		$user_id       = (int) $user_id;
		$attachment_id = (int) $attachment_id;
		if ( $user_id === (int) get_current_user_id() ) {
			return current_user_can( 'edit_post', $attachment_id );
		}
		return user_can( $user_id, 'edit_post', $attachment_id );
	}

	/**
	 * Record a skip. Does not write the attachment: the user may not edit it.
	 *
	 * @param int $attachment_id Attachment id.
	 * @param int $user_id       Initiating user.
	 */
	private static function log_skip( $attachment_id, $user_id ) {
		$log = get_option( self::SKIP_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log[] = array(
			'time'          => time(),
			'attachment_id' => (int) $attachment_id,
			'user_id'       => (int) $user_id,
			'reason'        => 'skipped: current user cannot edit_post',
		);
		if ( count( $log ) > 50 ) {
			$log = array_slice( $log, -50 );
		}
		update_option( self::SKIP_LOG, $log, false );
	}

	public static function store_usage( $usage ) {
		update_option(
			self::USAGE,
			array(
				'plan'    => isset( $usage['plan'] ) ? sanitize_key( $usage['plan'] ) : '',
				'used'    => (int) $usage['used'],
				'limit'   => (int) $usage['limit'],
				'month'   => isset( $usage['month'] ) ? sanitize_text_field( $usage['month'] ) : '',
				'checked' => time(),
			),
			false
		);
	}
}
