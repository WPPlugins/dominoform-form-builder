<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Admin {
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_menu', array( $this, 'hide_freemius_submenus' ), 9999 );
		add_action( 'admin_head', array( $this, 'hide_freemius_menu_css' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		add_action( 'admin_notices', array( $this, 'display_admin_notices' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'add_dashboard_widget' ) );
		add_action( 'admin_init', array( $this, 'handle_mark_read' ) );

		$basename = defined( 'DOMINOFORM_BASENAME' ) ? DOMINOFORM_BASENAME : plugin_basename( dirname( __DIR__ ) . '/dominoform-form-builder.php' );
		add_filter( 'plugin_action_links_' . $basename, array( $this, 'add_plugin_action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . $basename, array( $this, 'add_plugin_action_links' ) );
	}

	/**
	 * Check whether the DominoForm Pro campaign is currently active (until 2027).
	 *
	 * @return bool
	 */
	private function is_campaign_active() {
		return current_time( 'Y-m-d H:i:s' ) < '2027-01-01 00:00:00';
	}

	/**
	 * Build the DominoForm Pro URL with the current site passed as `ref`.
	 *
	 * @return string
	 */
	private function get_pro_upgrade_url() {
		$base_url = 'https://dominopress.com/plugin/dominoform-form-builder';
		$site_ref = preg_replace( '#^https?://#i', '', untrailingslashit( home_url() ) );
		$site_ref = ltrim( (string) $site_ref, ':/' );

		if ( empty( $site_ref ) ) {
			return $base_url;
		}

		return add_query_arg( 'ref', $site_ref, $base_url );
	}

	/**
	 * Add custom action links on plugins.php (Settings & Upgrade/Campaign button for free users).
	 *
	 * @param array $links Current plugin action links.
	 * @return array
	 */
	public function add_plugin_action_links( $links ) {
		$custom = array(
			'settings' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=dominoform' ) ),
				esc_html__( 'Settings', 'dominoform-form-builder' )
			),
		);

		$links = array_merge( $custom, (array) $links );

		if ( class_exists( 'DominoForm_License' ) && ! DominoForm_License::is_pro() ) {
			$campaign_active = $this->is_campaign_active();
			$cta_label       = $campaign_active
				? '<span style="font-size: 11px; line-height: 1;">🔥</span> ' . esc_html__( 'Claim 50% OFF', 'dominoform-form-builder' )
				: '<span style="font-size: 11px; line-height: 1;">⚡</span> ' . esc_html__( 'Upgrade to Pro', 'dominoform-form-builder' );

			$upgrade_btn = sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer" class="dominoform-upgrade-pro-btn" style="%2$s" onmouseover="%3$s" onmouseout="%4$s">%5$s</a>',
				esc_url( $this->get_pro_upgrade_url() ),
				'background: linear-gradient(135deg, #f59e0b 0%, #ea580c 100%); color: #ffffff !important; font-weight: 700; padding: 2px 8px; border-radius: 4px; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; font-size: 11px; vertical-align: middle; box-shadow: 0 1px 2px rgba(234, 88, 12, 0.25); line-height: 1.4;',
				'this.style.background=\'linear-gradient(135deg, #d97706 0%, #c2410c 100%)\'; this.style.boxShadow=\'0 2px 4px rgba(234, 88, 12, 0.35)\';',
				'this.style.background=\'linear-gradient(135deg, #f59e0b 0%, #ea580c 100%)\'; this.style.boxShadow=\'0 1px 2px rgba(234, 88, 12, 0.25)\';',
				$cta_label
			);

			if ( isset( $links['deactivate'] ) ) {
				$pos = array_search( 'deactivate', array_keys( $links ), true );
				if ( false !== $pos ) {
					$before = array_slice( $links, 0, $pos + 1, true );
					$after  = array_slice( $links, $pos + 1, null, true );
					$links  = $before + array( 'upgrade_to_pro' => $upgrade_btn ) + $after;
				} else {
					$links['upgrade_to_pro'] = $upgrade_btn;
				}
			} else {
				$links['upgrade_to_pro'] = $upgrade_btn;
			}
		}

		return $links;
	}

	public function hide_freemius_submenus() {
		remove_submenu_page( 'dominoform', 'dominoform-account' );
		remove_submenu_page( 'dominoform', 'dominoform-pricing' );
		remove_submenu_page( 'dominoform', 'dominoform-affiliation' );
		remove_submenu_page( 'dominoform', 'dominoform-contact' );
	}

	public function hide_freemius_menu_css() {
		echo '<style>
			#adminmenu a[href*="page=dominoform-account"],
			#adminmenu a[href*="page=dominoform-pricing"],
			#adminmenu a[href*="page=dominoform-affiliation"] {
				display: none !important;
			}
			.dominoform-upgrade-pro-btn:hover {
				background: linear-gradient(135deg, #d97706 0%, #c2410c 100%) !important;
				color: #ffffff !important;
			}
		</style>';
	}

	public function register_menu() {
		$unread = (int) get_option( 'dominoform_unread_submissions_count', 0 );
		$badge  = $unread > 0 ? ' <span class="update-plugins count-' . absint( $unread ) . '"><span class="plugin-count">' . absint( $unread ) . '</span></span>' : '';

		add_menu_page(
			__( 'DominoForm', 'dominoform-form-builder' ),
			__( 'DominoForm', 'dominoform-form-builder' ) . $badge,
			'manage_options',
			'dominoform',
			array( $this, 'render_admin_page' ),
			'dashicons-feedback',
			26
		);
		add_submenu_page( 'dominoform', __( 'Dashboard', 'dominoform-form-builder' ), __( 'Dashboard', 'dominoform-form-builder' ), 'manage_options', 'dominoform', array( $this, 'render_admin_page' ) );
		add_submenu_page( 'dominoform', __( 'Contact Forms', 'dominoform-form-builder' ), __( 'Contact Forms', 'dominoform-form-builder' ), 'manage_options', 'dominoform_contact', array( $this, 'render_admin_page' ) );
		add_submenu_page( 'dominoform', __( 'Surveys', 'dominoform-form-builder' ), __( 'Surveys', 'dominoform-form-builder' ), 'manage_options', 'dominoform_survey', array( $this, 'render_admin_page' ) );
		add_submenu_page( 'dominoform', __( 'Polls', 'dominoform-form-builder' ), __( 'Polls', 'dominoform-form-builder' ), 'manage_options', 'dominoform_poll', array( $this, 'render_admin_page' ) );
		add_submenu_page( 'dominoform', __( 'Quiz / Exam', 'dominoform-form-builder' ), __( 'Quiz / Exam', 'dominoform-form-builder' ), 'manage_options', 'dominoform_quiz', array( $this, 'render_admin_page' ) );
		add_submenu_page( 'dominoform', __( 'Submissions', 'dominoform-form-builder' ), __( 'Submissions', 'dominoform-form-builder' ) . $badge, 'manage_options', 'dominoform_submissions', array( $this, 'render_admin_page' ) );
		add_submenu_page( 'dominoform', __( 'Settings', 'dominoform-form-builder' ), __( 'Settings', 'dominoform-form-builder' ), 'manage_options', 'dominoform_settings', array( $this, 'render_admin_page' ) );

		// Hidden submenu aliases with hyphens so URLs with hyphens never error
		add_submenu_page( null, '', '', 'manage_options', 'dominoform-quiz', array( $this, 'render_admin_page' ) );
		add_submenu_page( null, '', '', 'manage_options', 'dominoform-survey', array( $this, 'render_admin_page' ) );
		add_submenu_page( null, '', '', 'manage_options', 'dominoform-poll', array( $this, 'render_admin_page' ) );
	}

	public function handle_mark_read() {
		// admin_init fires before the menu capability check, so verify the user can actually view submissions.
		if ( isset( $_GET['page'] ) && 'dominoform_submissions' === sanitize_text_field( wp_unslash( $_GET['page'] ) ) && current_user_can( 'manage_options' ) ) {
			update_option( 'dominoform_unread_submissions_count', 0 );
		}
	}

	public function display_admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) return;
		if ( isset( $_GET['page'] ) && strpos( sanitize_text_field( wp_unslash( $_GET['page'] ) ), 'dominoform' ) !== false ) return;
		
		$unread = (int) get_option( 'dominoform_unread_submissions_count', 0 );
		if ( $unread <= 0 ) return;

		$latest = get_option( 'dominoform_latest_submission_info', array() );
		$title  = ! empty( $latest['form_title'] ) ? $latest['form_title'] : 'Your Forms';
		$type   = ! empty( $latest['form_type'] ) ? ucfirst( $latest['form_type'] ) : 'Form';
		$url    = admin_url( 'admin.php?page=dominoform_submissions' );
		
		echo '<div class="notice notice-info is-dismissible" style="border-left: 4px solid #7c3aed; padding: 12px 15px; background: #faf5ff; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); margin: 15px 0;">';
		echo '<p style="font-size: 14px; margin: 0; color: #1e1b4b;"><strong style="color: #6b21a8;">🎉 DominoForm Notification:</strong> You have <strong>' . absint( $unread ) . '</strong> new unread submission(s)! Latest response received from <strong>' . esc_html( $title ) . '</strong> (' . esc_html( $type ) . '). <a href="' . esc_url( $url ) . '" class="button button-primary button-small" style="background: #7c3aed; border-color: #6d28d9; margin-left: 12px; font-weight: 600; border-radius: 6px;">Open Submissions Dashboard &rarr;</a></p>';
		echo '</div>';
	}

	public function add_dashboard_widget() {
		wp_add_dashboard_widget(
			'dominoform_dashboard_widget',
			'📊 DominoForm — Recent Submissions & Analytics',
			array( $this, 'render_dashboard_widget' )
		);
	}

	public function render_dashboard_widget() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'dominoform_entries';
		$total_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table_name" );
		$recent = $wpdb->get_results( "SELECT * FROM $table_name ORDER BY created_at DESC LIMIT 5", ARRAY_A );
		$unread = (int) get_option( 'dominoform_unread_submissions_count', 0 );
		
		echo '<div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Oxygen-Sans, Ubuntu, Cantarell, \'Helvetica Neue\', sans-serif;">';
		echo '<div style="display: flex; justify-content: space-between; align-items: center; background: #faf5ff; padding: 14px 16px; border-radius: 10px; border: 1px solid #e9d8fd; margin-bottom: 16px;">';
		echo '<div><span style="font-size: 26px; font-weight: 800; color: #6b21a8; line-height: 1;">' . absint( $total_count ) . '</span><br><span style="font-size: 12px; font-weight: 600; color: #737373; text-transform: uppercase; letter-spacing: 0.5px;">Total Responses</span></div>';
		if ( $unread > 0 ) {
			echo '<span style="background: #ef4444; color: white; padding: 5px 12px; border-radius: 20px; font-weight: 700; font-size: 12px; box-shadow: 0 2px 4px rgba(239, 68, 68, 0.3);">' . absint( $unread ) . ' New Unread!</span>';
		} else {
			echo '<span style="background: #10b981; color: white; padding: 5px 12px; border-radius: 20px; font-weight: 700; font-size: 12px;">Up to Date</span>';
		}
		echo '</div>';
		
		if ( empty( $recent ) ) {
			echo '<p style="color: #737373; text-align: center; padding: 20px 0; font-size: 13px;">No submissions recorded yet.</p>';
		} else {
			echo '<p style="font-weight: 700; font-size: 13px; margin-bottom: 10px; color: #374151;">Recent Entries:</p>';
			echo '<ul style="margin: 0; padding: 0; list-style: none;">';
			foreach ( $recent as $row ) {
				$post = get_post( $row['form_id'] );
				$form_title = $post ? $post->post_title : 'Deleted Form';
				$schema = get_post_meta( $row['form_id'], '_dominoform_schema', true );
				$schema = is_string( $schema ) ? json_decode( $schema, true ) : $schema;
				$type = ( is_array( $schema ) && isset( $schema['type'] ) ) ? ucfirst( $schema['type'] ) : 'Form';
				echo '<li style="padding: 10px 0; border-bottom: 1px solid #f3f4f6; display: flex; justify-content: space-between; align-items: center;">';
				echo '<span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 65%;"><strong>' . esc_html( $form_title ) . '</strong> <span style="color: #6b7280; font-size: 11px; font-weight: 600;">[' . esc_html( $type ) . ']</span></span>';
				echo '<span style="color: #9ca3af; font-size: 11px; flex-shrink: 0;">' . esc_html( date_i18n( 'M j, Y H:i', strtotime( $row['created_at'] ) ) ) . '</span>';
				echo '</li>';
			}
			echo '</ul>';
		}
		echo '<div style="margin-top: 18px; text-align: right;">';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=dominoform_submissions' ) ) . '" class="button button-primary" style="background: #7c3aed; border-color: #6d28d9; padding: 4px 14px; height: auto; font-weight: 600; border-radius: 6px;">Open Submissions Dashboard &rarr;</a>';
		echo '</div>';
		echo '</div>';
	}

	public function enqueue_admin_scripts( $hook ) {
		if ( strpos( $hook, 'dominoform' ) === false ) {
			return;
		}

		wp_enqueue_media();

		$script_path = DOMINOFORM_PATH . 'assets/admin.js';
		$script_url  = DOMINOFORM_URL . 'assets/admin.js';

		if ( file_exists( $script_path ) ) {
			wp_enqueue_script(
				'dominoform-admin',
				$script_url,
				array( 'wp-element' ),
				filemtime( $script_path ),
				true
			);

			wp_localize_script( 'dominoform-admin', 'dominoFormData', array(
				'rootUrl'            => home_url(),
				'apiUrl'             => rest_url( 'dominoform/v1/' ),
				'nonce'              => wp_create_nonce( 'wp_rest' ),
				'currentPage'        => isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : 'dominoform',
				'isPro'              => DominoForm_License::is_pro(),
				'showCampaignBanner' => ! DominoForm_License::is_pro() && $this->is_campaign_active(),
				// Public URL bases and Global Settings defaults the builders use for new items and links.
				'slugs'              => array(
					'survey' => DominoForm_Global_Settings::get( 'surveySlug', 'survey' ) ?: 'survey',
					'quiz'   => DominoForm_Global_Settings::get( 'quizSlug', 'quiz' ) ?: 'quiz',
					'poll'   => DominoForm_Global_Settings::get( 'pollSlug', 'poll' ) ?: 'poll',
				),
				'defaults'           => array(
					'quizPassingScore'    => intval( DominoForm_Global_Settings::get( 'quizDefaultPassingScore', 60 ) ),
					'quizDuration'        => intval( DominoForm_Global_Settings::get( 'quizDefaultDuration', 30 ) ),
					'quizAntiCheat'       => DominoForm_Global_Settings::get( 'quizAntiCheatDefault', true ) !== false,
					'quizNegative'        => (bool) DominoForm_Global_Settings::get( 'quizNegativeDefault', false ),
					'quizShuffleOptions'  => DominoForm_Global_Settings::get( 'quizShuffleOptionsDefault', true ) !== false,
					'quizCertificate'     => (bool) DominoForm_Global_Settings::get( 'quizCertificateEnabled', false ),
					'surveyProgressBar'   => DominoForm_Global_Settings::get( 'surveyProgressBar', 'percentage' ),
					'surveyAutoAdvance'   => DominoForm_Global_Settings::get( 'surveyAutoAdvance', true ) !== false,
					'pollVoteRestriction' => DominoForm_Global_Settings::get( 'pollVoteRestriction', 'ip_and_cookie' ),
					'pollResultsVisibility' => DominoForm_Global_Settings::get( 'pollResultsVisibility', 'after_vote' ),
					'pollAnimation'       => DominoForm_Global_Settings::get( 'pollAnimation', true ) !== false,
				),
			) );

			echo '<style>
				#wpfooter { display: none !important; }
				#wpbody-content { padding-bottom: 0 !important; }
				html, body, #wpwrap, #wpbody, #wpbody-content {
					overflow: visible !important;
					height: auto !important;
					min-height: 100vh;
				}
				#dominoform-admin-root { min-height: 100vh; }
				#dominoform-admin-root select,
				.chakra-portal select,
				select.chakra-select,
				.chakra-select,
				.chakra-select__wrapper select {
					max-width: 100% !important;
					width: 100% !important;
					background-image: none !important;
					-webkit-appearance: none !important;
					-moz-appearance: none !important;
					appearance: none !important;
				}
			</style>';
		}
	}

	public function render_admin_page() {
		echo '<div id="dominoform-admin-root"></div>';
	}
}
