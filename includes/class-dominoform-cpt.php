<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_CPT {
	public function init() {
		add_action( 'init', array( $this, 'register_cpt' ) );
	}

	public function register_cpt() {
		$labels = array(
			'name'                  => _x( 'Forms', 'Post Type General Name', 'dominoform-form-builder' ),
			'singular_name'         => _x( 'Form', 'Post Type Singular Name', 'dominoform-form-builder' ),
		);
		$args = array(
			'label'                 => __( 'Form', 'dominoform-form-builder' ),
			'labels'                => $labels,
			'supports'              => array( 'title', 'custom-fields' ),
			'public'                => false,
			'show_ui'               => false,
			'show_in_menu'          => false,
		);
		register_post_type( 'dominoform', $args );
	}
}
