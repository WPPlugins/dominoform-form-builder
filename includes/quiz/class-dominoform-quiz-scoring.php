<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Quiz_Scoring {

	/**
	 * Scores an attempt against the frozen questions snapshot and submitted answers.
	 *
	 * @param array $questions_snapshot Array of question objects/arrays.
	 * @param array $answers_data Key-value map of { question_id => answer_value }.
	 * @param array $quiz_settings Global quiz scoring and passing configurations.
	 * @return array Calculated scoring report with audit details.
	 */
	public static function calculate_score( $questions_snapshot, $answers_data, $quiz_settings = array() ) {
		$total_max_points     = 0.0;
		$total_earned_points  = 0.0;
		$correct_count        = 0;
		$incorrect_count      = 0;
		$partial_count        = 0;
		$unanswered_count     = 0;
		$has_manual_pending   = false;
		$question_details     = array();

		$global_negative_enabled = ! empty( $quiz_settings['negativeMarking'] );
		$global_default_negative = isset( $quiz_settings['defaultNegativePoints'] ) ? floatval( $quiz_settings['defaultNegativePoints'] ) : 0.0;
		$unanswered_penalty      = isset( $quiz_settings['unansweredPenalty'] ) ? floatval( $quiz_settings['unansweredPenalty'] ) : 0.0;
		$allow_negative_total    = ! empty( $quiz_settings['allowNegativeTotal'] );

		if ( ! is_array( $questions_snapshot ) ) {
			$questions_snapshot = array();
		}
		if ( ! is_array( $answers_data ) ) {
			$answers_data = array();
		}

		foreach ( $questions_snapshot as $question ) {
			$qid       = strval( isset( $question['id'] ) ? $question['id'] : '' );
			$qtype     = isset( $question['type'] ) ? $question['type'] : 'single_choice';
			$points    = isset( $question['points'] ) ? floatval( $question['points'] ) : 1.0;
			$total_max_points += $points;

			// Determine negative marking for this specific question
			$q_negative_enabled = isset( $question['negativeMarkingEnabled'] ) ? (bool) $question['negativeMarkingEnabled'] : $global_negative_enabled;
			$q_negative_type    = isset( $question['negative_type'] ) ? $question['negative_type'] : ( isset( $quiz_settings['negativeType'] ) ? $quiz_settings['negativeType'] : 'fixed' );
			$q_neg_value        = isset( $question['negative_points'] ) ? floatval( $question['negative_points'] ) : $global_default_negative;

			$neg_deduction = 0.0;
			if ( $q_negative_enabled ) {
				if ( $q_negative_type === 'percentage' ) {
					$neg_deduction = ( $points * $q_neg_value ) / 100.0;
				} else {
					$neg_deduction = $q_neg_value;
				}
			}

			// User answer
			$user_ans    = isset( $answers_data[ $qid ] ) ? $answers_data[ $qid ] : null;
			$is_answered = ( $user_ans !== null && $user_ans !== '' && ( ! is_array( $user_ans ) || count( $user_ans ) > 0 ) );

			$q_result = array(
				'question_id'    => $qid,
				'type'           => $qtype,
				'max_points'     => $points,
				'awarded_points' => 0.0,
				'status'         => 'unanswered', // 'correct', 'incorrect', 'partial', 'unanswered', 'pending_grading'
				'user_answer'    => $user_ans,
				'correct_answer' => isset( $question['correct_answers'] ) ? $question['correct_answers'] : null,
				'explanation'    => isset( $question['explanation'] ) ? $question['explanation'] : '',
				'feedback'       => '',
			);

			if ( ! $is_answered ) {
				$unanswered_count++;
				$q_result['status'] = 'unanswered';
				$q_result['awarded_points'] = -1.0 * abs( $unanswered_penalty );
				$total_earned_points += $q_result['awarded_points'];
				$question_details[ $qid ] = $q_result;
				continue;
			}

			// Evaluate based on question type
			switch ( $qtype ) {
				case 'single_choice':
				case 'single_mcq':
				case 'single':
				case 'true_false':
				case 'truefalse':
				case 'boolean':
				case 'yes_no':
				case 'yesno':
					$correct_key = self::normalize_single_answer( isset( $question['correct_answers'] ) ? $question['correct_answers'] : null );
					$submitted_key = is_array( $user_ans ) ? reset( $user_ans ) : strval( $user_ans );

					if ( strval( $submitted_key ) === strval( $correct_key ) && $correct_key !== '' ) {
						$q_result['status']         = 'correct';
						$q_result['awarded_points'] = $points;
						$correct_count++;
					} else {
						$q_result['status']         = 'incorrect';
						$q_result['awarded_points'] = -1.0 * abs( $neg_deduction );
						$incorrect_count++;
					}
					break;

				case 'multiple_choice':
				case 'multiple_mcq':
				case 'multiple':
					$correct_keys = self::normalize_array_answers( isset( $question['correct_answers'] ) ? $question['correct_answers'] : array() );
					$submitted_keys = is_array( $user_ans ) ? array_map( 'strval', $user_ans ) : array( strval( $user_ans ) );
					$multi_mode = isset( $question['multiScoringMode'] ) ? $question['multiScoringMode'] : ( isset( $quiz_settings['multiScoringMode'] ) ? $quiz_settings['multiScoringMode'] : 'all_or_nothing' );

					$total_correct_keys = count( $correct_keys );
					if ( $total_correct_keys === 0 ) {
						$q_result['status'] = 'correct';
						$q_result['awarded_points'] = $points;
						$correct_count++;
						break;
					}

					$correct_chosen   = array_intersect( $submitted_keys, $correct_keys );
					$incorrect_chosen = array_diff( $submitted_keys, $correct_keys );

					$count_correct_chosen   = count( $correct_chosen );
					$count_incorrect_chosen = count( $incorrect_chosen );

					if ( $multi_mode === 'all_or_nothing' ) {
						if ( $count_correct_chosen === $total_correct_keys && $count_incorrect_chosen === 0 ) {
							$q_result['status']         = 'correct';
							$q_result['awarded_points'] = $points;
							$correct_count++;
						} else {
							$q_result['status']         = 'incorrect';
							$q_result['awarded_points'] = -1.0 * abs( $neg_deduction );
							$incorrect_count++;
						}
					} elseif ( $multi_mode === 'partial_with_penalty' ) {
						$unit_points  = $points / $total_correct_keys;
						$penalty_rate = $q_negative_enabled ? ( $neg_deduction > 0 ? $neg_deduction : $unit_points * 0.5 ) : 0.0;
						$calc_points  = ( $count_correct_chosen * $unit_points ) - ( $count_incorrect_chosen * $penalty_rate );
						
						if ( ! $allow_negative_total && $calc_points < 0 ) {
							$calc_points = 0;
						}

						if ( $count_correct_chosen === $total_correct_keys && $count_incorrect_chosen === 0 ) {
							$q_result['status'] = 'correct';
							$correct_count++;
						} elseif ( $calc_points > 0 ) {
							$q_result['status'] = 'partial';
							$partial_count++;
						} else {
							$q_result['status'] = 'incorrect';
							$incorrect_count++;
						}
						$q_result['awarded_points'] = round( $calc_points, 2 );
					} else {
						// Simple Partial Credit (no penalty for wrong, but capped to points)
						$unit_points = $points / $total_correct_keys;
						$calc_points = ( $count_correct_chosen * $unit_points ) - ( $count_incorrect_chosen * ( $unit_points * 0.5 ) );
						if ( $calc_points < 0 ) $calc_points = 0;

						if ( $count_correct_chosen === $total_correct_keys && $count_incorrect_chosen === 0 ) {
							$q_result['status'] = 'correct';
							$correct_count++;
						} elseif ( $count_correct_chosen > 0 ) {
							$q_result['status'] = 'partial';
							$partial_count++;
						} else {
							$q_result['status'] = 'incorrect';
							$incorrect_count++;
						}
						$q_result['awarded_points'] = round( $calc_points, 2 );
					}
					break;

				case 'short_answer':
				case 'fill_blank':
					$accepted_answers = self::normalize_array_answers( isset( $question['correct_answers'] ) ? $question['correct_answers'] : array() );
					$is_case_sensitive = ! empty( $question['caseSensitive'] );
					$is_trimmed = isset( $question['trimWhitespace'] ) ? (bool) $question['trimWhitespace'] : true;

					$sub_clean = is_string( $user_ans ) ? $user_ans : '';
					if ( $is_trimmed ) $sub_clean = trim( $sub_clean );
					if ( ! $is_case_sensitive ) $sub_clean = strtolower( $sub_clean );

					$matched = false;
					foreach ( $accepted_answers as $accepted ) {
						$acc_clean = is_string( $accepted ) ? $accepted : '';
						if ( $is_trimmed ) $acc_clean = trim( $acc_clean );
						if ( ! $is_case_sensitive ) $acc_clean = strtolower( $acc_clean );

						if ( $sub_clean !== '' && $sub_clean === $acc_clean ) {
							$matched = true;
							break;
						}
					}

					if ( $matched ) {
						$q_result['status']         = 'correct';
						$q_result['awarded_points'] = $points;
						$correct_count++;
					} else {
						$q_result['status']         = 'incorrect';
						$q_result['awarded_points'] = -1.0 * abs( $neg_deduction );
						$incorrect_count++;
					}
					break;

				case 'essay':
				case 'long_answer':
					$q_result['status']         = 'pending_grading';
					$q_result['awarded_points'] = 0.0;
					$has_manual_pending         = true;
					break;

				default:
					$q_result['status']         = 'correct';
					$q_result['awarded_points'] = $points;
					$correct_count++;
					break;
			}

			$total_earned_points += $q_result['awarded_points'];
			$question_details[ $qid ] = $q_result;
		}

		if ( ! $allow_negative_total && $total_earned_points < 0 ) {
			$total_earned_points = 0.0;
		}

		$total_earned_points = round( $total_earned_points, 2 );
		$total_max_points    = round( $total_max_points, 2 );

		$percentage = $total_max_points > 0 ? round( ( $total_earned_points / $total_max_points ) * 100, 2 ) : 0.0;

		// Passing Criteria Check
		$pass_criteria = isset( $quiz_settings['passCriteria'] ) ? $quiz_settings['passCriteria'] : 'percentage';
		$is_passed     = false;

		if ( $pass_criteria === 'marks' ) {
			$required_marks = isset( $quiz_settings['requiredMarks'] ) ? floatval( $quiz_settings['requiredMarks'] ) : 0.0;
			$is_passed = ( $total_earned_points >= $required_marks );
		} else {
			$required_pct = isset( $quiz_settings['passingPercentage'] ) ? floatval( $quiz_settings['passingPercentage'] ) : 60.0;
			$is_passed = ( $percentage >= $required_pct );
		}

		return array(
			'earned_points'       => $total_earned_points,
			'max_points'          => $total_max_points,
			'percentage'          => $percentage,
			'is_passed'           => $is_passed,
			'has_manual_pending'  => $has_manual_pending,
			'counts'              => array(
				'total'        => count( $questions_snapshot ),
				'correct'      => $correct_count,
				'incorrect'    => $incorrect_count,
				'partial'      => $partial_count,
				'unanswered'   => $unanswered_count,
				'pending'      => $has_manual_pending ? 1 : 0,
			),
			'details'             => $question_details,
		);
	}

	private static function normalize_single_answer( $raw ) {
		if ( is_array( $raw ) ) {
			return strval( reset( $raw ) );
		}
		if ( is_string( $raw ) || is_numeric( $raw ) ) {
			return strval( $raw );
		}
		return '';
	}

	private static function normalize_array_answers( $raw ) {
		if ( is_array( $raw ) ) {
			return array_map( 'strval', $raw );
		}
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				return array_map( 'strval', $decoded );
			}
			return array_map( 'trim', explode( ',', $raw ) );
		}
		return array();
	}
}
