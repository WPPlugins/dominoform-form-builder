<?php
/**
 * Plugin Name:       DominoForm - Form Builder
 * Plugin URI:        https://dominopress.com/plugin/dominoform-form-builder/
 * Description:       All-in-one form builder for WordPress: contact forms, surveys, live polls and timed quizzes/exams with grading, analytics and CSV export.
 * Version:           1.3.4
 * Author:            DominoPress
 * Author URI:        https://dominopress.com
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dominoform-form-builder
 * Domain Path:       /languages
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

define( 'DOMINOFORM_VERSION', '1.3.4' );
define( 'DOMINOFORM_PATH', plugin_dir_path( __FILE__ ) );
define( 'DOMINOFORM_URL', plugin_dir_url( __FILE__ ) );
define( 'DOMINOFORM_BASENAME', plugin_basename( __FILE__ ) );

// Load Dependencies
require_once DOMINOFORM_PATH . 'includes/class-dominoform-license.php';
require_once DOMINOFORM_PATH . 'includes/class-dominoform-db.php';
require_once DOMINOFORM_PATH . 'includes/class-dominoform-global-settings.php';
require_once DOMINOFORM_PATH . 'includes/class-dominoform-cpt.php';
require_once DOMINOFORM_PATH . 'includes/class-dominoform-admin.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-contact.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-survey.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-poll.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-quiz.php';
require_once DOMINOFORM_PATH . 'includes/quiz/class-dominoform-quiz-scoring.php';
require_once DOMINOFORM_PATH . 'includes/quiz/class-dominoform-question-bank.php';
require_once DOMINOFORM_PATH . 'includes/quiz/class-dominoform-bulk-importer.php';
require_once DOMINOFORM_PATH . 'includes/certificate/class-dominoform-certificate-pdf.php';
require_once DOMINOFORM_PATH . 'includes/certificate/class-dominoform-certificate.php';
require_once DOMINOFORM_PATH . 'includes/api/class-dominoform-rest-forms.php';
require_once DOMINOFORM_PATH . 'includes/api/class-dominoform-rest-entries.php';
require_once DOMINOFORM_PATH . 'includes/api/class-dominoform-rest-settings.php';
require_once DOMINOFORM_PATH . 'includes/api/class-dominoform-rest-quiz.php';

class DominoForm_Plugin {

	public function __construct() {
		$this->fix_rest_route_query();
		register_activation_hook( __FILE__, array( 'DominoForm_DB', 'activate' ) );
		register_deactivation_hook( __FILE__, function () {
			wp_clear_scheduled_hook( DominoForm_Global_Settings::PURGE_HOOK );
		} );
		
		add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
		add_action( 'plugins_loaded', array( 'DominoForm_DB', 'init' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Initialize Modules
		$cpt = new DominoForm_CPT();
		$cpt->init();

		$admin = new DominoForm_Admin();
		$admin->init();

		$frontend_contact = new DominoForm_Frontend_Contact();
		$frontend_contact->init();

		$frontend_survey = new DominoForm_Frontend_Survey();
		$frontend_survey->init();

		$frontend_poll = new DominoForm_Frontend_Poll();
		$frontend_poll->init();

		$frontend_quiz = new DominoForm_Frontend_Quiz();
		$frontend_quiz->init();

		DominoForm_Certificate::init();
		DominoForm_Global_Settings::init();
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'dominoform-form-builder', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}

	public function register_rest_routes() {
		$forms_api = new DominoForm_Rest_Forms();
		$forms_api->init();

		$entries_api = new DominoForm_Rest_Entries();
		$entries_api->init();

		$settings_api = new DominoForm_Rest_Settings();
		$settings_api->init();

		$quiz_api = new DominoForm_Rest_Quiz();
		$quiz_api->init();
	}

	/**
	 * Fix plain permalinks where query parameters are erroneously appended with ?
	 * into rest_route (e.g. index.php?rest_route=/dominoform/v1/forms?type=survey).
	 */
	public function fix_rest_route_query() {
		if ( isset( $_GET['rest_route'] ) && strpos( $_GET['rest_route'], '?' ) !== false ) {
			list( $clean_route, $query_string ) = explode( '?', $_GET['rest_route'], 2 );
			$_GET['rest_route']     = $clean_route;
			$_REQUEST['rest_route'] = $clean_route;

			if ( ! empty( $query_string ) ) {
				parse_str( $query_string, $extra_params );
				foreach ( $extra_params as $key => $val ) {
					if ( ! isset( $_GET[ $key ] ) ) {
						$_GET[ $key ] = $val;
					}
					if ( ! isset( $_REQUEST[ $key ] ) ) {
						$_REQUEST[ $key ] = $val;
					}
				}
			}
		}
	}
}

new DominoForm_Plugin();
