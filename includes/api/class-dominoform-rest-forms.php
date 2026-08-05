<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Rest_Forms {
	public function init() {
		$namespace = 'dominoform/v1';

		register_rest_route( $namespace, '/forms', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_forms' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/forms/(?P<id>\d+)', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_form' ),
			'permission_callback' => '__return_true',
		) );

		register_rest_route( $namespace, '/forms', array(
			'methods'  => 'POST',
			'callback' => array( $this, 'save_form' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/forms/(?P<id>\d+)', array(
			'methods'  => 'DELETE',
			'callback' => array( $this, 'delete_form' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
	}

	public function admin_permission() {
		return current_user_can( 'manage_options' );
	}

	public function get_forms( $request ) {
		global $wpdb;
		$entries_table = $wpdb->prefix . 'dominoform_entries';

		$posts = get_posts( array(
			'post_type' => 'dominoform',
			'numberposts' => -1,
			'post_status' => array( 'publish', 'draft' )
		) );

		$forms = array();
		$settings = get_option('dominoform_global_settings', array());
		$survey_slug = isset($settings['surveySlug']) && !empty($settings['surveySlug']) ? $settings['surveySlug'] : 'survey';

		foreach ( $posts as $post ) {
			$schema_json = get_post_meta( $post->ID, '_dominoform_schema', true );
			if ( is_string( $schema_json ) ) {
				$schema = json_decode( $schema_json, true );
				if ( is_string( $schema ) ) {
					$schema = json_decode( $schema, true );
				}
			} else {
				$schema = $schema_json;
			}
			if ( ! is_array( $schema ) ) {
				$schema = array();
			}

			$entries_count = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$entries_table} WHERE form_id = %d",
				$post->ID
			) );

			$views_count = (int) get_post_meta( $post->ID, '_dominoform_views_count', true );

			$forms[] = array(
				'id'            => $post->ID,
				'title'         => $post->post_title,
				'schema'        => $schema,
				'entries_count' => $entries_count,
				'views_count'   => $views_count,
				'status'        => $post->post_status,
				'created_at'    => $post->post_date,
				'updated_at'    => $post->post_modified,
				'survey_url'    => home_url( '/' . $survey_slug . '/' . $post->post_name . '/' ),
				'shortcode'     => '[dominoform id="' . $post->ID . '"]',
			);
		}
		return rest_ensure_response( $forms );
	}

	public function get_form( $request ) {
		$id = $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			return new WP_Error( 'not_found', 'Form not found', array( 'status' => 404 ) );
		}

		$settings = get_option('dominoform_global_settings', array());
		$survey_slug = isset($settings['surveySlug']) && !empty($settings['surveySlug']) ? $settings['surveySlug'] : 'survey';

		$schema_json = get_post_meta( $post->ID, '_dominoform_schema', true );
		if ( is_string( $schema_json ) ) {
			$schema = json_decode( $schema_json, true );
			if ( is_string( $schema ) ) {
				$schema = json_decode( $schema, true );
			}
		} else {
			$schema = $schema_json;
		}

		return rest_ensure_response( array(
			'id' => $post->ID,
			'title' => $post->post_title,
			'status' => $post->post_status,
			'schema' => is_array($schema) ? $schema : array(),
			'survey_url' => home_url( '/' . $survey_slug . '/' . $post->post_name . '/' ),
			'shortcode'  => '[dominoform id="' . $post->ID . '"]',
		) );
	}

	public function save_form( $request ) {
		$params = $request->get_params();
		$id = $request->get_param( 'id' );
		$title = $request->get_param( 'title' );
		$status = $request->get_param( 'status' );

		if ( array_key_exists( 'schema', $params ) ) {
			$schema = $params['schema'];
			$schema_to_check = is_string( $schema ) ? json_decode( $schema, true ) : $schema;
			$validation = DominoForm_License::validate_schema_permissions( $schema_to_check );
			if ( is_wp_error( $validation ) ) {
				return $validation;
			}
		}

		$post_data = array(
			'post_type' => 'dominoform',
		);

		if ( ! empty( $title ) ) {
			$post_data['post_title'] = sanitize_text_field( $title );
		} else if ( ! $id ) {
			$post_data['post_title'] = 'Untitled Form';
		}

		if ( ! empty( $status ) && in_array( $status, array( 'publish', 'draft' ), true ) ) {
			$post_data['post_status'] = $status;
		} else if ( ! $id ) {
			$post_data['post_status'] = 'publish';
		}

		if ( $id ) {
			$post_data['ID'] = $id;
			$post_id = wp_update_post( $post_data );
		} else {
			$post_id = wp_insert_post( $post_data );
		}

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( array_key_exists( 'schema', $params ) ) {
			$schema = $params['schema'];
			$schema_to_save = is_string( $schema ) ? json_decode( $schema, true ) : $schema;
			if ( ! is_array( $schema_to_save ) ) {
				$schema_to_save = $schema;
			}
			update_post_meta( $post_id, '_dominoform_schema', wp_json_encode( $schema_to_save ) );
		}

		$updated_post = get_post( $post_id );
		return rest_ensure_response( array(
			'id' => $post_id,
			'title' => $updated_post->post_title,
			'status' => $updated_post->post_status
		) );
	}

	public function delete_form( $request ) {
		$id = $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			return new WP_Error( 'not_found', 'Form not found', array( 'status' => 404 ) );
		}

		wp_delete_post( $id, true );
		
		global $wpdb;
		$entries_table = $wpdb->prefix . 'dominoform_entries';
		$wpdb->delete( $entries_table, array( 'form_id' => $id ), array( '%d' ) );

		return rest_ensure_response( array( 'success' => true, 'id' => $id ) );
	}
}
