<?php
/**
 * Admin screens: the main Media > AltQuill Alt Text page (start free, fill missing alt text, review),
 * the setup notice, and Settings.
 *
 * @package altquill-alt-text
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Catalt_Admin {

	const CAP          = 'upload_files';
	const PAGE         = 'catalt-review';
	const DISMISS_META = 'catalt_setup_notice_dismissed';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menus' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CATALT_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_post_catalt_decide', array( __CLASS__, 'handle_decide' ) );
		add_action( 'admin_post_catalt_signup', array( __CLASS__, 'handle_signup' ) );
		add_action( 'admin_post_catalt_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_post_catalt_refresh_usage', array( __CLASS__, 'handle_refresh_usage' ) );
		add_action( 'wp_ajax_catalt_queue', array( __CLASS__, 'ajax_queue' ) );
		add_action( 'wp_ajax_catalt_generate_one', array( __CLASS__, 'ajax_generate_one' ) );
	}

	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'upload.php' ) );
	}

	public static function menus() {
		add_options_page( __( 'AltQuill Alt Text', 'altquill-alt-text' ), __( 'AltQuill Alt Text', 'altquill-alt-text' ), 'manage_options', 'catalt-settings', array( __CLASS__, 'settings_page' ) );
		add_media_page( __( 'AltQuill Alt Text', 'altquill-alt-text' ), __( 'AltQuill Alt Text', 'altquill-alt-text' ), self::CAP, self::PAGE, array( __CLASS__, 'review_page' ) );
	}

	public static function action_links( $links ) {
		$first = array(
			'<a href="' . esc_url( self::page_url() ) . '">' . esc_html( Catalt_Plugin::has_key() ? __( 'Fill missing alt text', 'altquill-alt-text' ) : __( 'Start free', 'altquill-alt-text' ) ) . '</a>',
			'<a href="' . esc_url( admin_url( 'options-general.php?page=catalt-settings' ) ) . '">' . esc_html__( 'Settings', 'altquill-alt-text' ) . '</a>',
		);
		return array_merge( $first, $links );
	}

	public static function assets( $hook ) {
		if ( 'media_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'catalt-admin', plugins_url( 'assets/admin.css', CATALT_FILE ), array(), CATALT_VERSION );
		wp_enqueue_script( 'catalt-admin', plugins_url( 'assets/admin.js', CATALT_FILE ), array(), CATALT_VERSION, true );
		wp_localize_script(
			'catalt-admin',
			'catalt',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'catalt_run' ),
				'autorun' => isset( $_GET['catalt_start'] ) ? 1 : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'i18n'    => array(
					'starting' => __( 'Finding images without alt text…', 'altquill-alt-text' ),
					'nothing'  => __( 'Every image already has alt text or a suggestion waiting. Nothing to do.', 'altquill-alt-text' ),
					/* translators: 1: images done, 2: images in this run */
					'progress' => __( 'Writing suggestions: %1$d of %2$d done. Keep this tab open; each image takes up to a minute.', 'altquill-alt-text' ),
					/* translators: 1: suggestions made, 2: failures */
					'done'     => __( 'Finished: %1$d suggestions made, %2$d failed. Review them below, then approve.', 'altquill-alt-text' ),
					'stopped'  => __( 'Stopped. Suggestions made so far are below.', 'altquill-alt-text' ),
					'busy'     => __( 'The service is busy; trying this image again in 30 seconds.', 'altquill-alt-text' ),
					'neterr'   => __( 'Could not reach your WordPress site. Check your connection and press Fill again.', 'altquill-alt-text' ),
					/* translators: %1$d: number of images */
					'missing'  => __( 'Images left in this run: %1$d.', 'altquill-alt-text' ),
					'approve'  => __( 'Approve', 'altquill-alt-text' ),
					'reject'   => __( 'Reject', 'altquill-alt-text' ),
				),
			)
		);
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

	/**
	 * One notice until the site has a key: how many images lack alt text, and the one-click start.
	 * Shown only on the Dashboard, Plugins and Media Library screens, to administrators, and dismissible.
	 */
	public static function setup_notice() {
		if ( Catalt_Plugin::has_key() || ! current_user_can( 'manage_options' ) || get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'upload' ), true ) ) {
			return;
		}
		$missing = count( Catalt_Plugin::missing_alt_ids( 500 ) );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=catalt_dismiss' ), 'catalt_dismiss' );
		?>
		<div class="notice notice-info">
			<p><strong><?php esc_html_e( 'AltQuill Alt Text is installed.', 'altquill-alt-text' ); ?></strong>
			<?php
			if ( $missing > 0 ) {
				/* translators: %s: number of images */
				printf( esc_html( _n( '%s image on this site has no alt text.', '%s images on this site have no alt text.', $missing, 'altquill-alt-text' ) ), esc_html( $missing >= 500 ? '500+' : (string) $missing ) );
				echo ' ';
			}
			esc_html_e( 'Get suggestions for them now: free for 25 images a month, no payment card, nothing is changed until you approve.', 'altquill-alt-text' );
			?>
			</p>
			<p><a class="button button-primary" href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Start free', 'altquill-alt-text' ); ?></a>
			<a class="button-link" style="margin-left:12px" href="<?php echo esc_url( $dismiss ); ?>"><?php esc_html_e( 'Dismiss', 'altquill-alt-text' ); ?></a></p>
		</div>
		<?php
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = Catalt_Plugin::settings();
		$name  = Catalt_Plugin::OPTION;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AltQuill Alt Text settings', 'altquill-alt-text' ); ?></h1>
			<p><a href="<?php echo esc_url( self::page_url() ); ?>"><?php echo esc_html( Catalt_Plugin::has_key() ? __( 'Fill missing alt text and review suggestions', 'altquill-alt-text' ) : __( 'No key yet? Start free in one click', 'altquill-alt-text' ) ); ?></a> &middot;
			<a href="<?php echo esc_url( 'https://altquill.com/pricing' ); ?>"><?php esc_html_e( 'Plans and pricing', 'altquill-alt-text' ); ?></a></p>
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
						<td><input id="catalt_key" type="password" class="regular-text" autocomplete="off" name="<?php echo esc_attr( $name ); ?>[api_key]" value="<?php echo esc_attr( $s['api_key'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Filled in for you when you start free. If you already have a key from altquill.com, paste it here.', 'altquill-alt-text' ); ?></p></td></tr>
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

	private static function render_message() {
		if ( ! isset( $_GET['catalt_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$type = isset( $_GET['catalt_err'] ) ? 'notice-error' : 'notice-success'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="notice ' . esc_attr( $type ) . '"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['catalt_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	private static function render_start_free() {
		$user  = wp_get_current_user();
		$email = $user && $user->user_email ? $user->user_email : get_option( 'admin_email' );
		?>
		<div class="catalt-card catalt-start">
			<h2><?php esc_html_e( 'Start free', 'altquill-alt-text' ); ?></h2>
			<p><?php esc_html_e( '25 images a month free. No payment card. One click creates your free AltQuill account, saves its key on this site, and starts writing suggestions for images that have no alt text. Nothing is written to an image until you approve it.', 'altquill-alt-text' ); ?></p>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="catalt_signup" />
				<?php wp_nonce_field( 'catalt_signup' ); ?>
				<p><label for="catalt_email"><?php esc_html_e( 'Account email', 'altquill-alt-text' ); ?></label><br />
				<input id="catalt_email" name="email" type="email" class="regular-text" required value="<?php echo esc_attr( $email ); ?>" /></p>
				<p><label><input type="checkbox" name="accept_terms" value="1" required />
				<?php
				printf(
					/* translators: 1: terms link, 2: privacy link */
					esc_html__( 'I agree to the AltQuill %1$s and %2$s. Images are sent to the AltQuill service to write suggestions.', 'altquill-alt-text' ),
					'<a href="https://altquill.com/terms" target="_blank" rel="noopener">' . esc_html__( 'Terms', 'altquill-alt-text' ) . '</a>',
					'<a href="https://altquill.com/privacy" target="_blank" rel="noopener">' . esc_html__( 'Privacy policy', 'altquill-alt-text' ) . '</a>'
				);
				?>
				</label></p>
				<?php submit_button( __( 'Start free and fill missing alt text', 'altquill-alt-text' ), 'primary hero', 'submit', false ); ?>
			</form>
			<p class="description"><?php esc_html_e( 'Already have a key?', 'altquill-alt-text' ); ?> <a href="<?php echo esc_url( admin_url( 'options-general.php?page=catalt-settings' ) ); ?>"><?php esc_html_e( 'Paste it in Settings', 'altquill-alt-text' ); ?></a></p>
			<?php else : ?>
			<p><?php esc_html_e( 'Ask a site administrator to start AltQuill from this page.', 'altquill-alt-text' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function review_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$has_key = Catalt_Plugin::has_key();
		$pending = Catalt_Plugin::ids_with_status( 'pending', 200 );
		$failed  = Catalt_Plugin::ids_with_status( 'failed', 20 );
		$missing = count( Catalt_Plugin::missing_alt_ids( 500 ) );
		?>
		<div class="wrap catalt-wrap">
			<h1><?php esc_html_e( 'AltQuill Alt Text', 'altquill-alt-text' ); ?></h1>
			<?php self::render_message(); ?>
			<?php
			if ( ! $has_key ) {
				self::render_start_free();
			} else {
				self::render_usage();
			}
			?>
			<div class="catalt-card">
				<h2><?php esc_html_e( 'Fill missing alt text', 'altquill-alt-text' ); ?></h2>
				<p id="catalt-missing">
				<?php
				/* translators: %s: number of images */
				printf( esc_html( _n( '%s image has no alt text and no suggestion yet.', '%s images have no alt text and no suggestion yet.', $missing, 'altquill-alt-text' ) ), esc_html( $missing >= 500 ? '500+' : (string) $missing ) );
				?>
				</p>
				<?php if ( $has_key ) : ?>
					<p><button type="button" class="button button-primary" id="catalt-run" <?php disabled( 0 === $missing ); ?>><?php esc_html_e( 'Fill missing alt text', 'altquill-alt-text' ); ?></button>
					<button type="button" class="button" id="catalt-stop" hidden><?php esc_html_e( 'Stop', 'altquill-alt-text' ); ?></button></p>
					<p id="catalt-status" class="catalt-status" role="status" aria-live="polite"></p>
					<p class="description"><?php esc_html_e( 'Suggestions are held below for you to read, edit and approve. Product images use the product name and attributes. Existing alt text is never replaced unless you turn that on in Settings.', 'altquill-alt-text' ); ?></p>
				<?php endif; ?>
			</div>

			<h2><?php esc_html_e( 'Waiting for approval', 'altquill-alt-text' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="catalt-review-form">
				<input type="hidden" name="action" value="catalt_decide" />
				<?php wp_nonce_field( 'catalt_decide' ); ?>
				<p><button class="button button-primary" name="bulk" value="approve"><?php esc_html_e( 'Approve selected', 'altquill-alt-text' ); ?></button>
				<button class="button" name="bulk" value="reject"><?php esc_html_e( 'Reject selected', 'altquill-alt-text' ); ?></button></p>
				<table class="widefat striped catalt-table">
					<thead><tr>
						<td class="check-column"><input type="checkbox" id="catalt-all" aria-label="<?php esc_attr_e( 'Select all', 'altquill-alt-text' ); ?>" checked /></td>
						<th><?php esc_html_e( 'Image', 'altquill-alt-text' ); ?></th>
						<th><?php esc_html_e( 'Suggested alt text (edit before approving)', 'altquill-alt-text' ); ?></th>
						<th><?php esc_html_e( 'Decision', 'altquill-alt-text' ); ?></th>
					</tr></thead>
					<tbody id="catalt-pending">
					<?php
					foreach ( $pending as $id ) {
						$sug = get_post_meta( $id, Catalt_Plugin::SUGG_KEY, true );
						echo self::row_html( $id, is_array( $sug ) ? $sug['alt'] : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in row_html
					}
					?>
					<tr class="catalt-empty" <?php echo $pending ? 'hidden' : ''; ?>><td colspan="4"><?php esc_html_e( 'Nothing is waiting.', 'altquill-alt-text' ); ?></td></tr>
					</tbody>
				</table>
			</form>
			<?php if ( $failed ) : ?>
				<h2><?php esc_html_e( 'Could not be processed', 'altquill-alt-text' ); ?></h2>
				<p class="description"><?php esc_html_e( 'These are tried again the next time you fill missing alt text.', 'altquill-alt-text' ); ?></p>
				<ul class="catalt-failed">
				<?php foreach ( $failed as $id ) : ?>
					<li><?php echo esc_html( get_the_title( $id ) . ': ' . get_post_meta( $id, Catalt_Plugin::ERROR_KEY, true ) ); ?></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One review row. All output escaped here.
	 *
	 * @param int    $id  Attachment id.
	 * @param string $alt Suggested alt text.
	 * @return string
	 */
	public static function row_html( $id, $alt ) {
		$id      = (int) $id;
		$product = Catalt_Plugin::product_for( $id );
		$label   = $product ? get_the_title( $product ) : get_the_title( $id );
		$html    = '<tr data-id="' . $id . '">';
		$html   .= '<th scope="row" class="check-column"><input type="checkbox" name="ids[]" value="' . $id . '" checked aria-label="' . esc_attr( $label ) . '" /></th>';
		$html   .= '<td class="catalt-thumb">' . wp_get_attachment_image( $id, array( 80, 80 ) ) . '<br /><span class="description">' . esc_html( $label ) . '</span></td>';
		$html   .= '<td><input type="text" class="large-text" maxlength="125" name="alt[' . $id . ']" value="' . esc_attr( $alt ) . '" /></td>';
		$html   .= '<td class="catalt-decide"><button class="button button-primary" name="one[' . $id . ']" value="approve">' . esc_html__( 'Approve', 'altquill-alt-text' ) . '</button> ';
		$html   .= '<button class="button" name="one[' . $id . ']" value="reject">' . esc_html__( 'Reject', 'altquill-alt-text' ) . '</button></td>';
		return $html . '</tr>';
	}

	private static function back( $msg, $error = false, $extra = array() ) {
		// add_query_arg() does not encode values (build_query() is called with urlencode off); WordPress expects callers
		// to encode them. Without rawurlencode() a message containing '&' or '#' would be cut short. PHP decodes it once
		// into $_GET, and render_message() escapes it.
		$args = array_merge( array( 'catalt_msg' => rawurlencode( $msg ) ), $error ? array( 'catalt_err' => 1 ) : array(), $extra );
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	/**
	 * Approve or reject one row (its own button) or every checked row (the bulk buttons), using the edited text.
	 */
	public static function handle_decide() {
		check_admin_referer( 'catalt_decide' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'altquill-alt-text' ), 403 );
		}
		$alts      = isset( $_POST['alt'] ) && is_array( $_POST['alt'] ) ? wp_unslash( $_POST['alt'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value sanitized below
		$decisions = array();
		if ( isset( $_POST['one'] ) && is_array( $_POST['one'] ) ) {
			foreach ( wp_unslash( $_POST['one'] ) as $id => $decision ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$decisions[ absint( $id ) ] = sanitize_key( $decision );
			}
		} elseif ( isset( $_POST['bulk'], $_POST['ids'] ) && is_array( $_POST['ids'] ) ) {
			$bulk = sanitize_key( wp_unslash( $_POST['bulk'] ) );
			foreach ( array_map( 'absint', wp_unslash( $_POST['ids'] ) ) as $id ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$decisions[ $id ] = $bulk;
			}
		}
		$approved = 0;
		$rejected = 0;
		$errors   = array();
		foreach ( $decisions as $id => $decision ) {
			if ( ! $id || ! current_user_can( 'edit_post', $id ) || 'pending' !== get_post_meta( $id, Catalt_Plugin::STATUS_KEY, true ) ) {
				continue;
			}
			if ( 'approve' === $decision ) {
				$alt = isset( $alts[ $id ] ) ? sanitize_text_field( $alts[ $id ] ) : null;
				$r   = Catalt_Plugin::approve( $id, $alt );
				if ( is_wp_error( $r ) ) {
					$errors[] = $r->get_error_message();
				} else {
					++$approved;
				}
			} elseif ( 'reject' === $decision ) {
				Catalt_Plugin::reject( $id );
				++$rejected;
			}
		}
		/* translators: 1: approved count, 2: rejected count */
		$msg = sprintf( __( '%1$d approved and written to the images, %2$d rejected.', 'altquill-alt-text' ), $approved, $rejected );
		if ( $errors ) {
			$msg .= ' ' . implode( ' ', array_unique( $errors ) );
		}
		self::back( $msg, (bool) $errors );
	}

	/**
	 * One-click free signup: sends the email the admin confirmed and their acceptance of the terms, stores the key.
	 */
	public static function handle_signup() {
		check_admin_referer( 'catalt_signup' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'altquill-alt-text' ), 403 );
		}
		if ( empty( $_POST['accept_terms'] ) ) {
			self::back( __( 'Please tick the box to accept the Terms and Privacy policy.', 'altquill-alt-text' ), true );
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( ! is_email( $email ) ) {
			self::back( __( 'Please enter a valid email address.', 'altquill-alt-text' ), true );
		}
		$settings = Catalt_Plugin::settings();
		$result   = Catalt_Client::signup( $email, $settings );
		if ( is_wp_error( $result ) ) {
			self::back( $result->get_error_message(), true );
		}
		$settings['api_key'] = sanitize_text_field( $result['api_key'] );
		update_option( Catalt_Plugin::OPTION, $settings );
		Catalt_Plugin::store_usage(
			array(
				'plan'  => isset( $result['plan'] ) ? $result['plan'] : 'free',
				'used'  => 0,
				'limit' => isset( $result['limit'] ) ? (int) $result['limit'] : 25,
				'month' => gmdate( 'Y-m' ),
			)
		);
		self::back( __( 'Your free AltQuill account is ready and its key is saved. Writing the first suggestions now.', 'altquill-alt-text' ), false, array( 'catalt_start' => 1 ) );
	}

	public static function handle_dismiss() {
		check_admin_referer( 'catalt_dismiss' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/** AJAX: the images this run will process, capped at what the plan has left this month. */
	public static function ajax_queue() {
		check_ajax_referer( 'catalt_run' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'altquill-alt-text' ) ), 403 );
		}
		if ( ! Catalt_Plugin::has_key() ) {
			wp_send_json_error( array( 'message' => __( 'Start free first: the button is at the top of this page.', 'altquill-alt-text' ) ) );
		}
		$cap   = 500;
		$usage = get_option( Catalt_Plugin::USAGE );
		if ( is_array( $usage ) && isset( $usage['limit'], $usage['used'] ) && ( ! isset( $usage['month'] ) || gmdate( 'Y-m' ) === $usage['month'] ) ) {
			$cap = max( 0, min( $cap, (int) $usage['limit'] - (int) $usage['used'] ) );
		}
		if ( 0 === $cap ) {
			wp_send_json_error( array( 'message' => self::quota_message() ) );
		}
		$user = get_current_user_id();
		$ids  = array_values(
			array_filter(
				Catalt_Plugin::missing_alt_ids( $cap, $user ),
				function ( $id ) {
					return current_user_can( 'edit_post', $id );
				}
			)
		);
		wp_send_json_success( array( 'ids' => $ids ) );
	}

	/** AJAX: write one suggestion. One image per request keeps every request well inside host time limits. */
	public static function ajax_generate_one() {
		check_ajax_referer( 'catalt_run' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! $id || ! current_user_can( self::CAP ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'altquill-alt-text' ) ), 403 );
		}
		$r = Catalt_Plugin::generate_for( $id, get_current_user_id() );
		if ( is_wp_error( $r ) ) {
			$code = $r->get_error_code();
			wp_send_json_error(
				array(
					'id'      => $id,
					'code'    => $code,
					'message' => 'catalt_http_402' === $code ? self::quota_message() : $r->get_error_message(),
					'stop'    => in_array( $code, array( 'catalt_http_401', 'catalt_http_402', 'catalt_not_configured' ), true ),
					'retry'   => in_array( $code, array( 'catalt_http_429', 'catalt_http_503' ), true ),
				)
			);
		}
		$status = get_post_meta( $id, Catalt_Plugin::STATUS_KEY, true );
		$sug    = get_post_meta( $id, Catalt_Plugin::SUGG_KEY, true );
		wp_send_json_success(
			array(
				'id'        => $id,
				'published' => 'published' === $status,
				'row'       => 'pending' === $status ? self::row_html( $id, is_array( $sug ) ? $sug['alt'] : '' ) : '',
				'usage'     => self::usage_text(),
			)
		);
	}

	private static function quota_message() {
		return __( 'This month\'s free images are used up. Nothing was charged. More images: see Plans and pricing at altquill.com/pricing, or wait for the next month.', 'altquill-alt-text' );
	}

	private static function usage_text() {
		$usage = get_option( Catalt_Plugin::USAGE );
		if ( ! is_array( $usage ) || ! isset( $usage['limit'] ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: images used, 2: plan limit, 3: plan name */
			__( 'This month: %1$d of %2$d images used (%3$s plan). Generation pauses at the limit and is never charged over.', 'altquill-alt-text' ),
			(int) $usage['used'],
			(int) $usage['limit'],
			isset( $usage['plan'] ) ? $usage['plan'] : ''
		);
	}

	/**
	 * Plan name and this month's usage, from the last service response.
	 */
	public static function render_usage() {
		$text = self::usage_text();
		if ( '' === $text ) {
			echo '<p class="catalt-usage" id="catalt-usage">' . esc_html__( 'Plan and this month\'s usage appear here after the service is reached.', 'altquill-alt-text' ) . '</p>';
			return;
		}
		echo '<p class="catalt-usage" id="catalt-usage">' . esc_html( $text ) . ' <a href="' . esc_url( 'https://altquill.com/pricing' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Plans', 'altquill-alt-text' ) . '</a></p>';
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
