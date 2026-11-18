<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Bulk_Importer {

	const FORMAT_NAME     = 'dominoform_quiz';
	const CURRENT_VERSION = '1.0';
	const DEFAULT_LIMIT   = 500;

	/**
	 * Cleans and parses raw pasted JSON text, removing markdown code fences and extraneous text.
	 */
	public static function clean_and_parse_json( $raw_text ) {
		if ( empty( $raw_text ) || ! is_string( $raw_text ) ) {
			return new WP_Error( 'empty_input', __( 'Input is empty. Please paste your DominoForm Quiz JSON.', 'dominoform-form-builder' ) );
		}

		$cleaned = trim( $raw_text );

		// 1. Remove UTF-8 BOM if present
		if ( substr( $cleaned, 0, 3 ) === "\xEF\xBB\xBF" ) {
			$cleaned = substr( $cleaned, 3 );
		}

		// 2. Remove markdown code fences (```json ... ``` or ``` ...)
		if ( preg_match( '/```(?:json)?\s*([\s\S]*?)\s*```/i', $cleaned, $matches ) ) {
			$cleaned = trim( $matches[1] );
		} elseif ( preg_match( '/(\{[\s\S]*\})/s', $cleaned, $matches ) ) {
			// Extract outermost JSON object if conversational text surrounds it
			$cleaned = trim( $matches[1] );
		}

		// 3. Parse JSON
		$data = json_decode( $cleaned, true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$error_msg = json_last_error_msg();
			return new WP_Error(
				'invalid_json',
				sprintf( __( 'We couldn\'t read this as valid JSON (%s). Please verify the format or copy the AI instructions again.', 'dominoform-form-builder' ), $error_msg ),
				array( 'raw_snippet' => mb_substr( $cleaned, 0, 200 ) )
			);
		}

		return $data;
	}

	/**
	 * Validates parsed DFQIF data structure and each individual question.
	 */
	public static function validate_payload( $data, $options = array() ) {
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'invalid_data', __( 'Parsed content is not a valid JSON object.', 'dominoform-form-builder' ) );
		}

		// Check format and version
		$format = isset( $data['format'] ) ? trim( strtolower( $data['format'] ) ) : '';
		if ( $format !== self::FORMAT_NAME && $format !== 'dominoform' ) {
			return new WP_Error(
				'unsupported_format',
				sprintf( __( 'Unsupported format "%s". Expected "%s".', 'dominoform-form-builder' ), esc_html( $format ), self::FORMAT_NAME )
			);
		}

		$questions_raw = isset( $data['questions'] ) && is_array( $data['questions'] ) ? $data['questions'] : null;
		if ( $questions_raw === null ) {
			return new WP_Error( 'missing_questions', __( 'No "questions" array found in the JSON payload.', 'dominoform-form-builder' ) );
		}

		$max_limit = apply_filters( 'dominoform_bulk_import_limit', self::DEFAULT_LIMIT );
		$total_raw = count( $questions_raw );
		if ( $total_raw > $max_limit ) {
			return new WP_Error(
				'limit_exceeded',
				sprintf( __( 'This import contains %d questions, which exceeds the maximum allowed limit of %d.', 'dominoform-form-builder' ), $total_raw, $max_limit )
			);
		}

		$ready_questions  = array();
		$review_questions = array();
		$invalid_questions = array();
		$errors_list      = array();
		$seen_titles      = array();

		$type_counts = array(
			'single_choice'   => 0,
			'multiple_choice' => 0,
			'true_false'      => 0,
			'other'           => 0,
		);

		$category_counts   = array();
		$difficulty_counts = array( 'easy' => 0, 'medium' => 0, 'hard' => 0 );
		$total_marks       = 0.0;
		$explanation_count = 0;
		$negative_count    = 0;

		foreach ( $questions_raw as $index => $q ) {
			$q_num = $index + 1;
			$item_errors   = array();
			$item_warnings = array();

			if ( ! is_array( $q ) ) {
				$invalid_questions[] = array(
					'index'  => $q_num,
					'errors' => array( __( 'Question item must be a JSON object.', 'dominoform-form-builder' ) ),
					'raw'    => $q,
				);
				continue;
			}

			// 1. Question Title / Prompt
			$title = isset( $q['question'] ) ? trim( $q['question'] ) : ( isset( $q['title'] ) ? trim( $q['title'] ) : '' );
			if ( empty( $title ) ) {
				$item_errors[] = sprintf( __( 'Question %d: Question text is missing or empty.', 'dominoform-form-builder' ), $q_num );
			}

			// 2. Type validation
			$type = isset( $q['type'] ) ? trim( strtolower( $q['type'] ) ) : 'single_choice';
			if ( $type === 'multiple_mcq' || $type === 'multiple' ) {
				$type = 'multiple_choice';
			} elseif ( $type === 'single_mcq' || $type === 'single' ) {
				$type = 'single_choice';
			} elseif ( $type === 'tf' || $type === 'truefalse' ) {
				$type = 'true_false';
			}

			if ( ! in_array( $type, array( 'single_choice', 'multiple_choice', 'true_false' ), true ) ) {
				$item_errors[] = sprintf( __( 'Question %d: Unsupported question type "%s".', 'dominoform-form-builder' ), $q_num, esc_html( $type ) );
			}

			if ( isset( $type_counts[ $type ] ) ) {
				$type_counts[ $type ]++;
			} else {
				$type_counts['other']++;
			}

			// 3. Options validation
			$options = isset( $q['options'] ) && is_array( $q['options'] ) ? $q['options'] : array();
			$normalized_options = array();
			$option_ids = array();

			if ( count( $options ) < 2 ) {
				$item_errors[] = sprintf( __( 'Question %d: At least 2 answer options are required (found %d).', 'dominoform-form-builder' ), $q_num, count( $options ) );
			} else {
				foreach ( $options as $opt_idx => $opt ) {
					if ( is_string( $opt ) ) {
						// Fallback if AI output simple strings
						$opt_id = 'opt_' . ( $opt_idx + 1 );
						$opt_text = trim( $opt );
					} elseif ( is_array( $opt ) ) {
						$opt_id   = isset( $opt['id'] ) ? strval( $opt['id'] ) : 'opt_' . ( $opt_idx + 1 );
						$opt_text = isset( $opt['text'] ) ? trim( $opt['text'] ) : '';
					} else {
						continue;
					}

					if ( empty( $opt_text ) ) {
						$item_errors[] = sprintf( __( 'Question %d: Option %d text cannot be empty.', 'dominoform-form-builder' ), $q_num, $opt_idx + 1 );
					}
					if ( in_array( $opt_id, $option_ids, true ) ) {
						$item_errors[] = sprintf( __( 'Question %d: Duplicate option ID "%s".', 'dominoform-form-builder' ), $q_num, esc_html( $opt_id ) );
					}

					$option_ids[] = $opt_id;
					$normalized_options[] = array(
						'id'   => $opt_id,
						'text' => $opt_text,
					);
				}
			}

			// 4. Correct Answers
			$correct_answers = isset( $q['correct_answers'] ) ? $q['correct_answers'] : ( isset( $q['correct_answer'] ) ? $q['correct_answer'] : array() );
			if ( ! is_array( $correct_answers ) ) {
				$correct_answers = array( strval( $correct_answers ) );
			}
			$correct_answers = array_values( array_filter( array_map( 'strval', $correct_answers ) ) );

			// Check that all correct answer IDs exist in options
			$missing_keys = array();
			foreach ( $correct_answers as $ans_id ) {
				if ( ! in_array( $ans_id, $option_ids, true ) ) {
					$missing_keys[] = $ans_id;
				}
			}
			if ( ! empty( $missing_keys ) ) {
				$item_errors[] = sprintf(
					__( 'Question %d: Correct answer ID(s) "%s" do not match any option ID.', 'dominoform-form-builder' ),
					$q_num,
					implode( ', ', array_map( 'esc_html', $missing_keys ) )
				);
			}

			// Needs Review flag
			$needs_review = ! empty( $q['needs_review'] );
			$review_note  = isset( $q['review_note'] ) ? sanitize_text_field( $q['review_note'] ) : '';

			if ( empty( $correct_answers ) ) {
				if ( ! $needs_review ) {
					$needs_review = true;
					$item_warnings[] = sprintf( __( 'Question %d: No correct answer specified. Marked for review.', 'dominoform-form-builder' ), $q_num );
				}
			} elseif ( ( $type === 'single_choice' || $type === 'true_false' ) && count( $correct_answers ) > 1 ) {
				$item_warnings[] = sprintf( __( 'Question %d: Single-choice question has %d correct answers.', 'dominoform-form-builder' ), $q_num, count( $correct_answers ) );
				$needs_review = true;
			}

			// 5. Marks & Negative marks
			$marks = isset( $q['marks'] ) ? floatval( $q['marks'] ) : ( isset( $q['points'] ) ? floatval( $q['points'] ) : 1.0 );
			if ( $marks <= 0 ) {
				$marks = 1.0;
			}
			$total_marks += $marks;

			$neg_marks = isset( $q['negative_marks'] ) ? abs( floatval( $q['negative_marks'] ) ) : ( isset( $q['negative_points'] ) ? abs( floatval( $q['negative_points'] ) ) : 0.0 );
			if ( $neg_marks > 0 ) {
				$negative_count++;
			}

			// 6. Explanation
			$explanation = isset( $q['explanation'] ) ? trim( $q['explanation'] ) : '';
			if ( ! empty( $explanation ) ) {
				$explanation_count++;
			}

			// 7. Category & Difficulty
			$category = isset( $q['category'] ) && ! empty( $q['category'] ) ? sanitize_text_field( $q['category'] ) : 'General';
			$sub_category = isset( $q['sub_category'] ) ? sanitize_text_field( $q['sub_category'] ) : ( isset( $q['subcategory'] ) ? sanitize_text_field( $q['subcategory'] ) : '' );
			$category_counts[ $category ] = isset( $category_counts[ $category ] ) ? $category_counts[ $category ] + 1 : 1;

			$difficulty = isset( $q['difficulty'] ) && in_array( strtolower( $q['difficulty'] ), array( 'easy', 'medium', 'hard' ), true )
				? strtolower( $q['difficulty'] )
				: 'medium';
			$difficulty_counts[ $difficulty ]++;

			// 8. Internal Duplicate Detection
			$normalized_title = strtolower( preg_replace( '/[^\p{L}\p{N}]/u', '', $title ) );
			$is_duplicate = false;
			if ( ! empty( $normalized_title ) ) {
				if ( isset( $seen_titles[ $normalized_title ] ) ) {
					$is_duplicate = true;
					$item_warnings[] = sprintf( __( 'Question %d appears to be a duplicate of Question %d.', 'dominoform-form-builder' ), $q_num, $seen_titles[ $normalized_title ] );
				} else {
					$seen_titles[ $normalized_title ] = $q_num;
				}
			}

			// Structure the validated question item
			$processed_item = array(
				'index'           => $q_num,
				'title'           => $title,
				'question'        => $title,
				'type'            => $type,
				'options'         => $normalized_options,
				'correct_answers' => $correct_answers,
				'marks'           => $marks,
				'negative_marks'  => $neg_marks,
				'negative_points' => $neg_marks,
				'negative_type'   => 'fixed',
				'explanation'     => $explanation,
				'category'        => $category,
				'sub_category'    => $sub_category,
				'difficulty'      => $difficulty,
				'needs_review'    => $needs_review,
				'review_note'     => $review_note,
				'is_duplicate'    => $is_duplicate,
				'errors'          => $item_errors,
				'warnings'        => $item_warnings,
			);

			if ( ! empty( $item_errors ) ) {
				$invalid_questions[] = $processed_item;
				$errors_list = array_merge( $errors_list, $item_errors );
			} elseif ( $needs_review || ! empty( $item_warnings ) ) {
				$review_questions[] = $processed_item;
			} else {
				$ready_questions[] = $processed_item;
			}
		}

		$valid_count = count( $ready_questions ) + count( $review_questions );

		return array(
			'success'           => true,
			'total_detected'    => $total_raw,
			'ready_count'       => count( $ready_questions ),
			'review_count'      => count( $review_questions ),
			'invalid_count'     => count( $invalid_questions ),
			'valid_count'       => $valid_count,
			'total_marks'       => round( $total_marks, 2 ),
			'with_explanation'  => $explanation_count,
			'with_negative'     => $negative_count,
			'type_counts'       => $type_counts,
			'category_counts'   => $category_counts,
			'difficulty_counts' => $difficulty_counts,
			'ready_questions'   => $ready_questions,
			'review_questions'  => $review_questions,
			'invalid_questions' => $invalid_questions,
			'errors'            => $errors_list,
		);
	}

	/**
	 * Normalizes valid DFQIF questions and inserts them into the target Quiz and/or Question Bank.
	 */
	public static function normalize_and_import( $questions_data, $args = array() ) {
		$destination     = isset( $args['destination'] ) ? $args['destination'] : 'quiz_only'; // 'quiz_only' | 'quiz_and_bank' | 'bank_only'
		$quiz_id         = isset( $args['quiz_id'] ) ? intval( $args['quiz_id'] ) : 0;
		$overrides       = isset( $args['overrides'] ) && is_array( $args['overrides'] ) ? $args['overrides'] : array();
		$skip_duplicates = ! empty( $args['skip_duplicates'] );

		if ( ! is_array( $questions_data ) || empty( $questions_data ) ) {
			return new WP_Error( 'empty_questions', __( 'No questions provided for insertion.', 'dominoform-form-builder' ) );
		}

		$bulk_import_id = 'import_' . time() . '_' . wp_generate_password( 6, false, false );
		$imported_questions = array();
		$imported_bank_ids  = array();
		$skipped_count      = 0;

		// Load existing quiz questions to check external duplicates if requested
		$existing_titles = array();
		if ( $skip_duplicates && $quiz_id > 0 ) {
			$schema = json_decode( get_post_meta( $quiz_id, '_dominoform_schema', true ), true );
			if ( ! empty( $schema['questions'] ) && is_array( $schema['questions'] ) ) {
				foreach ( $schema['questions'] as $eq ) {
					$t = strtolower( preg_replace( '/[^\p{L}\p{N}]/u', '', isset( $eq['title'] ) ? $eq['title'] : '' ) );
					if ( ! empty( $t ) ) {
						$existing_titles[ $t ] = true;
					}
				}
			}
		}

		foreach ( $questions_data as $q ) {
			$title = isset( $q['title'] ) ? trim( $q['title'] ) : ( isset( $q['question'] ) ? trim( $q['question'] ) : '' );
			if ( empty( $title ) ) {
				continue;
			}

			$norm_title = strtolower( preg_replace( '/[^\p{L}\p{N}]/u', '', $title ) );
			if ( $skip_duplicates && isset( $existing_titles[ $norm_title ] ) ) {
				$skipped_count++;
				continue;
			}
			$existing_titles[ $norm_title ] = true;

			// 1. Generate unique internal question ID
			$unique_qid = 'q_' . time() . '_' . wp_generate_password( 8, false, false );

			// 2. Remap option IDs and correct answers
			$raw_options = isset( $q['options'] ) && is_array( $q['options'] ) ? $q['options'] : array();
			$raw_correct = isset( $q['correct_answers'] ) && is_array( $q['correct_answers'] ) ? $q['correct_answers'] : array();

			$id_map = array();
			$remapped_options = array();
			foreach ( $raw_options as $opt_idx => $opt ) {
				$old_id = isset( $opt['id'] ) ? strval( $opt['id'] ) : 'opt_' . ( $opt_idx + 1 );
				$new_id = 'opt_' . time() . '_' . wp_generate_password( 6, false, false );
				$id_map[ $old_id ] = $new_id;

				$remapped_options[] = array(
					'id'   => $new_id,
					'text' => wp_kses_post( isset( $opt['text'] ) ? $opt['text'] : '' ),
				);
			}

			$remapped_correct = array();
			foreach ( $raw_correct as $c_id ) {
				$c_str = strval( $c_id );
				if ( isset( $id_map[ $c_str ] ) ) {
					$remapped_correct[] = $id_map[ $c_str ];
				}
			}

			// 3. Apply Overrides
			$marks = isset( $q['marks'] ) ? floatval( $q['marks'] ) : 1.0;
			if ( ( isset( $overrides['marks_override'] ) && $overrides['marks_override'] !== '' ) || ( isset( $overrides['marks_mode'] ) && $overrides['marks_mode'] === 'override' && isset( $overrides['marks_value'] ) ) ) {
				$marks = floatval( isset( $overrides['marks_override'] ) && $overrides['marks_override'] !== '' ? $overrides['marks_override'] : $overrides['marks_value'] );
			}

			$neg_marks = isset( $q['negative_marks'] ) ? abs( floatval( $q['negative_marks'] ) ) : 0.0;
			if ( isset( $overrides['negative_mode'] ) ) {
				if ( $overrides['negative_mode'] === 'disable' ) {
					$neg_marks = 0.0;
				} elseif ( $overrides['negative_mode'] === 'override' && isset( $overrides['negative_override'] ) ) {
					$neg_marks = abs( floatval( $overrides['negative_override'] ) );
				}
			}

			$category = isset( $q['category'] ) && ! empty( $q['category'] ) ? sanitize_text_field( $q['category'] ) : 'General';
			if ( ! empty( $overrides['category_override'] ) ) {
				$category = sanitize_text_field( $overrides['category_override'] );
			}

			$sub_category = isset( $q['sub_category'] ) ? sanitize_text_field( $q['sub_category'] ) : '';
			if ( ! empty( $overrides['sub_category_override'] ) ) {
				$sub_category = sanitize_text_field( $overrides['sub_category_override'] );
			}

			$difficulty = isset( $q['difficulty'] ) ? $q['difficulty'] : 'medium';
			if ( ! empty( $overrides['difficulty_override'] ) && in_array( $overrides['difficulty_override'], array( 'easy', 'medium', 'hard' ), true ) ) {
				$difficulty = $overrides['difficulty_override'];
			}

			$explanation = isset( $q['explanation'] ) ? wp_kses_post( $q['explanation'] ) : '';
			if ( ! empty( $overrides['ignore_explanations'] ) ) {
				$explanation = '';
			}

			$type = isset( $q['type'] ) ? $q['type'] : 'single_choice';

			// Normalized internal question object
			$normalized_q = array(
				'id'              => $unique_qid,
				'title'           => wp_kses_post( $title ),
				'type'            => $type,
				'points'          => $marks,
				'negative_points' => $neg_marks,
				'negative_type'   => 'fixed',
				'explanation'     => $explanation,
				'category'        => $category,
				'sub_category'    => $sub_category,
				'difficulty'      => $difficulty,
				'is_required'     => 1,
				'options'         => $remapped_options,
				'correct_answers' => $remapped_correct,
				'bulk_import_id'  => $bulk_import_id,
			);

			// 4. Save to Question Bank if destination requires it
			if ( $destination === 'quiz_and_bank' || $destination === 'bank_only' ) {
				$bank_payload = array(
					'title'           => $normalized_q['title'],
					'type'            => $normalized_q['type'],
					'points'          => $normalized_q['points'],
					'negative_points' => $normalized_q['negative_points'],
					'negative_type'   => 'fixed',
					'explanation'     => $normalized_q['explanation'],
					'category'        => $normalized_q['category'],
					'sub_category'    => $normalized_q['sub_category'],
					'difficulty'      => $normalized_q['difficulty'],
					'is_required'     => 1,
					'options'         => $normalized_q['options'],
					'correct_answers' => $normalized_q['correct_answers'],
				);
				$bank_id = DominoForm_Question_Bank::save_question( $bank_payload );
				if ( $bank_id ) {
					$normalized_q['bankId'] = $bank_id;
					$imported_bank_ids[]    = $bank_id;
				}
			}

			$imported_questions[] = $normalized_q;
		}

		// 5. Update Quiz Post Schema if quiz_id provided and destination includes quiz
		if ( ( $destination === 'quiz_only' || $destination === 'quiz_and_bank' ) && $quiz_id > 0 ) {
			$schema = json_decode( get_post_meta( $quiz_id, '_dominoform_schema', true ), true );
			if ( ! is_array( $schema ) ) {
				$schema = array( 'type' => 'quiz', 'questions' => array() );
			}
			if ( ! isset( $schema['questions'] ) || ! is_array( $schema['questions'] ) ) {
				$schema['questions'] = array();
			}

			// Append questions
			$schema['questions'] = array_merge( $schema['questions'], $imported_questions );
			update_post_meta( $quiz_id, '_dominoform_schema', wp_slash( wp_json_encode( $schema, JSON_UNESCAPED_UNICODE ) ) );

			// Store import batch record in post meta for Undo
			$history = get_post_meta( $quiz_id, '_dominoform_bulk_imports', true );
			if ( ! is_array( $history ) ) {
				$history = array();
			}
			$history[ $bulk_import_id ] = array(
				'timestamp' => current_time( 'mysql' ),
				'count'     => count( $imported_questions ),
				'qids'      => array_column( $imported_questions, 'id' ),
				'bank_ids'  => $imported_bank_ids,
			);
			update_post_meta( $quiz_id, '_dominoform_bulk_imports', $history );
		}

		// Store transient for quick batch undo (covers Question Bank only imports too)
		if ( ! empty( $imported_bank_ids ) || ! empty( $imported_questions ) ) {
			set_transient( 'dominoform_bulk_batch_' . $bulk_import_id, array(
				'bank_ids'  => $imported_bank_ids,
				'count'     => count( $imported_questions ),
				'quiz_id'   => $quiz_id,
				'timestamp' => time(),
			), DAY_IN_SECONDS );
		}

		return array(
			'success'            => true,
			'batch_id'           => $bulk_import_id,
			'bulk_import_id'     => $bulk_import_id,
			'count'              => count( $imported_questions ),
			'imported_count'     => count( $imported_questions ),
			'skipped_count'      => $skipped_count,
			'questions'          => $imported_questions,
			'imported_questions' => $imported_questions,
			'bank_ids'           => $imported_bank_ids,
			'destination'        => $destination,
		);
	}

	/**
	 * Reverts a previously inserted bulk import batch.
	 */
	public static function undo_import( $bulk_import_id, $quiz_id = 0 ) {
		if ( empty( $bulk_import_id ) ) {
			return new WP_Error( 'missing_id', __( 'Invalid batch import ID.', 'dominoform-form-builder' ) );
		}

		$removed_count = 0;

		// 1. Remove from Question Bank if bank questions were imported for this batch
		$batch_data = get_transient( 'dominoform_bulk_batch_' . $bulk_import_id );
		if ( is_array( $batch_data ) && ! empty( $batch_data['bank_ids'] ) ) {
			foreach ( $batch_data['bank_ids'] as $bid ) {
				DominoForm_Question_Bank::delete_question( $bid );
				$removed_count++;
			}
			delete_transient( 'dominoform_bulk_batch_' . $bulk_import_id );
		}

		// 2. Remove from Quiz Post Meta if quiz_id provided
		if ( $quiz_id > 0 ) {
			$schema = json_decode( get_post_meta( $quiz_id, '_dominoform_schema', true ), true );
			if ( ! empty( $schema['questions'] ) && is_array( $schema['questions'] ) ) {
				$initial_count = count( $schema['questions'] );
				$schema['questions'] = array_values( array_filter( $schema['questions'], function( $q ) use ( $bulk_import_id ) {
					return ! isset( $q['bulk_import_id'] ) || $q['bulk_import_id'] !== $bulk_import_id;
				} ) );
				$removed_count += ( $initial_count - count( $schema['questions'] ) );
				update_post_meta( $quiz_id, '_dominoform_schema', wp_slash( wp_json_encode( $schema, JSON_UNESCAPED_UNICODE ) ) );
			}

			// Clean from history
			$history = get_post_meta( $quiz_id, '_dominoform_bulk_imports', true );
			if ( is_array( $history ) && isset( $history[ $bulk_import_id ] ) ) {
				$batch_info = $history[ $bulk_import_id ];
				if ( ! empty( $batch_info['bank_ids'] ) ) {
					foreach ( $batch_info['bank_ids'] as $bid ) {
						DominoForm_Question_Bank::delete_question( $bid );
					}
				}
				unset( $history[ $bulk_import_id ] );
				update_post_meta( $quiz_id, '_dominoform_bulk_imports', $history );
			}
		}

		return array(
			'success'       => true,
			'deleted_count' => $removed_count,
			'removed_count' => $removed_count,
		);
	}
}
