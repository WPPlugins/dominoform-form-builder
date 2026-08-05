<?php
/**
 * Plugin Name:       DominoForm - Form Builder
 * Plugin URI:        https://dominopress.com/plugin/dominoform-form-builder/
 * Description:       A professional form builder for WordPress built with React and Chakra UI.
 * Version:           1.1.0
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

define( 'DOMINOFORM_VERSION', '1.1.0' );
define( 'DOMINOFORM_PATH', plugin_dir_path( __FILE__ ) );
define( 'DOMINOFORM_URL', plugin_dir_url( __FILE__ ) );

// Load Dependencies
require_once DOMINOFORM_PATH . 'includes/class-dominoform-license.php';
require_once DOMINOFORM_PATH . 'includes/class-dominoform-db.php';
require_once DOMINOFORM_PATH . 'includes/class-dominoform-cpt.php';
require_once DOMINOFORM_PATH . 'includes/class-dominoform-admin.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-contact.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-survey.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-poll.php';
require_once DOMINOFORM_PATH . 'includes/frontend/class-dominoform-frontend-quiz.php';
require_once DOMINOFORM_PATH . 'includes/api/class-dominoform-rest-forms.php';
require_once DOMINOFORM_PATH . 'includes/api/class-dominoform-rest-entries.php';
require_once DOMINOFORM_PATH . 'includes/api/class-dominoform-rest-settings.php';

class DominoForm_Plugin {

	public function __construct() {
		register_activation_hook( __FILE__, array( 'DominoForm_DB', 'activate' ) );
		
		add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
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
	}
}

new DominoForm_Plugin();
