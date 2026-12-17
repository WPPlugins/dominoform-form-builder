<?php
/**
 * Course Completion Certificates for DominoForm quizzes and exams.
 *
 * When a quiz has "Enable Course Completion Certificate" switched on, a candidate who passes
 * (after any manual grading) gets a certificate: a PDF attached to an email, and a page that
 * shows it in the browser and can be printed or saved as PDF. The page also works for names
 * and titles in scripts the PDF fonts can't draw, such as Bangla.
 *
 * @package DominoForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Certificate {

	const QUERY_VAR = 'dominoform_certificate';

	/**
	 * Registers the public certificate page.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ) );
	}

	/**
	 * Reads a quiz's settings from its schema.
	 *
	 * @param int $quiz_id Quiz post ID.
	 * @return array
	 */
	private static function quiz_settings( $quiz_id ) {
		$schema = json_decode( (string) get_post_meta( $quiz_id, '_dominoform_schema', true ), true );
		if ( ! is_array( $schema ) ) {
			return array();
		}
		if ( isset( $schema['quiz_settings'] ) && is_array( $schema['quiz_settings'] ) ) {
			return $schema['quiz_settings'];
		}
		return ( isset( $schema['settings'] ) && is_array( $schema['settings'] ) ) ? $schema['settings'] : array();
	}

	/**
	 * Loads an attempt row.
	 *
	 * @param int $attempt_id Attempt ID.
	 * @return array|null
	 */
	private static function get_attempt( $attempt_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'dominoform_quiz_attempts';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $attempt_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Whether the quiz has certificates switched on (a Pro feature).
	 *
	 * @param array $settings Quiz settings.
	 * @return bool
	 */
	public static function is_enabled( $settings ) {
		$on = ! empty( $settings['enableCertificate'] ) || ! empty( $settings['enable_certificate'] );
		return $on && class_exists( 'DominoForm_License' ) && DominoForm_License::is_pro();
	}

	/**
	 * Whether an attempt has earned a certificate: passed and fully graded.
	 *
	 * @param array $row      Attempt row.
	 * @param array $settings Quiz settings.
	 * @return bool
	 */
	public static function is_eligible( $row, $settings ) {
		if ( ! $row || ! self::is_enabled( $settings ) ) {
			return false;
		}
		$passed = ! empty( $row['is_passed'] ) && $row['is_passed'] !== '0';
		$graded = in_array( $row['status'], array( 'graded', 'submitted', 'auto_submitted' ), true );
		return $passed && $graded;
	}

	/**
	 * Secret key in the certificate link, tied to the attempt's private token.
	 *
	 * @param array $row Attempt row.
	 * @return string
	 */
	private static function key_for( $row ) {
		return substr( hash_hmac( 'sha256', 'certificate|' . $row['id'] . '|' . $row['attempt_token'], wp_salt( 'auth' ) ), 0, 24 );
	}

	/**
	 * Public link to the certificate page.
	 *
	 * @param array  $row    Attempt row.
	 * @param string $format '' for the page, 'pdf' for the PDF download.
	 * @return string
	 */
	public static function get_url( $row, $format = '' ) {
		$args = array(
			self::QUERY_VAR => intval( $row['id'] ),
			'key'           => self::key_for( $row ),
		);
		if ( $format === 'pdf' ) {
			$args['format'] = 'pdf';
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Link to the certificate page when the attempt has earned one, otherwise ''.
	 *
	 * @param array $row Attempt row.
	 * @return string
	 */
	public static function get_url_if_eligible( $row ) {
		if ( ! $row || empty( $row['quiz_id'] ) ) {
			return '';
		}
		return self::is_eligible( $row, self::quiz_settings( intval( $row['quiz_id'] ) ) ) ? self::get_url( $row ) : '';
	}

	/**
	 * Certificate number, e.g. DF-871-0007-3A9C.
	 *
	 * @param array $row Attempt row.
	 * @return string
	 */
	private static function certificate_id( $row ) {
		return sprintf( 'DF-%d-%04d-%s', intval( $row['quiz_id'] ), intval( $row['id'] ), strtoupper( substr( self::key_for( $row ), 0, 4 ) ) );
	}

	/**
	 * Everything printed on a certificate.
	 *
	 * @param array $row      Attempt row.
	 * @param array $settings Quiz settings.
	 * @return array
	 */
	public static function get_data( $row, $settings ) {
		$participant = json_decode( (string) $row['participant_data'], true );
		if ( ! is_array( $participant ) ) {
			$participant = array();
		}
		$name = ! empty( $participant['name'] ) ? $participant['name'] : '';
		if ( $name === '' && ! empty( $row['user_id'] ) ) {
			$user = get_userdata( $row['user_id'] );
			$name = $user ? $user->display_name : '';
		}
		$email = ! empty( $participant['email'] ) ? $participant['email'] : '';
		if ( $email === '' && ! empty( $row['user_id'] ) ) {
			$user  = get_userdata( $row['user_id'] );
			$email = $user ? $user->user_email : '';
		}

		$quiz_title = get_the_title( intval( $row['quiz_id'] ) );
		$issuer     = ! empty( $settings['institutionName'] ) ? $settings['institutionName'] : ( ! empty( $settings['institution_name'] ) ? $settings['institution_name'] : get_bloginfo( 'name' ) );
		$color      = ! empty( $settings['themeColor'] ) ? $settings['themeColor'] : '#5b21b6';
		if ( ! preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ) {
			$color = '#5b21b6';
		}

		$earned = round( floatval( $row['earned_points'] ), 2 );
		$max    = round( floatval( $row['max_points'] ), 2 );
		$pct    = round( floatval( $row['percentage'] ), 2 );
		$when   = ! empty( $row['submitted_at'] ) ? strtotime( $row['submitted_at'] ) : current_time( 'timestamp' );

		return array(
			'name'           => sanitize_text_field( $name !== '' ? $name : 'Candidate' ),
			'email'          => sanitize_email( $email ),
			'quiz_title'     => sanitize_text_field( $quiz_title !== '' ? $quiz_title : 'Quiz #' . intval( $row['quiz_id'] ) ),
			'issuer'         => sanitize_text_field( $issuer ),
			'date'           => date_i18n( 'F j, Y', $when ),
			'certificate_id' => self::certificate_id( $row ),
			'percentage'     => $pct,
			'earned'         => $earned,
			'max'            => $max,
			'score_line'     => sprintf( 'with a score of %s%% (%s of %s marks)', $pct, $earned, $max ),
			'color'          => $color,
			'logo'           => ! empty( $settings['institutionLogo'] ) ? esc_url_raw( $settings['institutionLogo'] ) : '',
		);
	}

	/**
	 * Issues the certificate for an attempt if it has earned one and none was sent yet:
	 * emails it to the candidate and records that on the attempt.
	 *
	 * Called after an attempt is scored and after manual grading.
	 *
	 * @param int $attempt_id Attempt ID.
	 * @return bool True when a certificate email was sent.
	 */
	public static function maybe_issue( $attempt_id ) {
		global $wpdb;
		$row = self::get_attempt( $attempt_id );
		if ( ! $row ) {
			return false;
		}
		$settings = self::quiz_settings( intval( $row['quiz_id'] ) );
		if ( ! self::is_eligible( $row, $settings ) ) {
			return false;
		}

		$score_data = json_decode( (string) $row['score_data'], true );
		if ( ! is_array( $score_data ) ) {
			$score_data = array();
		}
		if ( ! empty( $score_data['certificate']['emailed_at'] ) ) {
			return false; // Already sent once; the link keeps working.
		}

		$data = self::get_data( $row, $settings );
		$sent = false;
		if ( $data['email'] !== '' ) {
			$sent = self::send_email( $row, $data );
		}

		$score_data['certificate'] = array(
			'id'         => $data['certificate_id'],
			'issued_at'  => current_time( 'mysql' ),
			'emailed_at' => $sent ? current_time( 'mysql' ) : '',
		);
		$wpdb->update(
			$wpdb->prefix . 'dominoform_quiz_attempts',
			array( 'score_data' => wp_json_encode( $score_data ) ),
			array( 'id' => intval( $row['id'] ) )
		);
		return $sent;
	}

	/**
	 * Emails the certificate, with the PDF attached when its text can be drawn.
	 *
	 * @param array $row  Attempt row.
	 * @param array $data Certificate data.
	 * @return bool
	 */
	private static function send_email( $row, $data ) {
		$global     = get_option( 'dominoform_global_settings', array() );
		$from_email = ! empty( $global['defaultFromEmail'] ) ? sanitize_email( $global['defaultFromEmail'] ) : get_option( 'admin_email' );
		$site_name  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$headers    = array(
			'From: ' . DominoForm_Global_Settings::default_from_name() . ' <' . $from_email . '>',
			'Content-Type: text/html; charset=UTF-8',
		);

		$attachments = array();
		$pdf         = DominoForm_Certificate_PDF::build( $data );
		$pdf_path    = '';
		if ( $pdf !== null ) {
			$pdf_path = trailingslashit( get_temp_dir() ) . 'Certificate-' . $data['certificate_id'] . '.pdf';
			if ( false !== file_put_contents( $pdf_path, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$attachments[] = $pdf_path;
			}
		}

		$url     = self::get_url( $row );
		$accent  = esc_attr( $data['color'] );
		$subject = 'Your Certificate: ' . $data['quiz_title'];

		$body  = "<html><body style='font-family: -apple-system, BlinkMacSystemFont, Segoe UI, Roboto, Helvetica, Arial, sans-serif; color: #1f2937; line-height: 1.6; background: #f9fafb; padding: 20px 0;'>";
		$body .= "<div style='max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 12px; border: 1px solid #e5e7eb; overflow: hidden;'>";
		$body .= "<div style='background: " . $accent . "; padding: 24px; color: #ffffff;'>";
		$body .= "<h2 style='margin: 0; font-size: 20px; font-weight: 700;'>Congratulations, you passed!</h2>";
		$body .= "<p style='margin: 4px 0 0 0; opacity: 0.9; font-size: 13px;'>" . esc_html( $data['quiz_title'] ) . '</p>';
		$body .= '</div>';
		$body .= "<div style='padding: 24px;'>";
		$body .= "<p style='font-size: 14px; margin-top: 0;'>Dear <strong>" . esc_html( $data['name'] ) . '</strong>,</p>';
		$body .= "<p style='font-size: 13px; color: #4b5563;'>You passed <strong>" . esc_html( $data['quiz_title'] ) . '</strong> with ' . esc_html( $data['percentage'] ) . '%. ';
		$body .= $attachments
			? 'Your certificate is attached to this email as a PDF.</p>'
			: 'Your certificate is ready. Open it with the button below, then print it or save it as a PDF.</p>';
		$body .= "<div style='text-align: center; margin: 24px 0;'><a href='" . esc_url( $url ) . "' style='background: " . $accent . "; color: #ffffff; text-decoration: none; padding: 11px 24px; border-radius: 8px; font-weight: 600; font-size: 14px; display: inline-block;'>View Certificate</a></div>";
		$body .= "<p style='font-size: 12px; color: #6b7280; margin: 0;'>Certificate No. " . esc_html( $data['certificate_id'] ) . ' &bull; Issued ' . esc_html( $data['date'] ) . ' by ' . esc_html( $data['issuer'] ) . '</p>';
		$body .= '</div>';
		$body .= "<div style='background: #f9fafb; border-top: 1px solid #f3f4f6; padding: 12px 24px; text-align: center; font-size: 11px; color: #9ca3af;'>" . esc_html( $site_name ) . '</div>';
		$body .= '</div></body></html>';

		$sent = false;
		try {
			list( $body, $headers ) = DominoForm_Global_Settings::prepare_email( $body, $headers );
			$sent = (bool) wp_mail( $data['email'], $subject, $body, $headers, $attachments );
		} catch ( Exception $e ) {
			$sent = false;
		}
		if ( $pdf_path && file_exists( $pdf_path ) ) {
			wp_delete_file( $pdf_path );
		}
		return $sent;
	}

	/**
	 * Serves the certificate page or PDF for ?dominoform_certificate=ID&key=KEY.
	 */
	public static function handle_request() {
		if ( empty( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$attempt_id = absint( $_GET[ self::QUERY_VAR ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key        = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$row        = $attempt_id ? self::get_attempt( $attempt_id ) : null;
		$settings   = $row ? self::quiz_settings( intval( $row['quiz_id'] ) ) : array();

		if ( ! $row || $key === '' || ! hash_equals( self::key_for( $row ), $key ) || ! self::is_eligible( $row, $settings ) ) {
			status_header( 404 );
			nocache_headers();
			wp_die( esc_html__( 'This certificate could not be found.', 'dominoform-form-builder' ), 404 );
		}

		$data = self::get_data( $row, $settings );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );

		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $format === 'pdf' ) {
			$pdf = DominoForm_Certificate_PDF::build( $data );
			if ( $pdf !== null ) {
				header( 'Content-Type: application/pdf' );
				header( 'Content-Disposition: attachment; filename="Certificate-' . $data['certificate_id'] . '.pdf"' );
				header( 'Content-Length: ' . strlen( $pdf ) );
				echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				exit;
			}
		}

		$pdf_url = DominoForm_Certificate_PDF::can_render( array( $data['name'], $data['quiz_title'], $data['issuer'] ) ) ? self::get_url( $row, 'pdf' ) : '';
		include __DIR__ . '/views/certificate-page.php';
		exit;
	}
}
