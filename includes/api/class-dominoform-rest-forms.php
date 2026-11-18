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

		register_rest_route( $namespace, '/forms/bulk-delete', array(
			'methods'  => 'POST',
			'callback' => array( $this, 'bulk_delete_forms' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/forms/(?P<id>\d+)/duplicate', array(
			'methods'  => 'POST',
			'callback' => array( $this, 'duplicate_form' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/forms/(?P<id>\d+)/analytics', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_form_analytics' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/dashboard/stats', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_dashboard_stats' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		// Survey Bulk Insert endpoints
		register_rest_route( $namespace, '/survey/bulk-validate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'survey_bulk_validate' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $namespace, '/survey/bulk-import', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'survey_bulk_import' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $namespace, '/survey/bulk-undo', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'survey_bulk_undo' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
	}

	public function admin_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Determines whether the current visitor may see the raw (unfiltered) form schema.
	 *
	 * Falls back to validating the logged-in auth cookie because public REST requests
	 * made without a nonce are treated as anonymous by WordPress core.
	 *
	 * @param int $post_id Form post ID.
	 * @return bool
	 */
	private function current_user_can_edit_form( $post_id ) {
		if ( current_user_can( 'edit_post', $post_id ) || current_user_can( 'manage_options' ) ) {
			return true;
		}
		$cookie_user_id = wp_validate_auth_cookie( '', 'logged_in' );
		return $cookie_user_id && ( user_can( $cookie_user_id, 'edit_post', $post_id ) || user_can( $cookie_user_id, 'manage_options' ) );
	}

	/**
	 * Removes private data from a schema before it is served to public visitors.
	 *
	 * Strips quiz answer keys/explanations (scoring happens server-side, so the
	 * participant never needs them) and admin-only settings such as notification
	 * recipients, webhook URLs and quiz access passwords.
	 *
	 * @param array $schema Full form schema.
	 * @return array Public-safe schema.
	 */
	public static function sanitize_schema_for_public( $schema ) {
		if ( ! is_array( $schema ) ) {
			return array();
		}

		$private_question_keys = array( 'correct_answers', 'correct_answer', 'correctAnswer', 'correctAnswers', 'acceptedAnswers', 'explanation' );
		foreach ( array( 'questions', 'fields' ) as $list_key ) {
			if ( empty( $schema[ $list_key ] ) || ! is_array( $schema[ $list_key ] ) ) {
				continue;
			}
			// Answer keys only matter for quizzes; leave survey/contact field configs intact.
			if ( 'fields' === $list_key && ( ! isset( $schema['type'] ) || 'quiz' !== $schema['type'] ) ) {
				continue;
			}
			foreach ( $schema[ $list_key ] as $idx => $question ) {
				if ( ! is_array( $question ) ) {
					continue;
				}
				foreach ( $private_question_keys as $pk ) {
					unset( $schema[ $list_key ][ $idx ][ $pk ] );
				}
				if ( ! empty( $question['options'] ) && is_array( $question['options'] ) ) {
					foreach ( $question['options'] as $o_idx => $opt ) {
						if ( is_array( $opt ) ) {
							unset( $schema[ $list_key ][ $idx ]['options'][ $o_idx ]['is_correct'], $schema[ $list_key ][ $idx ]['options'][ $o_idx ]['isCorrect'] );
						}
					}
				}
			}
		}

		$private_setting_keys = array(
			'quizPassword', 'emailTo', 'emailCc', 'emailBcc', 'emailReplyTo', 'emailTemplate',
			'webhookUrl', 'autoReplyBody', 'autoReplySubject',
		);
		foreach ( array( 'settings', 'quiz_settings' ) as $settings_key ) {
			if ( ! empty( $schema[ $settings_key ] ) && is_array( $schema[ $settings_key ] ) ) {
				foreach ( $private_setting_keys as $sk ) {
					unset( $schema[ $settings_key ][ $sk ] );
				}
			}
		}

		return $schema;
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
		$quiz_slug   = isset($settings['quizSlug']) && !empty($settings['quizSlug']) ? $settings['quizSlug'] : 'quiz';
		$poll_slug   = isset($settings['pollSlug']) && !empty($settings['pollSlug']) ? $settings['pollSlug'] : 'poll';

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

			$fields_count = 0;
			if ( ! empty( $schema['fields'] ) && is_array( $schema['fields'] ) ) {
				$fields_count = count( $schema['fields'] );
			} elseif ( ! empty( $schema['questions'] ) && is_array( $schema['questions'] ) ) {
				$fields_count = count( $schema['questions'] );
			}

			$forms[] = array(
				'id'             => $post->ID,
				'title'          => $post->post_title,
				'slug'           => $post->post_name,
				'schema'         => $schema,
				'fields_count'   => $fields_count,
				'entries_count'  => $entries_count,
				'views_count'    => $views_count,
				'status'         => $post->post_status,
				'created_at'     => $post->post_date,
				'updated_at'     => $post->post_modified,
				'survey_url'     => home_url( '/' . $survey_slug . '/' . $post->post_name . '/' ),
				'quiz_url'       => home_url( '/' . $quiz_slug . '/' . $post->post_name . '/' ),
				'poll_url'       => home_url( '/' . $poll_slug . '/' . $post->post_name . '/' ),
				'shortcode'      => '[dominoform id="' . $post->ID . '"]',
				'quiz_shortcode' => '[dominoform_quiz id="' . $post->ID . '"]',
				'survey_shortcode' => '[dominoform_survey id="' . $post->ID . '"]',
				'poll_shortcode' => '[dominoform_poll id="' . $post->ID . '"]',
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

		$can_edit = $this->current_user_can_edit_form( $post->ID );

		// Any non-published status (draft, pending, private, trash) is hidden from the public.
		if ( $post->post_status !== 'publish' && ! $can_edit ) {
			return new WP_Error( 'unpublished', 'This assessment is currently unpublished (draft mode).', array( 'status' => 403 ) );
		}

		$settings = get_option('dominoform_global_settings', array());
		$survey_slug = isset($settings['surveySlug']) && !empty($settings['surveySlug']) ? $settings['surveySlug'] : 'survey';
		$quiz_slug   = isset($settings['quizSlug']) && !empty($settings['quizSlug']) ? $settings['quizSlug'] : 'quiz';
		$poll_slug   = isset($settings['pollSlug']) && !empty($settings['pollSlug']) ? $settings['pollSlug'] : 'poll';

		$schema_json = get_post_meta( $post->ID, '_dominoform_schema', true );
		if ( is_string( $schema_json ) ) {
			$schema = json_decode( $schema_json, true );
			if ( is_string( $schema ) ) {
				$schema = json_decode( $schema, true );
			}
		} else {
			$schema = $schema_json;
		}
		$schema = is_array( $schema ) ? $schema : array();

		// Public visitors must never receive answer keys or admin-only settings.
		if ( ! $can_edit ) {
			$schema = self::sanitize_schema_for_public( $schema );
		}

		return rest_ensure_response( array(
			'id'             => $post->ID,
			'title'          => $post->post_title,
			'status'         => $post->post_status,
			'slug'           => $post->post_name,
			'schema'         => $schema,
			'survey_url'     => home_url( '/' . $survey_slug . '/' . $post->post_name . '/' ),
			'quiz_url'       => home_url( '/' . $quiz_slug . '/' . $post->post_name . '/' ),
			'poll_url'       => home_url( '/' . $poll_slug . '/' . $post->post_name . '/' ),
			'shortcode'      => '[dominoform id="' . $post->ID . '"]',
			'quiz_shortcode' => '[dominoform_quiz id="' . $post->ID . '"]',
			'survey_shortcode' => '[dominoform_survey id="' . $post->ID . '"]',
			'poll_shortcode' => '[dominoform_poll id="' . $post->ID . '"]',
		) );
	}

	public function save_form( $request ) {
		$params = $request->get_params();
		$id     = $request->get_param( 'id' );
		$title  = $request->get_param( 'title' );
		$status = $request->get_param( 'status' );
		$slug   = $request->get_param( 'slug' );


		// Only allow updating existing DominoForm posts; otherwise an arbitrary post/page ID
		// would silently be converted into a 'dominoform' post by wp_update_post().
		if ( $id ) {
			$id = intval( $id );
			$existing = get_post( $id );
			if ( ! $existing || $existing->post_type !== 'dominoform' ) {
				return new WP_Error( 'not_found', 'Form not found', array( 'status' => 404 ) );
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

		if ( ! empty( $slug ) ) {
			$post_data['post_name'] = sanitize_title( $slug );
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
			// wp_slash() is required: update_post_meta() unslashes its value, which would strip
			// JSON escapes (\" and \n) and corrupt any schema containing quotes or newlines.
			update_post_meta( $post_id, '_dominoform_schema', wp_slash( wp_json_encode( $schema_to_save, JSON_UNESCAPED_UNICODE ) ) );
		}

		$settings = get_option('dominoform_global_settings', array());
		$survey_slug = isset($settings['surveySlug']) && !empty($settings['surveySlug']) ? $settings['surveySlug'] : 'survey';
		$quiz_slug   = isset($settings['quizSlug']) && !empty($settings['quizSlug']) ? $settings['quizSlug'] : 'quiz';
		$poll_slug   = isset($settings['pollSlug']) && !empty($settings['pollSlug']) ? $settings['pollSlug'] : 'poll';

		$updated_post = get_post( $post_id );
		return rest_ensure_response( array(
			'id'             => $post_id,
			'title'          => $updated_post->post_title,
			'status'         => $updated_post->post_status,
			'slug'           => $updated_post->post_name,
			'quiz_url'       => home_url( '/' . $quiz_slug . '/' . $updated_post->post_name . '/' ),
			'survey_url'     => home_url( '/' . $survey_slug . '/' . $updated_post->post_name . '/' ),
			'poll_url'       => home_url( '/' . $poll_slug . '/' . $updated_post->post_name . '/' ),
			'quiz_shortcode' => '[dominoform_quiz id="' . $post_id . '"]',
			'survey_shortcode' => '[dominoform_survey id="' . $post_id . '"]',
			'poll_shortcode' => '[dominoform_poll id="' . $post_id . '"]',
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

	public function bulk_delete_forms( $request ) {
		$ids = $request->get_param( 'ids' );
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return new WP_Error( 'invalid_ids', 'No form IDs provided', array( 'status' => 400 ) );
		}

		global $wpdb;
		$entries_table = $wpdb->prefix . 'dominoform_entries';
		$deleted_ids = array();

		foreach ( $ids as $id ) {
			$id = intval( $id );
			$post = get_post( $id );
			if ( $post && $post->post_type === 'dominoform' ) {
				wp_delete_post( $id, true );
				$wpdb->delete( $entries_table, array( 'form_id' => $id ), array( '%d' ) );
				$deleted_ids[] = $id;
			}
		}

		return rest_ensure_response( array(
			'success'     => true,
			'deleted_ids' => $deleted_ids,
			'count'       => count( $deleted_ids )
		) );
	}

	public function duplicate_form( $request ) {
		$id = $request->get_param( 'id' );
		$original = get_post( $id );
		if ( ! $original || $original->post_type !== 'dominoform' ) {
			return new WP_Error( 'not_found', 'Form not found', array( 'status' => 404 ) );
		}

		$schema_json = get_post_meta( $id, '_dominoform_schema', true );

		$new_title = $original->post_title . ' (Copy)';
		$new_post_id = wp_insert_post( array(
			'post_title'  => $new_title,
			'post_type'   => 'dominoform',
			'post_status' => 'draft',
		) );

		if ( is_wp_error( $new_post_id ) ) {
			return $new_post_id;
		}

		if ( ! empty( $schema_json ) ) {
			$schema = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
			if ( is_array( $schema ) ) {
				$schema['title'] = $new_title;
				if ( isset( $schema['type'] ) && $schema['type'] === 'poll' && ! empty( $schema['fields'] ) ) {
					foreach ( $schema['fields'] as &$f ) {
						if ( ! empty( $f['options'] ) && is_array( $f['options'] ) ) {
							foreach ( $f['options'] as $oIdx => &$opt ) {
								if ( is_array( $opt ) ) {
									$opt['id'] = 'opt_' . wp_generate_password( 8, false );
								}
							}
						}
					}
				}
				$schema_json = wp_json_encode( $schema, JSON_UNESCAPED_UNICODE );
			}
			update_post_meta( $new_post_id, '_dominoform_schema', wp_slash( $schema_json ) );
		}

		$updated = get_post( $new_post_id );
		$final_schema = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;

		return rest_ensure_response( array(
			'success' => true,
			'id'      => $new_post_id,
			'title'   => $updated->post_title,
			'status'  => $updated->post_status,
			'slug'    => $updated->post_name,
			'schema'  => is_array( $final_schema ) ? $final_schema : array(),
		) );
	}

	public function get_form_analytics( $request ) {
		global $wpdb;
		$id = $request->get_param( 'id' );
		$entries_table = $wpdb->prefix . 'dominoform_entries';

		// Entries are stamped with current_time('mysql') (site-local time), so compare against
		// site-local time instead of MySQL's NOW()/CURDATE(), which use the DB server's timezone.
		$wp_now   = current_time( 'mysql' );
		$wp_today = current_time( 'Y-m-d' );

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $entries_table WHERE form_id = %d", $id ) );
		$today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $entries_table WHERE form_id = %d AND DATE(created_at) = '{$wp_today}'", $id ) );
		$week  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $entries_table WHERE form_id = %d AND created_at >= DATE_SUB('{$wp_now}', INTERVAL 7 DAY)", $id ) );
		$views = (int) get_post_meta( $id, '_dominoform_views_count', true );
		$conv  = $views > 0 ? round( ( $total / $views ) * 100, 1 ) : 0;

		$latest = $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM $entries_table WHERE form_id = %d ORDER BY created_at DESC LIMIT 1", $id ) );

		return rest_ensure_response( array(
			'total_submissions'     => $total,
			'submissions_today'     => $today,
			'submissions_this_week' => $week,
			'views_count'           => $views,
			'conversion_rate'       => $conv,
			'latest_submission'     => $latest ? $latest : null,
		) );
	}

	public function get_dashboard_stats( $request ) {
		global $wpdb;
		$entries_table  = $wpdb->prefix . 'dominoform_entries';
		$posts_table    = $wpdb->posts;
		$postmeta_table = $wpdb->postmeta;

		// Use site-local time consistently (entries and post_date are stored in site-local time).
		$wp_now    = current_time( 'mysql' );
		$wp_today  = current_time( 'Y-m-d' );
		$wp_now_ts = current_time( 'timestamp' );

		// 1. Total Forms
		$total_forms = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$posts_table} WHERE post_type = 'dominoform' AND post_status IN ('publish', 'draft')"
		);

		// 1.1 Form Type Breakdown (Contact Form, Survey, Quiz, Poll)
		$all_form_ids = get_posts( array(
			'post_type'   => 'dominoform',
			'numberposts' => -1,
			'post_status' => array( 'publish', 'draft' ),
			'fields'      => 'ids',
		) );

		$breakdown = array(
			'contact' => 0,
			'survey'  => 0,
			'quiz'    => 0,
			'poll'    => 0,
		);

		foreach ( $all_form_ids as $form_id ) {
			$schema_json = get_post_meta( $form_id, '_dominoform_schema', true );
			$schema = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
			if ( is_string( $schema ) ) {
				$schema = json_decode( $schema, true );
			}
			$type = ( is_array( $schema ) && ! empty( $schema['type'] ) ) ? $schema['type'] : 'contact';
			if ( isset( $breakdown[ $type ] ) ) {
				$breakdown[ $type ]++;
			} else {
				$breakdown['contact']++;
			}
		}

		$forms_this_week = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$posts_table} 
			 WHERE post_type = 'dominoform' 
			   AND post_status IN ('publish', 'draft') 
			   AND post_date >= DATE_SUB('{$wp_now}', INTERVAL 7 DAY)"
		);

		$forms_last_week = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$posts_table} 
			 WHERE post_type = 'dominoform' 
			   AND post_status IN ('publish', 'draft') 
			   AND post_date >= DATE_SUB('{$wp_now}', INTERVAL 14 DAY) 
			   AND post_date < DATE_SUB('{$wp_now}', INTERVAL 7 DAY)"
		);

		// 2. Submissions
		$total_submissions = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$entries_table}"
		);

		$submissions_this_week = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$entries_table} WHERE created_at >= DATE_SUB('{$wp_now}', INTERVAL 7 DAY)"
		);

		$submissions_last_week = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$entries_table} 
			 WHERE created_at >= DATE_SUB('{$wp_now}', INTERVAL 14 DAY) 
			   AND created_at < DATE_SUB('{$wp_now}', INTERVAL 7 DAY)"
		);

		if ( $submissions_last_week > 0 ) {
			$submissions_diff_pct = round( ( ( $submissions_this_week - $submissions_last_week ) / $submissions_last_week ) * 100, 1 );
		} elseif ( $submissions_this_week > 0 ) {
			$submissions_diff_pct = 100.0;
		} else {
			$submissions_diff_pct = 0.0;
		}

		// 2.1 Submissions Breakdown by Form Type
		$submissions_breakdown = array(
			'contact' => 0,
			'survey'  => 0,
			'quiz'    => 0,
			'poll'    => 0,
		);

		$entries_grouped = $wpdb->get_results(
			"SELECT form_id, COUNT(*) as cnt FROM {$entries_table} GROUP BY form_id",
			ARRAY_A
		);

		$active_forms_count = 0;
		if ( ! empty( $entries_grouped ) ) {
			foreach ( $entries_grouped as $eg ) {
				$fid = (int) $eg['form_id'];
				$cnt = (int) $eg['cnt'];
				if ( $cnt > 0 ) {
					$active_forms_count++;
				}
				$schema_json = get_post_meta( $fid, '_dominoform_schema', true );
				$schema = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
				if ( is_string( $schema ) ) {
					$schema = json_decode( $schema, true );
				}
				$type = ( is_array( $schema ) && ! empty( $schema['type'] ) ) ? $schema['type'] : 'contact';
				if ( isset( $submissions_breakdown[ $type ] ) ) {
					$submissions_breakdown[ $type ] += $cnt;
				} else {
					$submissions_breakdown['contact'] += $cnt;
				}
			}
		}

		$avg_submissions_per_form = $total_forms > 0 ? round( $total_submissions / $total_forms, 1 ) : 0.0;

		// 3. Views & Conversion
		$total_views = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(CAST(meta_value AS UNSIGNED)), 0) 
				 FROM {$postmeta_table} pm 
				 JOIN {$posts_table} p ON pm.post_id = p.ID 
				 WHERE p.post_type = 'dominoform' 
				   AND pm.meta_key = %s",
				'_dominoform_views_count'
			)
		);

		if ( $total_views > 0 ) {
			$conversion_rate = round( ( $total_submissions / $total_views ) * 100, 1 );
		} else {
			$conversion_rate = 0.0;
		}

		$submissions_last_30 = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$entries_table} WHERE created_at >= DATE_SUB('{$wp_now}', INTERVAL 30 DAY)"
		);
		$submissions_prior_30 = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$entries_table} 
			 WHERE created_at >= DATE_SUB('{$wp_now}', INTERVAL 60 DAY) 
			   AND created_at < DATE_SUB('{$wp_now}', INTERVAL 30 DAY)"
		);

		if ( $submissions_prior_30 > 0 ) {
			$conversion_diff_pct = round( ( ( $submissions_last_30 - $submissions_prior_30 ) / $submissions_prior_30 ) * 100, 1 );
		} elseif ( $submissions_last_30 > 0 ) {
			$conversion_diff_pct = 100.0;
		} else {
			$conversion_diff_pct = 0.0;
		}

		// 4. Daily Submissions for the Last 7 Days (Chart)
		$raw_daily = $wpdb->get_results(
			"SELECT DATE(created_at) as entry_date, COUNT(*) as count 
			 FROM {$entries_table} 
			 WHERE created_at >= DATE_SUB('{$wp_today}', INTERVAL 6 DAY) 
			 GROUP BY DATE(created_at)",
			ARRAY_A
		);
		$counts_by_date = array();
		if ( is_array( $raw_daily ) ) {
			foreach ( $raw_daily as $row ) {
				$counts_by_date[ $row['entry_date'] ] = (int) $row['count'];
			}
		}

		$chart_data = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$date_str = gmdate( 'Y-m-d', $wp_now_ts - ( $i * DAY_IN_SECONDS ) );
			$day_name = gmdate( 'D', $wp_now_ts - ( $i * DAY_IN_SECONDS ) );
			$chart_data[] = array(
				'date'        => $date_str,
				'name'        => $day_name,
				'submissions' => isset( $counts_by_date[ $date_str ] ) ? $counts_by_date[ $date_str ] : 0,
			);
		}

		// 5. Recent Forms
		$recent_posts = get_posts( array(
			'post_type'   => 'dominoform',
			'numberposts' => 5,
			'post_status' => array( 'publish', 'draft' ),
			'orderby'     => 'date',
			'order'       => 'DESC',
		) );

		$recent_forms = array();
		foreach ( $recent_posts as $rp ) {
			$schema_json = get_post_meta( $rp->ID, '_dominoform_schema', true );
			$schema = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
			if ( ! is_array( $schema ) ) $schema = array();

			$type = isset( $schema['type'] ) ? $schema['type'] : 'contact';
			$entries_cnt = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$entries_table} WHERE form_id = %d",
				$rp->ID
			) );

			$recent_forms[] = array(
				'id'            => $rp->ID,
				'title'         => $rp->post_title ? $rp->post_title : 'Untitled Form',
				'status'        => $rp->post_status,
				'type'          => $type,
				'entries_count' => $entries_cnt,
				'created_at'    => $rp->post_date,
			);
		}

		return rest_ensure_response( array(
			'total_forms'              => $total_forms,
			'breakdown'                => $breakdown,
			'submissions_breakdown'    => $submissions_breakdown,
			'active_forms_count'       => $active_forms_count,
			'avg_submissions_per_form' => $avg_submissions_per_form,
			'forms_this_week'          => $forms_this_week,
			'forms_last_week'       => $forms_last_week,
			'total_submissions'     => $total_submissions,
			'submissions_this_week' => $submissions_this_week,
			'submissions_last_week' => $submissions_last_week,
			'submissions_diff_pct'  => $submissions_diff_pct,
			'total_views'           => $total_views,
			'conversion_rate'       => $conversion_rate,
			'conversion_diff_pct'   => $conversion_diff_pct,
			'chart_data'            => $chart_data,
			'recent_forms'          => $recent_forms,
		) );
	}

	// ==================== SURVEY BULK INSERT ====================

	/**
	 * Validate pasted DSIF JSON for survey questions.
	 * Reuses DominoForm_Bulk_Importer::clean_and_parse_json() but applies survey-specific checks.
	 */
	public function survey_bulk_validate( $request ) {
		$raw_json = $request->get_param( 'raw_json' );
		if ( empty( $raw_json ) ) {
			return new WP_Error( 'empty_input', __( 'Please provide raw JSON text to validate.', 'dominoform-form-builder' ), array( 'status' => 400 ) );
		}

		// Reuse existing JSON cleaner (strips markdown fences, etc.)
		$parsed = DominoForm_Bulk_Importer::clean_and_parse_json( $raw_json );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		// Validate using survey-aware logic
		$result = $this->validate_survey_payload( $parsed );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	private function validate_survey_payload( $payload ) {
		$allowed_types = array(
			'radio', 'checkbox', 'dropdown', 'yes_no', 'short_text', 'paragraph',
			'scale', 'rating', 'nps', 'numeric_rating', 'emoji_scale', 'satisfaction',
			'matrix_single', 'matrix_multiple', 'ranking', 'slider',
			'email', 'number', 'date', 'time', 'name', 'phone', 'country', 'consent',
			'semantic_diff', 'image_choice',
		);

		$questions = isset( $payload['questions'] ) && is_array( $payload['questions'] ) ? $payload['questions'] : array();
		if ( empty( $questions ) ) {
			return new WP_Error( 'no_questions', __( 'No questions found in payload.', 'dominoform-form-builder' ), array( 'status' => 422 ) );
		}

		$ready   = array();
		$review  = array();
		$invalid = array();

		foreach ( $questions as $idx => $q ) {
			$item_idx = $idx + 1;
			$errors   = array();
			$warnings = array();

			$type     = isset( $q['type'] ) ? sanitize_text_field( $q['type'] ) : '';
			$question = isset( $q['question'] ) ? sanitize_text_field( $q['question'] ) : ( isset( $q['label'] ) ? sanitize_text_field( $q['label'] ) : '' );
			$options  = isset( $q['options'] ) && is_array( $q['options'] ) ? $q['options'] : array();
			$required = isset( $q['required'] ) ? (bool) $q['required'] : true;
			$description = isset( $q['description'] ) ? sanitize_textarea_field( $q['description'] ) : '';
			$needs_review = false;
			$review_note  = '';

			// Validate type
			if ( empty( $type ) ) {
				$type = 'radio'; // default
				$warnings[] = 'No type specified, defaulted to radio.';
				$needs_review = true;
				$review_note = 'Question type was missing, defaulted to radio.';
			} elseif ( ! in_array( $type, $allowed_types, true ) ) {
				$type = 'radio';
				$warnings[] = 'Unrecognised type, defaulted to radio.';
				$needs_review = true;
				$review_note = 'Unrecognised question type, defaulted to radio.';
			}

			// Validate question text
			if ( empty( $question ) ) {
				$errors[] = 'Question text is required.';
			}

			// Validate options for choice types
			$choice_types = array( 'radio', 'checkbox', 'dropdown', 'image_choice', 'ranking' );
			if ( in_array( $type, $choice_types, true ) ) {
				if ( empty( $options ) || count( $options ) < 2 ) {
					$errors[] = 'Choice questions require at least 2 options.';
				} else {
					// Ensure options have IDs
					$sanitized_opts = array();
					foreach ( $options as $oi => $opt ) {
						$opt_id   = isset( $opt['id'] ) && ! empty( $opt['id'] ) ? sanitize_key( $opt['id'] ) : 'opt_' . ( $oi + 1 );
						$opt_text = isset( $opt['text'] ) ? sanitize_text_field( $opt['text'] ) : '';
						if ( empty( $opt_text ) ) {
							$warnings[] = 'Option ' . ( $oi + 1 ) . ' has empty text.';
							$needs_review = true;
						}
						$sanitized_opts[] = array( 'id' => $opt_id, 'text' => $opt_text );
					}
					$options = $sanitized_opts;
				}
			} else {
				if ( ! is_array( $options ) ) {
					$options = array();
				}
			}

			$row = array(
				'index'       => $item_idx,
				'type'        => $type,
				'question'    => $question,
				'description' => $description,
				'options'     => $options,
				'required'    => $required,
				'needs_review'=> $needs_review,
				'review_note' => $review_note,
				'warnings'    => $warnings,
				'errors'      => $errors,
			);

			if ( ! empty( $errors ) ) {
				$invalid[] = $row;
			} elseif ( $needs_review ) {
				$review[] = $row;
			} else {
				$ready[] = $row;
			}
		}

		return array(
			'total_detected'   => count( $questions ),
			'valid_count'      => count( $ready ) + count( $review ),
			'ready_count'      => count( $ready ),
			'review_count'     => count( $review ),
			'invalid_count'    => count( $invalid ),
			'ready_questions'  => $ready,
			'review_questions' => $review,
			'invalid_questions'=> $invalid,
		);
	}

	/**
	 * Import validated survey questions into the survey's schema fields array.
	 */
	public function survey_bulk_import( $request ) {
		global $wpdb;

		$survey_id     = intval( $request->get_param( 'survey_id' ) );
		$questions     = $request->get_param( 'questions' );
		$skip_dupes    = ! empty( $request->get_param( 'skip_duplicates' ) );
		$overrides     = is_array( $request->get_param( 'overrides' ) ) ? $request->get_param( 'overrides' ) : array();
		$type_override = isset( $overrides['type_override'] ) ? sanitize_text_field( $overrides['type_override'] ) : '';
		$make_required = ! empty( $overrides['make_all_required'] );

		if ( ! is_array( $questions ) || empty( $questions ) ) {
			return new WP_Error( 'empty_questions', __( 'No questions provided for import.', 'dominoform-form-builder' ), array( 'status' => 400 ) );
		}

		// Load existing survey schema
		$post = $survey_id > 0 ? get_post( $survey_id ) : null;
		$schema = array();
		if ( $post && $post->post_type === 'dominoform' ) {
			$schema_json = get_post_meta( $post->ID, '_dominoform_schema', true );
			if ( ! empty( $schema_json ) ) {
				$schema = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
				if ( ! is_array( $schema ) ) $schema = array();
			}
		}

		$existing_fields = isset( $schema['fields'] ) && is_array( $schema['fields'] ) ? $schema['fields'] : array();
		$existing_labels = array_map( function( $f ) {
			return strtolower( trim( isset( $f['label'] ) ? $f['label'] : ( isset( $f['question'] ) ? $f['question'] : '' ) ) );
		}, $existing_fields );

		$imported_count = 0;
		$imported_ids   = array();
		$bulk_import_id = 'sbulk_' . time() . '_' . wp_generate_password( 6, false );

		foreach ( $questions as $q ) {
			$type     = ! empty( $type_override ) ? sanitize_text_field( $type_override ) : sanitize_text_field( $q['type'] ?? 'radio' );
			$label    = sanitize_text_field( $q['question'] ?? $q['label'] ?? '' );
			$desc     = sanitize_textarea_field( $q['description'] ?? '' );
			$required = $make_required ? true : (bool) ( $q['required'] ?? true );
			$options  = isset( $q['options'] ) && is_array( $q['options'] ) ? $q['options'] : array();

			if ( empty( $label ) ) continue;

			// Skip duplicates check
			if ( $skip_dupes && in_array( strtolower( trim( $label ) ), $existing_labels, true ) ) {
				continue;
			}

			$field_id = 'field_' . wp_generate_password( 8, false );
			$new_field = array(
				'id'             => $field_id,
				'type'           => $type,
				'label'          => $label,
				'description'    => $desc,
				'required'       => $required,
				'options'        => $options,
				'_bulk_import_id'=> $bulk_import_id,
			);

			$existing_fields[] = $new_field;
			$existing_labels[] = strtolower( trim( $label ) );
			$imported_ids[]    = $field_id;
			$imported_count++;
		}

		if ( $imported_count === 0 ) {
			return new WP_Error( 'no_imported', __( 'No questions were imported (all may have been duplicates).', 'dominoform-form-builder' ), array( 'status' => 422 ) );
		}

		// Merge back into schema and save
		if ( ! isset( $schema['fields'] ) ) $schema['fields'] = array();
		$schema['fields'] = $existing_fields;

		if ( $post && $post->post_type === 'dominoform' ) {
			update_post_meta( $post->ID, '_dominoform_schema', wp_slash( wp_json_encode( $schema, JSON_UNESCAPED_UNICODE ) ) );
		}

		return rest_ensure_response( array(
			'success'        => true,
			'imported_count' => $imported_count,
			'imported_ids'   => $imported_ids,
			'bulk_import_id' => $bulk_import_id,
		) );
	}

	/**
	 * Undo a previous survey bulk import by removing fields tagged with the bulk_import_id.
	 */
	public function survey_bulk_undo( $request ) {
		$bulk_import_id = sanitize_text_field( $request->get_param( 'bulk_import_id' ) );
		$survey_id      = intval( $request->get_param( 'survey_id' ) );

		if ( empty( $bulk_import_id ) ) {
			return new WP_Error( 'missing_id', __( 'Invalid batch import ID.', 'dominoform-form-builder' ), array( 'status' => 400 ) );
		}

		$post = $survey_id > 0 ? get_post( $survey_id ) : null;
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			return new WP_Error( 'not_found', __( 'Survey not found.', 'dominoform-form-builder' ), array( 'status' => 404 ) );
		}

		$schema_json = get_post_meta( $post->ID, '_dominoform_schema', true );
		$schema = ! empty( $schema_json ) ? ( is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json ) : array();
		if ( ! is_array( $schema ) ) $schema = array();

		// Guard against schemas without a fields array (count(null) is a TypeError on PHP 8).
		if ( ! isset( $schema['fields'] ) || ! is_array( $schema['fields'] ) ) {
			$schema['fields'] = array();
		}
		$original_count = count( $schema['fields'] );
		$schema['fields'] = array_values( array_filter( $schema['fields'], function( $f ) use ( $bulk_import_id ) {
			return ! isset( $f['_bulk_import_id'] ) || $f['_bulk_import_id'] !== $bulk_import_id;
		} ) );

		$removed_count = $original_count - count( $schema['fields'] );
		update_post_meta( $post->ID, '_dominoform_schema', wp_slash( wp_json_encode( $schema, JSON_UNESCAPED_UNICODE ) ) );

		return rest_ensure_response( array(
			'success'       => true,
			'removed_count' => $removed_count,
		) );
	}
}
