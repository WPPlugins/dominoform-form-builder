<?php
/**
 * Plugin Name:       DominoForm - Form Builder
 * Plugin URI:        https://wordpress.org/plugins/dominoform-form-builder/
 * Description:       A simple, lightweight, and easy-to-use form builder for WordPress. Create beautiful contact forms using a simple shortcode.
 * Version:           1.0.0
 * Author:            DominoPress
 * Author URI:        https://dominopress.com
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dominoform-form-builder
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Define constants.
define( 'DOMINOFORM_VERSION', '1.0.0' );
define( 'DOMINOFORM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DOMINOFORM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Register Admin Menu.
 */
function dominoform_admin_menu() {
	add_options_page(
		__( 'DominoForm', 'dominoform-form-builder' ),
		__( 'DominoForm', 'dominoform-form-builder' ),
		'manage_options',
		'dominoform',
		'dominoform_admin_page'
	);
}
add_action( 'admin_menu', 'dominoform_admin_menu' );

/**
 * Render Admin Page.
 */
function dominoform_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
		<p><?php esc_html_e( 'Welcome to DominoForm - Form Builder.', 'dominoform-form-builder' ); ?></p>
		<h2><?php esc_html_e( 'How to use', 'dominoform-form-builder' ); ?></h2>
		<p><?php esc_html_e( 'To display the contact form on any page or post, simply use the following shortcode:', 'dominoform-form-builder' ); ?></p>
		<p><code>[dominoform_contact]</code></p>
	</div>
	<?php
}

/**
 * Register Shortcode.
 */
function dominoform_contact_shortcode( $atts ) {
	// Handle form submission.
	$message = '';
	if ( isset( $_POST['dominoform_submit'] ) && isset( $_POST['dominoform_nonce'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dominoform_nonce'] ) ), 'dominoform_submit_action' ) ) {
			$name    = isset( $_POST['dominoform_name'] ) ? sanitize_text_field( wp_unslash( $_POST['dominoform_name'] ) ) : '';
			$email   = isset( $_POST['dominoform_email'] ) ? sanitize_email( wp_unslash( $_POST['dominoform_email'] ) ) : '';
			$content = isset( $_POST['dominoform_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['dominoform_message'] ) ) : '';

			if ( ! empty( $name ) && is_email( $email ) && ! empty( $content ) ) {
				$to      = get_option( 'admin_email' );
				/* translators: %s: submitter name */
				$subject = sprintf( __( 'New Contact Form Submission from %s', 'dominoform-form-builder' ), $name );
				$body    = "Name: $name\nEmail: $email\n\nMessage:\n$content";
				$headers = array( 'Reply-To: ' . $email );

				if ( wp_mail( $to, $subject, $body, $headers ) ) {
					$message = '<div style="color: green; margin-bottom: 15px;">' . esc_html__( 'Thank you! Your message has been sent successfully.', 'dominoform-form-builder' ) . '</div>';
				} else {
					$message = '<div style="color: red; margin-bottom: 15px;">' . esc_html__( 'There was an error sending your message. Please try again later.', 'dominoform-form-builder' ) . '</div>';
				}
			} else {
				$message = '<div style="color: red; margin-bottom: 15px;">' . esc_html__( 'Please fill out all fields correctly.', 'dominoform-form-builder' ) . '</div>';
			}
		}
	}

	// Output form.
	ob_start();
	?>
	<div class="dominoform-container">
		<?php echo wp_kses_post( $message ); ?>
		<form action="<?php echo esc_url( sanitize_text_field( wp_unslash( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '' ) ) ); ?>" method="post">
			<?php wp_nonce_field( 'dominoform_submit_action', 'dominoform_nonce' ); ?>
			
			<p>
				<label for="dominoform_name"><?php esc_html_e( 'Name *', 'dominoform-form-builder' ); ?></label><br/>
				<input type="text" name="dominoform_name" id="dominoform_name" required="required" value="<?php echo isset( $_POST['dominoform_name'] ) ? esc_attr( sanitize_text_field( wp_unslash( $_POST['dominoform_name'] ) ) ) : ''; ?>" />
			</p>
			
			<p>
				<label for="dominoform_email"><?php esc_html_e( 'Email *', 'dominoform-form-builder' ); ?></label><br/>
				<input type="email" name="dominoform_email" id="dominoform_email" required="required" value="<?php echo isset( $_POST['dominoform_email'] ) ? esc_attr( sanitize_email( wp_unslash( $_POST['dominoform_email'] ) ) ) : ''; ?>" />
			</p>
			
			<p>
				<label for="dominoform_message"><?php esc_html_e( 'Message *', 'dominoform-form-builder' ); ?></label><br/>
				<textarea name="dominoform_message" id="dominoform_message" rows="5" required="required"><?php echo isset( $_POST['dominoform_message'] ) ? esc_textarea( sanitize_textarea_field( wp_unslash( $_POST['dominoform_message'] ) ) ) : ''; ?></textarea>
			</p>
			
			<p>
				<input type="submit" name="dominoform_submit" value="<?php esc_attr_e( 'Send Message', 'dominoform-form-builder' ); ?>" />
			</p>
		</form>
	</div>
	<?php
	return ob_get_clean();
}
add_shortcode( 'dominoform_contact', 'dominoform_contact_shortcode' );

