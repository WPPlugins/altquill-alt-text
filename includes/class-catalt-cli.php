<?php
/**
 * WP-CLI: wp altquill-alt-text bulk [--limit=<n>] | pending | approve <id> [--alt=<text>] | reject <id> | usage
 *
 * @package altquill-alt-text
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Catalt_CLI {

	/**
	 * Generate suggestions for images that have no alt text.
	 *
	 * [--limit=<n>]
	 * : How many images. Default 20.
	 */
	public function bulk( $args, $assoc ) {
		$limit = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 20;
		list( $done, $failed ) = Catalt_Plugin::bulk_batch( $limit );
		WP_CLI::success( sprintf( '%d suggestions made, %d failed.', $done, $failed ) );
	}

	/**
	 * List suggestions waiting for approval as JSON.
	 */
	public function pending() {
		$rows = array();
		foreach ( Catalt_Plugin::ids_with_status( 'pending', 500 ) as $id ) {
			$sug    = get_post_meta( $id, Catalt_Plugin::SUGG_KEY, true );
			$rows[] = array(
				'id'      => $id,
				'alt'     => $sug['alt'],
				'lang'    => $sug['lang'],
				'current' => get_post_meta( $id, '_wp_attachment_image_alt', true ),
			);
		}
		WP_CLI::line( wp_json_encode( $rows ) );
	}

	/**
	 * Approve a suggestion.
	 *
	 * <id>
	 * : Attachment id.
	 *
	 * [--alt=<text>]
	 * : Edited alt text to publish instead of the suggestion.
	 */
	public function approve( $args, $assoc ) {
		$r = Catalt_Plugin::approve( (int) $args[0], isset( $assoc['alt'] ) ? $assoc['alt'] : null );
		is_wp_error( $r ) ? WP_CLI::error( $r->get_error_message() ) : WP_CLI::success( 'Approved.' );
	}

	/**
	 * Reject a suggestion.
	 *
	 * <id>
	 * : Attachment id.
	 */
	public function reject( $args ) {
		Catalt_Plugin::reject( (int) $args[0] );
		WP_CLI::success( 'Rejected.' );
	}

	/**
	 * Show this month's usage from the service.
	 */
	public function usage() {
		$u = Catalt_Client::usage( Catalt_Plugin::settings() );
		if ( is_wp_error( $u ) ) {
			WP_CLI::error( $u->get_error_message() );
		}
		Catalt_Plugin::store_usage( $u );
		WP_CLI::line( wp_json_encode( $u ) );
	}
}
