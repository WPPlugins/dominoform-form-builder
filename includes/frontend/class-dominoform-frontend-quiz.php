<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Frontend_Quiz {
	public function init() {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'quiz_template_redirect' ) );
		add_shortcode( 'dominoform_quiz', array( $this, 'render_quiz_shortcode' ) );
	}

	public function add_rewrite_rules() {
		$settings = get_option( 'dominoform_global_settings', array() );
		$slug     = ! empty( $settings['quizSlug'] ) ? sanitize_title( $settings['quizSlug'] ) : 'quiz';

		add_rewrite_rule(
			'^' . $slug . '/([^/]+)/?$',
			'index.php?dominoform_view=quiz&dominoform_slug=$matches[1]',
			'top'
		);
	}

	public function register_query_vars( $vars ) {
		$vars[] = 'dominoform_view';
		$vars[] = 'dominoform_id';
		$vars[] = 'dominoform_slug';
		return $vars;
	}

	public function render_quiz_shortcode( $atts ) {
		$atts = shortcode_atts( array(
			'id' => 0,
		), $atts, 'dominoform_quiz' );

		$form_id = intval( $atts['id'] );
		if ( ! $form_id ) {
			return '<!-- DominoForm Quiz: Invalid Quiz ID -->';
		}

		$post = get_post( $form_id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			return '<!-- DominoForm: Quiz not found -->';
		}

		// Treat every non-published status (draft, pending, private, trash) as unpublished.
		if ( $post->post_status !== 'publish' ) {
			if ( current_user_can( 'edit_post', $form_id ) ) {
				return '<div style="padding: 16px 20px; border: 1px dashed #f59e0b; border-radius: 12px; background: #fef3c7; color: #92400e; font-size: 13px; text-align: center; margin: 16px 0;"><strong>🔒 Quiz in Draft Mode:</strong> Shortcode embedding is disabled until this quiz/exam is published. Please use the <strong>Preview</strong> feature inside the Quiz Builder to test the exam.</div>';
			}
			return '<!-- DominoForm: Quiz is unpublished (draft) -->';
		}

		$views = (int) get_post_meta( $form_id, '_dominoform_views_count', true );
		update_post_meta( $form_id, '_dominoform_views_count', $views + 1 );

		$script_path = DOMINOFORM_PATH . 'assets/frontend.js';
		$script_url  = DOMINOFORM_URL . 'assets/frontend.js';

		if ( file_exists( $script_path ) ) {
			wp_enqueue_script(
				'dominoform-frontend',
				$script_url,
				array( 'wp-element' ),
				file_exists( $script_path ) ? filemtime( $script_path ) : DOMINOFORM_VERSION,
				true
			);

			wp_localize_script( 'dominoform-frontend', 'dominoFormFrontendData', array(
				'apiUrl'  => rest_url( 'dominoform/v1/' ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'rootUrl' => home_url(),
				'user'    => is_user_logged_in() ? array(
					'id'    => get_current_user_id(),
					'name'  => wp_get_current_user()->display_name,
					'email' => wp_get_current_user()->user_email,
				) : null,
			) );
		}

		return '<div class="dominoform-frontend-root" data-form-id="' . esc_attr( $form_id ) . '"></div>';
	}

	public function quiz_template_redirect() {
		$view = get_query_var( 'dominoform_view' );
		if ( empty( $view ) && isset( $_GET['dominoform_view'] ) ) {
			$view = sanitize_text_field( wp_unslash( $_GET['dominoform_view'] ) );
		}

		if ( $view !== 'quiz' ) {
			return;
		}

		$form_id   = get_query_var( 'dominoform_id' );
		$form_slug = get_query_var( 'dominoform_slug' );

		if ( ! empty( $form_slug ) ) {
			$posts = get_posts( array(
				'name'           => sanitize_title( $form_slug ),
				'post_type'      => 'dominoform',
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 1,
			) );
			if ( ! empty( $posts ) ) {
				$form_id = $posts[0]->ID;
			} elseif ( is_numeric( $form_slug ) ) {
				$p = get_post( intval( $form_slug ) );
				if ( $p && $p->post_type === 'dominoform' ) {
					$form_id = $p->ID;
				}
			}
		} elseif ( empty( $form_id ) && isset( $_GET['dominoform_id'] ) ) {
			$form_id = intval( $_GET['dominoform_id'] );
		}

		if ( $form_id ) {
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

		// Treat every non-published status (draft, pending, private, trash) as unpublished.
		if ( $post->post_status !== 'publish' ) {
			$builder_url = admin_url( 'admin.php?page=dominoform_quiz#/builder/' . $form_id );
			$is_editor   = current_user_can( 'edit_post', $form_id );
			?>
			<!DOCTYPE html>
			<html <?php language_attributes(); ?>>
			<head>
				<meta charset="<?php bloginfo( 'charset' ); ?>">
				<meta name="viewport" content="width=device-width, initial-scale=1">
				<title>Quiz in Draft Mode - <?php bloginfo( 'name' ); ?></title>
				<style>
					body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f8fafc; display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; box-sizing: border-box; }
					.card { max-width: 520px; width: 100%; background: #ffffff; border-radius: 20px; padding: 44px 32px; text-align: center; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.05), 0 10px 10px -5px rgba(0,0,0,0.04); border: 1px solid #e2e8f0; }
					.icon { width: 64px; height: 64px; background: #fef3c7; color: #d97706; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px auto; font-size: 28px; }
					h2 { font-size: 22px; font-weight: 800; color: #1e293b; margin: 0 0 10px 0; letter-spacing: -0.02em; }
					p { font-size: 14px; color: #64748b; line-height: 1.6; margin: 0 0 24px 0; }
					.btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; background: #8b5cf6; color: #ffffff; padding: 12px 24px; border-radius: 12px; font-size: 14px; font-weight: 700; text-decoration: none; transition: background 0.2s; }
					.btn:hover { background: #7c3aed; }
					.badge { display: inline-block; background: #fef3c7; color: #b45309; padding: 4px 10px; border-radius: 9999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 12px; }
				</style>
			</head>
			<body>
				<div class="card">
					<div class="icon">🔒</div>
					<span class="badge">Draft Status (Unpublished)</span>
					<h2><?php echo esc_html( $post->post_title ); ?></h2>
					<p>
						<?php if ( $is_editor ) : ?>
							Direct examination links and shortcodes are inactive while this quiz is in draft status. Please use the <strong>Preview</strong> button inside the Quiz Builder to test and review your quiz.
						<?php else : ?>
							This quiz/exam is currently in draft mode and is not available for candidates. Please check back later once published.
						<?php endif; ?>
					</p>
					<?php if ( $is_editor ) : ?>
						<a href="<?php echo esc_url( $builder_url ); ?>" class="btn">
							Open in Quiz Builder
						</a>
					<?php endif; ?>
				</div>
			</body>
			</html>
			<?php
			exit;
		}

		if ( $post->post_status === 'publish' && ! current_user_can( 'edit_post', $form_id ) ) {
			$views = (int) get_post_meta( $form_id, '_dominoform_views_count', true );
			update_post_meta( $form_id, '_dominoform_views_count', $views + 1 );
		}

		$script_path = DOMINOFORM_PATH . 'assets/frontend.js';
		$script_url  = DOMINOFORM_URL . 'assets/frontend.js';

		if ( file_exists( $script_path ) ) {
			wp_enqueue_script( 'dominoform-frontend', $script_url, array( 'wp-element' ), filemtime( $script_path ), true );
			wp_localize_script( 'dominoform-frontend', 'dominoFormFrontendData', array(
				'apiUrl'  => rest_url( 'dominoform/v1/' ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'rootUrl' => home_url(),
				'user'    => is_user_logged_in() ? array(
					'id'    => get_current_user_id(),
					'name'  => wp_get_current_user()->display_name,
					'email' => wp_get_current_user()->user_email,
				) : null,
			) );
		}

		// The schema is stored as a JSON string; it must be decoded before reading settings
		// (previously it was never decoded, so the institution name never reached the title).
		$schema = get_post_meta( $form_id, '_dominoform_schema', true );
		if ( is_string( $schema ) ) {
			$schema = json_decode( $schema, true );
		}
		if ( ! is_array( $schema ) ) {
			$schema = array();
		}
		$settings = ! empty( $schema['quiz_settings'] ) ? $schema['quiz_settings'] : ( ! empty( $schema['settings'] ) ? $schema['settings'] : array() );
		$institution_name = ! empty( $settings['institutionName'] ) ? $settings['institutionName'] : ( ! empty( $settings['institution_name'] ) ? $settings['institution_name'] : '' );

		$title = esc_html( $post->post_title );
		$doc_title = $institution_name ? $title . ' - ' . esc_html( $institution_name ) : $title;
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo $doc_title; ?> - <?php bloginfo( 'name' ); ?></title>
			<?php wp_head(); ?>
			<style>
				html, body {
					margin: 0;
					padding: 0;
					min-height: 100vh;
					background-color: #f8fafc;
					font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
					overflow-x: hidden;
					box-sizing: border-box;
				}
				*, *::before, *::after {
					box-sizing: border-box;
				}
				.dominoform-standalone-quiz {
					padding: 30px 15px;
					width: 100%;
					max-width: 100vw;
				}
				@media (max-width: 640px) {
					.dominoform-standalone-quiz {
						padding: 8px 4px;
					}
				}
				.dominoform-quiz-page {
					max-width: 960px;
					margin: 0 auto;
					width: 100%;
					overflow-x: hidden;
					box-sizing: border-box;
				}
				.dominoform-frontend-root {
					min-height: 450px;
					display: flex;
					flex-direction: column;
					justify-content: center;
					width: 100%;
					overflow-x: hidden;
				}
			</style>
		</head>
		<body class="dominoform-standalone-quiz">
			<div class="dominoform-quiz-page">
				<?php if ( $post->post_status === 'draft' ) : ?>
					<div style="background: #fef3c7; border: 1px solid #f59e0b; color: #92400e; padding: 12px 20px; border-radius: 12px; margin-bottom: 24px; font-size: 13px; font-weight: 600; text-align: center; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
						⚠️ <strong>Preview Mode:</strong> This quiz / examination is currently in <strong>DRAFT</strong> status (unpublished). Only instructors/editors can view it.
					</div>
				<?php endif; ?>
				<div class="dominoform-frontend-root" data-form-id="<?php echo esc_attr( $form_id ); ?>"></div>
			</div>
			<?php wp_footer(); ?>
		</body>
		</html>
		<?php
	}
}
