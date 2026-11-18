<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Question_Bank {

	public static function get_table() {
		global $wpdb;
		return $wpdb->prefix . 'dominoform_questions';
	}

	public static function get_questions( $args = array() ) {
		global $wpdb;
		$table = self::get_table();

		$defaults = array(
			'search'       => '',
			'category'     => '',
			'sub_category' => '',
			'type'         => '',
			'difficulty'   => '',
			'orderby'      => 'id',
			'order'        => 'DESC',
			'limit'        => 100,
			'offset'       => 0,
		);
		$args = wp_parse_args( $args, $defaults );

		$where_clauses = array( '1=1' );
		$params        = array();

		if ( ! empty( $args['search'] ) ) {
			$where_clauses[] = "(title LIKE %s OR description LIKE %s)";
			$like = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$params[] = $like;
			$params[] = $like;
		}

		if ( ! empty( $args['category'] ) && $args['category'] !== 'all' ) {
			$where_clauses[] = "category = %s";
			$params[] = $args['category'];
		}

		if ( ! empty( $args['sub_category'] ) && $args['sub_category'] !== 'all' ) {
			$where_clauses[] = "sub_category = %s";
			$params[] = $args['sub_category'];
		}

		if ( ! empty( $args['type'] ) && $args['type'] !== 'all' ) {
			$where_clauses[] = "type = %s";
			$params[] = $args['type'];
		}

		if ( ! empty( $args['difficulty'] ) && $args['difficulty'] !== 'all' ) {
			$where_clauses[] = "difficulty = %s";
			$params[] = $args['difficulty'];
		}

		$where_sql = implode( ' AND ', $where_clauses );
		$allowed_orders = array( 'id', 'title', 'category', 'difficulty', 'points', 'created_at' );
		$orderby = in_array( $args['orderby'], $allowed_orders, true ) ? $args['orderby'] : 'id';
		$order   = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';

		$limit_sql = $wpdb->prepare( "LIMIT %d OFFSET %d", intval( $args['limit'] ), intval( $args['offset'] ) );

		if ( ! empty( $params ) ) {
			$query = $wpdb->prepare( "SELECT * FROM $table WHERE $where_sql ORDER BY $orderby $order $limit_sql", $params );
		} else {
			$query = "SELECT * FROM $table WHERE $where_sql ORDER BY $orderby $order $limit_sql";
		}

		$results = $wpdb->get_results( $query, ARRAY_A );

		foreach ( $results as &$row ) {
			$row['options']         = ! empty( $row['options'] ) ? json_decode( $row['options'], true ) : array();
			$row['correct_answers'] = ! empty( $row['correct_answers'] ) ? json_decode( $row['correct_answers'], true ) : array();
			$row['points']          = floatval( $row['points'] );
			$row['negative_points'] = floatval( $row['negative_points'] );
		}

		return $results;
	}

	public static function get_question( $id ) {
		global $wpdb;
		$table = self::get_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", intval( $id ) ), ARRAY_A );
		if ( ! $row ) return null;

		$row['options']         = ! empty( $row['options'] ) ? json_decode( $row['options'], true ) : array();
		$row['correct_answers'] = ! empty( $row['correct_answers'] ) ? json_decode( $row['correct_answers'], true ) : array();
		$row['points']          = floatval( $row['points'] );
		$row['negative_points'] = floatval( $row['negative_points'] );
		return $row;
	}

	public static function save_question( $data ) {
		global $wpdb;
		$table = self::get_table();

		$id = ! empty( $data['id'] ) ? intval( $data['id'] ) : 0;

		$record = array(
			'title'           => sanitize_text_field( isset( $data['title'] ) ? $data['title'] : 'Untitled Question' ),
			'description'     => wp_kses_post( isset( $data['description'] ) ? $data['description'] : '' ),
			'type'            => sanitize_text_field( isset( $data['type'] ) ? $data['type'] : 'single_choice' ),
			'options'         => wp_json_encode( isset( $data['options'] ) && is_array( $data['options'] ) ? $data['options'] : array(), JSON_UNESCAPED_UNICODE ),
			'correct_answers' => wp_json_encode( isset( $data['correct_answers'] ) ? ( is_array( $data['correct_answers'] ) ? $data['correct_answers'] : array( $data['correct_answers'] ) ) : array(), JSON_UNESCAPED_UNICODE ),
			'points'          => isset( $data['points'] ) ? floatval( $data['points'] ) : 1.0,
			'negative_points' => isset( $data['negative_points'] ) ? floatval( $data['negative_points'] ) : 0.0,
			'negative_type'   => isset( $data['negative_type'] ) && in_array( $data['negative_type'], array( 'fixed', 'percentage' ), true ) ? $data['negative_type'] : 'fixed',
			'explanation'     => wp_kses_post( isset( $data['explanation'] ) ? $data['explanation'] : '' ),
			'image_url'       => esc_url_raw( isset( $data['image_url'] ) ? $data['image_url'] : '' ),
			'category'        => sanitize_text_field( isset( $data['category'] ) && ! empty( $data['category'] ) ? $data['category'] : 'General' ),
			'sub_category'    => sanitize_text_field( isset( $data['sub_category'] ) ? $data['sub_category'] : ( isset( $data['subcategory'] ) ? $data['subcategory'] : '' ) ),
			'difficulty'      => isset( $data['difficulty'] ) && in_array( $data['difficulty'], array( 'easy', 'medium', 'hard' ), true ) ? $data['difficulty'] : 'medium',
			'is_required'     => ! empty( $data['is_required'] ) ? 1 : 0,
			'author_id'       => get_current_user_id(),
		);

		if ( $id > 0 ) {
			$wpdb->update( $table, $record, array( 'id' => $id ) );
			return $id;
		} else {
			$wpdb->insert( $table, $record );
			return $wpdb->insert_id;
		}
	}

	public static function delete_question( $id ) {
		global $wpdb;
		$table = self::get_table();
		return $wpdb->delete( $table, array( 'id' => intval( $id ) ), array( '%d' ) );
	}

	public static function duplicate_question( $id ) {
		$q = self::get_question( $id );
		if ( ! $q ) return false;
		unset( $q['id'] );
		$q['title'] .= ' (Copy)';
		return self::save_question( $q );
	}

	public static function get_categories() {
		global $wpdb;
		$table = self::get_table();
		$cats = $wpdb->get_col( "SELECT DISTINCT category FROM $table WHERE category != '' ORDER BY category ASC" );
		return ! empty( $cats ) ? $cats : array( 'General' );
	}

	public static function get_sub_categories( $category = '' ) {
		global $wpdb;
		$table = self::get_table();
		if ( ! empty( $category ) && $category !== 'all' ) {
			$subs = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT sub_category FROM $table WHERE category = %s AND sub_category != '' ORDER BY sub_category ASC", $category ) );
		} else {
			$subs = $wpdb->get_col( "SELECT DISTINCT sub_category FROM $table WHERE sub_category != '' ORDER BY sub_category ASC" );
		}
		return ! empty( $subs ) ? $subs : array();
	}

	/**
	 * Resolves questions for a quiz attempt by pulling direct question IDs or random pools.
	 */
	public static function compile_quiz_questions( $quiz_schema ) {
		global $wpdb;
		$table = self::get_table();

		$compiled = array();
		$questions_config = isset( $quiz_schema['questions'] ) && is_array( $quiz_schema['questions'] ) ? $quiz_schema['questions'] : array();
		$settings         = isset( $quiz_schema['quiz_settings'] ) && is_array( $quiz_schema['quiz_settings'] )
			? $quiz_schema['quiz_settings']
			: ( isset( $quiz_schema['settings'] ) && is_array( $quiz_schema['settings'] ) ? $quiz_schema['settings'] : array() );
		$random_pools     = isset( $settings['randomPools'] ) && is_array( $settings['randomPools'] ) ? $settings['randomPools'] : array();

		// Bank question IDs already in the attempt. Random pools exclude these so the same
		// question can't appear twice (duplicate IDs would collide in the answers map and
		// double-count in scoring).
		$used_bank_ids = array();

		// 1. Process explicit questions in quiz definition
		foreach ( $questions_config as $q ) {
			// If it's a reference to bank question
			if ( ! empty( $q['bankId'] ) ) {
				$bank_q = self::get_question( $q['bankId'] );
				if ( $bank_q ) {
					// Allow quiz-level overrides
					if ( isset( $q['points'] ) ) $bank_q['points'] = floatval( $q['points'] );
					if ( isset( $q['negative_points'] ) ) $bank_q['negative_points'] = floatval( $q['negative_points'] );
					$compiled[] = $bank_q;
					$used_bank_ids[] = intval( $bank_q['id'] );
					continue;
				}
			}
			// Standalone question embedded in schema
			$compiled[] = $q;
		}

		// 2. Process Random Pools
		if ( ! empty( $settings['enableRandomPool'] ) && ! empty( $random_pools ) ) {
			foreach ( $random_pools as $pool ) {
				$cat     = ! empty( $pool['category'] ) ? $pool['category'] : '';
				$sub_cat = ! empty( $pool['sub_category'] ) ? $pool['sub_category'] : ( ! empty( $pool['subcategory'] ) ? $pool['subcategory'] : '' );
				$diff    = ! empty( $pool['difficulty'] ) ? $pool['difficulty'] : '';
				$count   = ! empty( $pool['count'] ) ? intval( $pool['count'] ) : 5;

				$where = array( '1=1' );
				$params = array();
				if ( $cat && $cat !== 'all' ) {
					$where[] = "category = %s";
					$params[] = $cat;
				}
				if ( $sub_cat && $sub_cat !== 'all' ) {
					$where[] = "sub_category = %s";
					$params[] = $sub_cat;
				}
				if ( $diff && $diff !== 'all' ) {
					$where[] = "difficulty = %s";
					$params[] = $diff;
				}

				if ( ! empty( $used_bank_ids ) ) {
					$where[] = 'id NOT IN (' . implode( ',', array_fill( 0, count( $used_bank_ids ), '%d' ) ) . ')';
					$params  = array_merge( $params, $used_bank_ids );
				}

				$where_sql = implode( ' AND ', $where );
				$pool_q_sql = "SELECT * FROM $table WHERE $where_sql ORDER BY RAND() LIMIT %d";
				$params[] = $count;

				$pool_results = $wpdb->get_results( $wpdb->prepare( $pool_q_sql, $params ), ARRAY_A );
				foreach ( $pool_results as $row ) {
					$used_bank_ids[] = intval( $row['id'] );
					$row['options']         = ! empty( $row['options'] ) ? json_decode( $row['options'], true ) : array();
					$row['correct_answers'] = ! empty( $row['correct_answers'] ) ? json_decode( $row['correct_answers'], true ) : array();
					$row['points']          = floatval( $row['points'] );
					$row['negative_points'] = floatval( $row['negative_points'] );
					$compiled[] = $row;
				}
			}
		}

		// 3. Shuffle questions if enabled
		if ( ! empty( $settings['randomizeQuestions'] ) || ! empty( $settings['shuffleQuestions'] ) ) {
			shuffle( $compiled );
		}

		// 4. Shuffle options within each question if enabled for each examinee/student
		$shuffle_options = ! empty( $settings['randomizeOptions'] ) || ! empty( $settings['shuffleOptions'] );
		foreach ( $compiled as &$q_item ) {
			if ( $shuffle_options ) {
				if ( ! empty( $q_item['options'] ) && is_array( $q_item['options'] ) ) {
					shuffle( $q_item['options'] );
				}
				if ( ! empty( $q_item['data']['options'] ) && is_array( $q_item['data']['options'] ) ) {
					shuffle( $q_item['data']['options'] );
				}
			}
		}
		unset( $q_item ); // Break the by-reference loop variable before returning the array.

		return $compiled;
	}

	/**
	 * Sanitizes question objects before delivering to frontend participant (strips correct answers and explanations).
	 */
	public static function sanitize_for_participant( $questions_snapshot ) {
		$sanitized = array();
		foreach ( $questions_snapshot as $q ) {
			$clean = $q;
			// Strip every answer-key variant (bank rows use correct_answers; schema-embedded or
			// imported questions may carry other spellings or per-option is_correct flags).
			foreach ( array( 'correct_answers', 'correct_answer', 'correctAnswer', 'correctAnswers', 'acceptedAnswers', 'explanation' ) as $private_key ) {
				unset( $clean[ $private_key ] );
			}
			if ( ! empty( $clean['options'] ) && is_array( $clean['options'] ) ) {
				foreach ( $clean['options'] as $o_idx => $opt ) {
					if ( is_array( $opt ) ) {
						unset( $clean['options'][ $o_idx ]['is_correct'], $clean['options'][ $o_idx ]['isCorrect'] );
					}
				}
			}
			$sanitized[] = $clean;
		}
		return $sanitized;
	}
}
