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
			) );
		}

		return '<div class="dominoform-frontend-root" data-form-id="' . esc_attr( $form_id ) . '"></div>';
	}
}
