<?php
/**
 * Handles DominoForm Pro licensing and feature verification via Freemius.
 *
 * @package DominoForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DominoForm_License
 *
 * Provides OOP methods to authenticate Pro status with dominoform-pro and validate payloads.
 */
class DominoForm_License {

	/**
	 * Checks if an active DominoForm Pro license is running via Freemius activator.
	 *
	 * @return bool True if Pro features should be enabled, false otherwise.
	 */
	public static function is_pro() {
		$is_pro = false;

		if ( function_exists( 'dominoform_pro_fs' ) ) {
			$fs = dominoform_pro_fs();
			if ( is_object( $fs ) && ( $fs->can_use_premium_code() || $fs->is_paying() || $fs->is_trial() || $fs->is_premium() ) ) {
				$is_pro = true;
			}
		}

		// Allow override for local debugging or custom filter extensions.
		if ( defined( 'DOMINOFORM_PRO_FORCE_ACTIVE' ) && DOMINOFORM_PRO_FORCE_ACTIVE ) {
			$is_pro = true;
		}

		return apply_filters( 'dominoform_is_pro', $is_pro );
	}

	/**
	 * Retrieves an array of all Pro-only field types and advanced question IDs.
	 *
	 * @return array List of Pro feature strings.
	 */
	public static function get_pro_field_types() {
		return array(
			// Form & Quiz Advanced fields
			'file',
			'slider',
			'rating',
			'html',
			// Survey Advanced question types
			'likert',
			'matrix',
			'ranking',
			'image_choice',
			'file_upload',
			'date',
			'time',
			'signature',
			// Survey Specialized rating types
			'nps',
			'emoji',
		);
	}

	/**
	 * Scans a form schema to ensure no Pro features are utilized without an active license.
	 *
	 * @param array $schema The form schema JSON array.
	 * @return true|WP_Error True if schema is permitted, WP_Error if Pro required.
	 */
	public static function validate_schema_permissions( $schema ) {
		if ( self::is_pro() ) {
			return true;
		}

		if ( ! is_array( $schema ) ) {
			return true;
		}

		// 1. Check Pro Poll Types (Versus & Image Choice)
		if ( ! empty( $schema['pollType'] ) && in_array( $schema['pollType'], array( 'versus', 'image_choice' ), true ) ) {
			return new WP_Error( 'pro_required', 'DominoForm Pro is required to create Versus or Image Choice polls.', array( 'status' => 403 ) );
		}

		// 2. Check Pro Field Types in normal Forms / Surveys
		$pro_types = self::get_pro_field_types();
		
		// Inspect 'fields' array
		if ( ! empty( $schema['fields'] ) && is_array( $schema['fields'] ) ) {
			foreach ( $schema['fields'] as $field ) {
				if ( is_array( $field ) && ! empty( $field['type'] ) && in_array( $field['type'], $pro_types, true ) ) {
					return new WP_Error( 'pro_required', sprintf( 'DominoForm Pro is required to use the "%s" field type.', $field['type'] ), array( 'status' => 403 ) );
				}
			}
		}

		// Inspect 'questions' array (for Surveys)
		if ( ! empty( $schema['questions'] ) && is_array( $schema['questions'] ) ) {
			foreach ( $schema['questions'] as $question ) {
				if ( is_array( $question ) && ! empty( $question['type'] ) && in_array( $question['type'], $pro_types, true ) ) {
					return new WP_Error( 'pro_required', sprintf( 'DominoForm Pro is required to use the "%s" question type.', $question['type'] ), array( 'status' => 403 ) );
				}
			}
		}

		// 3. Check Advanced Pro Settings & Controls
		if ( ! empty( $schema['settings'] ) && is_array( $schema['settings'] ) ) {
			$settings = $schema['settings'];
			// Max submissions cap
			if ( ! empty( $settings['maxSubmissions'] ) && intval( $settings['maxSubmissions'] ) > 0 ) {
				return new WP_Error( 'pro_required', 'DominoForm Pro is required to set Submission Limits (Max Submissions).', array( 'status' => 403 ) );
			}
			// Poll scheduling or anonymous mode
			if ( ! empty( $settings['isAnonymous'] ) || ! empty( $settings['schedulePoll'] ) || ! empty( $settings['startDate'] ) || ! empty( $settings['endDate'] ) ) {
				return new WP_Error( 'pro_required', 'DominoForm Pro is required to enable Anonymous Voting or Poll Scheduling.', array( 'status' => 403 ) );
			}
			// Redirect URL after submission
			if ( ! empty( $settings['redirectUrl'] ) ) {
				return new WP_Error( 'pro_required', 'DominoForm Pro is required to use Redirect URL after submission.', array( 'status' => 403 ) );
			}
		}

		// 4. Check Root Level Redirect URL (Surveys/Polls)
		if ( ! empty( $schema['redirectUrl'] ) ) {
			return new WP_Error( 'pro_required', 'DominoForm Pro is required to configure post-submission Redirect URLs.', array( 'status' => 403 ) );
		}

		// 5. Check Custom Branding (Banners & Logos)
		if ( ! empty( $schema['bannerUrl'] ) || ! empty( $schema['logoUrl'] ) ) {
			return new WP_Error( 'pro_required', 'DominoForm Pro is required to customize Header Banners and Brand Logos.', array( 'status' => 403 ) );
		}

		return true;
	}
}
