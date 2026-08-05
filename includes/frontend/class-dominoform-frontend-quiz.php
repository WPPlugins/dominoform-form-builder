<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Frontend_Quiz {
	public function init() {
		// Quizzes can also use the standalone page renderer
		add_action( 'template_redirect', array( $this, 'quiz_template_redirect' ) );
	}

	public function quiz_template_redirect() {
		$form_id = get_query_var( 'dominoform_id' );
		$view = get_query_var( 'dominoform_view' );

		if ( empty( $form_id ) ) {
			$form_id = isset( $_GET['dominoform_id'] ) ? intval( $_GET['dominoform_id'] ) : 0;
			$view = isset( $_GET['dominoform_view'] ) ? sanitize_text_field( $_GET['dominoform_view'] ) : '';
		}

		if ( $form_id && $view === 'quiz' ) {
			$this->render_standalone_quiz( $form_id );
			exit;
		}
	}

	private function render_standalone_quiz( $form_id ) {
		$form_id = intval( $form_id );
		if ( ! $form_id ) wp_die( 'Invalid Quiz ID' );

		$post = get_post( $form_id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			wp_die( 'Quiz not found' );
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
				.dominoform-standalone-quiz { padding: 40px 20px; }
				.dominoform-quiz-page { max-width: 800px; margin: 0 auto; }
				.dominoform-frontend-root { min-height: 400px; display: flex; flex-direction: column; justify-content: center; }
			</style>
		</head>
		<body class="dominoform-standalone-quiz">
			<div class="dominoform-quiz-page">
				<div class="dominoform-frontend-root" data-form-id="<?php echo esc_attr( $form_id ); ?>"></div>
			</div>
			<?php wp_footer(); ?>
		</body>
		</html>
		<?php
	}
}
