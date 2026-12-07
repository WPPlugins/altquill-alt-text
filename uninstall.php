<?php
/**
 * Removes the plugin's settings and suggestion state. Alt text already written to images is the merchant's and stays.
 *
 * @package altquill-alt-text
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'catalt_settings' );
delete_option( 'catalt_usage' );
delete_option( 'catalt_skip_log' );
foreach ( array( '_catalt_suggestion', '_catalt_status', '_catalt_error', '_catalt_request_id' ) as $catalt_key ) {
	delete_post_meta_by_key( $catalt_key );
}
wp_unschedule_hook( 'catalt_generate' ); // all queued events, whatever their args
delete_metadata( 'user', 0, 'catalt_setup_notice_dismissed', '', true );
