<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Rest_Entries {
	public function init() {
		$namespace = 'dominoform/v1';

		register_rest_route( $namespace, '/entries', array(
			'methods'  => 'POST',
			'callback' => array( $this, 'submit_entry' ),
			'permission_callback' => '__return_true',
		) );
		
		register_rest_route( $namespace, '/entries', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_entries' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		
		register_rest_route( $namespace, '/poll-results/(?P<id>\d+)', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_poll_results' ),
			'permission_callback' => '__return_true',
		) );

		register_rest_route( $namespace, '/entries/(?P<id>\d+)', array(
			'methods'  => 'DELETE',
			'callback' => array( $this, 'delete_entry' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
	}

	public function admin_permission() {
		return current_user_can( 'manage_options' );
	}

	public function submit_entry( $request ) {
		global $wpdb;
		$form_id = intval( $request->get_param( 'form_id' ) );
		$data = $request->get_param( 'data' );
		$honeypot = $request->get_param( '_honeypot' );

		// Honeypot check: If a bot fills this, silently discard but return success
		if ( ! empty( $honeypot ) ) {
			return rest_ensure_response( array(
				'success' => true,
				'message' => 'Entry submitted successfully',
				'score' => 0
			) );
		}

		if ( ! $form_id || empty( $data ) ) {
			return new WP_Error( 'invalid_data', 'Invalid submission data', array( 'status' => 400 ) );
		}

		$schema_json = get_post_meta( $form_id, '_dominoform_schema', true );
		$schema = json_decode( $schema_json, true );
		
		$table_name = $wpdb->prefix . 'dominoform_entries';

		// Max Submissions check
		if ( !empty($schema['settings']['maxSubmissions']) ) {
			$max_limit = intval($schema['settings']['maxSubmissions']);
			if ( $max_limit > 0 ) {
				$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM $table_name WHERE form_id = %d", $form_id ) );
				if ( $count >= $max_limit ) {
					return new WP_Error( 'limit_reached', 'Limit reached: Maximum number of submissions for this form has been exceeded.', array( 'status' => 403 ) );
				}
			}
		}
		
		$score = 0;
		if ( isset( $schema['type'] ) && $schema['type'] === 'quiz' && isset( $schema['fields'] ) ) {
			foreach ( $schema['fields'] as $field ) {
				if ( isset( $field['correctAnswer'] ) && isset( $data[ $field['id'] ] ) ) {
					if ( $data[ $field['id'] ] == $field['correctAnswer'] ) {
						$score += isset( $field['points'] ) ? intval( $field['points'] ) : 1;
					}
				}
			}
		}

		$user_id = get_current_user_id();
		if ( isset($schema['settings']['anonymousPoll']) && filter_var($schema['settings']['anonymousPoll'], FILTER_VALIDATE_BOOLEAN) ) {
			$user_id = 0;
		}

		$wpdb->insert(
			$table_name,
			array(
				'form_id' => $form_id,
				'user_id' => $user_id,
				'entry_data' => wp_json_encode( $data ),
				'score' => $score
			),
			array( '%d', '%d', '%s', '%f' )
		);

		// Record notification metadata in WP options for dashboard & badges
		$unread_count = (int) get_option( 'dominoform_unread_submissions_count', 0 );
		update_option( 'dominoform_unread_submissions_count', $unread_count + 1 );
		
		$post = get_post( $form_id );
		$form_title_notif = $post ? $post->post_title : (isset($schema['title']) ? $schema['title'] : 'Form #' . $form_id);
		update_option( 'dominoform_latest_submission_info', array(
			'form_id'    => $form_id,
			'form_title' => $form_title_notif,
			'form_type'  => isset($schema['type']) ? $schema['type'] : 'contact',
			'time'       => current_time( 'mysql' )
		) );

		if ( isset( $schema['type'] ) && $schema['type'] === 'contact' ) {
			$is_email_enabled = isset($schema['settings']['emailNotification']) ? filter_var($schema['settings']['emailNotification'], FILTER_VALIDATE_BOOLEAN) : true;
			
			if ( $is_email_enabled ) {
				// 1. Determine Receiver Address (emailTo from settings, fallback to admin_email)
				$to = !empty($schema['settings']['emailTo']) ? $schema['settings']['emailTo'] : get_option('admin_email');
				
				// 2. Determine Email Subject
				$form_title = isset($schema['title']) ? $schema['title'] : get_the_title($form_id);
				$subject = !empty($schema['settings']['emailSubject']) ? $schema['settings']['emailSubject'] : 'New Form Submission: ' . $form_title;
				
				// 3. Format the Email Body using actual Field Labels
				$body = "You have received a new form submission for '{$form_title}':\n\n";
				$body .= "------------------------------------------------------\n";
				
				foreach ($data as $key => $value) {
					// Find the readable label for this field key
					$label = $key;
					if (isset($schema['fields']) && is_array($schema['fields'])) {
						foreach ($schema['fields'] as $field) {
							if ($field['id'] === $key && !empty($field['label'])) {
								$label = $field['label'];
								break;
							}
						}
					}
					
					// Format arrays (like checkboxes/selects) nicely
					$formatted_value = is_array($value) ? implode(', ', $value) : $value;
					
					$body .= strtoupper($label) . ":\n" . $formatted_value . "\n\n";
				}
				
				$body .= "------------------------------------------------------\n";
				$body .= "Powered by DominoForm Builder\n";
				$body .= home_url() . "\n";
				
				// 4. Send the Email
				wp_mail( $to, $subject, $body );
			}
		}

		$response_payload = array(
			'success' => true,
			'message' => 'Entry submitted successfully',
			'score' => $score
		);

		if ( isset( $schema['type'] ) && $schema['type'] === 'poll' ) {
			$response_payload['poll_results'] = $this->calculate_poll_tally( $form_id, $schema );
		}

		return rest_ensure_response( $response_payload );
	}

	public function get_entries( $request ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'dominoform_entries';
		
		$form_id = $request->get_param( 'form_id' );
		$where = "";
		if ( $form_id ) {
			$where = $wpdb->prepare( " WHERE form_id = %d", $form_id );
		}

		$results = $wpdb->get_results( "SELECT * FROM $table_name $where ORDER BY created_at DESC LIMIT 300", ARRAY_A );
		
		foreach ( $results as &$row ) {
			$row['entry_data'] = json_decode( $row['entry_data'], true );
			$post = get_post( $row['form_id'] );
			$row['form_title'] = $post ? $post->post_title : 'Archived / Deleted Form';
			$meta = get_post_meta( $row['form_id'], '_dominoform_schema', true );
			$schema = ! empty( $meta ) ? json_decode( $meta, true ) : array();
			$row['form_type'] = isset( $schema['type'] ) ? $schema['type'] : 'unknown';
			$row['form_fields'] = isset( $schema['fields'] ) ? $schema['fields'] : array();
		}

		return rest_ensure_response( $results );
	}

	public function get_poll_results( $request ) {
		$form_id = intval( $request->get_param( 'id' ) );
		if ( ! $form_id ) {
			return new WP_Error( 'invalid_id', 'Invalid Form ID', array( 'status' => 400 ) );
		}
		$results = $this->calculate_poll_tally( $form_id );
		return rest_ensure_response( $results );
	}

	private function calculate_poll_tally( $form_id, $schema = null ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'dominoform_entries';
		$entries = $wpdb->get_col( $wpdb->prepare( "SELECT entry_data FROM $table_name WHERE form_id = %d", $form_id ) );
		
		if ( ! $schema ) {
			$schema_json = get_post_meta( $form_id, '_dominoform_schema', true );
			$schema = json_decode( $schema_json, true );
		}

		$total_votes = count( $entries );
		$option_counts = array();
		
		if ( ! empty( $schema['fields'] ) && is_array( $schema['fields'] ) ) {
			foreach ( $schema['fields'] as $field ) {
				$fid = $field['id'];
				$option_counts[ $fid ] = array(
					'total' => 0,
					'options' => array()
				);
				if ( ! empty( $field['options'] ) ) {
					$opts = is_array( $field['options'] ) ? $field['options'] : array_map( 'trim', explode( ',', $field['options'] ) );
					foreach ( $opts as $opt ) {
						$opt_label = is_array($opt) && isset($opt['label']) ? $opt['label'] : (is_string($opt) ? $opt : (string)$opt);
						$option_counts[ $fid ]['options'][ $opt_label ] = 0;
					}
				}
			}
		}

		foreach ( $entries as $json ) {
			$data = json_decode( $json, true );
			if ( ! is_array( $data ) ) continue;
			foreach ( $data as $field_id => $val ) {
				if ( ! isset( $option_counts[ $field_id ] ) ) {
					$option_counts[ $field_id ] = array( 'total' => 0, 'options' => array() );
				}
				$values = is_array( $val ) ? $val : array( $val );
				foreach ( $values as $v ) {
					$v_str = (string) $v;
					if ( ! isset( $option_counts[ $field_id ]['options'][ $v_str ] ) ) {
						$option_counts[ $field_id ]['options'][ $v_str ] = 0;
					}
					$option_counts[ $field_id ]['options'][ $v_str ]++;
					$option_counts[ $field_id ]['total']++;
				}
			}
		}

		foreach ( $option_counts as $field_id => &$f_data ) {
			$tot = $f_data['total'];
			$f_data['percentages'] = array();
			foreach ( $f_data['options'] as $opt => $cnt ) {
				$f_data['percentages'][ $opt ] = $tot > 0 ? round( ( $cnt / $tot ) * 100, 1 ) : 0;
			}
		}

		return array(
			'total_submissions' => $total_votes,
			'tally' => $option_counts
		);
	}

	public function delete_entry( $request ) {
		global $wpdb;
		$id = intval( $request->get_param( 'id' ) );
		if ( ! $id ) {
			return new WP_Error( 'invalid_id', 'Invalid entry ID', array( 'status' => 400 ) );
		}
		$table_name = $wpdb->prefix . 'dominoform_entries';
		$deleted = $wpdb->delete( $table_name, array( 'id' => $id ), array( '%d' ) );
		return rest_ensure_response( array( 'success' => (bool) $deleted ) );
	}
}
