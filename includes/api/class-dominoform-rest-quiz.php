<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Rest_Quiz {

	public function init() {
		$ns = 'dominoform/v1';

		// Question Bank CRUD
		register_rest_route( $ns, '/quiz/questions', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_questions' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/questions', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'save_question' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/questions/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( $this, 'delete_question' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/questions/(?P<id>\d+)/duplicate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'duplicate_question' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/categories', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_categories' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/sub-categories', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_sub_categories' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/import', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'import_questions' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/export', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'export_questions' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/bulk-validate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'bulk_validate_questions' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/bulk-import', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'bulk_import_questions' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/bulk-undo', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'bulk_undo_import' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		// Participant Quiz Session / Attempt Endpoints
		register_rest_route( $ns, '/quiz/start', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'start_attempt' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route( $ns, '/quiz/auto-save', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'auto_save_attempt' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route( $ns, '/quiz/submit', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'submit_attempt' ),
			'permission_callback' => '__return_true',
		) );

		// Admin Attempt Management & Grading
		register_rest_route( $ns, '/quiz/attempts', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_attempts' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/attempts/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_attempt_detail' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/attempts/(?P<id>\d+)/grade', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'grade_attempt' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/attempts/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( $this, 'delete_attempt' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		// Analytics & Leaderboard
		register_rest_route( $ns, '/quiz/analytics/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_quiz_analytics' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
		register_rest_route( $ns, '/quiz/leaderboard/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_quiz_leaderboard' ),
			// Only the admin Quiz dashboard consumes this; it exposes candidate names and scores,
			// so it must not be public.
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
	}

	public function admin_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Safely reads a property from a user account. Returns '' if the user no longer exists,
	 * avoiding fatal "property on false" errors for attempts made by since-deleted users.
	 *
	 * @param int    $user_id User ID.
	 * @param string $field   WP_User property (e.g. display_name, user_email).
	 * @return string
	 */
	private static function user_field( $user_id, $field ) {
		if ( ! $user_id ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return ( $user && isset( $user->$field ) ) ? (string) $user->$field : '';
	}

	// ==================== QUESTION BANK METHODS ====================

	public function get_questions( $request ) {
		$params = $request->get_params();
		$questions = DominoForm_Question_Bank::get_questions( $params );
		return rest_ensure_response( $questions );
	}

	public function save_question( $request ) {
		$data = $request->get_json_params();
		if ( empty( $data ) ) {
			$data = $request->get_params();
		}
		$id = DominoForm_Question_Bank::save_question( $data );
		return rest_ensure_response( array( 'success' => true, 'id' => $id ) );
	}

	public function delete_question( $request ) {
		$id = intval( $request->get_param( 'id' ) );
		$res = DominoForm_Question_Bank::delete_question( $id );
		return rest_ensure_response( array( 'success' => (bool) $res ) );
	}

	public function duplicate_question( $request ) {
		$id = intval( $request->get_param( 'id' ) );
		$new_id = DominoForm_Question_Bank::duplicate_question( $id );
		return rest_ensure_response( array( 'success' => (bool) $new_id, 'id' => $new_id ) );
	}

	public function get_categories() {
		$cats = DominoForm_Question_Bank::get_categories();
		return rest_ensure_response( $cats );
	}

	public function get_sub_categories( $request ) {
		$category = sanitize_text_field( $request->get_param( 'category' ) );
		$subs     = DominoForm_Question_Bank::get_sub_categories( $category );
		return rest_ensure_response( $subs );
	}

	public function export_questions() {
		$questions = DominoForm_Question_Bank::get_questions( array( 'limit' => 5000 ) );
		return rest_ensure_response( $questions );
	}

	public function import_questions( $request ) {
		$items = $request->get_param( 'questions' );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'invalid_data', 'Expected an array of questions.', array( 'status' => 400 ) );
		}
		$imported = 0;
		foreach ( $items as $item ) {
			unset( $item['id'] );
			DominoForm_Question_Bank::save_question( $item );
			$imported++;
		}
		return rest_ensure_response( array( 'success' => true, 'count' => $imported ) );
	}

	public function bulk_validate_questions( $request ) {
		$raw_json = $request->get_param( 'raw_json' );
		if ( empty( $raw_json ) ) {
			$raw_json = $request->get_param( 'json' );
		}

		if ( empty( $raw_json ) ) {
			$payload = $request->get_param( 'payload' );
			if ( is_array( $payload ) ) {
				$validation = DominoForm_Bulk_Importer::validate_payload( $payload );
				return is_wp_error( $validation ) ? $validation : rest_ensure_response( $validation );
			}
			return new WP_Error( 'empty_input', __( 'Please provide raw JSON text to validate.', 'dominoform-form-builder' ), array( 'status' => 400 ) );
		}

		$parsed = DominoForm_Bulk_Importer::clean_and_parse_json( $raw_json );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$validation = DominoForm_Bulk_Importer::validate_payload( $parsed );
		return is_wp_error( $validation ) ? $validation : rest_ensure_response( $validation );
	}

	public function bulk_import_questions( $request ) {
		$questions = $request->get_param( 'questions' );
		$args      = array(
			'destination'     => sanitize_text_field( $request->get_param( 'destination' ) ? $request->get_param( 'destination' ) : 'quiz_only' ),
			'quiz_id'         => intval( $request->get_param( 'quiz_id' ) ),
			'overrides'       => is_array( $request->get_param( 'overrides' ) ) ? $request->get_param( 'overrides' ) : array(),
			'skip_duplicates' => ! empty( $request->get_param( 'skip_duplicates' ) ),
		);

		if ( ! is_array( $questions ) || empty( $questions ) ) {
			return new WP_Error( 'empty_questions', __( 'No questions provided for import.', 'dominoform-form-builder' ), array( 'status' => 400 ) );
		}

		$result = DominoForm_Bulk_Importer::normalize_and_import( $questions, $args );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public function bulk_undo_import( $request ) {
		$bulk_import_id = sanitize_text_field( $request->get_param( 'bulk_import_id' ) );
		$quiz_id        = intval( $request->get_param( 'quiz_id' ) );

		if ( empty( $bulk_import_id ) ) {
			return new WP_Error( 'missing_id', __( 'Invalid batch import ID.', 'dominoform-form-builder' ), array( 'status' => 400 ) );
		}

		$result = DominoForm_Bulk_Importer::undo_import( $bulk_import_id, $quiz_id );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	// ==================== PARTICIPANT EXAM SESSION ====================

	public function start_attempt( $request ) {
		global $wpdb;
		$quiz_id = intval( $request->get_param( 'quiz_id' ) );
		if ( ! $quiz_id ) {
			$quiz_id = intval( $request->get_param( 'form_id' ) );
		}
		$post = get_post( $quiz_id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			return new WP_Error( 'not_found', 'Quiz not found.', array( 'status' => 404 ) );
		}
		// Unpublished quizzes (draft/pending/private/trash) cannot be attempted by the public.
		if ( $post->post_status !== 'publish' && ! current_user_can( 'edit_post', $quiz_id ) ) {
			return new WP_Error( 'unpublished', 'This assessment is currently unpublished (draft mode).', array( 'status' => 403 ) );
		}

		$schema = json_decode( get_post_meta( $quiz_id, '_dominoform_schema', true ), true );
		if ( ! is_array( $schema ) ) {
			$schema = array();
		}
		$settings = isset( $schema['quiz_settings'] ) && is_array( $schema['quiz_settings'] )
			? $schema['quiz_settings']
			: ( isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array() );

		// 1. Check Schedule / Availability
		$now = current_time( 'timestamp' );
		if ( ! empty( $settings['startDate'] ) && strtotime( $settings['startDate'] ) > $now ) {
			return new WP_Error( 'not_started', 'This quiz has not opened yet.', array( 'status' => 403 ) );
		}
		if ( ! empty( $settings['endDate'] ) && strtotime( $settings['endDate'] ) < $now ) {
			return new WP_Error( 'closed', 'This quiz is closed.', array( 'status' => 403 ) );
		}

		// 2. Access Control / Roles / Login Check
		$user_id = get_current_user_id();
		$who_can_take   = isset( $settings['whoCanTake'] ) ? $settings['whoCanTake'] : ( isset( $settings['who_can_take'] ) ? $settings['who_can_take'] : '' );
		$login_required = ! empty( $settings['requireLogin'] ) || 'logged_in' === $who_can_take;
		if ( $login_required && ! is_user_logged_in() ) {
			return new WP_Error( 'login_required', 'You must log in to access this quiz.', array( 'status' => 401 ) );
		}
		if ( is_user_logged_in() && ! empty( $settings['allowedRoles'] ) && is_array( $settings['allowedRoles'] ) ) {
			$user = wp_get_current_user();
			$has_role = array_intersect( (array) $user->roles, $settings['allowedRoles'] );
			if ( empty( $has_role ) && ! current_user_can( 'administrator' ) ) {
				return new WP_Error( 'role_forbidden', 'Your user role is not authorized to take this exam.', array( 'status' => 403 ) );
			}
		}

		// 3. Password / Access Code Check
		if ( ! empty( $settings['requirePassword'] ) && ! empty( $settings['quizPassword'] ) ) {
			$submitted_pass = strval( $request->get_param( 'password' ) );
			if ( ! hash_equals( strval( $settings['quizPassword'] ), $submitted_pass ) ) {
				return new WP_Error( 'invalid_password', 'Incorrect quiz access password.', array( 'status' => 403 ) );
			}
		}

		// 4. Attempt Limits & Retake Delays
		$table_attempts = $wpdb->prefix . 'dominoform_quiz_attempts';
		$max_attempts   = isset( $settings['maxAttempts'] ) ? intval( $settings['maxAttempts'] ) : 0; // 0 = unlimited
		$retake_delay   = isset( $settings['retakeDelayHours'] ) ? floatval( $settings['retakeDelayHours'] ) : 0.0;

		if ( $user_id > 0 ) {
			$past_attempts = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, started_at, submitted_at, status FROM $table_attempts WHERE quiz_id = %d AND user_id = %d ORDER BY id DESC",
				$quiz_id, $user_id
			), ARRAY_A );

			if ( $max_attempts > 0 && count( $past_attempts ) >= $max_attempts ) {
				return new WP_Error( 'max_attempts', sprintf( 'You have reached the maximum limit of %d attempt(s) for this quiz.', $max_attempts ), array( 'status' => 403 ) );
			}

			if ( ! empty( $past_attempts ) && $retake_delay > 0 ) {
				$last_attempt = $past_attempts[0];
				$last_time = strtotime( $last_attempt['submitted_at'] ? $last_attempt['submitted_at'] : $last_attempt['started_at'] );
				$cooldown_seconds = intval( $retake_delay * 3600 );
				if ( ( $now - $last_time ) < $cooldown_seconds ) {
					$hours_left = ceil( ( $cooldown_seconds - ( $now - $last_time ) ) / 3600 );
					return new WP_Error( 'retake_cooldown', sprintf( 'You must wait %d hour(s) before retaking this quiz.', $hours_left ), array( 'status' => 403 ) );
				}
			}
		}

		// 5. Compile Frozen Questions Snapshot
		$questions_snapshot = DominoForm_Question_Bank::compile_quiz_questions( $schema );
		if ( empty( $questions_snapshot ) ) {
			return new WP_Error( 'no_questions', 'This quiz does not have any questions configured.', array( 'status' => 400 ) );
		}

		// Ensure question IDs exist
		foreach ( $questions_snapshot as $idx => &$q_snap ) {
			if ( empty( $q_snap['id'] ) ) {
				$q_snap['id'] = 'q_' . ( $idx + 1 );
			}
		}
		unset( $q_snap ); // Break the reference so later loops can't overwrite the last question.

		// 6. Compute Timing
		$timer_enabled = ! empty( $settings['enableTimer'] );
		$duration_mins = isset( $settings['timerDuration'] ) ? intval( $settings['timerDuration'] ) : 30;
		$started_at    = current_time( 'mysql' );
		$expires_at    = null;
		$remaining_sec = null;

		if ( $timer_enabled && $duration_mins > 0 ) {
			$duration_seconds = $duration_mins * 60;
			$expires_time     = $now + $duration_seconds;

			// Check fixed window constraint if enabled
			if ( ! empty( $settings['fixedWindowMode'] ) && ! empty( $settings['endDate'] ) ) {
				$fixed_end = strtotime( $settings['endDate'] );
				if ( $fixed_end < $expires_time ) {
					$expires_time = $fixed_end;
				}
			}

			$expires_at    = date( 'Y-m-d H:i:s', $expires_time );
			$remaining_sec = max( 0, $expires_time - $now );
		}

		// 7. Participant Demographic Intake
		$participant_data = $request->get_param( 'participant' ) ? $request->get_param( 'participant' ) : $request->get_param( 'participant_data' );
		if ( ! is_array( $participant_data ) ) {
			$cand_name  = sanitize_text_field( $request->get_param( 'candidate_name' ) ? $request->get_param( 'candidate_name' ) : $request->get_param( 'name' ) );
			$cand_email = sanitize_email( $request->get_param( 'candidate_email' ) ? $request->get_param( 'candidate_email' ) : $request->get_param( 'email' ) );
			$student_id = sanitize_text_field( $request->get_param( 'student_id' ) ? $request->get_param( 'student_id' ) : $request->get_param( 'reg_no' ) );

			if ( empty( $cand_name ) && $user_id ) {
				$cand_name = self::user_field( $user_id, 'display_name' );
			}
			if ( empty( $cand_email ) && $user_id ) {
				$cand_email = self::user_field( $user_id, 'user_email' );
			}

			$participant_data = array(
				'name'       => $cand_name,
				'email'      => $cand_email,
				'student_id' => $student_id,
			);
		} else {
			if ( empty( $participant_data['name'] ) ) {
				$cand_name = sanitize_text_field( $request->get_param( 'candidate_name' ) ? $request->get_param( 'candidate_name' ) : $request->get_param( 'name' ) );
				$participant_data['name'] = $cand_name ? $cand_name : self::user_field( $user_id, 'display_name' );
			}
			if ( empty( $participant_data['email'] ) ) {
				$cand_email = sanitize_email( $request->get_param( 'candidate_email' ) ? $request->get_param( 'candidate_email' ) : $request->get_param( 'email' ) );
				$participant_data['email'] = $cand_email ? $cand_email : self::user_field( $user_id, 'user_email' );
			}
		}

		// 8. Generate Cryptographic Attempt Token & Record Session
		$attempt_token = wp_generate_password( 48, false );

		$wpdb->insert(
			$table_attempts,
			array(
				'attempt_token'      => $attempt_token,
				'quiz_id'            => $quiz_id,
				'user_id'            => $user_id,
				'participant_data'   => wp_json_encode( is_array( $participant_data ) ? $participant_data : array() ),
				'status'             => 'in_progress',
				'started_at'         => $started_at,
				'expires_at'         => $expires_at,
				'questions_snapshot' => wp_json_encode( $questions_snapshot ),
				'answers_data'       => wp_json_encode( array() ),
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		$attempt_id = $wpdb->insert_id;

		// 9. Deliver Clean, Sanitized Questions (Zero answer keys leaked!)
		$sanitized_questions = DominoForm_Question_Bank::sanitize_for_participant( $questions_snapshot );

		return rest_ensure_response( array(
			'success'                 => true,
			'attempt_id'              => $attempt_id,
			'attempt_token'           => $attempt_token,
			'session_token'           => $attempt_token,
			'started_at'              => $started_at,
			'expires_at'              => $expires_at,
			'remaining_seconds'       => $remaining_sec,
			'questions'               => $sanitized_questions,
			'pagination'              => isset( $settings['pagination'] ) ? $settings['pagination'] : 'all',
			'questions_per_page'      => isset( $settings['questionsPerPage'] ) ? intval( $settings['questionsPerPage'] ) : 1,
			'allow_back'              => isset( $settings['allowBackNavigation'] ) ? (bool) $settings['allowBackNavigation'] : true,
			'lock_answers'            => ! empty( $settings['lockAnswerAfterNext'] ),
			'anti_cheating'           => ! empty( $settings['enableAntiCheating'] ),
			'question_timer_seconds'  => ! empty( $settings['enableQuestionTimer'] ) ? intval( $settings['questionTimerSeconds'] ) : 0,
		) );
	}

	public function auto_save_attempt( $request ) {
		global $wpdb;
		$token        = sanitize_text_field( $request->get_param( 'attempt_token' ) ? $request->get_param( 'attempt_token' ) : $request->get_param( 'session_token' ) );
		$answers      = $request->get_param( 'answers' );
		$time_taken   = intval( $request->get_param( 'time_taken_seconds' ) );
		$violations   = intval( $request->get_param( 'tab_violations' ) );

		if ( empty( $token ) ) {
			return new WP_Error( 'missing_token', 'Invalid attempt token.', array( 'status' => 400 ) );
		}

		$table = $wpdb->prefix . 'dominoform_quiz_attempts';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE attempt_token = %s", $token ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'not_found', 'Attempt record not found.', array( 'status' => 404 ) );
		}

		if ( in_array( $row['status'], array( 'submitted', 'auto_submitted', 'graded', 'pending_review', 'finalizing' ), true ) ) {
			return rest_ensure_response( array( 'finalized' => true ) );
		}

		// Check hard expiration
		$now = current_time( 'timestamp' );
		if ( ! empty( $row['expires_at'] ) ) {
			$expiry_timestamp = strtotime( $row['expires_at'] );
			if ( $now > ( $expiry_timestamp + 15 ) ) {
				// Expired: finalize immediately using the answers saved before the deadline,
				// not the ones in this (post-deadline) request.
				$saved = json_decode( (string) $row['answers_data'], true );
				$this->finalize_attempt_record( $row, is_array( $saved ) ? $saved : array(), true );
				return rest_ensure_response( array( 'finalized' => true, 'expired' => true ) );
			}
		}

		$wpdb->update(
			$table,
			array(
				'answers_data'       => wp_json_encode( is_array( $answers ) ? $answers : array() ),
				'time_taken_seconds' => $time_taken,
				'tab_violations'     => $violations,
			),
			array( 'attempt_token' => $token )
		);

		$remaining = null;
		if ( ! empty( $row['expires_at'] ) ) {
			$remaining = max( 0, strtotime( $row['expires_at'] ) - $now );
		}

		return rest_ensure_response( array( 'success' => true, 'remaining_seconds' => $remaining ) );
	}

	public function submit_attempt( $request ) {
		global $wpdb;
		$token      = sanitize_text_field( $request->get_param( 'attempt_token' ) ? $request->get_param( 'attempt_token' ) : $request->get_param( 'session_token' ) );
		$answers    = $request->get_param( 'answers' );
		$time_taken = intval( $request->get_param( 'time_taken_seconds' ) );
		$violations = intval( $request->get_param( 'tab_violations' ) );

		if ( empty( $token ) ) {
			return new WP_Error( 'missing_token', 'Invalid attempt token.', array( 'status' => 400 ) );
		}

		$table = $wpdb->prefix . 'dominoform_quiz_attempts';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE attempt_token = %s", $token ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'not_found', 'Attempt record not found.', array( 'status' => 404 ) );
		}

		// Idempotency: If already finalized, return existing score
		if ( in_array( $row['status'], array( 'submitted', 'auto_submitted', 'graded', 'pending_review', 'finalizing' ), true ) ) {
			return rest_ensure_response( $this->format_submission_response( $row ) );
		}

		$cand_info = array();
		$raw_part = $request->get_param( 'participant' ) ? $request->get_param( 'participant' ) : $request->get_param( 'participant_data' );
		if ( is_array( $raw_part ) ) {
			$cand_info = $raw_part;
		}
		if ( $request->get_param( 'candidate_name' ) ) {
			$cand_info['name'] = sanitize_text_field( $request->get_param( 'candidate_name' ) );
		}
		if ( $request->get_param( 'candidate_email' ) ) {
			$cand_info['email'] = sanitize_email( $request->get_param( 'candidate_email' ) );
		}
		if ( $request->get_param( 'student_id' ) ) {
			$cand_info['student_id'] = sanitize_text_field( $request->get_param( 'student_id' ) );
		}

		// Enforce the server-side timer: a submission arriving well after expiry (beyond a grace window
		// for network latency) is scored on the last auto-saved answers, not on answers changed after
		// time ran out. The client auto-saves ~1s after every answer change, so nothing legit is lost.
		$is_late = false;
		if ( ! empty( $row['expires_at'] ) ) {
			$grace_seconds = 60;
			if ( current_time( 'timestamp' ) > ( strtotime( $row['expires_at'] ) + $grace_seconds ) ) {
				$is_late = true;
				$saved   = json_decode( (string) $row['answers_data'], true );
				$answers = is_array( $saved ) ? $saved : array();
			}
		}

		$finalized_row = $this->finalize_attempt_record( $row, $answers, $is_late, $time_taken, $violations, $cand_info );
		if ( ! $finalized_row ) {
			return new WP_Error( 'finalize_failed', 'Unable to record your submission. Please try again.', array( 'status' => 500 ) );
		}
		return rest_ensure_response( $this->format_submission_response( $finalized_row ) );
	}

	private function finalize_attempt_record( $row, $answers, $is_auto = false, $time_taken = 0, $violations = 0, $cand_info = array() ) {
		global $wpdb;
		$table = $wpdb->prefix . 'dominoform_quiz_attempts';

		// Atomically claim the attempt. Two concurrent requests (double-click, submit racing an
		// expiry auto-save) previously both scored it, creating duplicate entries and emails.
		$claimed = $wpdb->query( $wpdb->prepare(
			"UPDATE $table SET status = 'finalizing' WHERE id = %d AND status = 'in_progress'",
			$row['id']
		) );
		if ( ! $claimed ) {
			// Another request already finalized (or is finalizing) this attempt; return its current state.
			return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $row['id'] ), ARRAY_A );
		}

		// Reconcile and backfill participant demographic details
		$participant = ! empty( $row['participant_data'] ) ? json_decode( $row['participant_data'], true ) : array();
		if ( ! is_array( $participant ) ) {
			$participant = array();
		}
		if ( ! empty( $cand_info['name'] ) && empty( $participant['name'] ) ) {
			$participant['name'] = $cand_info['name'];
		}
		if ( ! empty( $cand_info['email'] ) && empty( $participant['email'] ) ) {
			$participant['email'] = $cand_info['email'];
		}
		if ( ! empty( $cand_info['student_id'] ) && empty( $participant['student_id'] ) ) {
			$participant['student_id'] = $cand_info['student_id'];
		}
		if ( empty( $participant['name'] ) && ! empty( $row['user_id'] ) ) {
			$u = get_userdata( $row['user_id'] );
			if ( $u ) {
				$participant['name'] = $u->display_name;
			}
		}
		if ( empty( $participant['email'] ) && ! empty( $row['user_id'] ) ) {
			$u = get_userdata( $row['user_id'] );
			if ( $u ) {
				$participant['email'] = $u->user_email;
			}
		}
		$row['participant_data'] = wp_json_encode( $participant );

		$questions_snapshot = json_decode( $row['questions_snapshot'], true );
		$quiz_id            = intval( $row['quiz_id'] );
		$schema             = json_decode( get_post_meta( $quiz_id, '_dominoform_schema', true ), true );
		$settings           = isset( $schema['quiz_settings'] ) && is_array( $schema['quiz_settings'] )
			? $schema['quiz_settings']
			: ( isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array() );

		// Execute Server-Side Scoring Engine
		$score_report = DominoForm_Quiz_Scoring::calculate_score( $questions_snapshot, $answers, $settings );

		$status = $is_auto ? 'auto_submitted' : 'submitted';
		$manual_status = 'none';

		if ( $score_report['has_manual_pending'] ) {
			$status        = 'pending_review';
			$manual_status = 'pending';
		} else {
			$status        = 'graded';
			$manual_status = 'completed';
		}

		$submitted_at = current_time( 'mysql' );
		if ( $time_taken <= 0 ) {
			$time_taken = max( 1, strtotime( $submitted_at ) - strtotime( $row['started_at'] ) );
		}

		$wpdb->update(
			$table,
			array(
				'status'                => $status,
				'submitted_at'          => $submitted_at,
				'time_taken_seconds'    => $time_taken,
				'participant_data'      => $row['participant_data'],
				'answers_data'          => wp_json_encode( is_array( $answers ) ? $answers : array() ),
				'score_data'            => wp_json_encode( $score_report ),
				'earned_points'         => $score_report['earned_points'],
				'max_points'            => $score_report['max_points'],
				'percentage'            => $score_report['percentage'],
				'is_passed'             => $score_report['is_passed'] ? 1 : 0,
				'manual_grading_status' => $manual_status,
				'tab_violations'        => $violations,
			),
			array( 'id' => $row['id'] )
		);

		// Record in generic entries table for unified submission history
		$entries_table = $wpdb->prefix . 'dominoform_entries';
		$wpdb->insert(
			$entries_table,
			array(
				'form_id'    => $quiz_id,
				'user_id'    => $row['user_id'],
				'entry_data' => wp_json_encode( array(
					'attempt_id'       => $row['id'],
					'score'            => $score_report['earned_points'],
					'max_score'        => $score_report['max_points'],
					'percentage'       => $score_report['percentage'],
					'is_passed'        => $score_report['is_passed'],
					'participant_data' => json_decode( $row['participant_data'], true ),
					'answers'          => $answers,
				) ),
				'score'      => $score_report['earned_points'],
				'status'     => 'unread',
				// Explicit site-local timestamp, matching contact/survey/poll entries (the column
				// default would use the DB server's clock and skew dashboard date filters).
				'created_at' => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%f', '%s', '%s' )
		);

		// Notifications
		$unread = (int) get_option( 'dominoform_unread_submissions_count', 0 );
		update_option( 'dominoform_unread_submissions_count', $unread + 1 );
		update_option( 'dominoform_latest_submission_info', array(
			'form_id'    => $quiz_id,
			'form_title' => isset( $schema['title'] ) ? $schema['title'] : get_the_title( $quiz_id ),
			'form_type'  => 'quiz',
			'time'       => current_time( 'mysql' ),
		) );

		// Email Dispatch
		$this->send_quiz_notification_emails( $quiz_id, $schema, $row, $score_report );

		// Course Completion Certificate (only when switched on and the attempt passed).
		DominoForm_Certificate::maybe_issue( $row['id'] );

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $row['id'] ), ARRAY_A );
	}

	private function send_quiz_notification_emails( $quiz_id, $schema, $attempt_row, $score_report ) {
		$settings = isset( $schema['quiz_settings'] ) && is_array( $schema['quiz_settings'] )
			? $schema['quiz_settings']
			: ( isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array() );

		$title = ! empty( $schema['title'] ) ? $schema['title'] : get_the_title( $quiz_id );
		if ( empty( $title ) ) {
			$title = 'Quiz #' . $quiz_id;
		}

		$global_settings = get_option( 'dominoform_global_settings', array() );
		$from_email = ! empty( $global_settings['defaultFromEmail'] ) ? sanitize_email( $global_settings['defaultFromEmail'] ) : get_option( 'admin_email' );
		$site_name  = get_bloginfo( 'name' );

		// Decode participant info
		$participant = ! empty( $attempt_row['participant_data'] ) ? json_decode( $attempt_row['participant_data'], true ) : array();
		if ( ! is_array( $participant ) ) {
			$participant = array();
		}

		$part_name = ! empty( $participant['name'] )
			? $participant['name']
			: self::user_field( $attempt_row['user_id'], 'display_name' );
		if ( $part_name === '' ) {
			$part_name = 'Guest Examinee';
		}
		$part_email = ! empty( $participant['email'] )
			? sanitize_email( $participant['email'] )
			: self::user_field( $attempt_row['user_id'], 'user_email' );
		// Participant data is user-supplied: strip CR/LF so it can't inject extra mail headers.
		$part_name = sanitize_text_field( $part_name );
		$student_id = ! empty( $participant['student_id'] ) ? $participant['student_id'] : '';

		$is_passed  = ! empty( $score_report['is_passed'] );
		$has_manual = ! empty( $score_report['has_manual_pending'] );

		if ( $has_manual ) {
			$pass_status = 'Pending Review ⏳';
			$badge_color = '#d97706';
			$badge_bg    = '#fef3c7';
		} elseif ( $is_passed ) {
			$pass_status = 'PASSED ✅';
			$badge_color = '#059669';
			$badge_bg    = '#d1fae5';
		} else {
			$pass_status = 'FAILED ❌';
			$badge_color = '#dc2626';
			$badge_bg    = '#fee2e2';
		}

		$earned_points = floatval( $score_report['earned_points'] );
		$max_points    = floatval( $score_report['max_points'] );
		$percentage    = round( floatval( $score_report['percentage'] ), 1 );
		$violations    = intval( isset( $attempt_row['tab_violations'] ) ? $attempt_row['tab_violations'] : 0 );

		// 1. Admin Email Dispatch
		$admin_notify_enabled = ! isset( $settings['emailNotification'] ) || filter_var( $settings['emailNotification'], FILTER_VALIDATE_BOOLEAN );
		if ( $admin_notify_enabled ) {
			$admin_to = ! empty( $settings['emailTo'] ) ? sanitize_email( $settings['emailTo'] ) : get_option( 'admin_email' );

			$admin_headers = array(
				'From: ' . DominoForm_Global_Settings::default_from_name() . ' <' . $from_email . '>',
				'Content-Type: text/html; charset=UTF-8',
			);
			if ( ! empty( $part_email ) ) {
				$admin_headers[] = 'Reply-To: ' . $part_name . ' <' . $part_email . '>';
			}

			$admin_subject = "Quiz Result: {$title} - {$part_name} [{$pass_status}]";

			$admin_body  = "<html><body style='font-family: -apple-system, BlinkMacSystemFont, Segoe UI, Roboto, Helvetica, Arial, sans-serif; color: #1f2937; line-height: 1.6; background: #f9fafb; padding: 20px 0;'>";
			$admin_body .= "<div style='max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e5e7eb; overflow: hidden;'>";
			
			// Header Banner
			$admin_body .= "<div style='background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); padding: 24px; color: #ffffff;'>";
			$admin_body .= "<h2 style='margin: 0; font-size: 20px; font-weight: 700;'>New Quiz Submission</h2>";
			$admin_body .= "<p style='margin: 4px 0 0 0; opacity: 0.9; font-size: 13px;'>" . esc_html( $title ) . "</p>";
			$admin_body .= "</div>";

			$admin_body .= "<div style='padding: 24px;'>";
			
			// Status Badge Card
			$admin_body .= "<div style='background: " . $badge_bg . "; border: 1px solid " . $badge_color . "40; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px;'>";
			$admin_body .= "<span style='font-size: 14px; font-weight: 700; color: " . $badge_color . ";'>Outcome: " . esc_html( $pass_status ) . " (" . $percentage . "%)</span>";
			$admin_body .= "</div>";

			// Details Table
			$admin_body .= "<table style='width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 20px;'>";
			$admin_body .= "<tr><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #6b7280; width: 35%; font-weight: 600;'>Candidate Name</td><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #111827; font-weight: 600;'>" . esc_html( $part_name ) . "</td></tr>";
			if ( ! empty( $part_email ) ) {
				$admin_body .= "<tr><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #6b7280; font-weight: 600;'>Candidate Email</td><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #111827;'><a href='mailto:" . esc_attr( $part_email ) . "' style='color: #4f46e5; text-decoration: none;'>" . esc_html( $part_email ) . "</a></td></tr>";
			}
			if ( ! empty( $student_id ) ) {
				$admin_body .= "<tr><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #6b7280; font-weight: 600;'>Student / Reg ID</td><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #111827;'>" . esc_html( $student_id ) . "</td></tr>";
			}
			$admin_body .= "<tr><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #6b7280; font-weight: 600;'>Score Earned</td><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #111827; font-weight: 700;'>" . $earned_points . " / " . $max_points . " points</td></tr>";
			$admin_body .= "<tr><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #6b7280; font-weight: 600;'>Percentage</td><td style='padding: 8px 12px; border-bottom: 1px solid #f3f4f6; color: #111827; font-weight: 700;'>" . $percentage . "%</td></tr>";
			if ( $violations > 0 ) {
				$admin_body .= "<tr><td style='padding: 8px 12px; border-bottom: 1px solid #fee2e2; color: #dc2626; font-weight: 600;'>⚠️ Tab Switch Violations</td><td style='padding: 8px 12px; border-bottom: 1px solid #fee2e2; color: #dc2626; font-weight: 700;'>" . $violations . " detected</td></tr>";
			}
			$admin_body .= "<tr><td style='padding: 8px 12px; color: #6b7280; font-weight: 600;'>Submitted At</td><td style='padding: 8px 12px; color: #111827;'>" . current_time( 'F j, Y, g:i a' ) . "</td></tr>";
			$admin_body .= "</table>";

			// Action Link
			$admin_body .= "<div style='text-align: center; margin-top: 24px;'>";
			$admin_body .= "<a href='" . esc_url( admin_url( 'admin.php?page=dominoform_quiz' ) ) . "' style='background: #4f46e5; color: #ffffff; text-decoration: none; padding: 10px 22px; border-radius: 8px; font-weight: 600; font-size: 13px; display: inline-block;'>View Quiz Dashboard &rarr;</a>";
			$admin_body .= "</div>";

			$admin_body .= "</div>";
			$admin_body .= "<div style='background: #f9fafb; border-top: 1px solid #f3f4f6; padding: 12px 24px; text-align: center; font-size: 11px; color: #9ca3af;'>Powered by DominoForm Quiz Engine &bull; " . esc_html( $site_name ) . "</div>";
			$admin_body .= "</div></body></html>";

			try {
				list( $admin_body, $admin_headers ) = DominoForm_Global_Settings::prepare_email( $admin_body, $admin_headers );
				wp_mail( $admin_to, $admin_subject, $admin_body, $admin_headers );
			} catch ( Exception $e ) {
				// Local server protection
			}
		}

		// 2. Candidate / Examinee Confirmation Email
		$cand_notify_enabled = ! isset( $settings['notifyParticipant'] ) || filter_var( $settings['notifyParticipant'], FILTER_VALIDATE_BOOLEAN );
		if ( $cand_notify_enabled && ! empty( $part_email ) ) {
			$cand_headers = array(
				'From: ' . DominoForm_Global_Settings::default_from_name() . ' <' . $from_email . '>',
				'Content-Type: text/html; charset=UTF-8',
			);

			$cand_subject = "Quiz Submission Confirmation: {$title}";

			$cand_body  = "<html><body style='font-family: -apple-system, BlinkMacSystemFont, Segoe UI, Roboto, Helvetica, Arial, sans-serif; color: #1f2937; line-height: 1.6; background: #f9fafb; padding: 20px 0;'>";
			$cand_body .= "<div style='max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e5e7eb; overflow: hidden;'>";
			
			// Header Banner
			$cand_body .= "<div style='background: linear-gradient(135deg, #059669 0%, #0d9488 100%); padding: 24px; color: #ffffff;'>";
			$cand_body .= "<h2 style='margin: 0; font-size: 20px; font-weight: 700;'>Submission Received</h2>";
			$cand_body .= "<p style='margin: 4px 0 0 0; opacity: 0.9; font-size: 13px;'>" . esc_html( $title ) . "</p>";
			$cand_body .= "</div>";

			$cand_body .= "<div style='padding: 24px;'>";
			$cand_body .= "<p style='font-size: 14px; margin-top: 0;'>Dear <strong>" . esc_html( $part_name ) . "</strong>,</p>";
			$cand_body .= "<p style='font-size: 13px; color: #4b5563;'>Thank you for taking the examination. Your responses have been submitted and safely recorded in our system.</p>";

			// Score & Status Card
			$cand_body .= "<div style='background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 18px; margin: 20px 0;'>";
			$cand_body .= "<h4 style='margin: 0 0 12px 0; color: #1e293b; font-size: 14px;'>Assessment Summary</h4>";
			$cand_body .= "<div style='display: flex; gap: 12px; margin-bottom: 12px;'>";
			$cand_body .= "<div style='flex: 1; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px; text-align: center;'>";
			$cand_body .= "<div style='font-size: 11px; color: #64748b; font-weight: 600; text-transform: uppercase;'>Your Score</div>";
			$cand_body .= "<div style='font-size: 18px; font-weight: 800; color: #0f172a; margin-top: 2px;'>" . $earned_points . " / " . $max_points . "</div>";
			$cand_body .= "</div>";
			$cand_body .= "<div style='flex: 1; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px; text-align: center;'>";
			$cand_body .= "<div style='font-size: 11px; color: #64748b; font-weight: 600; text-transform: uppercase;'>Percentage</div>";
			$cand_body .= "<div style='font-size: 18px; font-weight: 800; color: #0f172a; margin-top: 2px;'>" . $percentage . "%</div>";
			$cand_body .= "</div>";
			$cand_body .= "<div style='flex: 1; background: " . $badge_bg . "; border: 1px solid " . $badge_color . "40; border-radius: 8px; padding: 10px; text-align: center;'>";
			$cand_body .= "<div style='font-size: 11px; color: " . $badge_color . "; font-weight: 600; text-transform: uppercase;'>Status</div>";
			$cand_body .= "<div style='font-size: 14px; font-weight: 800; color: " . $badge_color . "; margin-top: 4px;'>" . esc_html( $pass_status ) . "</div>";
			$cand_body .= "</div>";
			$cand_body .= "</div>";
			$cand_body .= "<div style='font-size: 11px; color: #94a3b8; text-align: right;'>Attempt Ref: #" . intval( $attempt_row['id'] ) . " &bull; " . current_time( 'F j, Y, g:i a' ) . "</div>";
			$cand_body .= "</div>";

			$cand_body .= "<p style='font-size: 12px; color: #6b7280; margin: 16px 0 0 0;'>If you have any questions regarding your test results or certification, please contact the institution administrator directly.</p>";
			$cand_body .= "</div>";

			$cand_body .= "<div style='background: #f9fafb; border-top: 1px solid #f3f4f6; padding: 12px 24px; text-align: center; font-size: 11px; color: #9ca3af;'>DominoForm Examination Engine &bull; " . esc_html( $site_name ) . "</div>";
			$cand_body .= "</div></body></html>";

			try {
				list( $cand_body, $cand_headers ) = DominoForm_Global_Settings::prepare_email( $cand_body, $cand_headers );
				wp_mail( $part_email, $cand_subject, $cand_body, $cand_headers );
			} catch ( Exception $e ) {
				// Local server protection
			}
		}
	}

	private function format_submission_response( $attempt_row ) {
		$score_data = json_decode( (string) $attempt_row['score_data'], true );
		$quiz_id    = intval( $attempt_row['quiz_id'] );
		$schema     = json_decode( get_post_meta( $quiz_id, '_dominoform_schema', true ), true );
		$settings   = isset( $schema['quiz_settings'] ) && is_array( $schema['quiz_settings'] )
			? $schema['quiz_settings']
			: ( isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array() );

		$hide_answers = ! empty( $settings['hideAnswersInResults'] );
		$details      = isset( $score_data['details'] ) ? $score_data['details'] : array();

		if ( $hide_answers ) {
			foreach ( $details as &$d ) {
				unset( $d['correct_answer'] );
				unset( $d['correct_reference'] );
				unset( $d['explanation'] );
			}
			unset( $d );
		}

		$earned = floatval( $attempt_row['earned_points'] );
		$max    = floatval( $attempt_row['max_points'] );
		$pct    = floatval( $attempt_row['percentage'] );
		$passed = (bool) $attempt_row['is_passed'];
		$counts = isset( $score_data['counts'] ) ? $score_data['counts'] : array();

		// Sum of marks taken off for wrong or skipped answers (the scorecard always showed 0,
		// because the scorer never wrote the old 'negative_points' key).
		$negative_total = 0.0;
		foreach ( $details as $d_item ) {
			$pts = isset( $d_item['awarded_points'] ) ? floatval( $d_item['awarded_points'] ) : 0.0;
			if ( $pts < 0 ) {
				$negative_total += abs( $pts );
			}
		}
		$negative_total = round( $negative_total, 2 );

		// The passing rule as the candidate should read it (the scorecard showed "Target:" blank).
		if ( isset( $settings['passCriteria'] ) && $settings['passCriteria'] === 'marks' ) {
			$passing_rule = ( isset( $settings['requiredMarks'] ) ? floatval( $settings['requiredMarks'] ) : 0 ) . ' marks';
		} else {
			$passing_rule = ( isset( $settings['passingPercentage'] ) ? floatval( $settings['passingPercentage'] ) : ( isset( $settings['passing_percentage'] ) ? floatval( $settings['passing_percentage'] ) : 60 ) ) . '%';
		}

		return array(
			'success'                 => true,
			'status'                  => $attempt_row['status'],
			'attempt_status'          => $attempt_row['status'],
			'earned_points'           => $earned,
			'user_obtained_marks'     => $earned,
			'max_points'              => $max,
			'total_obtainable_marks'  => $max,
			'percentage'              => $pct,
			'is_passed'               => $passed,
			'pass_fail'               => $passed ? 'PASS' : 'FAIL',
			'counts'                  => $counts,
			'correct_count'           => isset( $counts['correct'] ) ? $counts['correct'] : 0,
			'incorrect_count'         => isset( $counts['incorrect'] ) ? $counts['incorrect'] : 0,
			'unanswered_count'        => isset( $counts['unanswered'] ) ? $counts['unanswered'] : 0,
			'negative_marks_deducted' => $negative_total,
			'passing_criteria'        => $passing_rule,
			'requires_manual_grading' => ( $attempt_row['status'] === 'pending_grading' || $attempt_row['manual_grading_status'] === 'pending' ),
			'time_taken_seconds'      => intval( $attempt_row['time_taken_seconds'] ),
			'details'                 => array_values( $details ),
			'question_evaluations'    => array_values( $details ),
			'passed_message'          => isset( $settings['passedMessage'] ) && ! empty( $settings['passedMessage'] ) ? $settings['passedMessage'] : 'Congratulations! You passed the exam.',
			'failed_message'          => isset( $settings['failedMessage'] ) && ! empty( $settings['failedMessage'] ) ? $settings['failedMessage'] : 'Unfortunately, you did not achieve the required passing score.',
			'certificate_enabled'     => ! empty( $settings['enableCertificate'] ) && $passed,
			'certificate_url'         => DominoForm_Certificate::get_url_if_eligible( $attempt_row ),
			'certificate_emailed'     => ! empty( $score_data['certificate']['emailed_at'] ),
		);
	}

	// ==================== ADMIN RESULTS & GRADING ====================

	public function get_attempts( $request ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'dominoform_quiz_attempts';
		$quiz_id = intval( $request->get_param( 'quiz_id' ) );
		$status  = sanitize_text_field( $request->get_param( 'status' ) );
		$limit   = intval( $request->get_param( 'limit' ) );
		if ( $limit <= 0 ) $limit = 50;
		$offset  = intval( $request->get_param( 'offset' ) );

		$where = array( "status != 'in_progress'" );
		$params = array();

		if ( $quiz_id > 0 ) {
			$where[] = "quiz_id = %d";
			$params[] = $quiz_id;
		}
		if ( ! empty( $status ) && $status !== 'all' ) {
			$where[] = "status = %s";
			$params[] = $status;
		}

		$where_sql = implode( ' AND ', $where );
		$query = "SELECT id, attempt_token, quiz_id, user_id, participant_data, status, started_at, submitted_at, time_taken_seconds, earned_points, max_points, percentage, is_passed, manual_grading_status FROM $table WHERE $where_sql ORDER BY submitted_at DESC LIMIT %d OFFSET %d";
		$params[] = $limit;
		$params[] = $offset;

		$results = $wpdb->get_results( $wpdb->prepare( $query, $params ), ARRAY_A );

		foreach ( $results as &$r ) {
			$r['participant_data'] = json_decode( (string) $r['participant_data'], true );
			if ( ! is_array( $r['participant_data'] ) ) {
				$r['participant_data'] = array();
			}
			self::cast_attempt_row( $r );
			$post = get_post( $r['quiz_id'] );
			$r['quiz_title'] = $post ? $post->post_title : 'Archived Quiz';
			// The name and email the candidate entered win over the logged-in WordPress account:
			// an admin previewing or testing an exam is logged in, which previously showed the
			// admin's name on every attempt.
			$part_name  = ! empty( $r['participant_data']['name'] ) ? $r['participant_data']['name'] : '';
			$part_email = ! empty( $r['participant_data']['email'] ) ? $r['participant_data']['email'] : '';
			$r['certificate_url'] = DominoForm_Certificate::get_url_if_eligible( $r );
			unset( $r['attempt_token'] );
			if ( $r['user_id'] > 0 ) {
				$u = get_userdata( $r['user_id'] );
				$r['user_name']  = $part_name !== '' ? $part_name : ( $u ? $u->display_name : 'User #' . $r['user_id'] );
				$r['user_email'] = $part_email !== '' ? $part_email : ( $u ? $u->user_email : '' );
			} else {
				$r['user_name']  = $part_name !== '' ? $part_name : 'Guest';
				$r['user_email'] = $part_email;
			}
		}
		unset( $r );

		return rest_ensure_response( $results );
	}

	/**
	 * Casts the numeric columns of an attempt row. $wpdb returns every column as a string,
	 * and "0" is truthy in JavaScript, so failed attempts were shown as PASS in the admin.
	 *
	 * @param array $row Attempt row, changed in place.
	 */
	private static function cast_attempt_row( &$row ) {
		foreach ( array( 'id', 'quiz_id', 'user_id', 'time_taken_seconds' ) as $k ) {
			if ( isset( $row[ $k ] ) ) {
				$row[ $k ] = intval( $row[ $k ] );
			}
		}
		foreach ( array( 'earned_points', 'max_points', 'percentage' ) as $k ) {
			if ( isset( $row[ $k ] ) ) {
				$row[ $k ] = floatval( $row[ $k ] );
			}
		}
		if ( array_key_exists( 'is_passed', $row ) ) {
			$row['is_passed'] = ! empty( $row['is_passed'] ) && $row['is_passed'] !== '0';
		}
	}

	public function get_attempt_detail( $request ) {
		global $wpdb;
		$id = intval( $request->get_param( 'id' ) );
		$table = $wpdb->prefix . 'dominoform_quiz_attempts';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'not_found', 'Attempt record not found.', array( 'status' => 404 ) );
		}

		$row['participant_data']   = json_decode( $row['participant_data'], true );
		$row['questions_snapshot'] = json_decode( $row['questions_snapshot'], true );
		$row['answers_data']       = json_decode( $row['answers_data'], true );
		$row['score_data']          = json_decode( $row['score_data'], true );
		self::cast_attempt_row( $row );

		$post = get_post( $row['quiz_id'] );
		$row['quiz_title'] = $post ? $post->post_title : 'Archived Quiz';
		$row['certificate_url'] = DominoForm_Certificate::get_url_if_eligible( $row );

		return rest_ensure_response( $row );
	}

	public function grade_attempt( $request ) {
		global $wpdb;
		$id           = intval( $request->get_param( 'id' ) );
		$manual_marks = $request->get_param( 'marks' ); // Map of question_id => float
		$feedbacks    = $request->get_param( 'feedback' ); // Map of question_id => string

		$grades = $request->get_param( 'grades' );
		if ( ! empty( $grades ) && is_array( $grades ) ) {
			if ( empty( $manual_marks ) ) $manual_marks = array();
			if ( empty( $feedbacks ) ) $feedbacks = array();
			foreach ( $grades as $g_qid => $g_val ) {
				if ( is_array( $g_val ) ) {
					if ( isset( $g_val['marks'] ) ) $manual_marks[ $g_qid ] = $g_val['marks'];
					if ( isset( $g_val['feedback'] ) ) $feedbacks[ $g_qid ] = $g_val['feedback'];
				} else {
					$manual_marks[ $g_qid ] = $g_val;
				}
			}
		}

		$table = $wpdb->prefix . 'dominoform_quiz_attempts';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'not_found', 'Attempt record not found.', array( 'status' => 404 ) );
		}

		$score_data = json_decode( $row['score_data'], true );
		$earned     = floatval( $row['earned_points'] );

		if ( ! empty( $manual_marks ) && is_array( $manual_marks ) ) {
			foreach ( $manual_marks as $qid => $mark ) {
				$mark_val = floatval( $mark );
				if ( isset( $score_data['details'][ $qid ] ) ) {
					$prev_mark = floatval( $score_data['details'][ $qid ]['awarded_points'] );
					$earned += ( $mark_val - $prev_mark );
					$score_data['details'][ $qid ]['awarded_points'] = $mark_val;
					$score_data['details'][ $qid ]['marks_awarded']  = $mark_val;
					$score_data['details'][ $qid ]['status']         = $mark_val > 0 ? 'correct' : 'incorrect';
					if ( isset( $feedbacks[ $qid ] ) ) {
						$score_data['details'][ $qid ]['feedback'] = sanitize_textarea_field( $feedbacks[ $qid ] );
					}
				}
			}
		}

		$max_points = floatval( $row['max_points'] );
		$pct = $max_points > 0 ? round( ( $earned / $max_points ) * 100, 2 ) : 0.0;

		$schema   = json_decode( get_post_meta( $row['quiz_id'], '_dominoform_schema', true ), true );
		$settings = isset( $schema['quiz_settings'] ) && is_array( $schema['quiz_settings'] )
			? $schema['quiz_settings']
			: ( isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array() );
		// Mirror DominoForm_Quiz_Scoring: honour "pass by marks" as well as "pass by percentage"
		// (previously manual grading always used the percentage rule, flipping marks-based outcomes).
		if ( isset( $settings['passCriteria'] ) && $settings['passCriteria'] === 'marks' ) {
			$req_marks = isset( $settings['requiredMarks'] ) ? floatval( $settings['requiredMarks'] ) : 0.0;
			$is_pass   = ( $earned >= $req_marks );
		} else {
			$req_pct = isset( $settings['passingPercentage'] ) ? floatval( $settings['passingPercentage'] ) : ( isset( $settings['passing_percentage'] ) ? floatval( $settings['passing_percentage'] ) : 60.0 );
			$is_pass = ( $pct >= $req_pct );
		}

		$score_data['earned_points'] = $earned;
		$score_data['percentage']    = $pct;
		$score_data['is_passed']     = $is_pass;

		$wpdb->update(
			$table,
			array(
				'status'                => 'graded',
				'manual_grading_status' => 'completed',
				'earned_points'         => $earned,
				'percentage'            => $pct,
				'is_passed'             => $is_pass ? 1 : 0,
				'score_data'            => wp_json_encode( $score_data ),
			),
			array( 'id' => $id )
		);

		// Keep the unified Submissions record in sync with the graded result, otherwise the
		// Submissions hub and CSV export keep showing the pre-grading score.
		$this->sync_entry_with_attempt( $row['quiz_id'], $id, $earned, $max_points, $pct, $is_pass );

		// A manually graded attempt that now passes earns its certificate here.
		DominoForm_Certificate::maybe_issue( $id );

		return rest_ensure_response( array(
			'success'        => true,
			'score'          => $earned,
			'earned_points'  => $earned,
			'total_marks'    => $max_points,
			'max_points'     => $max_points,
			'percentage'     => $pct,
			'status'         => 'graded',
			'is_passed'      => $is_pass,
			'pass_fail'      => $is_pass ? 'PASS' : 'FAIL',
		) );
	}

	/**
	 * Updates the generic entries-table row created for a quiz attempt after (re)grading.
	 *
	 * The row is located by its JSON payload, which always starts with the attempt_id key
	 * (see finalize_attempt_record), so the LIKE prefix match is exact.
	 *
	 * @param int   $quiz_id    Quiz post ID.
	 * @param int   $attempt_id Attempt ID.
	 * @param float $earned     Earned points.
	 * @param float $max        Maximum points.
	 * @param float $pct        Percentage.
	 * @param bool  $is_pass    Whether the attempt passed.
	 */
	private function sync_entry_with_attempt( $quiz_id, $attempt_id, $earned, $max, $pct, $is_pass ) {
		global $wpdb;
		$entries_table = $wpdb->prefix . 'dominoform_entries';
		$prefixes      = array( '{"attempt_id":' . intval( $attempt_id ) . ',', '{"attempt_id":"' . intval( $attempt_id ) . '",' );

		foreach ( $prefixes as $prefix ) {
			$entry = $wpdb->get_row( $wpdb->prepare(
				"SELECT id, entry_data FROM $entries_table WHERE form_id = %d AND entry_data LIKE %s LIMIT 1",
				intval( $quiz_id ),
				$wpdb->esc_like( $prefix ) . '%'
			), ARRAY_A );
			if ( ! $entry ) {
				continue;
			}
			$data = json_decode( $entry['entry_data'], true );
			if ( ! is_array( $data ) ) {
				return;
			}
			$data['score']      = $earned;
			$data['max_score']  = $max;
			$data['percentage'] = $pct;
			$data['is_passed']  = (bool) $is_pass;
			$wpdb->update(
				$entries_table,
				array( 'entry_data' => wp_json_encode( $data ), 'score' => $earned ),
				array( 'id' => intval( $entry['id'] ) ),
				array( '%s', '%f' ),
				array( '%d' )
			);
			return;
		}
	}

	public function delete_attempt( $request ) {
		global $wpdb;
		$id = intval( $request->get_param( 'id' ) );
		$table = $wpdb->prefix . 'dominoform_quiz_attempts';
		$res = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		return rest_ensure_response( array( 'success' => (bool) $res ) );
	}

	public function get_quiz_analytics( $request ) {
		global $wpdb;
		$quiz_id = intval( $request->get_param( 'id' ) );
		$table   = $wpdb->prefix . 'dominoform_quiz_attempts';

		$stats = $wpdb->get_row( $wpdb->prepare(
			"SELECT 
				COUNT(id) as total_attempts,
				COUNT(DISTINCT user_id) as unique_users,
				AVG(percentage) as avg_score,
				MAX(percentage) as high_score,
				MIN(percentage) as low_score,
				AVG(time_taken_seconds) as avg_time,
				SUM(CASE WHEN is_passed = 1 THEN 1 ELSE 0 END) as pass_count
			FROM $table WHERE quiz_id = %d AND status IN ('graded', 'submitted', 'auto_submitted')",
			$quiz_id
		), ARRAY_A );

		$total = intval( $stats['total_attempts'] ?? 0 );
		$pass  = intval( $stats['pass_count'] ?? 0 );
		$fail  = max( 0, $total - $pass );
		$pass_rate = $total > 0 ? round( ( $pass / $total ) * 100, 1 ) : 0;

		// Load Quiz Schema
		$schema_json = get_post_meta( $quiz_id, '_dominoform_schema', true );
		$schema      = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
		$schema_questions = isset( $schema['questions'] ) && is_array( $schema['questions'] ) ? $schema['questions'] : array();

		// Fetch attempts
		$attempts = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, percentage, is_passed, score_data, answers_data, submitted_at, time_taken_seconds FROM $table WHERE quiz_id = %d AND status IN ('graded', 'submitted', 'auto_submitted') ORDER BY id DESC LIMIT 10000", // Newest first; was the OLDEST 500 only, so charts ignored recent attempts.
			$quiz_id
		), ARRAY_A );

		// Timeline & Grade Distribution
		$timeline = array();
		$grade_counts = array(
			'A (90-100%)' => 0,
			'B (80-89%)'  => 0,
			'C (70-79%)'  => 0,
			'D (60-69%)'  => 0,
			'F (<60%)'    => 0,
		);

		// Initialize questions map from schema
		$q_analytics_map = array();
		foreach ( $schema_questions as $sq_idx => $sq ) {
			$qid = isset( $sq['id'] ) ? (string) $sq['id'] : 'q_' . $sq_idx;
			$q_type = isset( $sq['type'] ) ? $sq['type'] : 'single_choice';
			$q_title = isset( $sq['title'] ) && ! empty( $sq['title'] ) ? $sq['title'] : ( isset( $sq['question'] ) ? $sq['question'] : "Question #" . ( $sq_idx + 1 ) );

			$raw_options = isset( $sq['options'] ) && is_array( $sq['options'] ) ? $sq['options'] : array();
			if ( empty( $raw_options ) && $q_type === 'true_false' ) {
				$raw_options = array(
					array( 'id' => 'true', 'label' => 'True', 'is_correct' => false ),
					array( 'id' => 'false', 'label' => 'False', 'is_correct' => false ),
				);
			}

			$options_map = array();
			foreach ( $raw_options as $o_idx => $opt ) {
				$opt_id = is_array( $opt ) && isset( $opt['id'] ) ? (string) $opt['id'] : 'opt_' . ( $o_idx + 1 );
				$opt_label = is_array( $opt ) && isset( $opt['label'] ) ? (string) $opt['label'] : ( is_array( $opt ) && isset( $opt['text'] ) ? (string) $opt['text'] : (string) $opt );
				if ( empty( $opt_label ) && is_array( $opt ) && isset( $opt['id'] ) ) {
					$opt_label = (string) $opt['id'];
				}

				$is_correct = false;
				if ( is_array( $opt ) && ! empty( $opt['is_correct'] ) ) {
					$is_correct = true;
				} elseif ( isset( $sq['correct_answer'] ) ) {
					$corr = is_array( $sq['correct_answer'] ) ? $sq['correct_answer'] : array( $sq['correct_answer'] );
					if ( in_array( $opt_id, $corr, true ) || in_array( $opt_label, $corr, true ) ) {
						$is_correct = true;
					}
				}

				$options_map[ $opt_id ] = array(
					'id'         => $opt_id,
					'label'      => ! empty( $opt_label ) ? $opt_label : "Option " . ( $o_idx + 1 ),
					'is_correct' => $is_correct,
					'count'      => 0,
					'percentage' => 0,
				);
			}

			$q_analytics_map[ $qid ] = array(
				'question_id'        => $qid,
				'title'              => $q_title,
				'type'               => $q_type,
				'total_answered'     => 0,
				'correct_count'      => 0,
				'incorrect_count'    => 0,
				'correct_percentage' => 0,
				'difficulty_rating'  => 'Medium',
				'options'            => $options_map,
				'text_responses'     => array(),
			);
		}

		// Process attempt rows
		foreach ( $attempts as $att ) {
			$pct = floatval( $att['percentage'] );
			if ( $pct >= 90 ) $grade_counts['A (90-100%)']++;
			elseif ( $pct >= 80 ) $grade_counts['B (80-89%)']++;
			elseif ( $pct >= 70 ) $grade_counts['C (70-79%)']++;
			elseif ( $pct >= 60 ) $grade_counts['D (60-69%)']++;
			else $grade_counts['F (<60%)']++;

			$date_key = ! empty( $att['submitted_at'] ) ? substr( $att['submitted_at'], 0, 10 ) : current_time( 'Y-m-d' );
			if ( ! isset( $timeline[ $date_key ] ) ) $timeline[ $date_key ] = 0;
			$timeline[ $date_key ]++;

			$sd = json_decode( $att['score_data'] ?? '', true );
			$ad = json_decode( $att['answers_data'] ?? '', true );
			if ( ! is_array( $ad ) ) $ad = array();

			$details = ! empty( $sd['details'] ) && is_array( $sd['details'] ) ? $sd['details'] : array();

			foreach ( $details as $qd_key => $qd ) {
				$qid = isset( $qd['question_id'] ) ? (string) $qd['question_id'] : ( isset( $qd['id'] ) ? (string) $qd['id'] : (string) $qd_key );
				if ( empty( $qid ) ) continue;

				if ( ! isset( $q_analytics_map[ $qid ] ) ) {
					$q_analytics_map[ $qid ] = array(
						'question_id'        => $qid,
						'title'              => isset( $qd['question_title'] ) ? $qd['question_title'] : "Question #$qid",
						'type'               => isset( $qd['type'] ) ? $qd['type'] : 'single_choice',
						'total_answered'     => 0,
						'correct_count'      => 0,
						'incorrect_count'    => 0,
						'correct_percentage' => 0,
						'difficulty_rating'  => 'Medium',
						'options'            => array(),
						'text_responses'     => array(),
					);
				}

				$qa = &$q_analytics_map[ $qid ];
				$qa['total_answered']++;

				if ( isset( $qd['status'] ) && $qd['status'] === 'correct' ) {
					$qa['correct_count']++;
				} else {
					$qa['incorrect_count']++;
				}

				// Find user selected answers
				$user_ans = isset( $ad[ $qid ] ) ? $ad[ $qid ] : ( isset( $qd['user_answer'] ) ? $qd['user_answer'] : null );
				if ( $user_ans !== null && $user_ans !== '' ) {
					if ( is_string( $user_ans ) && ( $qa['type'] === 'essay' || $qa['type'] === 'short_answer' ) ) {
						if ( count( $qa['text_responses'] ) < 30 ) {
							$qa['text_responses'][] = array(
								'attempt_id' => $att['id'],
								'answer'     => $user_ans,
								'status'     => $qd['status'] ?? 'pending',
							);
						}
					} else {
						$ans_list = is_array( $user_ans ) ? $user_ans : array( $user_ans );
						foreach ( $ans_list as $ans_val ) {
							$ans_str = (string) $ans_val;
							if ( empty( $ans_str ) ) continue;

							// Check if key exists in options
							if ( isset( $qa['options'][ $ans_str ] ) ) {
								$qa['options'][ $ans_str ]['count']++;
							} else {
								// Try matching by label
								$matched = false;
								foreach ( $qa['options'] as &$opt_item ) {
									if ( strcasecmp( $opt_item['label'], $ans_str ) === 0 || strcasecmp( $opt_item['id'], $ans_str ) === 0 ) {
										$opt_item['count']++;
										$matched = true;
										break;
									}
								}
								unset( $opt_item );

								if ( ! $matched ) {
									$qa['options'][ $ans_str ] = array(
										'id'         => $ans_str,
										'label'      => $ans_str,
										'is_correct' => false,
										'count'      => 1,
										'percentage' => 0,
									);
								}
							}
						}
					}
				}
			}
		}
		unset( $qa );

		// Final calculations per question
		$question_analytics = array();
		foreach ( $q_analytics_map as $qid => $qa ) {
			$tot = $qa['total_answered'];
			$pct = $tot > 0 ? round( ( $qa['correct_count'] / $tot ) * 100, 1 ) : 0;
			$qa['correct_percentage'] = $pct;
			$qa['difficulty_rating']  = $pct < 40 ? 'Hard' : ( $pct > 75 ? 'Easy' : 'Medium' );

			// Compute percentages for each option
			$formatted_options = array();
			foreach ( $qa['options'] as $opt_key => $opt_data ) {
				$opt_data['percentage'] = $tot > 0 ? round( ( $opt_data['count'] / $tot ) * 100, 1 ) : 0;
				$formatted_options[] = $opt_data;
			}
			$qa['options'] = $formatted_options;
			$question_analytics[] = $qa;
		}

		// Timeline chart array
		ksort( $timeline );
		$timeline_chart = array();
		foreach ( $timeline as $d => $c ) {
			$timeline_chart[] = array( 'date' => $d, 'count' => $c );
		}

		// Score distribution chart array
		$score_dist_chart = array();
		foreach ( $grade_counts as $grade => $g_count ) {
			$score_dist_chart[] = array(
				'grade'      => $grade,
				'count'      => $g_count,
				'percentage' => $total > 0 ? round( ( $g_count / $total ) * 100, 1 ) : 0,
			);
		}

		return rest_ensure_response( array(
			'total_attempts'     => $total,
			'unique_users'       => intval( $stats['unique_users'] ?? 0 ),
			'avg_score'          => round( floatval( $stats['avg_score'] ?? 0 ), 1 ),
			'average_score'      => round( floatval( $stats['avg_score'] ?? 0 ), 1 ),
			'high_score'         => round( floatval( $stats['high_score'] ?? 0 ), 1 ),
			'low_score'          => round( floatval( $stats['low_score'] ?? 0 ), 1 ),
			'avg_time'           => intval( $stats['avg_time'] ?? 0 ),
			'pass_rate'          => $pass_rate,
			'pass_count'         => $pass,
			'fail_count'         => $fail,
			'timeline'           => $timeline_chart,
			'score_distribution' => $score_dist_chart,
			'question_analytics' => $question_analytics,
		) );
	}

	public function get_quiz_leaderboard( $request ) {
		global $wpdb;
		$quiz_id = intval( $request->get_param( 'id' ) );
		$table   = $wpdb->prefix . 'dominoform_quiz_attempts';

		$results = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, user_id, participant_data, earned_points, max_points, percentage, time_taken_seconds, submitted_at
			FROM $table 
			WHERE quiz_id = %d AND status IN ('graded', 'submitted', 'auto_submitted')
			ORDER BY earned_points DESC, time_taken_seconds ASC 
			LIMIT 25",
			$quiz_id
		), ARRAY_A );

		$ranked = array();
		$rank = 1;
		foreach ( $results as $r ) {
			$part = json_decode( $r['participant_data'], true );
			$display_name = ! empty( $part['name'] ) ? $part['name'] : self::user_field( $r['user_id'], 'display_name' );
			if ( $display_name === '' ) {
				$display_name = 'Anonymous Candidate';
			}

			$ranked[] = array(
				'rank'               => $rank++,
				'name'               => $display_name,
				'score'              => floatval( $r['earned_points'] ),
				'max_score'          => floatval( $r['max_points'] ),
				'percentage'         => floatval( $r['percentage'] ),
				'time_taken_seconds' => intval( $r['time_taken_seconds'] ),
				'date'               => $r['submitted_at'],
			);
		}

		return rest_ensure_response( $ranked );
	}
}
