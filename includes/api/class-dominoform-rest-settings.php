<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Rest_Settings {

	public function init() {
		$namespace = 'dominoform/v1';

		register_rest_route( $namespace, '/settings', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_settings' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/settings', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'save_settings' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/settings/flush-rewrites', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'flush_rewrites' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/settings/test-email', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'send_test_email' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );

		register_rest_route( $namespace, '/settings/system-info', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_system_info' ),
			'permission_callback' => array( $this, 'admin_permission' ),
		) );
	}

	public function admin_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Default settings structure ensuring clean fallback values
	 */
	public static function get_defaults() {
		return array(
			// General & Brand
			'defaultFromName'            => get_bloginfo( 'name' ),
			'defaultFromEmail'           => get_option( 'admin_email' ),
			'adminEmail'                 => get_option( 'admin_email' ),
			'brandColor'                 => '#8b5cf6',
			'enableFrontendCSS'          => true,

			// Forms & Entries
			'enableHoneypot'             => true,
			'maxUploadSizeMB'            => 10,
			'allowedFileTypes'           => 'pdf, doc, docx, xlsx, png, jpg, jpeg, zip',
			'enableIpLogging'            => true,
			'dataRetentionDays'          => 0, // 0 = indefinite

			// Surveys
			'surveySlug'                 => 'survey',
			'surveyDefaultTheme'         => 'light',
			'surveyProgressBar'          => 'percentage',
			'surveyAutoAdvance'          => true,

			// Polls
			'pollSlug'                   => 'poll',
			'pollVoteRestriction'        => 'ip_and_cookie', // 'ip_and_cookie' | 'cookie_only' | 'ip_only' | 'logged_in'
			'pollResultsVisibility'      => 'after_vote',    // 'always' | 'after_vote' | 'admin_only'
			'pollAnimation'              => true,

			// Quizzes & Exams
			'quizSlug'                   => 'quiz',
			'quizDefaultPassingScore'    => 60,
			'quizDefaultDuration'        => 30,
			'quizAntiCheatDefault'       => true,
			'quizNegativeDefault'        => false,
			'quizShuffleOptionsDefault'  => true,
			'quizCertificateEnabled'     => false,

			// Security & Anti-Spam
			'spamProtectionType'         => 'honeypot', // 'none' | 'honeypot' | 'recaptcha_v2' | 'recaptcha_v3' | 'turnstile'
			'recaptchaSiteKey'           => '',
			'recaptchaSecretKey'         => '',
			'turnstileSiteKey'           => '',
			'turnstileSecretKey'         => '',
			'blockedDomains'             => '',
			'blockedIps'                 => '',

			// Email Delivery & Notifications
			'emailTemplateStyle'         => 'modern_card', // 'modern_card' | 'plain_text'
			'emailFooterText'            => 'Sent automatically via DominoForm Form & Quiz Builder',
			'emailLogoUrl'               => '',
		);
	}

	public function get_settings() {
		$saved    = get_option( 'dominoform_global_settings', array() );
		$defaults = self::get_defaults();
		$merged   = wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
		return rest_ensure_response( $merged );
	}

	public function save_settings( $request ) {
		$settings = $request->get_param( 'settings' );
		if ( ! is_array( $settings ) ) {
			return new WP_Error( 'invalid_data', 'Settings must be provided as an array/object.', array( 'status' => 400 ) );
		}

		$old_settings = get_option( 'dominoform_global_settings', array() );
		if ( ! is_array( $old_settings ) ) {
			$old_settings = array();
		}

		// Sanitize slugs
		if ( isset( $settings['surveySlug'] ) ) {
			$settings['surveySlug'] = sanitize_title( $settings['surveySlug'] );
			if ( empty( $settings['surveySlug'] ) ) $settings['surveySlug'] = 'survey';
		}
		if ( isset( $settings['pollSlug'] ) ) {
			$settings['pollSlug'] = sanitize_title( $settings['pollSlug'] );
			if ( empty( $settings['pollSlug'] ) ) $settings['pollSlug'] = 'poll';
		}
		if ( isset( $settings['quizSlug'] ) ) {
			$settings['quizSlug'] = sanitize_title( $settings['quizSlug'] );
			if ( empty( $settings['quizSlug'] ) ) $settings['quizSlug'] = 'quiz';
		}

		// Sanitize emails
		if ( ! empty( $settings['defaultFromEmail'] ) ) {
			$settings['defaultFromEmail'] = sanitize_email( $settings['defaultFromEmail'] );
		}
		if ( ! empty( $settings['adminEmail'] ) ) {
			$settings['adminEmail'] = sanitize_email( $settings['adminEmail'] );
		}

		// Numeric sanitization
		if ( isset( $settings['maxUploadSizeMB'] ) ) {
			$settings['maxUploadSizeMB'] = max( 1, intval( $settings['maxUploadSizeMB'] ) );
		}
		if ( isset( $settings['dataRetentionDays'] ) ) {
			$settings['dataRetentionDays'] = max( 0, intval( $settings['dataRetentionDays'] ) );
		}
		if ( isset( $settings['quizDefaultPassingScore'] ) ) {
			$settings['quizDefaultPassingScore'] = min( 100, max( 1, intval( $settings['quizDefaultPassingScore'] ) ) );
		}
		if ( isset( $settings['quizDefaultDuration'] ) ) {
			$settings['quizDefaultDuration'] = max( 1, intval( $settings['quizDefaultDuration'] ) );
		}

		// Merge with defaults
		$defaults = self::get_defaults();
		$final_settings = wp_parse_args( $settings, $defaults );

		update_option( 'dominoform_global_settings', $final_settings );

		// Check if any slug changed and flush rewrite rules automatically
		$old_survey = isset( $old_settings['surveySlug'] ) ? sanitize_title( $old_settings['surveySlug'] ) : 'survey';
		$new_survey = $final_settings['surveySlug'];
		$old_poll   = isset( $old_settings['pollSlug'] ) ? sanitize_title( $old_settings['pollSlug'] ) : 'poll';
		$new_poll   = $final_settings['pollSlug'];
		$old_quiz   = isset( $old_settings['quizSlug'] ) ? sanitize_title( $old_settings['quizSlug'] ) : 'quiz';
		$new_quiz   = $final_settings['quizSlug'];

		$flushed = false;
		if ( $old_survey !== $new_survey || $old_poll !== $new_poll || $old_quiz !== $new_quiz ) {
			flush_rewrite_rules();
			$flushed = true;
		}

		return rest_ensure_response( array(
			'success'        => true,
			'flushed_routes' => $flushed,
			'settings'       => $final_settings,
			'message'        => 'Global settings saved successfully.',
		) );
	}

	public function flush_rewrites() {
		flush_rewrite_rules();
		return rest_ensure_response( array(
			'success' => true,
			'message' => 'WordPress rewrite rules and permalinks flushed successfully.',
		) );
	}

	public function send_test_email( $request ) {
		$target_email = sanitize_email( $request->get_param( 'email' ) );
		if ( empty( $target_email ) ) {
			$target_email = get_option( 'admin_email' );
		}

		$settings   = get_option( 'dominoform_global_settings', self::get_defaults() );
		$site_name  = get_bloginfo( 'name' );
		$from_name  = ! empty( $settings['defaultFromName'] ) ? $settings['defaultFromName'] : $site_name;
		$from_email = ! empty( $settings['defaultFromEmail'] ) ? $settings['defaultFromEmail'] : get_option( 'admin_email' );

		$headers = array(
			'From: ' . $from_name . ' <' . $from_email . '>',
			'Content-Type: text/html; charset=UTF-8',
		);

		$subject = 'DominoForm Email Delivery Test - ' . current_time( 'Y-m-d H:i:s' );
		$body    = '
		<!DOCTYPE html>
		<html>
		<head>
			<meta charset="UTF-8">
			<title>DominoForm Test Email</title>
		</head>
		<body style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; background: #f8fafc; padding: 40px 20px; color: #1e293b;">
			<div style="max-width: 560px; margin: 0 auto; background: #ffffff; border-radius: 16px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);">
				<div style="background: linear-gradient(135deg, #6366f1 0%, #8b5cf6 100%); padding: 32px 24px; text-align: center; color: #ffffff;">
					<h1 style="margin: 0; font-size: 22px; font-weight: 700; letter-spacing: -0.5px;">DominoForm Email Test</h1>
					<p style="margin: 8px 0 0; opacity: 0.9; font-size: 14px;">Notification Delivery Verification</p>
				</div>
				<div style="padding: 28px 24px;">
					<p style="margin: 0 0 16px; font-size: 15px; line-height: 1.6;">
						Hello <strong>' . esc_html( wp_get_current_user()->display_name ) . '</strong>,
					</p>
					<p style="margin: 0 0 20px; font-size: 14px; line-height: 1.6; color: #475569;">
						This is a test message from your <strong>DominoForm Global Settings</strong> panel. If you are reading this, your WordPress email delivery system (<code style="background: #f1f5f9; padding: 2px 6px; border-radius: 4px;">wp_mail</code>) is configured and dispatching properly!
					</p>
					<div style="background: #f8fafc; border-radius: 12px; padding: 16px; margin-bottom: 24px; border: 1px solid #e2e8f0;">
						<table style="width: 100%; font-size: 13px; border-collapse: collapse;">
							<tr>
								<td style="padding: 6px 0; color: #64748b; font-weight: 600;">Sender Name:</td>
								<td style="padding: 6px 0; color: #0f172a; text-align: right;">' . esc_html( $from_name ) . '</td>
							</tr>
							<tr>
								<td style="padding: 6px 0; color: #64748b; font-weight: 600;">Sender Email:</td>
								<td style="padding: 6px 0; color: #0f172a; text-align: right;">' . esc_html( $from_email ) . '</td>
							</tr>
							<tr>
								<td style="padding: 6px 0; color: #64748b; font-weight: 600;">Recipient:</td>
								<td style="padding: 6px 0; color: #0f172a; text-align: right;">' . esc_html( $target_email ) . '</td>
							</tr>
							<tr>
								<td style="padding: 6px 0; color: #64748b; font-weight: 600;">Dispatched At:</td>
								<td style="padding: 6px 0; color: #0f172a; text-align: right;">' . current_time( 'mysql' ) . '</td>
							</tr>
						</table>
					</div>
					<div style="text-align: center;">
						<a href="' . esc_url( admin_url( 'admin.php?page=dominoform_settings' ) ) . '" style="display: inline-block; background: #8b5cf6; color: #ffffff; text-decoration: none; padding: 12px 24px; border-radius: 10px; font-weight: 600; font-size: 14px;">Open Global Settings</a>
					</div>
				</div>
				<div style="background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 16px 24px; text-align: center; font-size: 12px; color: #94a3b8;">
					' . esc_html( ! empty( $settings['emailFooterText'] ) ? $settings['emailFooterText'] : 'Sent automatically via DominoForm Form & Quiz Builder' ) . '
				</div>
			</div>
		</body>
		</html>
		';

		$sent = wp_mail( $target_email, $subject, $body, $headers );

		if ( ! $sent ) {
			return new WP_Error( 'mail_failed', 'wp_mail() was unable to send the email. Please check your WordPress SMTP or mail server configuration.', array( 'status' => 500 ) );
		}

		return rest_ensure_response( array(
			'success' => true,
			'message' => sprintf( 'Test email successfully dispatched to %s.', $target_email ),
		) );
	}

	public function get_system_info() {
		global $wpdb;

		$entries_table  = $wpdb->prefix . 'dominoform_entries';
		$questions_tbl  = $wpdb->prefix . 'dominoform_questions';
		$attempts_tbl   = $wpdb->prefix . 'dominoform_quiz_attempts';

		// Count database items safely
		$forms_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'dominoform' AND post_status IN ('publish', 'draft')" );

		$entries_count = 0;
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$entries_table}'" ) === $entries_table ) {
			$entries_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$entries_table}" );
		}

		$questions_count = 0;
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$questions_tbl}'" ) === $questions_tbl ) {
			$questions_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$questions_tbl}" );
		}

		$attempts_count = 0;
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$attempts_tbl}'" ) === $attempts_tbl ) {
			$attempts_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$attempts_tbl}" );
		}

		$info = array(
			'wp_version'         => get_bloginfo( 'version' ),
			'php_version'        => phpversion(),
			'mysql_version'      => $wpdb->db_version(),
			'server_software'    => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( $_SERVER['SERVER_SOFTWARE'] ) : 'Unknown',
			'memory_limit'       => WP_MEMORY_LIMIT,
			'max_execution_time' => ini_get( 'max_execution_time' ) . 's',
			'upload_max_size'    => size_format( wp_max_upload_size() ),
			'site_url'           => home_url(),
			'rest_url'           => rest_url(),
			'counts'             => array(
				'forms'         => $forms_count,
				'submissions'   => $entries_count,
				'questions'     => $questions_count,
				'quiz_attempts' => $attempts_count,
			),
		);

		return rest_ensure_response( $info );
	}
}
