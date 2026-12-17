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
		
		register_rest_route( $namespace, '/entries/(?P<id>\d+)/status', array(
			'methods'  => array( 'POST', 'PATCH' ),
			'callback' => array( $this, 'update_entry_status' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/entries/bulk', array(
			'methods'  => 'POST',
			'callback' => array( $this, 'bulk_entry_action' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/entries/export', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'export_entries_csv' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/poll-results/(?P<id>\d+)', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_poll_results' ),
			'permission_callback' => '__return_true',
		) );

		register_rest_route( $namespace, '/poll-votes/(?P<id>\d+)', array(
			'methods'  => 'DELETE',
			'callback' => array( $this, 'reset_poll_votes' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/survey-analytics/(?P<id>\d+)', array(
			'methods'  => 'GET',
			'callback' => array( $this, 'get_survey_analytics' ),
			'permission_callback' => array( $this, 'admin_permission' ),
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

		// Real visitor IP (Cloudflare / local reverse proxy aware) so per-IP limits don't lump
		// every visitor behind a CDN together.
		$ip_address = DominoForm_Global_Settings::client_ip();
		$global     = DominoForm_Global_Settings::all();
		$user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

		$form_id = intval( $request->get_param( 'form_id' ) );
		$data = $request->get_param( 'data' );

		// Decode JSON payload if received as a string (e.g. from FormData.append('data', JSON.stringify(...)))
		if ( is_string( $data ) ) {
			$decoded = json_decode( $data, true );
			if ( ! is_array( $decoded ) ) {
				$decoded = json_decode( wp_unslash( $data ), true );
			}
			if ( is_array( $decoded ) ) {
				$data = $decoded;
			}
		}

		if ( ! is_array( $data ) ) {
			$data = array();
		} else {
			// Ensure any JSON-encoded strings from multipart FormData are parsed into arrays
			foreach ( $data as $k => $v ) {
				if ( is_string( $v ) && ( strpos( $v, '[' ) === 0 || strpos( $v, '{' ) === 0 ) ) {
					$decoded = json_decode( $v, true );
					if ( ! is_array( $decoded ) ) {
						$decoded = json_decode( wp_unslash( $v ), true );
					}
					if ( is_array( $decoded ) ) {
						$data[ $k ] = $decoded;
					}
				}
			}
		}

		// Honeypot check: If filled, silently discard but return success to trap bots
		$honeypot = $request->get_param( '_honeypot' );
		if ( ! empty( $honeypot ) && ( ! isset( $global['enableHoneypot'] ) || $global['enableHoneypot'] !== false ) ) {
			return rest_ensure_response( array(
				'success' => true,
				'message' => 'Entry submitted successfully',
				'score' => 0
			) );
		}

		if ( ! $form_id ) {
			return new WP_Error( 'invalid_data', 'Missing form ID', array( 'status' => 400 ) );
		}

		// Only accept submissions for existing, published DominoForm posts (editors may test drafts).
		$form_post = get_post( $form_id );
		if ( ! $form_post || $form_post->post_type !== 'dominoform' ) {
			return new WP_Error( 'not_found', 'Form not found', array( 'status' => 404 ) );
		}
		if ( $form_post->post_status !== 'publish' && ! current_user_can( 'edit_post', $form_id ) ) {
			return new WP_Error( 'unpublished', 'This form is not currently accepting submissions.', array( 'status' => 403 ) );
		}

		// Global Settings > Security: blocked IPs / email domains and the reCAPTCHA / Turnstile check.
		if ( DominoForm_Global_Settings::is_ip_blocked( $ip_address ) ) {
			return new WP_Error( 'blocked', 'Submissions from your network are not accepted.', array( 'status' => 403 ) );
		}
		if ( DominoForm_Global_Settings::has_blocked_email_domain( $data ) ) {
			return new WP_Error( 'blocked_domain', 'Submissions from this email domain are not accepted. Please use a different email address.', array( 'status' => 403 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			$captcha_check = DominoForm_Global_Settings::verify_spam_token( $request->get_param( '_captcha_token' ), $ip_address );
			if ( is_wp_error( $captcha_check ) ) {
				return $captcha_check;
			}
		}

		$schema_json = get_post_meta( $form_id, '_dominoform_schema', true );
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

		$form_settings = isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array();
		$all_fields    = isset( $schema['fields'] ) && is_array( $schema['fields'] ) ? $schema['fields'] : array();

		// For polls: ensure flexible mapping between schema field ID and submitted data keys
		if ( isset( $schema['type'] ) && $schema['type'] === 'poll' && ! empty( $all_fields ) ) {
			$first_field_id = isset( $all_fields[0]['id'] ) ? $all_fields[0]['id'] : 'poll_q_main';
			if ( empty( $data[ $first_field_id ] ) ) {
				if ( ! empty( $data['poll_q_main'] ) ) {
					$data[ $first_field_id ] = $data['poll_q_main'];
				} else {
					foreach ( $data as $dk => $dv ) {
						if ( strpos( $dk, '_' ) !== 0 && ! empty( $dv ) ) {
							$data[ $first_field_id ] = $dv;
							break;
						}
					}
				}
			} elseif ( empty( $data['poll_q_main'] ) ) {
				$data['poll_q_main'] = $data[ $first_field_id ];
			}
		}

		// 1. Rate Limiting based on form settings or default
		$rate_limit_cooldown = isset( $form_settings['rateLimitCooldown'] ) ? $form_settings['rateLimitCooldown'] : '5m';
		$cooldown_seconds = 300;
		if ( $rate_limit_cooldown === '10m' ) $cooldown_seconds = 600;
		elseif ( $rate_limit_cooldown === '1h' ) $cooldown_seconds = 3600;
		elseif ( $rate_limit_cooldown === '24h' ) $cooldown_seconds = 86400;
		elseif ( $rate_limit_cooldown === 'forever' ) $cooldown_seconds = 10 * YEAR_IN_SECONDS;
		elseif ( $rate_limit_cooldown === 'none' ) $cooldown_seconds = 0;

		// Only CHECK the limit here; the counter is incremented after a successful insert so that
		// validation errors (e.g. a missing required field) don't count as a submission. Previously,
		// with the 'forever' cooldown a single failed attempt locked the visitor out permanently.
		$rl_transient_key = 'domino_rl_' . md5( $form_id . '_' . $ip_address );
		$rl_requests      = 0;
		if ( $cooldown_seconds > 0 ) {
			$existing_req = get_transient( $rl_transient_key );
			if ( $rate_limit_cooldown === 'forever' && $existing_req ) {
				return new WP_Error( 'rate_limited', !empty($form_settings['rateLimitMessage']) ? $form_settings['rateLimitMessage'] : 'You have already submitted this form.', array( 'status' => 429 ) );
			}
			$rl_requests = (int) $existing_req;
			if ( $rl_requests >= 10 ) {
				return new WP_Error( 'rate_limited', !empty($form_settings['rateLimitMessage']) ? $form_settings['rateLimitMessage'] : 'Too many requests. Please try again later.', array( 'status' => 429 ) );
			}
		}

		// Side effects (vote markers/cookies) that must only be recorded once the entry is saved.
		$post_insert_markers = array();

		// 2. Double Submission Protection (10 second fingerprint lock)
		$fingerprint = md5( $form_id . '_' . $ip_address . '_' . wp_json_encode( $data ) );
		$double_key  = 'domino_dsp_' . $fingerprint;
		if ( get_transient( $double_key ) ) {
			return new WP_Error( 'double_submission', 'Duplicate submission detected. Please wait a moment before trying again.', array( 'status' => 429 ) );
		}
		set_transient( $double_key, 1, 10 );

		// 2.5 Access Restriction (Logged-in Only)
		if ( ! empty( $form_settings['accessRestriction'] ) && $form_settings['accessRestriction'] === 'logged_in' ) {
			if ( ! is_user_logged_in() ) {
				$msg = ! empty( $form_settings['loginRequiredMessage'] ) ? $form_settings['loginRequiredMessage'] : 'You must be logged in to submit this form.';
				return new WP_Error( 'login_required', $msg, array( 'status' => 401 ) );
			}
		}

		// 3. Form Scheduling Check
		if ( ! empty( $form_settings['enableScheduling'] ) ) {
			$now = current_time( 'timestamp' );
			if ( ! empty( $form_settings['startDate'] ) && $now < strtotime( $form_settings['startDate'] ) ) {
				$msg = ! empty( $form_settings['closedMessage'] ) ? $form_settings['closedMessage'] : 'This form has not opened yet.';
				return new WP_Error( 'form_not_started', $msg, array( 'status' => 403 ) );
			}
			if ( ! empty( $form_settings['endDate'] ) && $now > strtotime( $form_settings['endDate'] ) ) {
				$msg = ! empty( $form_settings['closedMessage'] ) ? $form_settings['closedMessage'] : 'This form is now closed for submissions.';
				return new WP_Error( 'form_closed', $msg, array( 'status' => 403 ) );
			}
		}

		$table_name = $wpdb->prefix . 'dominoform_entries';

		// 4. Max Submissions limit check
		if ( ! empty( $form_settings['maxSubmissions'] ) ) {
			$max_limit = intval( $form_settings['maxSubmissions'] );
			if ( $max_limit > 0 ) {
				$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM $table_name WHERE form_id = %d", $form_id ) );
				if ( $count >= $max_limit ) {
					$msg = ! empty( $form_settings['limitReachedMessage'] ) ? $form_settings['limitReachedMessage'] : 'Maximum submission limit reached for this form.';
					return new WP_Error( 'limit_reached', $msg, array( 'status' => 403 ) );
				}
			}
		}

		// 4.1 Poll-specific Restrictions & Security
		if ( isset( $schema['type'] ) && $schema['type'] === 'poll' ) {
			// Status check
			$poll_status = isset( $schema['status'] ) ? $schema['status'] : ( isset( $form_settings['status'] ) ? $form_settings['status'] : 'publish' );
			if ( $poll_status === 'draft' ) {
				return new WP_Error( 'poll_draft', 'This poll is currently in draft mode and is not accepting votes.', array( 'status' => 403 ) );
			}
			if ( $poll_status === 'closed' ) {
				return new WP_Error( 'poll_closed', ! empty( $form_settings['closedMessage'] ) ? $form_settings['closedMessage'] : 'Voting is now closed.', array( 'status' => 403 ) );
			}

			// Scheduling check
			if ( ! empty( $form_settings['enableScheduling'] ) ) {
				$now = current_time( 'timestamp' );
				if ( ! empty( $form_settings['startDate'] ) && $now < strtotime( $form_settings['startDate'] ) ) {
					return new WP_Error( 'poll_not_started', ! empty( $form_settings['notStartedMessage'] ) ? $form_settings['notStartedMessage'] : "Voting hasn't started yet.", array( 'status' => 403 ) );
				}
				if ( ! empty( $form_settings['endDate'] ) && $now > strtotime( $form_settings['endDate'] ) ) {
					return new WP_Error( 'poll_closed', ! empty( $form_settings['expiredMessage'] ) ? $form_settings['expiredMessage'] : 'Voting is now closed.', array( 'status' => 403 ) );
				}
			}

			// Maximum total votes limit
			$max_poll_votes = ! empty( $form_settings['maxTotalVotes'] ) ? intval( $form_settings['maxTotalVotes'] ) : ( ! empty( $form_settings['maxSubmissions'] ) ? intval( $form_settings['maxSubmissions'] ) : 0 );
			if ( $max_poll_votes > 0 ) {
				$cur_votes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM $table_name WHERE form_id = %d", $form_id ) );
				if ( $cur_votes >= $max_poll_votes ) {
					return new WP_Error( 'poll_limit_reached', ! empty( $form_settings['limitReachedMessage'] ) ? $form_settings['limitReachedMessage'] : 'This poll has reached its maximum total vote limit and is now closed.', array( 'status' => 403 ) );
				}
			}

			// Access restriction: Who can vote?
			$who_can_vote = ! empty( $form_settings['whoCanVote'] ) ? $form_settings['whoCanVote'] : 'everyone';
			if ( $who_can_vote === 'logged_in' ) {
				if ( ! is_user_logged_in() ) {
					return new WP_Error( 'login_required', 'Please log in to vote.', array( 'status' => 401 ) );
				}
			} elseif ( $who_can_vote === 'roles' ) {
				if ( ! is_user_logged_in() ) {
					return new WP_Error( 'login_required', 'Please log in to vote.', array( 'status' => 401 ) );
				}
				$allowed_roles = ! empty( $form_settings['allowedRoles'] ) && is_array( $form_settings['allowedRoles'] ) ? $form_settings['allowedRoles'] : array();
				$current_user = wp_get_current_user();
				$user_roles = (array) $current_user->roles;
				if ( ! empty( $allowed_roles ) && empty( array_intersect( $allowed_roles, $user_roles ) ) ) {
					return new WP_Error( 'role_unauthorized', 'Your user role is not permitted to vote in this poll.', array( 'status' => 403 ) );
				}
			}

			// Duplicate vote prevention
			$restriction = ! empty( $form_settings['votingRestriction'] ) ? $form_settings['votingRestriction'] : ( ! empty( $form_settings['oneVotePer'] ) ? $form_settings['oneVotePer'] : '' );
			if ( $restriction === '' ) {
				// Poll has no rule of its own: use Global Settings > Polls > Duplicate Voting Restriction.
				$global_rule = isset( $global['pollVoteRestriction'] ) ? $global['pollVoteRestriction'] : 'ip_and_cookie';
				$map         = array( 'ip_and_cookie' => 'ip_and_cookie', 'cookie_only' => 'cookie', 'ip_only' => 'ip', 'logged_in' => 'user' );
				$restriction = isset( $map[ $global_rule ] ) ? $map[ $global_rule ] : 'ip_and_cookie';
			}
			$current_user_id = get_current_user_id();

			if ( $restriction === 'user' ) {
				if ( ! $current_user_id ) {
					return new WP_Error( 'login_required', 'Please log in to vote.', array( 'status' => 401 ) );
				}
				$has_voted = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM $table_name WHERE form_id = %d AND user_id = %d", $form_id, $current_user_id ) );
				if ( $has_voted > 0 ) {
					return new WP_Error( 'already_voted', 'You have already voted in this poll.', array( 'status' => 403 ) );
				}
			}
			if ( $restriction === 'ip' || $restriction === 'ip_and_cookie' ) {
				$hashed_ip = hash( 'sha256', $ip_address . '_' . wp_salt( 'auth' ) );
				$ip_key = 'domino_pv_ip_' . $form_id . '_' . substr( $hashed_ip, 0, 24 );
				if ( get_transient( $ip_key ) ) {
					return new WP_Error( 'already_voted', 'You have already voted in this poll.', array( 'status' => 403 ) );
				}
				$db_ip_check = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM $table_name WHERE form_id = %d AND ip_address = %s", $form_id, $ip_address ) );
				if ( $db_ip_check > 0 ) {
					return new WP_Error( 'already_voted', 'You have already voted in this poll.', array( 'status' => 403 ) );
				}
				$post_insert_markers['ip_transient'] = $ip_key;
			}
			if ( $restriction === 'cookie' || $restriction === 'ip_and_cookie' ) {
				$cookie_name = 'domino_voted_' . $form_id;
				if ( ! empty( $_COOKIE[ $cookie_name ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- presence check only
					return new WP_Error( 'already_voted', 'You have already voted in this poll.', array( 'status' => 403 ) );
				}
				$post_insert_markers['cookie'] = $cookie_name;
			}
			if ( $restriction === 'email' ) {
				$voter_email = ! empty( $data['_voter_email'] ) ? strtolower( sanitize_email( $data['_voter_email'] ) ) : '';
				if ( empty( $voter_email ) || ! is_email( $voter_email ) ) {
					return new WP_Error( 'email_required', 'Please enter a valid email address to vote.', array( 'status' => 400 ) );
				}
				$data['_voter_email'] = $voter_email;
				// Match the stored "_voter_email":"<address>" pair exactly. A bare %address% search
				// also matched longer addresses (a@b.com inside xa@b.com) and other fields.
				$email_needle     = substr( wp_json_encode( array( '_voter_email' => $voter_email ), JSON_UNESCAPED_UNICODE ), 1, -1 );
				$voted_with_email = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM $table_name WHERE form_id = %d AND entry_data LIKE %s", $form_id, '%' . $wpdb->esc_like( $email_needle ) . '%' ) );
				if ( $voted_with_email > 0 ) {
					return new WP_Error( 'already_voted', 'A vote has already been recorded with this email address.', array( 'status' => 403 ) );
				}
			}

			// Validate selected options against defined schema
			$poll_fields = isset( $schema['fields'] ) && is_array( $schema['fields'] ) ? $schema['fields'] : array();
			foreach ( $poll_fields as $pfield ) {
				$pfid = isset( $pfield['id'] ) ? $pfield['id'] : '';
				if ( empty( $pfid ) || ! isset( $data[ $pfid ] ) ) continue;

				$allowed_opts = array();
				if ( ! empty( $pfield['options'] ) ) {
					$raw_opts = is_array( $pfield['options'] ) ? $pfield['options'] : array_map( 'trim', explode( ',', $pfield['options'] ) );
					foreach ( $raw_opts as $ropt ) {
						if ( is_array( $ropt ) ) {
							if ( isset( $ropt['id'] ) ) $allowed_opts[] = (string) $ropt['id'];
							if ( isset( $ropt['label'] ) ) $allowed_opts[] = (string) $ropt['label'];
						} else {
							$allowed_opts[] = (string) $ropt;
						}
					}
				}

				$submitted_vals = is_array( $data[ $pfid ] ) ? $data[ $pfid ] : array( $data[ $pfid ] );
				$is_multiple = ( isset( $pfield['type'] ) && in_array( $pfield['type'], array( 'checkbox', 'multiple_choice' ), true ) );

				if ( $is_multiple ) {
					if ( ! empty( $pfield['minSelections'] ) && count( $submitted_vals ) < intval( $pfield['minSelections'] ) ) {
						return new WP_Error( 'min_selections', sprintf( 'Please select at least %d option(s).', intval( $pfield['minSelections'] ) ), array( 'status' => 400 ) );
					}
					if ( ! empty( $pfield['maxSelections'] ) && intval( $pfield['maxSelections'] ) > 0 && count( $submitted_vals ) > intval( $pfield['maxSelections'] ) ) {
						return new WP_Error( 'max_selections', sprintf( 'You cannot select more than %d option(s).', intval( $pfield['maxSelections'] ) ), array( 'status' => 400 ) );
					}
				}

				$enable_other = ! empty( $pfield['enableOtherOption'] );
				foreach ( $submitted_vals as $sval ) {
					$sval_str = (string) $sval;
					if ( $enable_other && strpos( $sval_str, '__other__:' ) === 0 ) {
						continue;
					}
					if ( ! empty( $allowed_opts ) && ! in_array( $sval_str, $allowed_opts, true ) ) {
						return new WP_Error( 'invalid_option', 'Invalid choice selected for this poll.', array( 'status' => 400 ) );
					}
				}
			}
		}

		// 5. Secure File Upload Handling
		$files = $request->get_file_params();
		if ( ! empty( $files['data'] ) && is_array( $files['data'] ) ) {
			require_once( ABSPATH . 'wp-admin/includes/file.php' );
			require_once( ABSPATH . 'wp-admin/includes/media.php' );
			require_once( ABSPATH . 'wp-admin/includes/image.php' );

			$fields_map = array();
			if ( ! empty( $schema['fields'] ) && is_array( $schema['fields'] ) ) {
				foreach ( $schema['fields'] as $f ) {
					if ( isset( $f['id'] ) ) $fields_map[ $f['id'] ] = $f;
				}
			}

			// Blacklisted executable extensions
			$blocked_extensions = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phar', 'exe', 'sh', 'bat', 'cmd', 'cgi', 'pl', 'py', 'js', 'com', 'dll', 'vbs', 'msi', 'bin', 'bash' );

			// PHP stores nested multipart file inputs (data[field] / data[field][]) transposed:
			// $_FILES['data']['name'][field_id] rather than $_FILES['data'][field_id]['name'].
			// Re-group them per field before processing.
			$files_by_field = $this->normalize_uploaded_files( $files['data'] );

			// Only these field types may receive uploads; files posted under any other key are ignored.
			$file_field_types = array( 'file', 'file_upload', 'upload' );

			foreach ( $files_by_field as $field_id => $file_batches ) {
				$field_def = isset( $fields_map[ $field_id ] ) ? $fields_map[ $field_id ] : array();
				if ( empty( $field_def ) || ! isset( $field_def['type'] ) || ! in_array( $field_def['type'], $file_field_types, true ) ) {
					continue;
				}

				// A field's own limits win; otherwise Global Settings > Forms & Entries applies.
				$max_size_mb = ! empty( $field_def['maxFileSize'] ) ? floatval( $field_def['maxFileSize'] ) : max( 1, floatval( isset( $global['maxUploadSizeMB'] ) ? $global['maxUploadSizeMB'] : 10 ) );
				$allowed_ext_rule = ! empty( $field_def['allowedExtensions'] ) ? $field_def['allowedExtensions'] : ( isset( $global['allowedFileTypes'] ) ? $global['allowedFileTypes'] : '' );
				$max_bytes   = $max_size_mb * 1024 * 1024;

				$uploaded_urls = array();
				foreach ( $file_batches as $file_to_upload ) {
					if ( empty( $file_to_upload['name'] ) || ! empty( $file_to_upload['error'] ) ) {
						continue;
					}

					// Extension check
					$ext = strtolower( pathinfo( $file_to_upload['name'], PATHINFO_EXTENSION ) );
					if ( in_array( $ext, $blocked_extensions, true ) ) {
						return new WP_Error( 'file_security_violation', 'Dangerous or executable file types are strictly prohibited.', array( 'status' => 400 ) );
					}

					// Size check
					if ( $file_to_upload['size'] > $max_bytes ) {
						return new WP_Error( 'file_too_large', sprintf( 'Uploaded file "%s" exceeds maximum allowed size of %s MB.', esc_html( $file_to_upload['name'] ), $max_size_mb ), array( 'status' => 400 ) );
					}

					// Validate allowed extensions if configured
					if ( trim( (string) $allowed_ext_rule ) !== '' ) {
						$allowed = array_map( 'trim', explode( ',', strtolower( $allowed_ext_rule ) ) );
						$clean_allowed = array_map( function( $item ) { return ltrim( $item, '.' ); }, $allowed );
						if ( ! in_array( $ext, $clean_allowed, true ) ) {
							return new WP_Error( 'file_type_invalid', sprintf( 'File extension ".%s" is not permitted for %s.', $ext, esc_html( !empty($field_def['label']) ? $field_def['label'] : 'File Upload' ) ), array( 'status' => 400 ) );
						}
					}

					$upload_overrides = array( 'test_form' => false );
					$moved = wp_handle_upload( $file_to_upload, $upload_overrides );
					if ( $moved && empty( $moved['error'] ) ) {
						$uploaded_urls[] = $moved['url'];
					} else {
						return new WP_Error( 'upload_failed', isset( $moved['error'] ) ? $moved['error'] : 'File upload failed.', array( 'status' => 400 ) );
					}
				}

				if ( ! empty( $uploaded_urls ) ) {
					$data[ $field_id ] = count( $uploaded_urls ) === 1 ? $uploaded_urls[0] : $uploaded_urls;
				}
			}
		}

		// 6. Server-Side Conditional Visibility & Required Field Validation
		$all_fields = isset( $schema['fields'] ) && is_array( $schema['fields'] ) ? $schema['fields'] : array();
		
		foreach ( $all_fields as $field ) {
			$fid = isset( $field['id'] ) ? $field['id'] : '';
			if ( empty( $fid ) ) continue;

			if ( ! isset( $field['type'] ) ) {
				$field['type'] = 'text';
			}
			if ( ! isset( $field['label'] ) ) {
				$field['label'] = '';
			}

			// Skip layout fields entirely (heading, description, divider, html, section, page_break)
			if ( in_array( $field['type'], array( 'heading', 'description', 'divider', 'html', 'section', 'page_break' ), true ) ) {
				continue;
			}

			// Evaluate conditional visibility on the server
			$is_visible = $this->is_field_visible_server( $field, $all_fields, $data );
			
			// Critical rule: If hidden by conditional logic, it MUST NOT fail validation!
			if ( ! $is_visible ) {
				continue;
			}

			$val = isset( $data[ $fid ] ) ? $data[ $fid ] : null;
			$is_empty = ( $val === null || $val === '' || ( is_array( $val ) && count( $val ) === 0 ) );

			// Check Required
			if ( ! empty( $field['required'] ) ) {
				if ( $field['type'] === 'consent' ) {
					if ( empty( $val ) || $val === false || $val === '0' || $val === 'false' ) {
						$label = ! empty( $field['label'] ) ? $field['label'] : 'Consent';
						return new WP_Error( 'validation_failed', sprintf( 'You must agree to %s before submitting.', esc_html( $label ) ), array( 'status' => 400 ) );
					}
				} elseif ( $field['type'] === 'address' ) {
					if ( empty( $val ) || ( is_array( $val ) && empty( $val['street'] ) && empty( $val['city'] ) ) ) {
						$label = ! empty( $field['label'] ) ? $field['label'] : 'Address';
						return new WP_Error( 'validation_failed', sprintf( 'Please provide a valid street address and city for %s.', esc_html( $label ) ), array( 'status' => 400 ) );
					}
				} elseif ( $is_empty ) {
					$label = ! empty( $field['label'] ) ? $field['label'] : 'Field';
					return new WP_Error( 'validation_failed', sprintf( 'Required field missing: %s', esc_html( $label ) ), array( 'status' => 400 ) );
				}
			}

			// If value is provided, validate field type constraints
			if ( ! $is_empty ) {
				$val_str = $this->stringify_value( $val );

				// Email validation
				if ( $field['type'] === 'email' ) {
					if ( ! is_email( $val_str ) ) {
						return new WP_Error( 'validation_failed', sprintf( 'Please enter a valid email address for %s.', esc_html( $field['label'] ) ), array( 'status' => 400 ) );
					}
					// Confirm email check
					if ( ! empty( $field['confirmEmail'] ) ) {
						$confirm_key = $fid . '_confirm';
						$confirm_val = isset( $data[ $confirm_key ] ) ? $data[ $confirm_key ] : '';
						if ( $val_str !== $confirm_val ) {
							return new WP_Error( 'validation_failed', sprintf( 'Email confirmation does not match for %s.', esc_html( $field['label'] ) ), array( 'status' => 400 ) );
						}
					}
				}

				// URL validation (Strictly allow safe protocols HTTP and HTTPS only)
				if ( $field['type'] === 'url' || $field['type'] === 'website' ) {
					$sanitized_url = esc_url_raw( $val_str, array( 'http', 'https' ) );
					if ( empty( $sanitized_url ) || ! filter_var( $sanitized_url, FILTER_VALIDATE_URL ) ) {
						return new WP_Error( 'validation_failed', sprintf( 'Please enter a valid, safe URL (http or https) for %s.', esc_html( $field['label'] ) ), array( 'status' => 400 ) );
					}
				}

				// Number validation
				if ( $field['type'] === 'number' ) {
					if ( ! is_numeric( $val_str ) ) {
						return new WP_Error( 'validation_failed', sprintf( 'Please enter a numeric value for %s.', esc_html( $field['label'] ) ), array( 'status' => 400 ) );
					}
					$num = floatval( $val_str );
					if ( isset( $field['min'] ) && $field['min'] !== '' && $num < floatval( $field['min'] ) ) {
						return new WP_Error( 'validation_failed', sprintf( '%s cannot be less than %s.', esc_html( $field['label'] ), $field['min'] ), array( 'status' => 400 ) );
					}
					if ( isset( $field['max'] ) && $field['max'] !== '' && $num > floatval( $field['max'] ) ) {
						return new WP_Error( 'validation_failed', sprintf( '%s cannot be greater than %s.', esc_html( $field['label'] ), $field['max'] ), array( 'status' => 400 ) );
					}
				}

				// Length validation (text, textarea, name)
				if ( in_array( $field['type'], array( 'text', 'textarea', 'name', 'password' ), true ) ) {
					$len = mb_strlen( $val_str );
					if ( ! empty( $field['minLength'] ) && $len < intval( $field['minLength'] ) ) {
						return new WP_Error( 'validation_failed', sprintf( '%s must be at least %d characters.', esc_html( $field['label'] ), intval( $field['minLength'] ) ), array( 'status' => 400 ) );
					}
					if ( ! empty( $field['maxLength'] ) && $len > intval( $field['maxLength'] ) ) {
						return new WP_Error( 'validation_failed', sprintf( '%s cannot exceed %d characters.', esc_html( $field['label'] ), intval( $field['maxLength'] ) ), array( 'status' => 400 ) );
					}
					if ( ! empty( $field['pattern'] ) ) {
						// Mirror the client's `new RegExp(pattern)`: use a delimiter that can't clash
						// with '/' inside the pattern, and skip (rather than reject) patterns PCRE
						// can't compile so a bad pattern never makes the form impossible to submit.
						$pattern = '~' . str_replace( '~', '\~', (string) $field['pattern'] ) . '~u';
						$match   = @preg_match( $pattern, $val_str );
						if ( $match === 0 ) {
							return new WP_Error( 'validation_failed', sprintf( '%s does not match the required format.', esc_html( $field['label'] ) ), array( 'status' => 400 ) );
						}
					}
				}

				// Checkbox / Multiple Choice constraint validation
				if ( in_array( $field['type'], array( 'checkbox', 'multiple_choice' ), true ) ) {
					$selected_items = is_array( $val ) ? $val : ( ! empty( $val ) ? array( $val ) : array() );
					if ( isset( $field['allowMultiple'] ) && $field['allowMultiple'] === false && count( $selected_items ) > 1 ) {
						return new WP_Error( 'validation_failed', sprintf( '%s only allows a single selection.', esc_html( $field['label'] ) ), array( 'status' => 400 ) );
					}
					if ( ! empty( $field['minSelections'] ) && count( $selected_items ) < intval( $field['minSelections'] ) ) {
						return new WP_Error( 'validation_failed', sprintf( 'Please select at least %d option(s) for %s.', intval( $field['minSelections'] ), esc_html( $field['label'] ) ), array( 'status' => 400 ) );
					}
					if ( ! empty( $field['maxSelections'] ) && intval( $field['maxSelections'] ) > 0 && count( $selected_items ) > intval( $field['maxSelections'] ) ) {
						return new WP_Error( 'validation_failed', sprintf( 'You can select at most %d option(s) for %s.', intval( $field['maxSelections'] ), esc_html( $field['label'] ) ), array( 'status' => 400 ) );
					}
				}
			}
		}

		// 7. Calculate score if quiz type
		$score = 0;
		if ( isset( $schema['type'] ) && $schema['type'] === 'quiz' && isset( $schema['fields'] ) ) {
			foreach ( $schema['fields'] as $field ) {
				if ( isset( $field['id'], $field['correctAnswer'] ) && isset( $data[ $field['id'] ] ) ) {
					if ( $data[ $field['id'] ] == $field['correctAnswer'] ) {
						$score += isset( $field['points'] ) ? intval( $field['points'] ) : 1;
					}
				}
			}
		}

		// 8. User ID and Privacy handling
		$user_id = get_current_user_id();
		if ( ! empty( $form_settings['anonymousPoll'] ) || ! empty( $form_settings['isAnonymous'] ) ) {
			$user_id = 0;
		}

		$stored_ip = ( ( isset( $form_settings['storeIp'] ) && $form_settings['storeIp'] === false ) || ( isset( $global['enableIpLogging'] ) && $global['enableIpLogging'] === false ) ) ? '' : $ip_address;
		$stored_ua = ( isset( $form_settings['storeUserAgent'] ) && $form_settings['storeUserAgent'] === false ) ? '' : substr( $user_agent, 0, 500 );

		// 9. Insert Record into Database
		$insert_res = $wpdb->insert(
			$table_name,
			array(
				'form_id'    => $form_id,
				'user_id'    => $user_id,
				'entry_data' => wp_json_encode( $data, JSON_UNESCAPED_UNICODE ),
				'score'      => $score,
				'status'     => 'unread',
				'is_starred' => 0,
				'ip_address' => $stored_ip,
				'user_agent' => $stored_ua,
				'created_at' => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%f', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $insert_res ) {
			return new WP_Error( 'db_insert_failed', 'Failed to save submission entry to database.', array( 'status' => 500 ) );
		}

		$entry_id = $wpdb->insert_id;

		// 9.1 Record rate-limit usage and duplicate-vote markers now that the entry is stored.
		if ( $cooldown_seconds > 0 ) {
			set_transient( $rl_transient_key, $rl_requests + 1, $cooldown_seconds );
		}
		if ( ! empty( $post_insert_markers['ip_transient'] ) ) {
			set_transient( $post_insert_markers['ip_transient'], 1, 30 * DAY_IN_SECONDS );
		}
		if ( ! empty( $post_insert_markers['cookie'] ) && ! headers_sent() ) {
			// Not HttpOnly: PollEngine reads this marker via document.cookie to show "already voted".
			setcookie( $post_insert_markers['cookie'], '1', time() + ( 365 * DAY_IN_SECONDS ), COOKIEPATH, COOKIE_DOMAIN, is_ssl(), false );
		}

		// 10. Notifications metadata tracking
		$unread_count = (int) get_option( 'dominoform_unread_submissions_count', 0 );
		update_option( 'dominoform_unread_submissions_count', $unread_count + 1 );
		
		$post = get_post( $form_id );
		$form_title_notif = $post ? $post->post_title : ( isset( $schema['title'] ) ? $schema['title'] : 'Form #' . $form_id );
		update_option( 'dominoform_latest_submission_info', array(
			'form_id'    => $form_id,
			'form_title' => $form_title_notif,
			'form_type'  => isset( $schema['type'] ) ? $schema['type'] : 'contact',
			'time'       => current_time( 'mysql' )
		) );

		// 11. Dispatch Emails for Contact Forms & Surveys
		if ( empty( $schema['type'] ) || in_array( $schema['type'], array( 'contact', 'survey' ), true ) ) {
			$this->dispatch_contact_emails( $form_id, $entry_id, $schema, $data, $stored_ip, $stored_ua );
		}

		$response_payload = array(
			'success'   => true,
			'message'   => ! empty( $form_settings['successMessage'] ) ? $form_settings['successMessage'] : 'Your message has been successfully submitted.',
			'entry_id'  => $entry_id,
			'score'     => $score,
		);

		if ( isset( $schema['type'] ) && $schema['type'] === 'poll' ) {
			// Only hand back the standings when this poll lets voters see them.
			if ( $this->poll_results_are_public( $form_settings, true ) ) {
				$response_payload['poll_results'] = $this->calculate_poll_tally( $form_id, $schema );
			}
			$response_payload['success_title']   = ! empty( $form_settings['successTitle'] ) ? $form_settings['successTitle'] : 'Thank You!';
			$response_payload['success_message'] = ! empty( $form_settings['successMessage'] ) ? $form_settings['successMessage'] : 'Your vote has been recorded successfully.';
			$response_payload['redirect_url']    = ! empty( $form_settings['redirectUrl'] ) ? esc_url_raw( $form_settings['redirectUrl'] ) : '';
			$response_payload['redirect_delay']  = isset( $form_settings['redirectDelay'] ) ? intval( $form_settings['redirectDelay'] ) : 0;
			$response_payload['button_text']     = ! empty( $form_settings['buttonText'] ) ? $form_settings['buttonText'] : '';
			$response_payload['button_url']      = ! empty( $form_settings['buttonUrl'] ) ? esc_url_raw( $form_settings['buttonUrl'] ) : '';
		}

		return rest_ensure_response( $response_payload );
	}

	/**
	 * Re-groups a transposed nested $_FILES entry into per-field lists of single-file arrays.
	 *
	 * Input  (PHP layout):  [ 'name' => [ fid => 'a.png' | [ 'a.png', 'b.png' ] ], 'type' => [...], ... ]
	 * Output:               [ fid => [ [ 'name' => 'a.png', 'type' => ..., 'tmp_name' => ..., 'error' => ..., 'size' => ... ], ... ] ]
	 *
	 * @param array $file_group The $_FILES['data'] entry.
	 * @return array
	 */
	private function normalize_uploaded_files( $file_group ) {
		$normalized = array();
		if ( ! is_array( $file_group ) || ! isset( $file_group['name'] ) || ! is_array( $file_group['name'] ) ) {
			return $normalized;
		}

		$keys = array( 'name', 'type', 'tmp_name', 'error', 'size' );
		foreach ( $file_group['name'] as $field_id => $names ) {
			$field_id = (string) $field_id;
			$is_multi = is_array( $names );
			$indexes  = $is_multi ? array_keys( $names ) : array( null );

			foreach ( $indexes as $i ) {
				$single = array();
				foreach ( $keys as $k ) {
					$bucket = isset( $file_group[ $k ][ $field_id ] ) ? $file_group[ $k ][ $field_id ] : null;
					$single[ $k ] = $is_multi ? ( isset( $bucket[ $i ] ) ? $bucket[ $i ] : null ) : $bucket;
				}
				if ( empty( $single['name'] ) ) {
					continue;
				}
				$normalized[ $field_id ][] = $single;
			}
		}
		return $normalized;
	}

	/**
	 * Converts any submitted value (including nested arrays such as address or matrix answers)
	 * into a readable string without triggering "Array to string conversion" warnings.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	private function stringify_value( $value ) {
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $k => $v ) {
				$str = $this->stringify_value( $v );
				if ( $str === '' ) {
					continue;
				}
				$parts[] = is_string( $k ) ? $k . ': ' . $str : $str;
			}
			return implode( ', ', $parts );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'Yes' : 'No';
		}
		return (string) $value;
	}

	/**
	 * Neutralises spreadsheet formula injection in CSV cells (values starting with = + - @ or control chars),
	 * since submitted values come from anonymous visitors and the CSV is opened in Excel/Sheets by admins.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private function csv_safe( $value ) {
		$value = $this->stringify_value( $value );
		if ( $value !== '' && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $value ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/**
	 * Evaluates whether a field is visible based on conditional logic rules.
	 */
	private function is_field_visible_server( $field, $all_fields, $data ) {
		// Survey questions keep their rules at the top level (conditionalRules / conditionalAction /
		// conditionalLogicType, each rule using `condition`), mirroring SurveyEngine's isQuestionVisible.
		// Without this, a required survey question hidden by its rules was treated as visible here and
		// the submission failed with "Required field missing".
		if ( ( empty( $field['conditionalLogic'] ) || empty( $field['conditionalLogic']['enabled'] ) )
			&& ! empty( $field['conditionalRules'] ) && is_array( $field['conditionalRules'] ) ) {
			$survey_rules = array();
			foreach ( $field['conditionalRules'] as $sr ) {
				if ( ! is_array( $sr ) ) {
					continue;
				}
				$survey_rules[] = array(
					'fieldId'  => isset( $sr['fieldId'] ) ? $sr['fieldId'] : '',
					'operator' => isset( $sr['condition'] ) ? $sr['condition'] : ( isset( $sr['operator'] ) ? $sr['operator'] : 'equals' ),
					'value'    => isset( $sr['value'] ) ? $sr['value'] : '',
				);
			}
			$field['conditionalLogic'] = array(
				'enabled'   => true,
				'action'    => ! empty( $field['conditionalAction'] ) ? $field['conditionalAction'] : 'show',
				'logicType' => ! empty( $field['conditionalLogicType'] ) ? $field['conditionalLogicType'] : 'all',
				'rules'     => $survey_rules,
			);
		}

		if ( empty( $field['conditionalLogic'] ) || empty( $field['conditionalLogic']['enabled'] ) ) {
			return true;
		}

		$cl = $field['conditionalLogic'];
		$action = isset( $cl['action'] ) ? $cl['action'] : 'show'; // 'show' or 'hide'
		$logic_type = isset( $cl['logicType'] ) ? strtolower( $cl['logicType'] ) : 'all'; // 'all' (AND) or 'any' (OR)

		$rules = array();
		if ( ! empty( $cl['rules'] ) && is_array( $cl['rules'] ) ) {
			$rules = $cl['rules'];
		} elseif ( ! empty( $cl['fieldId'] ) ) {
			// Legacy format support
			$rules = array(
				array(
					'fieldId'  => $cl['fieldId'],
					'operator' => isset( $cl['operator'] ) ? $cl['operator'] : 'is',
					'value'    => isset( $cl['value'] ) ? $cl['value'] : '',
				)
			);
		}

		if ( empty( $rules ) ) {
			return true;
		}

		$matched_count = 0;
		$total_rules   = count( $rules );

		foreach ( $rules as $rule ) {
			$parent_id = isset( $rule['fieldId'] ) ? $rule['fieldId'] : '';
			$operator  = isset( $rule['operator'] ) ? $rule['operator'] : 'is';
			$target    = isset( $rule['value'] ) ? (string) $rule['value'] : '';

			$parent_val = isset( $data[ $parent_id ] ) ? $data[ $parent_id ] : null;

			$rule_matches = false;
			$parent_str   = is_array( $parent_val ) ? implode( ', ', $parent_val ) : (string) $parent_val;

			switch ( $operator ) {
				case 'is':
				case 'equals':
					if ( is_array( $parent_val ) ) {
						$rule_matches = in_array( $target, $parent_val, true );
					} else {
						$rule_matches = ( strcasecmp( trim( $parent_str ), trim( $target ) ) === 0 );
					}
					break;

				case 'is_not':
				case 'not_equals':
					if ( is_array( $parent_val ) ) {
						$rule_matches = ! in_array( $target, $parent_val, true );
					} else {
						$rule_matches = ( strcasecmp( trim( $parent_str ), trim( $target ) ) !== 0 );
					}
					break;

				case 'contains':
					$rule_matches = ( stripos( $parent_str, $target ) !== false );
					break;

				case 'not_contains':
					$rule_matches = ( stripos( $parent_str, $target ) === false );
					break;

				case 'starts_with':
					$rule_matches = ( stripos( $parent_str, $target ) === 0 );
					break;

				case 'ends_with':
					$rule_matches = ( substr( strtolower( $parent_str ), -strlen( $target ) ) === strtolower( $target ) );
					break;

				case 'greater_than':
					$rule_matches = ( floatval( $parent_str ) > floatval( $target ) );
					break;

				case 'less_than':
					$rule_matches = ( floatval( $parent_str ) < floatval( $target ) );
					break;

				case 'is_answered':
					$rule_matches = ( $parent_val !== null && $parent_val !== '' && ( ! is_array( $parent_val ) || count( $parent_val ) > 0 ) );
					break;

				case 'is_empty':
					$rule_matches = ( $parent_val === null || $parent_val === '' || ( is_array( $parent_val ) && count( $parent_val ) === 0 ) );
					break;

				default:
					$rule_matches = ( strcasecmp( trim( $parent_str ), trim( $target ) ) === 0 );
					break;
			}

			if ( $rule_matches ) {
				$matched_count++;
			}
		}

		$conditions_met = ( $logic_type === 'any' ) ? ( $matched_count > 0 ) : ( $matched_count === $total_rules );

		// If action is 'show', visible when conditions are met
		// If action is 'hide', visible when conditions are NOT met
		return ( $action === 'hide' ) ? ( ! $conditions_met ) : $conditions_met;
	}

	/**
	 * Dispatches Admin notification email and Respondent auto-reply.
	 */
	private function dispatch_contact_emails( $form_id, $entry_id, $schema, $data, $ip_address = '', $user_agent = '' ) {
		$settings   = isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array();
		$post       = get_post( $form_id );
		$form_type  = isset( $schema['type'] ) && ! empty( $schema['type'] ) ? strtolower( $schema['type'] ) : 'contact';
		$form_title = $post ? $post->post_title : ( isset( $schema['title'] ) ? $schema['title'] : ( $form_type === 'survey' ? 'Survey' : 'Contact Form' ) );

		$fields = ! empty( $schema['fields'] ) && is_array( $schema['fields'] )
			? $schema['fields']
			: ( ! empty( $schema['questions'] ) && is_array( $schema['questions'] ) ? $schema['questions'] : array() );

		// 1. Detect respondent email and name from data
		$respondent_email = '';
		$respondent_name  = '';

		if ( ! empty( $fields ) && is_array( $fields ) ) {
			foreach ( $fields as $f ) {
				$fid = isset( $f['id'] ) ? $f['id'] : '';
				if ( ! $fid || empty( $data[ $fid ] ) ) continue;

				$val = $data[ $fid ];
				$val_str = is_array( $val ) ? reset( $val ) : $val;

				// Match email field
				if ( empty( $respondent_email ) ) {
					$is_email_field = ( isset( $f['type'] ) && $f['type'] === 'email' )
						|| ( isset( $f['label'] ) && stripos( $f['label'], 'email' ) !== false );

					if ( $is_email_field && is_string( $val_str ) && is_email( trim( $val_str ) ) ) {
						$respondent_email = sanitize_email( trim( $val_str ) );
					}
				}

				// Match name field
				if ( empty( $respondent_name ) ) {
					$is_name_field = ( isset( $f['type'] ) && $f['type'] === 'name' )
						|| ( isset( $f['label'] ) && ( stripos( $f['label'], 'name' ) !== false || stripos( $f['label'], 'full name' ) !== false ) );

					if ( $is_name_field ) {
						$respondent_name = sanitize_text_field( is_array( $val ) ? implode( ' ', $val ) : $val );
					}
				}
			}
		}

		// Fallback: search any key/value in data for a valid email address
		if ( empty( $respondent_email ) && is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				if ( is_string( $v ) && is_email( trim( $v ) ) ) {
					$respondent_email = sanitize_email( trim( $v ) );
					break;
				}
			}
		}

		// Fallback: if user is logged in, grab account email & display name
		if ( is_user_logged_in() ) {
			$cur_user = wp_get_current_user();
			if ( empty( $respondent_email ) && ! empty( $cur_user->user_email ) ) {
				$respondent_email = sanitize_email( $cur_user->user_email );
			}
			if ( empty( $respondent_name ) && ! empty( $cur_user->display_name ) ) {
				$respondent_name = sanitize_text_field( $cur_user->display_name );
			}
		}

		if ( empty( $respondent_name ) ) {
			$respondent_name = ( $form_type === 'survey' ) ? 'Valued Respondent' : 'Customer';
		}

		// 2. Build readable fields HTML table
		$fields_table = "<table border='1' cellpadding='10' cellspacing='0' style='border-collapse: collapse; width: 100%; max-width: 600px; border: 1px solid #e5e7eb; font-family: sans-serif; font-size: 14px;'>";
		foreach ( $data as $key => $value ) {
			if ( strpos( $key, '_confirm' ) !== false ) continue;
			$label = $key;
			if ( ! empty( $fields ) && is_array( $fields ) ) {
				foreach ( $fields as $field ) {
					if ( isset( $field['id'] ) && $field['id'] === $key ) {
						$label = ! empty( $field['label'] ) ? $field['label'] : ( ! empty( $field['title'] ) ? $field['title'] : $key );
						break;
					}
				}
			}

			$formatted = $this->stringify_value( $value );
			if ( filter_var( $formatted, FILTER_VALIDATE_URL ) ) {
				$formatted = "<a href='" . esc_url( $formatted ) . "' target='_blank' style='color: #4f46e5; font-weight: bold;'>View Attached File / Link &rarr;</a>";
			} else {
				$formatted = nl2br( esc_html( $formatted ) );
			}

			$fields_table .= "<tr>";
			$fields_table .= "<td style='background-color: #f9fafb; font-weight: bold; width: 35%; color: #374151;'>" . esc_html( $label ) . "</td>";
			$fields_table .= "<td style='color: #1f2937;'>" . $formatted . "</td>";
			$fields_table .= "</tr>";
		}
		$fields_table .= "</table>";

		// 3. Tag replacement helper
		$replace_tags = function( $template ) use ( $form_title, $entry_id, $respondent_name, $respondent_email, $fields_table, $data ) {
			$search = array(
				'{form_name}',
				'{submission_id}',
				'{response_id}',
				'{date}',
				'{name}',
				'{email}',
				'{all_fields}',
			);
			$replace = array(
				esc_html( $form_title ),
				$entry_id,
				$entry_id,
				current_time( 'F j, Y, g:i a' ),
				esc_html( $respondent_name ),
				esc_html( $respondent_email ),
				$fields_table,
			);
			$output = str_replace( $search, $replace, $template );

			// Replace any individual field tags like {f_name} or {field_123}
			foreach ( $data as $k => $v ) {
				$val_clean = $this->stringify_value( $v );
				$output = str_replace( '{' . $k . '}', esc_html( $val_clean ), $output );
			}

			return $output;
		};

		// 4. Send Admin Notification Email
		$is_admin_email_enabled = isset( $settings['emailNotification'] ) ? filter_var( $settings['emailNotification'], FILTER_VALIDATE_BOOLEAN ) : true;
		if ( $is_admin_email_enabled ) {
			$to = ! empty( $settings['emailTo'] ) ? sanitize_email( $settings['emailTo'] ) : get_option( 'admin_email' );
			
			$default_subject = ( $form_type === 'survey' ) 
				? 'New Survey Response: ' . $form_title 
				: 'New Contact Submission: ' . $form_title;
			$subject = ! empty( $settings['emailSubject'] ) ? $replace_tags( $settings['emailSubject'] ) : $default_subject;

			$site_name  = get_bloginfo( 'name' );
			$from_name  = ! empty( $settings['emailFromName'] ) ? sanitize_text_field( $settings['emailFromName'] ) : DominoForm_Global_Settings::default_from_name();
			$global_set = get_option( 'dominoform_global_settings', array() );
			$from_email = ! empty( $global_set['defaultFromEmail'] ) ? sanitize_email( $global_set['defaultFromEmail'] ) : get_option( 'admin_email' );

			$headers = array(
				'From: ' . $from_name . ' <' . $from_email . '>',
				'Content-Type: text/html; charset=UTF-8',
			);

			$reply_to = ! empty( $settings['emailReplyTo'] ) ? sanitize_email( $settings['emailReplyTo'] ) : $respondent_email;
			if ( ! empty( $reply_to ) ) {
				$headers[] = 'Reply-To: ' . $reply_to;
			}

			if ( ! empty( $settings['emailCc'] ) ) {
				$cc_list = array_map( 'sanitize_email', explode( ',', $settings['emailCc'] ) );
				foreach ( $cc_list as $cc ) {
					if ( is_email( $cc ) ) $headers[] = 'Cc: ' . $cc;
				}
			}

			if ( ! empty( $settings['emailBcc'] ) ) {
				$bcc_list = array_map( 'sanitize_email', explode( ',', $settings['emailBcc'] ) );
				foreach ( $bcc_list as $bcc ) {
					if ( is_email( $bcc ) ) $headers[] = 'Bcc: ' . $bcc;
				}
			}

			$custom_template = ! empty( $settings['emailTemplate'] ) ? $settings['emailTemplate'] : '';
			if ( ! empty( $custom_template ) ) {
				$body = "<html><body style='font-family: sans-serif; color: #333; line-height: 1.6;'>" . $replace_tags( $custom_template ) . "</body></html>";
			} else {
				$header_title = ( $form_type === 'survey' ) ? 'New Survey Response: ' : 'New Contact Submission: ';
				$body  = "<html><body style='font-family: sans-serif; color: #333;'>";
				$body .= "<div style='background-color: #f3f4f6; padding: 20px; border-radius: 8px; margin-bottom: 20px;'>";
				$body .= "<h2 style='color: #4f46e5; margin-top: 0;'>" . esc_html( $header_title . $form_title ) . "</h2>";
				$body .= "<p style='color: #6b7280; font-size: 13px;'>Submission ID: #" . $entry_id . " &bull; " . current_time( 'F j, Y, g:i a' ) . "</p>";
				if ( ! empty( $respondent_email ) ) {
					$body .= "<p style='color: #374151; font-size: 13px; margin: 4px 0;'><strong>From:</strong> " . esc_html( $respondent_name ) . " (" . esc_html( $respondent_email ) . ")</p>";
				}
				$body .= "</div>";
				$body .= $fields_table;
				if ( trim( (string) DominoForm_Global_Settings::get( 'emailFooterText', '' ) ) === '' ) {
					$body .= "<p style='margin-top: 25px; font-size: 12px; color: #9ca3af;'>Powered by DominoForm Builder &bull; <a href='" . home_url() . "' style='color: #6366f1;'>" . home_url() . "</a></p>";
				}
				$body .= "</body></html>";
			}

			list( $body, $headers ) = DominoForm_Global_Settings::prepare_email( $body, $headers );
			wp_mail( $to, $subject, $body, $headers );
		}

		// 5. Send Respondent Auto-Reply / Confirmation Email
		// Opt-in only. The builder shows auto-reply as OFF when unset, and surveys have no auto-reply
		// control at all, so defaulting to ON sent emails admins believed were disabled. It also let
		// anyone make the site email arbitrary addresses typed into a public form.
		$auto_reply_setting = isset( $settings['enableAutoReply'] ) ? filter_var( $settings['enableAutoReply'], FILTER_VALIDATE_BOOLEAN ) : false;
		if ( $auto_reply_setting && ! empty( $respondent_email ) ) {
			$default_ar_subject = ( $form_type === 'survey' )
				? 'Thank you for completing our survey: ' . $form_title
				: 'Thank you for contacting us!';
			$ar_subject = ! empty( $settings['autoReplySubject'] ) ? $replace_tags( $settings['autoReplySubject'] ) : $default_ar_subject;

			$site_name    = get_bloginfo( 'name' );
			$ar_from_name = ! empty( $settings['autoReplyFromName'] ) ? sanitize_text_field( $settings['autoReplyFromName'] ) : DominoForm_Global_Settings::default_from_name();
			$global_set   = get_option( 'dominoform_global_settings', array() );
			$from_email   = ! empty( $global_set['defaultFromEmail'] ) ? sanitize_email( $global_set['defaultFromEmail'] ) : get_option( 'admin_email' );

			$ar_headers = array(
				'From: ' . $ar_from_name . ' <' . $from_email . '>',
				'Content-Type: text/html; charset=UTF-8',
			);

			if ( ! empty( $settings['autoReplyBody'] ) ) {
				$ar_content = nl2br( $replace_tags( $settings['autoReplyBody'] ) );
			} else {
				if ( $form_type === 'survey' ) {
					$ar_content = "<p>Hi " . esc_html( $respondent_name ) . ",</p>"
						. "<p>Thank you for participating! We have successfully received your feedback for <strong>" . esc_html( $form_title ) . "</strong>.</p>"
						. "<p>Your responses have been safely recorded in our system and will help us improve our services.</p>";
				} else {
					$ar_content = "<p>Hi " . esc_html( $respondent_name ) . ",</p>"
						. "<p>Thank you for reaching out! We have successfully received your message regarding <strong>" . esc_html( $form_title ) . "</strong>.</p>"
						. "<p>Our team is reviewing your details and will get back to you shortly.</p>";
				}
			}

			$ar_html  = "<html><body style='font-family: -apple-system, BlinkMacSystemFont, Segoe UI, Roboto, sans-serif; color: #1f2937; line-height: 1.6;'>";
			$ar_html .= "<div style='max-width: 600px; margin: 20px auto; padding: 24px; border: 1px solid #e5e7eb; border-radius: 12px; background: #ffffff;'>";
			$ar_html .= "<div style='background: #f8fafc; padding: 14px 18px; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #6366f1;'>";
			$ar_html .= "<h3 style='margin: 0 0 4px 0; color: #1e1b4b; font-size: 16px;'>Submission Confirmed</h3>";
			$ar_html .= "<p style='margin: 0; color: #64748b; font-size: 12px;'>Reference ID: #" . $entry_id . " &bull; " . current_time( 'F j, Y, g:i a' ) . "</p>";
			$ar_html .= "</div>";
			$ar_html .= $ar_content;
			$ar_html .= "<hr style='border: none; border-top: 1px solid #f1f5f9; margin: 24px 0 16px 0;' />";
			$ar_html .= "<p style='font-size: 12px; color: #9ca3af; margin: 0;'>Best regards,<br><strong style='color: #4b5563;'>" . esc_html( $site_name ) . "</strong></p>";
			$ar_html .= "</div></body></html>";

			list( $ar_html, $ar_headers ) = DominoForm_Global_Settings::prepare_email( $ar_html, $ar_headers );
			wp_mail( $respondent_email, $ar_subject, $ar_html, $ar_headers );
		}

		// 6. Webhook Notification Trigger
		if ( ! empty( $settings['enableWebhook'] ) && ! empty( $settings['webhookUrl'] ) ) {
			$webhook_url = esc_url_raw( $settings['webhookUrl'] );
			$webhook_payload = array(
				'form_id'    => $form_id,
				'form_title' => $form_title,
				'form_type'  => $form_type,
				'entry_id'   => $entry_id,
				'created_at' => current_time( 'mysql' ),
				'fields'     => $data, // Previously referenced an undefined $clean_entry_data (always null).
				'ip_address' => $ip_address,
				'user_agent' => $user_agent,
			);
			wp_remote_post( $webhook_url, array(
				'timeout'     => 12,
				'redirection' => 5,
				'httpversion' => '1.1',
				'blocking'    => false,
				'headers'     => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'X-DominoForm-Event' => 'form_submission',
				),
				'body'        => wp_json_encode( $webhook_payload ),
				'data_format' => 'body',
			) );
		}
	}

	public function get_entries( $request ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'dominoform_entries';
		
		$form_id = $request->get_param( 'form_id' );
		$status  = $request->get_param( 'status' );
		$search  = $request->get_param( 'search' );
		$limit   = intval( $request->get_param( 'limit' ) );
		if ( $limit <= 0 || $limit > 500 ) $limit = 200;
		$offset  = max( 0, intval( $request->get_param( 'offset' ) ) );

		$where_clauses = array( '1=1' );
		$params = array();

		if ( ! empty( $form_id ) ) {
			$where_clauses[] = "form_id = %d";
			$params[] = intval( $form_id );
		}

		if ( ! empty( $status ) && $status !== 'all' ) {
			if ( $status === 'starred' ) {
				$where_clauses[] = "is_starred = 1";
			} else {
				$where_clauses[] = "status = %s";
				$params[] = sanitize_text_field( $status );
			}
		}

		if ( ! empty( $search ) ) {
			$where_clauses[] = "entry_data LIKE %s";
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$where_sql = implode( ' AND ', $where_clauses );
		if ( ! empty( $params ) ) {
			$sql = $wpdb->prepare( "SELECT * FROM $table_name WHERE $where_sql ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $limit, $offset ) ) );
		} else {
			$sql = $wpdb->prepare( "SELECT * FROM $table_name WHERE $where_sql ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $limit, $offset );
		}

		$results = $wpdb->get_results( $sql, ARRAY_A );
		
		foreach ( $results as &$row ) {
			$row['entry_data'] = json_decode( $row['entry_data'], true );
			$post = get_post( $row['form_id'] );
			$row['form_title'] = $post ? $post->post_title : 'Archived / Deleted Form';
			$meta = get_post_meta( $row['form_id'], '_dominoform_schema', true );
			$schema = ! empty( $meta ) ? ( is_string( $meta ) ? json_decode( $meta, true ) : $meta ) : array();
			$row['form_type'] = isset( $schema['type'] ) ? $schema['type'] : 'contact';
			$row['form_fields'] = ! empty( $schema['questions'] ) ? $schema['questions'] : ( ! empty( $schema['fields'] ) ? $schema['fields'] : array() );
			$row['status'] = ! empty( $row['status'] ) ? $row['status'] : 'unread';
			$row['is_starred'] = ! empty( $row['is_starred'] ) ? 1 : 0;
		}

		return rest_ensure_response( $results );
	}

	public function update_entry_status( $request ) {
		global $wpdb;
		$id     = intval( $request->get_param( 'id' ) );
		$status = $request->get_param( 'status' );
		$star   = $request->get_param( 'is_starred' );

		if ( ! $id ) {
			return new WP_Error( 'invalid_id', 'Invalid submission ID', array( 'status' => 400 ) );
		}

		$table_name = $wpdb->prefix . 'dominoform_entries';
		$updates = array();
		$formats = array();

		if ( $status !== null && in_array( $status, array( 'read', 'unread', 'starred', 'spam', 'archived' ), true ) ) {
			$updates['status'] = $status;
			$formats[] = '%s';
		}

		if ( $star !== null ) {
			$updates['is_starred'] = filter_var( $star, FILTER_VALIDATE_BOOLEAN ) ? 1 : 0;
			$formats[] = '%d';
		}

		if ( ! empty( $updates ) ) {
			$wpdb->update( $table_name, $updates, array( 'id' => $id ), $formats, array( '%d' ) );
		}

		$updated = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table_name WHERE id = %d", $id ), ARRAY_A );
		if ( $updated ) {
			$updated['entry_data'] = json_decode( $updated['entry_data'], true );
		}

		return rest_ensure_response( array(
			'success' => true,
			'entry'   => $updated,
		) );
	}

	public function bulk_entry_action( $request ) {
		global $wpdb;
		$ids    = $request->get_param( 'ids' );
		$action = $request->get_param( 'action' );

		if ( empty( $ids ) || ! is_array( $ids ) ) {
			return new WP_Error( 'invalid_params', 'No entry IDs provided', array( 'status' => 400 ) );
		}

		$table_name = $wpdb->prefix . 'dominoform_entries';
		$int_ids = array_map( 'intval', $ids );
		$placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );

		if ( $action === 'delete' ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM $table_name WHERE id IN ($placeholders)", $int_ids ) );
		} elseif ( in_array( $action, array( 'mark_read', 'read' ), true ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table_name SET status = 'read' WHERE id IN ($placeholders)", $int_ids ) );
		} elseif ( in_array( $action, array( 'mark_unread', 'unread' ), true ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table_name SET status = 'unread' WHERE id IN ($placeholders)", $int_ids ) );
		} elseif ( $action === 'star' ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table_name SET is_starred = 1 WHERE id IN ($placeholders)", $int_ids ) );
		} elseif ( $action === 'unstar' ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table_name SET is_starred = 0 WHERE id IN ($placeholders)", $int_ids ) );
		} elseif ( $action === 'spam' ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table_name SET status = 'spam' WHERE id IN ($placeholders)", $int_ids ) );
		} elseif ( $action === 'archive' ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table_name SET status = 'archived' WHERE id IN ($placeholders)", $int_ids ) );
		}

		return rest_ensure_response( array(
			'success' => true,
			'count'   => count( $int_ids ),
			'action'  => $action,
		) );
	}

	public function export_entries_csv( $request ) {
		global $wpdb;
		$form_id = intval( $request->get_param( 'form_id' ) );
		$table_name = $wpdb->prefix . 'dominoform_entries';

		$where = $form_id ? $wpdb->prepare( " WHERE form_id = %d", $form_id ) : "";
		$results = $wpdb->get_results( "SELECT * FROM $table_name $where ORDER BY created_at DESC", ARRAY_A );

		// Load form schemas to get human-readable field labels and option texts. For an
		// all-forms export, gather labels from every form present in the results (previously
		// only a single-form export got labels; the rest showed raw internal field IDs).
		$fields_map  = array();
		$options_map = array();
		$schema_form_ids = $form_id ? array( $form_id ) : array_unique( array_map( 'intval', wp_list_pluck( $results, 'form_id' ) ) );
		foreach ( $schema_form_ids as $schema_form_id ) {
			$meta = get_post_meta( $schema_form_id, '_dominoform_schema', true );
			$schema = is_string( $meta ) ? json_decode( $meta, true ) : $meta;
			if ( ! is_array( $schema ) ) {
				continue;
			}
			$items_list = ! empty( $schema['questions'] ) ? $schema['questions'] : ( ! empty( $schema['fields'] ) ? $schema['fields'] : array() );
			if ( is_array( $items_list ) ) {
				foreach ( $items_list as $f ) {
					$fid = isset( $f['id'] ) ? $f['id'] : ( isset( $f['name'] ) ? $f['name'] : '' );
					if ( ! $fid ) continue;
					$label = ! empty( $f['label'] ) ? $f['label'] : ( ! empty( $f['title'] ) ? $f['title'] : ( ! empty( $f['question'] ) ? $f['question'] : $fid ) );
					$fields_map[ $fid ] = $label;
					if ( ! empty( $f['options'] ) && is_array( $f['options'] ) ) {
						foreach ( $f['options'] as $opt ) {
							$oid = isset( $opt['id'] ) ? $opt['id'] : ( isset( $opt['value'] ) ? $opt['value'] : '' );
							$otext = ! empty( $opt['text'] ) ? $opt['text'] : ( ! empty( $opt['label'] ) ? $opt['label'] : $oid );
							if ( $oid ) {
								$options_map[ $fid ][ $oid ] = $otext;
							}
						}
					}
				}
			}
		}

		// Friendly labels for quiz system keys
		$friendly_system_keys = array(
			'attempt_id'       => 'Exam Attempt Number',
			'score'            => 'Score Earned',
			'max_score'        => 'Total Obtainable Marks',
			'percentage'       => 'Score Percentage',
			'is_passed'        => 'Outcome Status',
			'participant_data' => 'Candidate Details',
			'answers'          => 'Submitted Answers',
		);

		// Discover all unique field keys across entries
		$dynamic_keys = array();
		foreach ( $results as $row ) {
			$data = json_decode( $row['entry_data'], true );
			if ( is_array( $data ) ) {
				foreach ( array_keys( $data ) as $k ) {
					if ( strpos( $k, '_confirm' ) === false && ! in_array( $k, $dynamic_keys, true ) ) {
						$dynamic_keys[] = $k;
					}
				}
			}
		}

		$filename = 'dominoform-entries-' . ( $form_id ? 'form-' . $form_id . '-' : '' ) . date( 'Y-m-d' ) . '.csv';

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		$output = fopen( 'php://output', 'w' );
		// UTF-8 BOM for Excel compatibility
		fprintf( $output, chr(0xEF).chr(0xBB).chr(0xBF) );

		// CSV Header
		$headers = array( 'Submission ID', 'Form ID', 'Date Submitted', 'Status', 'Starred', 'IP Address' );
		foreach ( $dynamic_keys as $k ) {
			if ( isset( $friendly_system_keys[ $k ] ) ) {
				$headers[] = $friendly_system_keys[ $k ];
			} elseif ( isset( $fields_map[ $k ] ) ) {
				$headers[] = $fields_map[ $k ];
			} else {
				$headers[] = ucwords( str_replace( array( 'q_', 'field_', '_' ), array( 'Question ', '', ' ' ), $k ) );
			}
		}
		fputcsv( $output, $headers );

		foreach ( $results as $row ) {
			$data = json_decode( $row['entry_data'], true );
			$line = array(
				$row['id'],
				$row['form_id'],
				$row['created_at'],
				! empty( $row['status'] ) ? $row['status'] : 'unread',
				! empty( $row['is_starred'] ) ? 'Yes' : 'No',
				! empty( $row['ip_address'] ) ? $row['ip_address'] : '',
			);
			foreach ( $dynamic_keys as $k ) {
				$val = isset( $data[ $k ] ) ? $data[ $k ] : '';
				if ( $k === 'attempt_id' ) {
					$line[] = 'Attempt #' . $val;
				} elseif ( $k === 'is_passed' ) {
					$line[] = $val ? 'Passed' : 'Failed';
				} elseif ( $k === 'participant_data' && is_array( $val ) ) {
					$cand_parts = array();
					if ( ! empty( $val['name'] ) ) $cand_parts[] = 'Name: ' . $val['name'];
					if ( ! empty( $val['email'] ) ) $cand_parts[] = 'Email: ' . $val['email'];
					if ( ! empty( $val['student_id'] ) ) $cand_parts[] = 'Student ID: ' . $val['student_id'];
					$line[] = ! empty( $cand_parts ) ? implode( ', ', $cand_parts ) : 'Guest';
				} elseif ( $k === 'answers' && is_array( $val ) ) {
					$ans_parts = array();
					foreach ( $val as $qid => $qans ) {
						$q_title = isset( $fields_map[ $qid ] ) ? $fields_map[ $qid ] : $qid;
						if ( is_array( $qans ) ) {
							$resolved = array();
							foreach ( $qans as $single_ans ) {
								$resolved[] = is_scalar( $single_ans ) && isset( $options_map[ $qid ][ $single_ans ] ) ? $options_map[ $qid ][ $single_ans ] : $single_ans;
							}
							$ans_str = $this->stringify_value( $resolved );
						} else {
							$ans_str = is_scalar( $qans ) && isset( $options_map[ $qid ][ $qans ] ) ? $options_map[ $qid ][ $qans ] : $qans;
						}
						$ans_parts[] = $q_title . ": " . $this->stringify_value( $ans_str );
					}
					$line[] = implode( ' | ', $ans_parts );
				} elseif ( is_array( $val ) ) {
					$resolved = array();
					foreach ( $val as $v ) {
						$resolved[] = is_scalar( $v ) && isset( $options_map[ $k ][ $v ] ) ? $options_map[ $k ][ $v ] : $this->stringify_value( $v );
					}
					$line[] = implode( '; ', $resolved );
				} else {
					$line[] = is_scalar( $val ) && isset( $options_map[ $k ][ $val ] ) ? $options_map[ $k ][ $val ] : (string) $val;
				}
			}
			// Escape formula-like values so opening the export can't execute injected spreadsheet formulas.
			fputcsv( $output, array_map( array( $this, 'csv_safe' ), $line ) );
		}

		fclose( $output );
		exit;
	}

	public function get_poll_results( $request ) {
		$form_id = intval( $request->get_param( 'id' ) );
		if ( ! $form_id ) {
			return new WP_Error( 'invalid_id', 'Invalid Form ID', array( 'status' => 400 ) );
		}

		// This endpoint is public, so only expose tallies for published polls whose settings allow
		// results to be shown. Without this check, any contact form/survey ID could be passed and
		// every submitted value (names, emails, messages) would be returned as "ad-hoc options".
		if ( ! current_user_can( 'manage_options' ) ) {
			$post = get_post( $form_id );
			if ( ! $post || $post->post_type !== 'dominoform' || $post->post_status !== 'publish' ) {
				return new WP_Error( 'not_found', 'Poll not found', array( 'status' => 404 ) );
			}
			$schema_json = get_post_meta( $form_id, '_dominoform_schema', true );
			$schema      = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
			if ( is_string( $schema ) ) {
				$schema = json_decode( $schema, true ); // Legacy double-encoded schemas.
			}
			if ( ! is_array( $schema ) || ! isset( $schema['type'] ) || $schema['type'] !== 'poll' ) {
				return new WP_Error( 'not_found', 'Poll not found', array( 'status' => 404 ) );
			}
			$poll_settings = isset( $schema['settings'] ) && is_array( $schema['settings'] ) ? $schema['settings'] : array();
			if ( ! $this->poll_results_are_public( $poll_settings, true ) && ! $this->poll_results_are_public( $poll_settings, false ) ) {
				return new WP_Error( 'results_hidden', 'Results for this poll are not public.', array( 'status' => 403 ) );
			}
		}

		$results = $this->calculate_poll_tally( $form_id );
		return rest_ensure_response( $results );
	}

	/**
	 * Whether voters may see a poll's standings, combining the poll's own toggles with
	 * Global Settings > Polls > Results Visibility ("admin_only" hides them everywhere,
	 * "always" shows them before and after voting).
	 *
	 * @param array $poll_settings The poll schema's settings.
	 * @param bool  $after_vote    True for the post-vote screen, false for before voting.
	 */
	private function poll_results_are_public( $poll_settings, $after_vote ) {
		$visibility = DominoForm_Global_Settings::get( 'pollResultsVisibility', 'after_vote' );
		if ( $visibility === 'admin_only' ) {
			return false;
		}
		if ( $visibility === 'always' ) {
			return true;
		}
		if ( $after_vote ) {
			return ! isset( $poll_settings['showResultsAfterVote'] ) || $poll_settings['showResultsAfterVote'] !== false;
		}
		return ! empty( $poll_settings['showResultsBeforeVote'] );
	}

	public function reset_poll_votes( $request ) {
		global $wpdb;
		$form_id = intval( $request->get_param( 'id' ) );
		if ( ! $form_id ) {
			return new WP_Error( 'invalid_id', 'Invalid Poll ID', array( 'status' => 400 ) );
		}
		// Only polls: this used to delete the entries of whatever form ID it was given.
		$post = get_post( $form_id );
		$schema_json = $post ? get_post_meta( $form_id, '_dominoform_schema', true ) : '';
		$schema      = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
		if ( is_string( $schema ) ) {
			$schema = json_decode( $schema, true );
		}
		if ( ! $post || $post->post_type !== 'dominoform' || ! is_array( $schema ) || ! isset( $schema['type'] ) || $schema['type'] !== 'poll' ) {
			return new WP_Error( 'not_a_poll', 'Votes can only be reset for polls.', array( 'status' => 400 ) );
		}
		$table_name = $wpdb->prefix . 'dominoform_entries';
		$deleted = $wpdb->delete( $table_name, array( 'form_id' => $form_id ), array( '%d' ) );
		return rest_ensure_response( array(
			'success'       => true,
			'message'       => 'All votes for this poll have been permanently reset.',
			'deleted_votes' => (int) $deleted,
		) );
	}

	private function calculate_poll_tally( $form_id, $schema = null ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'dominoform_entries';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, entry_data, user_id, ip_address, created_at FROM $table_name WHERE form_id = %d ORDER BY id ASC", $form_id ), ARRAY_A );
		
		if ( ! $schema ) {
			$schema_json = get_post_meta( $form_id, '_dominoform_schema', true );
			if ( is_string( $schema_json ) ) {
				$schema = json_decode( $schema_json, true );
			} else {
				$schema = $schema_json;
			}
		}

		$total_votes = is_array( $rows ) ? count( $rows ) : 0;
		$option_counts = array();
		$unique_identifiers = array();
		$timeline = array();

		// 1. Initialize options from schema
		$fields_options_map = array();
		$primary_fid = '';
		if ( ! empty( $schema['fields'] ) && is_array( $schema['fields'] ) ) {
			foreach ( $schema['fields'] as $fieldIdx => $field ) {
				$fid = ! empty( $field['id'] ) ? $field['id'] : 'poll_q_' . $fieldIdx;
				if ( empty( $primary_fid ) ) {
					$primary_fid = $fid;
				}
				$option_counts[ $fid ] = array(
					'question_id' => $fid,
					'question'    => ! empty( $field['label'] ) ? $field['label'] : ( ! empty( $field['title'] ) ? $field['title'] : 'Question' ),
					'total'       => 0,
					'options'     => array(),
					'percentages' => array(),
					'items'       => array(),
					'other_votes' => array(),
					'winner'      => null
				);
				$fields_options_map[ $fid ] = array();

				if ( ! empty( $field['options'] ) ) {
					$opts = is_array( $field['options'] ) ? $field['options'] : array_map( 'trim', explode( ',', $field['options'] ) );
					foreach ( $opts as $optIdx => $opt ) {
						$opt_id = is_array( $opt ) && ! empty( $opt['id'] ) ? (string) $opt['id'] : 'opt_' . substr( md5( $fid . '_' . $optIdx . '_' . ( is_array($opt) ? (isset($opt['label']) ? $opt['label'] : '') : $opt ) ), 0, 8 );
						$opt_label = is_array( $opt ) && isset( $opt['label'] ) ? (string) $opt['label'] : (is_string( $opt ) ? $opt : (string) $opt);
						$opt_image = is_array( $opt ) && isset( $opt['image'] ) ? (string) $opt['image'] : ( is_array( $opt ) && isset( $opt['image_url'] ) ? (string) $opt['image_url'] : '' );
						$opt_desc  = is_array( $opt ) && isset( $opt['description'] ) ? (string) $opt['description'] : '';
						$opt_icon  = is_array( $opt ) && isset( $opt['icon'] ) ? (string) $opt['icon'] : '';

						$item_def = array(
							'id'          => $opt_id,
							'label'       => $opt_label,
							'description' => $opt_desc,
							'image'       => $opt_image,
							'icon'        => $opt_icon,
							'votes'       => 0,
							'percentage'  => 0,
							'is_winner'   => false,
						);

						$fields_options_map[ $fid ][ $opt_id ] = $item_def;
						// Dual mapping by label as well for backward compatibility
						$fields_options_map[ $fid ]['__lbl__' . $opt_label] = $opt_id;

						$option_counts[ $fid ]['options'][ $opt_label ] = 0;
					}
				}
			}
		}

		// 2. Scan voter rows and aggregate
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				// Unique voters tracking
				if ( ! empty( $row['user_id'] ) && intval( $row['user_id'] ) > 0 ) {
					$unique_identifiers[ 'u_' . $row['user_id'] ] = true;
				} elseif ( ! empty( $row['ip_address'] ) ) {
					$unique_identifiers[ 'ip_' . $row['ip_address'] ] = true;
				} else {
					$unique_identifiers[ 'row_' . $row['id'] ] = true;
				}

				// Timeline grouping by day
				$day_key = ! empty( $row['created_at'] ) ? substr( $row['created_at'], 0, 10 ) : current_time( 'Y-m-d' );
				if ( ! isset( $timeline[ $day_key ] ) ) {
					$timeline[ $day_key ] = 0;
				}
				$timeline[ $day_key ]++;

				$entry_data = json_decode( $row['entry_data'], true );
				if ( ! is_array( $entry_data ) ) continue;

				$tallied_fields = array();
				foreach ( $entry_data as $field_id => $val ) {
					// Ignore metadata keys like _voter_email, _honeypot
					if ( strpos( $field_id, '_' ) === 0 && $field_id !== '__other__' ) continue;

					// Alias unknown field to primary question if schema has a matching primary question
					if ( ! empty( $primary_fid ) && ! isset( $option_counts[ $field_id ] ) && isset( $option_counts[ $primary_fid ] ) ) {
						$field_id = $primary_fid;
					}

					// Prevent counting the same question twice if aliased
					if ( isset( $tallied_fields[ $field_id ] ) ) {
						continue;
					}
					$tallied_fields[ $field_id ] = true;

					if ( ! isset( $option_counts[ $field_id ] ) ) {
						$option_counts[ $field_id ] = array(
							'question_id' => $field_id,
							'question'    => 'Poll Question',
							'total'       => 0,
							'options'     => array(),
							'percentages' => array(),
							'items'       => array(),
							'other_votes' => array(),
							'winner'      => null
						);
						$fields_options_map[ $field_id ] = array();
					}

					$values = is_array( $val ) ? $val : array( $val );
					foreach ( $values as $v ) {
						$v_str = trim( (string) $v );
						if ( empty( $v_str ) ) continue;

						$is_other = ( strpos( $v_str, '__other__:' ) === 0 );
						if ( $is_other ) {
							$custom_text = substr( $v_str, 10 );
							$other_label = 'Other: ' . ( ! empty( $custom_text ) ? $custom_text : '(unspecified)' );
							if ( ! isset( $option_counts[ $field_id ]['options'][ $other_label ] ) ) {
								$option_counts[ $field_id ]['options'][ $other_label ] = 0;
							}
							$option_counts[ $field_id ]['options'][ $other_label ]++;
							$option_counts[ $field_id ]['total']++;
							$option_counts[ $field_id ]['other_votes'][] = $custom_text;
							continue;
						}

						// Check if value matches an option ID directly
						if ( isset( $fields_options_map[ $field_id ][ $v_str ] ) ) {
							$fields_options_map[ $field_id ][ $v_str ]['votes']++;
							$lbl = $fields_options_map[ $field_id ][ $v_str ]['label'];
							if ( ! isset( $option_counts[ $field_id ]['options'][ $lbl ] ) ) {
								$option_counts[ $field_id ]['options'][ $lbl ] = 0;
							}
							$option_counts[ $field_id ]['options'][ $lbl ]++;
							$option_counts[ $field_id ]['total']++;
						} elseif ( isset( $fields_options_map[ $field_id ][ '__lbl__' . $v_str ] ) ) {
							// Value matched label string
							$matched_id = $fields_options_map[ $field_id ][ '__lbl__' . $v_str ];
							$fields_options_map[ $field_id ][ $matched_id ]['votes']++;
							if ( ! isset( $option_counts[ $field_id ]['options'][ $v_str ] ) ) {
								$option_counts[ $field_id ]['options'][ $v_str ] = 0;
							}
							$option_counts[ $field_id ]['options'][ $v_str ]++;
							$option_counts[ $field_id ]['total']++;
						} else {
							// Ad-hoc option (e.g. legacy options)
							if ( ! isset( $option_counts[ $field_id ]['options'][ $v_str ] ) ) {
								$option_counts[ $field_id ]['options'][ $v_str ] = 0;
							}
							$option_counts[ $field_id ]['options'][ $v_str ]++;
							$option_counts[ $field_id ]['total']++;
						}
					}
				}
			}
		}

		// 3. Calculate percentages, winners, and assemble items array
		$global_winner = null;
		$highest_global_votes = -1;

		foreach ( $option_counts as $field_id => &$f_data ) {
			$tot = $f_data['total'];
			$f_data['percentages'] = array();
			$f_data['items'] = array();

			$max_field_votes = 0;
			$field_winner_key = null;

			// Populate items from defined options
			if ( isset( $fields_options_map[ $field_id ] ) ) {
				foreach ( $fields_options_map[ $field_id ] as $opt_key => $item ) {
					if ( strpos( $opt_key, '__lbl__' ) === 0 ) continue; // skip label pointer
					$pct = $tot > 0 ? round( ( $item['votes'] / $tot ) * 100, 1 ) : 0;
					$item['percentage'] = $pct;
					if ( $item['votes'] > $max_field_votes ) {
						$max_field_votes = $item['votes'];
						$field_winner_key = $item['id'];
					}
					$f_data['items'][] = $item;
				}
			}

			// Calculate percentages for options map
			foreach ( $f_data['options'] as $opt_lbl => $cnt ) {
				$f_data['percentages'][ $opt_lbl ] = $tot > 0 ? round( ( $cnt / $tot ) * 100, 1 ) : 0;
				if ( $cnt > $max_field_votes && empty( $f_data['items'] ) ) {
					$max_field_votes = $cnt;
					$field_winner_key = $opt_lbl;
				}
			}

			// Tag winner item
			if ( $max_field_votes > 0 ) {
				foreach ( $f_data['items'] as &$it ) {
					if ( $it['votes'] === $max_field_votes ) {
						$it['is_winner'] = true;
						$f_data['winner'] = $it;
						if ( $it['votes'] > $highest_global_votes ) {
							$highest_global_votes = $it['votes'];
							$global_winner = $it;
						}
					}
				}
			}
		}

		// Format timeline array for Recharts
		$timeline_chart = array();
		ksort( $timeline );
		foreach ( $timeline as $date_str => $vote_count ) {
			$timeline_chart[] = array(
				'date'  => $date_str,
				'votes' => $vote_count,
			);
		}

		return array(
			'total_submissions' => $total_votes,
			'unique_voters'     => count( $unique_identifiers ),
			'winner'            => $global_winner,
			'tally'             => $option_counts,
			'timeline'          => $timeline_chart,
		);
	}

	public function get_survey_analytics( $request ) {
		$form_id = intval( $request->get_param( 'id' ) );
		if ( ! $form_id ) {
			return new WP_Error( 'invalid_id', 'Invalid Survey ID', array( 'status' => 400 ) );
		}
		$analytics = $this->calculate_survey_analytics( $form_id );
		return rest_ensure_response( $analytics );
	}

	private function calculate_survey_analytics( $form_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'dominoform_entries';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, entry_data, user_id, ip_address, created_at FROM $table_name WHERE form_id = %d ORDER BY id ASC", $form_id ), ARRAY_A );

		$schema_json = get_post_meta( $form_id, '_dominoform_schema', true );
		$schema = is_string( $schema_json ) ? json_decode( $schema_json, true ) : $schema_json;
		if ( ! is_array( $schema ) ) $schema = array();

		$total_responses = is_array( $rows ) ? count( $rows ) : 0;
		$timeline = array();
		$question_analytics = array();

		$fields = isset( $schema['fields'] ) && is_array( $schema['fields'] ) ? $schema['fields'] : array();

		// Initialize question analytics
		foreach ( $fields as $f ) {
			$fid = isset( $f['id'] ) ? $f['id'] : '';
			if ( empty( $fid ) ) continue;

			// Skip layout blocks
			if ( ! isset( $f['type'] ) || in_array( $f['type'], array( 'heading', 'description', 'divider', 'html', 'page_break' ), true ) ) {
				continue;
			}

			$question_analytics[ $fid ] = array(
				'id'       => $fid,
				'type'     => $f['type'],
				'label'    => ! empty( $f['label'] ) ? $f['label'] : 'Question',
				'total'    => 0,
				'data'     => array(),
			);

			if ( $f['type'] === 'nps' ) {
				$question_analytics[ $fid ]['nps'] = array(
					'promoters'  => 0,
					'passives'   => 0,
					'detractors' => 0,
					'score'      => 0,
					'counts'     => array_fill( 0, 11, 0 ),
				);
			} elseif ( in_array( $f['type'], array( 'rating', 'star', 'scale', 'number', 'slider' ), true ) ) {
				$question_analytics[ $fid ]['numeric'] = array(
					'sum'   => 0,
					'count' => 0,
					'avg'   => 0,
					'min'   => null,
					'max'   => null,
					'counts'=> array(),
				);
			} elseif ( in_array( $f['type'], array( 'radio', 'select', 'dropdown', 'checkbox', 'yes_no', 'image_choice', 'ranking', 'image_picker' ), true ) ) {
				$opts = isset( $f['options'] ) ? ( is_array( $f['options'] ) ? $f['options'] : array_map( 'trim', explode( ',', $f['options'] ) ) ) : array();
				$question_analytics[ $fid ]['choices'] = array();
				foreach ( $opts as $opt ) {
					$lbl = is_array( $opt ) ? ( isset( $opt['label'] ) ? $opt['label'] : ( isset( $opt['text'] ) ? $opt['text'] : ( isset( $opt['id'] ) ? $opt['id'] : '' ) ) ) : (string) $opt;
					if ( ! empty( $lbl ) ) {
						$question_analytics[ $fid ]['choices'][ $lbl ] = 0;
					}
				}
			} elseif ( in_array( $f['type'], array( 'matrix_single', 'matrix_multiple' ), true ) ) {
				$question_analytics[ $fid ]['matrix'] = array(
					'rows'    => isset( $f['rows'] ) ? ( is_array( $f['rows'] ) ? $f['rows'] : array_map( 'trim', explode( "\n", $f['rows'] ) ) ) : array(),
					'columns' => isset( $f['columns'] ) ? ( is_array( $f['columns'] ) ? $f['columns'] : array_map( 'trim', explode( ',', $f['columns'] ) ) ) : array(),
					'counts'  => array(),
				);
			} elseif ( in_array( $f['type'], array( 'text', 'textarea' ), true ) ) {
				$question_analytics[ $fid ]['text_responses'] = array();
			}
		}

		// Process response rows
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$day_key = ! empty( $row['created_at'] ) ? substr( $row['created_at'], 0, 10 ) : current_time( 'Y-m-d' );
				if ( ! isset( $timeline[ $day_key ] ) ) $timeline[ $day_key ] = 0;
				$timeline[ $day_key ]++;

				$data = json_decode( $row['entry_data'], true );
				if ( ! is_array( $data ) ) continue;

				foreach ( $data as $key => $val ) {
					if ( ! isset( $question_analytics[ $key ] ) ) continue;
					$q = &$question_analytics[ $key ];
					$q['total']++;

					// NPS calculation
					if ( $q['type'] === 'nps' ) {
						$num = intval( $val );
						if ( $num >= 0 && $num <= 10 ) {
							$q['nps']['counts'][ $num ]++;
							if ( $num >= 9 ) $q['nps']['promoters']++;
							elseif ( $num >= 7 ) $q['nps']['passives']++;
							else $q['nps']['detractors']++;
						}
					} elseif ( isset( $q['numeric'] ) && is_numeric( $val ) ) {
						$num = floatval( $val );
						$q['numeric']['sum'] += $num;
						$q['numeric']['count']++;
						if ( $q['numeric']['min'] === null || $num < $q['numeric']['min'] ) $q['numeric']['min'] = $num;
						if ( $q['numeric']['max'] === null || $num > $q['numeric']['max'] ) $q['numeric']['max'] = $num;
						$val_key = (string) $val;
						if ( ! isset( $q['numeric']['counts'][ $val_key ] ) ) $q['numeric']['counts'][ $val_key ] = 0;
						$q['numeric']['counts'][ $val_key ]++;
					} elseif ( isset( $q['choices'] ) ) {
						$vals = is_array( $val ) ? $val : array( $val );
						foreach ( $vals as $v ) {
							$v_str = (string) $v;
							if ( isset( $q['choices'][ $v_str ] ) ) {
								$q['choices'][ $v_str ]++;
							} else {
								$matched = false;
								foreach ( $q['choices'] as $ckey => $cval ) {
									if ( strcasecmp( $ckey, $v_str ) === 0 ) {
										$q['choices'][ $ckey ]++;
										$matched = true;
										break;
									}
								}
								if ( ! $matched && ! empty( $v_str ) ) {
									$q['choices'][ $v_str ] = 1;
								}
							}
						}
					} elseif ( isset( $q['matrix'] ) && is_array( $val ) ) {
						foreach ( $val as $r => $c ) {
							$c_vals = is_array( $c ) ? $c : array( $c );
							foreach ( $c_vals as $col_choice ) {
								$coord = $r . ':::' . $col_choice;
								if ( ! isset( $q['matrix']['counts'][ $coord ] ) ) $q['matrix']['counts'][ $coord ] = 0;
								$q['matrix']['counts'][ $coord ]++;
							}
						}
					} elseif ( isset( $q['text_responses'] ) && is_string( $val ) && ! empty( trim( $val ) ) ) {
						if ( count( $q['text_responses'] ) < 50 ) {
							$q['text_responses'][] = array(
								'id'   => $row['id'],
								'date' => $row['created_at'],
								'text' => trim( $val ),
							);
						}
					}
				}
			}
		}

		// Final calculations (NPS percentages and numeric averages)
		$overall_nps = null;
		foreach ( $question_analytics as &$qa ) {
			if ( $qa['type'] === 'nps' && $qa['total'] > 0 ) {
				$tot = $qa['total'];
				$prom_pct = ( $qa['nps']['promoters'] / $tot ) * 100;
				$detr_pct = ( $qa['nps']['detractors'] / $tot ) * 100;
				$qa['nps']['score'] = round( $prom_pct - $detr_pct, 1 );
				$qa['nps']['promoter_pct'] = round( $prom_pct, 1 );
				$qa['nps']['passive_pct'] = round( ( $qa['nps']['passives'] / $tot ) * 100, 1 );
				$qa['nps']['detractor_pct'] = round( $detr_pct, 1 );
				if ( $overall_nps === null ) $overall_nps = $qa['nps']['score'];
			} elseif ( isset( $qa['numeric'] ) && $qa['numeric']['count'] > 0 ) {
				$qa['numeric']['avg'] = round( $qa['numeric']['sum'] / $qa['numeric']['count'], 2 );
			}
		}

		ksort( $timeline );
		$timeline_chart = array();
		foreach ( $timeline as $d => $c ) {
			$timeline_chart[] = array( 'date' => $d, 'count' => $c );
		}

		return array(
			'total_responses' => $total_responses,
			'nps_score'       => $overall_nps,
			'timeline'        => $timeline_chart,
			'questions'       => $question_analytics,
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
