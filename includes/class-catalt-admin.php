<?php
/**
 * Admin screens: Settings (with the usage counter), Review queue, Bulk generate.
 *
 * @package altquill-alt-text
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Catalt_Admin {

	const CAP = 'upload_files';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menus' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_catalt_decide', array( __CLASS__, 'handle_decide' ) );
		add_action( 'admin_post_catalt_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_catalt_refresh_usage', array( __CLASS__, 'handle_refresh_usage' ) );
	}

	public static function menus() {
		add_options_page( __( 'AltQuill Alt Text', 'altquill-alt-text' ), __( 'AltQuill Alt Text', 'altquill-alt-text' ), 'manage_options', 'catalt-settings', array( __CLASS__, 'settings_page' ) );
		add_media_page( __( 'Alt Text Review', 'altquill-alt-text' ), __( 'Alt Text Review', 'altquill-alt-text' ), self::CAP, 'catalt-review', array( __CLASS__, 'review_page' ) );
	}

	public static function register_settings() {
		register_setting(
			'catalt',
			Catalt_Plugin::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	public static function sanitize( $input ) {
		$input = (array) $input;
		$out   = Catalt_Plugin::defaults();
		$out['api_key']     = isset( $input['api_key'] ) ? sanitize_text_field( $input['api_key'] ) : '';
		if ( isset( $input['service_url'] ) ) {
			$raw_url            = esc_url_raw( trim( $input['service_url'] ), array( 'https', 'http' ) );
			$out['service_url'] = $raw_url;
			if ( ! empty( $raw_url ) && ! Catalt_Client::is_secure_or_local( $raw_url ) ) {
				add_settings_error( 'catalt', 'catalt_insecure_url', __( 'Remote service URLs must use HTTPS. Plain HTTP is only permitted for local development (e.g. localhost or 127.0.0.1).', 'altquill-alt-text' ) );
			}
		}
		$out['lang']        = isset( $input['lang'] ) && in_array( $input['lang'], array( 'auto', 'en', 'es' ), true ) ? $input['lang'] : 'auto';
		foreach ( array( 'auto_publish', 'want_title', 'want_caption', 'overwrite', 'on_upload' ) as $flag ) {
			$out[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}
		return $out;
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = Catalt_Plugin::settings();
		$name  = Catalt_Plugin::OPTION;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AltQuill Alt Text', 'altquill-alt-text' ); ?></h1>
			<p><a href="<?php echo esc_url( 'https://altquill.com/get-key' ); ?>"><?php esc_html_e( 'Get your free key', 'altquill-alt-text' ); ?></a> &middot;
			<a href="<?php echo esc_url( 'https://altquill.com/pricing' ); ?>"><?php esc_html_e( 'View plans and pricing', 'altquill-alt-text' ); ?></a></p>
			<?php self::render_usage(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="catalt_refresh_usage" />
				<?php wp_nonce_field( 'catalt_refresh_usage' ); ?>
				<?php submit_button( __( 'Refresh usage', 'altquill-alt-text' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="options.php">
				<?php settings_fields( 'catalt' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="catalt_key"><?php esc_html_e( 'API key', 'altquill-alt-text' ); ?></label></th>
						<td><input id="catalt_key" type="password" class="regular-text" autocomplete="off" name="<?php echo esc_attr( $name ); ?>[api_key]" value="<?php echo esc_attr( $s['api_key'] ); ?>" /></td></tr>
					<tr><th scope="row"><label for="catalt_url"><?php esc_html_e( 'Service URL', 'altquill-alt-text' ); ?></label></th>
						<td><input id="catalt_url" type="url" class="regular-text" name="<?php echo esc_attr( $name ); ?>[service_url]" value="<?php echo esc_attr( $s['service_url'] ); ?>" /></td></tr>
					<tr><th scope="row"><label for="catalt_lang"><?php esc_html_e( 'Language', 'altquill-alt-text' ); ?></label></th>
						<td><select id="catalt_lang" name="<?php echo esc_attr( $name ); ?>[lang]">
							<?php
							foreach ( array(
								'auto' => __( 'Follow site language', 'altquill-alt-text' ),
								'en'   => __( 'English', 'altquill-alt-text' ),
								'es'   => __( 'Spanish', 'altquill-alt-text' ),
							) as $value => $label ) {
								printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $s['lang'], $value, false ), esc_html( $label ) );
							}
							?>
						</select></td></tr>
					<?php
					$flags = array(
						'on_upload'    => __( 'Generate a suggestion when an image is uploaded', 'altquill-alt-text' ),
						'auto_publish' => __( 'Auto-publish: write suggestions to images without review (off = hold for approval)', 'altquill-alt-text' ),
						'overwrite'    => __( 'Overwrite alt text that already exists', 'altquill-alt-text' ),
						'want_title'   => __( 'Also suggest an image title', 'altquill-alt-text' ),
						'want_caption' => __( 'Also suggest an image caption', 'altquill-alt-text' ),
					);
					foreach ( $flags as $flag => $label ) :
						?>
						<tr><th scope="row"><?php echo esc_html( $label ); ?></th>
							<td><input type="checkbox" name="<?php echo esc_attr( $name . '[' . $flag . ']' ); ?>" value="1" <?php checked( ! empty( $s[ $flag ] ) ); ?> /></td></tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public static function review_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$pending = Catalt_Plugin::ids_with_status( 'pending', 100 );
		$failed  = Catalt_Plugin::ids_with_status( 'failed', 20 );
		$missing = count( Catalt_Plugin::missing_alt_ids( 500 ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Alt Text Review', 'altquill-alt-text' ); ?></h1>
			<?php self::render_usage(); ?>
			<?php if ( isset( $_GET['catalt_msg'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-info"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['catalt_msg'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p></div>
			<?php endif; ?>
			<h2><?php esc_html_e( 'Bulk generate', 'altquill-alt-text' ); ?></h2>
			<p>
			<?php
			/* translators: %d: number of images */
			printf( esc_html__( '%d images have no alt text and no suggestion yet.', 'altquill-alt-text' ), (int) $missing );
			?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="catalt_bulk" />
				<?php wp_nonce_field( 'catalt_bulk' ); ?>
				<?php submit_button( __( 'Generate next 5', 'altquill-alt-text' ), 'primary', 'submit', false ); ?>
			</form>
			<h2><?php esc_html_e( 'Waiting for approval', 'altquill-alt-text' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Image', 'altquill-alt-text' ); ?></th><th><?php esc_html_e( 'Suggested alt text', 'altquill-alt-text' ); ?></th><th><?php esc_html_e( 'Decision', 'altquill-alt-text' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $pending as $id ) : $sug = get_post_meta( $id, Catalt_Plugin::SUGG_KEY, true ); ?>
					<tr>
						<td><?php echo wp_get_attachment_image( $id, array( 80, 80 ) ); ?></td>
						<td colspan="2">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="catalt_decide" />
								<input type="hidden" name="attachment_id" value="<?php echo (int) $id; ?>" />
								<?php wp_nonce_field( 'catalt_decide_' . $id ); ?>
								<input type="text" class="large-text" maxlength="125" name="alt" value="<?php echo esc_attr( $sug['alt'] ); ?>" />
								<button class="button button-primary" name="decision" value="approve"><?php esc_html_e( 'Approve', 'altquill-alt-text' ); ?></button>
								<button class="button" name="decision" value="reject"><?php esc_html_e( 'Reject', 'altquill-alt-text' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $pending ) : ?>
					<tr><td colspan="3"><?php esc_html_e( 'Nothing is waiting.', 'altquill-alt-text' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $failed ) : ?>
				<h2><?php esc_html_e( 'Failed', 'altquill-alt-text' ); ?></h2>
				<ul>
				<?php foreach ( $failed as $id ) : ?>
					<li><?php echo esc_html( get_the_title( $id ) . ': ' . get_post_meta( $id, Catalt_Plugin::ERROR_KEY, true ) ); ?></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function back( $msg ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'catalt-review', 'catalt_msg' => rawurlencode( $msg ) ), admin_url( 'upload.php' ) ) );
		exit;
	}

	public static function handle_decide() {
		$id = isset( $_POST['attachment_id'] ) ? absint( $_POST['attachment_id'] ) : 0;
		check_admin_referer( 'catalt_decide_' . $id );
		if ( ! current_user_can( self::CAP ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'altquill-alt-text' ), 403 );
		}
		$decision = isset( $_POST['decision'] ) ? sanitize_key( $_POST['decision'] ) : '';
		if ( 'approve' === $decision ) {
			$alt = isset( $_POST['alt'] ) ? sanitize_text_field( wp_unslash( $_POST['alt'] ) ) : null;
			$r   = Catalt_Plugin::approve( $id, $alt );
			self::back( is_wp_error( $r ) ? $r->get_error_message() : __( 'Approved.', 'altquill-alt-text' ) );
		}
		Catalt_Plugin::reject( $id );
		self::back( __( 'Rejected.', 'altquill-alt-text' ) );
	}

	public static function handle_bulk() {
		check_admin_referer( 'catalt_bulk' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'altquill-alt-text' ), 403 );
		}
		list( $done, $failed ) = Catalt_Plugin::bulk_batch( 5, get_current_user_id() );
		/* translators: 1: suggestions made, 2: failures */
		self::back( sprintf( __( '%1$d suggestions made, %2$d failed.', 'altquill-alt-text' ), $done, $failed ) );
	}

	/**
	 * Plan name and this month's usage, from the last service response.
	 */
	public static function render_usage() {
		$usage = get_option( Catalt_Plugin::USAGE );
		if ( ! is_array( $usage ) || ! isset( $usage['limit'] ) ) {
			echo '<p class="catalt-usage">' . esc_html__( 'Plan and this month\'s usage appear here after the service is reached.', 'altquill-alt-text' ) . '</p>';
			return;
		}
		echo '<p class="catalt-usage"><strong>' . esc_html__( 'This month:', 'altquill-alt-text' ) . '</strong> ';
		printf(
			/* translators: 1: images used, 2: plan limit, 3: plan name, 4: calendar month */
			esc_html__( '%1$d of %2$d images used (%3$s plan, month %4$s). Generation pauses at the limit and is never charged over.', 'altquill-alt-text' ),
			(int) $usage['used'],
			(int) $usage['limit'],
			isset( $usage['plan'] ) ? esc_html( $usage['plan'] ) : '',
			isset( $usage['month'] ) ? esc_html( $usage['month'] ) : ''
		);
		echo '</p>';
	}

	public static function handle_refresh_usage() {
		check_admin_referer( 'catalt_refresh_usage' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'altquill-alt-text' ), 403 );
		}
		$u = Catalt_Client::usage( Catalt_Plugin::settings() );
		if ( ! is_wp_error( $u ) ) {
			Catalt_Plugin::store_usage( $u );
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=catalt-settings' ) );
		exit;
	}
}
