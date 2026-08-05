<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Frontend_Survey {
	public function init() {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'survey_template_redirect' ) );
	}

	public function add_rewrite_rules() {
		$settings = get_option('dominoform_global_settings', array());
		$slug = isset($settings['surveySlug']) && !empty($settings['surveySlug']) ? $settings['surveySlug'] : 'survey';
		
		add_rewrite_rule(
			'^' . $slug . '/([^/]+)/?$',
			'index.php?dominoform_view=survey&dominoform_slug=$matches[1]',
			'top'
		);
	}

	public function register_query_vars( $vars ) {
		$vars[] = 'dominoform_view';
		$vars[] = 'dominoform_id';
		$vars[] = 'dominoform_slug';
		return $vars;
	}

	public function survey_template_redirect() {
		$view = get_query_var( 'dominoform_view' );
		if ( empty( $view ) && isset( $_GET['dominoform_view'] ) ) {
			$view = sanitize_text_field( $_GET['dominoform_view'] );
		}

		if ( $view !== 'survey' ) return;

		$form_id = get_query_var( 'dominoform_id' );
		$form_slug = get_query_var( 'dominoform_slug' );

		if ( ! empty( $form_slug ) ) {
			$post = get_page_by_path( $form_slug, OBJECT, 'dominoform' );
			if ( $post ) {
				$form_id = $post->ID;
			} else if ( is_numeric( $form_slug ) ) {
				$p = get_post( intval( $form_slug ) );
				if ( $p && $p->post_type === 'dominoform' ) {
					$form_id = $p->ID;
				}
			}
		} else if ( empty( $form_id ) && isset( $_GET['dominoform_id'] ) ) {
			$form_id = intval( $_GET['dominoform_id'] );
		}

		if ( $form_id ) {
			$this->render_standalone_survey( $form_id );
			exit;
		}
	}

	private function render_standalone_survey( $form_id ) {
		$form_id = intval( $form_id );
		if ( ! $form_id ) wp_die( 'Invalid Survey ID' );

		$post = get_post( $form_id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			wp_die( 'Survey not found' );
		}

		$script_path = DOMINOFORM_PATH . 'assets/frontend.js';
		$script_url  = DOMINOFORM_URL . 'assets/frontend.js';

		if ( file_exists( $script_path ) ) {
			wp_enqueue_script( 'dominoform-frontend', $script_url, array( 'wp-element' ), filemtime( $script_path ), true );
			wp_localize_script( 'dominoform-frontend', 'dominoFormFrontendData', array(
				'apiUrl'  => rest_url( 'dominoform/v1/' ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
			) );
		}

		$title = esc_html( $post->post_title );
		
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo $title; ?> - <?php bloginfo( 'name' ); ?></title>
			<?php wp_head(); ?>
			<style>
				html, body { margin: 0; padding: 0; min-height: 100vh; background-color: #f3f4f6; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
				.dominoform-standalone-survey { padding: 40px 20px; }
				.dominoform-survey-page { max-width: 800px; margin: 0 auto; }
				.dominoform-frontend-root { min-height: 400px; display: flex; flex-direction: column; justify-content: center; }
			</style>
		</head>
		<body class="dominoform-standalone-survey">
			<div class="dominoform-survey-page">
				<div class="dominoform-frontend-root" data-form-id="<?php echo esc_attr( $form_id ); ?>"></div>
			</div>
			<?php wp_footer(); ?>
		</body>
		</html>
		<?php
	}
}
