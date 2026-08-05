<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Rest_Settings {
	public function init() {
		$namespace = 'dominoform/v1';

		register_rest_route( $namespace, '/settings', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_settings' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		
		register_rest_route( $namespace, '/settings', array(
			'methods'  => 'POST',
			'callback' => array( $this, 'save_settings' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
	}

	public function admin_permission() {
		return current_user_can( 'manage_options' );
	}

	public function get_settings() {
		return rest_ensure_response( get_option('dominoform_global_settings', array()) );
	}

	public function save_settings( $request ) {
		$settings = $request->get_param('settings');
		$old_settings = get_option('dominoform_global_settings', array());
		
		update_option('dominoform_global_settings', $settings);

		// If survey slug changed, we need to flush rewrite rules
		$old_slug = isset($old_settings['surveySlug']) ? $old_settings['surveySlug'] : 'survey';
		$new_slug = isset($settings['surveySlug']) ? $settings['surveySlug'] : 'survey';
		
		if ( $old_slug !== $new_slug ) {
			flush_rewrite_rules();
		}

		return rest_ensure_response( array('success' => true) );
	}
}
