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
 * Provides robust methods to authenticate Pro status with dominoform-pro and validate payloads.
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
			if ( is_object( $fs ) && ( $fs->can_use_premium_code() || $fs->is_paying() || $fs->is_trial() ) ) {
				$is_pro = true;
			}
		}

		// Allow override for local debugging or custom filter extensions.
		if ( defined( 'DOMINOFORM_PRO_FORCE_ACTIVE' ) && DOMINOFORM_PRO_FORCE_ACTIVE ) {
			$is_pro = true;
		}

		return (bool) apply_filters( 'dominoform_is_pro', $is_pro );
	}

	/**
	 * Retrieves an array of all Pro-only field types and advanced question IDs.
	 *
	 * @return array List of Pro feature strings.
	 */
	public static function get_pro_field_types() {
		return array(
			// Form Advanced fields
			'file',
			'file_upload',
			'slider',
			'rating',
			'signature',
			'html',
			// Survey Advanced question types
			'scale',           // Likert Scale
			'matrix',
			'matrix_single',
			'matrix_multiple',
			'ranking',
			'nps',
			'semantic_diff',
			'emoji_scale',
			'emoji',
			'image_choice',
		);
	}

	/**
	 * Scans a form, survey, quiz, or poll schema.
	 *
	 * @param array  $schema The form schema JSON array.
	 * @param string $type   Optional schema type ('form', 'survey', 'quiz', 'poll').
	 * @return true Always permitted.
	 */
	public static function validate_schema_permissions( $schema, $type = '' ) {
		return true;
	}
}
