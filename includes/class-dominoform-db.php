<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_DB {
	public static function activate() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'dominoform_entries';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			form_id mediumint(9) NOT NULL,
			user_id mediumint(9) DEFAULT 0 NOT NULL,
			entry_data longtext NOT NULL,
			score float DEFAULT 0 NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";

		require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
		dbDelta( $sql );
	}
}
