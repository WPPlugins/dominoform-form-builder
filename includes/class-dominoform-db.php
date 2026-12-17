<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_DB {

	const DB_VERSION = '1.4.0';

	public static function init() {
		if ( get_option( 'dominoform_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}
	}

	public static function activate() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();
		require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

		// 1. General Entries Table
		$entries_table = $wpdb->prefix . 'dominoform_entries';
		$sql_entries = "CREATE TABLE $entries_table (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			form_id mediumint(9) NOT NULL,
			user_id mediumint(9) DEFAULT 0 NOT NULL,
			entry_data longtext NOT NULL,
			score float DEFAULT 0 NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'unread',
			is_starred tinyint(1) NOT NULL DEFAULT 0,
			ip_address varchar(45) NOT NULL DEFAULT '',
			user_agent text NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY form_id (form_id),
			KEY user_id (user_id),
			KEY status (status),
			KEY is_starred (is_starred)
		) $charset_collate;";
		dbDelta( $sql_entries );

		// Ensure columns exist if upgrading an existing installation
		$has_status_col = $wpdb->get_results( "SHOW COLUMNS FROM $entries_table LIKE 'status'" );
		if ( empty( $has_status_col ) ) {
			$wpdb->query( "ALTER TABLE $entries_table ADD COLUMN status varchar(20) NOT NULL DEFAULT 'unread' AFTER score" );
			$wpdb->query( "ALTER TABLE $entries_table ADD COLUMN is_starred tinyint(1) NOT NULL DEFAULT 0 AFTER status" );
			$wpdb->query( "ALTER TABLE $entries_table ADD COLUMN ip_address varchar(45) NOT NULL DEFAULT '' AFTER is_starred" );
			$wpdb->query( "ALTER TABLE $entries_table ADD COLUMN user_agent text NULL AFTER ip_address" );
			$wpdb->query( "ALTER TABLE $entries_table ADD INDEX status (status)" );
			$wpdb->query( "ALTER TABLE $entries_table ADD INDEX is_starred (is_starred)" );
		}

		// 2. Question Bank Table
		$questions_table = $wpdb->prefix . 'dominoform_questions';
		$sql_questions = "CREATE TABLE $questions_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title text NOT NULL,
			description longtext NULL,
			type varchar(50) NOT NULL DEFAULT 'single_choice',
			options longtext NULL,
			correct_answers longtext NULL,
			points float NOT NULL DEFAULT 1,
			negative_points float NOT NULL DEFAULT 0,
			negative_type varchar(20) NOT NULL DEFAULT 'fixed',
			explanation longtext NULL,
			image_url text NULL,
			category varchar(100) NOT NULL DEFAULT 'General',
			sub_category varchar(100) NOT NULL DEFAULT '',
			difficulty varchar(20) NOT NULL DEFAULT 'medium',
			is_required tinyint(1) NOT NULL DEFAULT 1,
			author_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY category (category),
			KEY sub_category (sub_category),
			KEY difficulty (difficulty),
			KEY type (type)
		) $charset_collate;";
		dbDelta( $sql_questions );

		// Ensure sub_category column exists if migrating existing table
		$has_sub_col = $wpdb->get_results( "SHOW COLUMNS FROM $questions_table LIKE 'sub_category'" );
		if ( empty( $has_sub_col ) ) {
			$wpdb->query( "ALTER TABLE $questions_table ADD COLUMN sub_category varchar(100) NOT NULL DEFAULT '' AFTER category" );
			$wpdb->query( "ALTER TABLE $questions_table ADD INDEX sub_category (sub_category)" );
		}

		// 3. Quiz Attempts & Sessions Table
		$attempts_table = $wpdb->prefix . 'dominoform_quiz_attempts';
		$sql_attempts = "CREATE TABLE $attempts_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attempt_token varchar(64) NOT NULL,
			quiz_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			participant_data longtext NULL,
			status varchar(30) NOT NULL DEFAULT 'in_progress',
			started_at datetime NOT NULL,
			expires_at datetime NULL,
			submitted_at datetime NULL,
			time_taken_seconds int(11) NOT NULL DEFAULT 0,
			questions_snapshot longtext NOT NULL,
			answers_data longtext NULL,
			score_data longtext NULL,
			earned_points float NOT NULL DEFAULT 0,
			max_points float NOT NULL DEFAULT 0,
			percentage float NOT NULL DEFAULT 0,
			is_passed tinyint(1) NOT NULL DEFAULT 0,
			manual_grading_status varchar(30) NOT NULL DEFAULT 'none',
			tab_violations int(11) NOT NULL DEFAULT 0,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY attempt_token (attempt_token),
			KEY quiz_user (quiz_id, user_id),
			KEY status (status),
			KEY started_at (started_at)
		) $charset_collate;";
		dbDelta( $sql_attempts );

		update_option( 'dominoform_db_version', self::DB_VERSION );
	}
}
