<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Frontend_Contact {
	public function init() {
		add_shortcode( 'dominoform', array( $this, 'render_shortcode' ) );
	}

	public function render_shortcode( $atts ) {
		$atts = shortcode_atts( array(
			'id' => 0,
		), $atts, 'dominoform' );

		$form_id = intval( $atts['id'] );
		if ( ! $form_id ) return 'Invalid Form ID';

		$post = get_post( $form_id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			return '<!-- DominoForm: Form not found -->';
		}

		// Treat every non-published status (draft, pending, private, trash) as unpublished.
		if ( $post->post_status !== 'publish' ) {
			if ( current_user_can( 'edit_post', $form_id ) ) {
				return '<div style="padding: 16px 20px; border: 1px dashed #f59e0b; border-radius: 12px; background: #fef3c7; color: #92400e; font-size: 13px; text-align: center; margin: 16px 0;"><strong>🔒 Form in Draft Mode:</strong> Shortcode embedding is disabled until this form is published. Please use the <strong>Preview</strong> feature inside the Form Builder to test this form.</div>';
			}
			return '<!-- DominoForm: Form is unpublished (draft) -->';
		}

		// Increment views count
		if ( $post->post_status === 'publish' && ! current_user_can( 'edit_post', $form_id ) ) {
			$views = (int) get_post_meta( $form_id, '_dominoform_views_count', true );
			update_post_meta( $form_id, '_dominoform_views_count', $views + 1 );
		}

		$script_path = DOMINOFORM_PATH . 'assets/frontend.js';
		$script_url  = DOMINOFORM_URL . 'assets/frontend.js';

		if ( file_exists( $script_path ) ) {
			wp_enqueue_script(
				'dominoform-frontend',
				$script_url,
				array( 'wp-element' ),
				filemtime( $script_path ),
				true
			);

			wp_localize_script( 'dominoform-frontend', 'dominoFormFrontendData', array(
				'apiUrl'  => rest_url( 'dominoform/v1/' ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'rootUrl' => home_url(),
				'user'    => is_user_logged_in() ? array(
					'id'    => get_current_user_id(),
					'name'  => wp_get_current_user()->display_name,
					'email' => wp_get_current_user()->user_email,
				) : null,
			) );
		}

		return '<div class="dominoform-frontend-root" data-form-id="' . esc_attr( $form_id ) . '"></div>';
	}
}
