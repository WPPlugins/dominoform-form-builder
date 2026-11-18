<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Frontend_Poll {
	public function init() {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'poll_template_redirect' ) );
		add_shortcode( 'dominoform_poll', array( $this, 'render_poll_shortcode' ) );
	}

	public function add_rewrite_rules() {
		$settings = get_option('dominoform_global_settings', array());
		$slug = isset($settings['pollSlug']) && !empty($settings['pollSlug']) ? $settings['pollSlug'] : 'poll';
		
		add_rewrite_rule(
			'^' . $slug . '/([^/]+)/?$',
			'index.php?dominoform_view=poll&dominoform_slug=$matches[1]',
			'top'
		);
	}

	public function register_query_vars( $vars ) {
		if ( ! in_array( 'dominoform_view', $vars ) ) {
			$vars[] = 'dominoform_view';
		}
		if ( ! in_array( 'dominoform_id', $vars ) ) {
			$vars[] = 'dominoform_id';
		}
		if ( ! in_array( 'dominoform_slug', $vars ) ) {
			$vars[] = 'dominoform_slug';
		}
		return $vars;
	}

	public function render_poll_shortcode( $atts ) {
		$atts = shortcode_atts( array(
			'id' => 0,
		), $atts, 'dominoform_poll' );

		$form_id = intval( $atts['id'] );
		if ( ! $form_id ) return 'Invalid Poll ID';

		$post = get_post( $form_id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			return '<!-- DominoForm: Poll not found -->';
		}

		// Treat every non-published status (draft, pending, private, trash) as unpublished.
		if ( $post->post_status !== 'publish' ) {
			if ( current_user_can( 'edit_post', $form_id ) ) {
				return '<div style="padding: 16px 20px; border: 1px dashed #f59e0b; border-radius: 12px; background: #fef3c7; color: #92400e; font-size: 13px; text-align: center; margin: 16px 0;"><strong>🔒 Poll in Draft Mode:</strong> Shortcode embedding is disabled until this poll is published. Please use the <strong>Preview</strong> feature inside the Polls Dashboard to view this poll.</div>';
			}
			return '<!-- DominoForm: Poll is unpublished (draft) -->';
		}

		if ( $post->post_status === 'publish' && ! current_user_can( 'edit_post', $form_id ) ) {
			$views = (int) get_post_meta( $form_id, '_dominoform_views_count', true );
			update_post_meta( $form_id, '_dominoform_views_count', $views + 1 );
		}

		$schema_raw = get_post_meta( $form_id, '_dominoform_schema', true );
		if ( is_string( $schema_raw ) ) {
			$schema = json_decode( $schema_raw, true );
			if ( is_string( $schema ) ) {
				$schema = json_decode( $schema, true );
			}
		} else {
			$schema = $schema_raw;
		}
		if ( ! is_array( $schema ) ) {
			$schema = array();
		}

		// This schema is embedded in public HTML, so strip admin-only settings (recipients, webhooks).
		$schema = DominoForm_Rest_Forms::sanitize_schema_for_public( $schema );
		$this->enqueue_frontend_assets( $form_id, $schema );

		return '<div class="dominoform-frontend-root" data-form-id="' . esc_attr( $form_id ) . '" data-initial-schema="' . esc_attr( wp_json_encode( $schema ) ) . '"></div>';
	}

	public function poll_template_redirect() {
		$view = get_query_var( 'dominoform_view' );
		if ( empty( $view ) && isset( $_GET['dominoform_view'] ) ) {
			$view = sanitize_text_field( wp_unslash( $_GET['dominoform_view'] ) );
		}

		if ( $view !== 'poll' ) return;

		$form_id = get_query_var( 'dominoform_id' );
		$form_slug = get_query_var( 'dominoform_slug' );

		if ( ! empty( $form_slug ) ) {
			$post = get_page_by_path( $form_slug, OBJECT, 'dominoform' );
			if ( $post ) {
				$form_id = $post->ID;
			}
		} else if ( empty( $form_id ) && isset( $_GET['dominoform_id'] ) ) {
			$form_id = intval( $_GET['dominoform_id'] );
		}

		if ( $form_id ) {
			$this->render_standalone_poll( $form_id );
			exit;
		}
	}

	private function enqueue_frontend_assets( $form_id = 0, $schema = null ) {
		$script_path = DOMINOFORM_PATH . 'assets/frontend.js';
		$script_url  = DOMINOFORM_URL . 'assets/frontend.js';

		if ( file_exists( $script_path ) ) {
			wp_enqueue_script( 'dominoform-frontend', $script_url, array( 'wp-element' ), filemtime( $script_path ), true );
			wp_localize_script( 'dominoform-frontend', 'dominoFormFrontendData', array(
				'apiUrl'        => rest_url( 'dominoform/v1/' ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'rootUrl'       => home_url(),
				'loginUrl'      => wp_login_url(),
				'initialFormId' => $form_id,
				'initialSchema' => $schema,
				'user'          => is_user_logged_in() ? array(
					'id'    => get_current_user_id(),
					'name'  => wp_get_current_user()->display_name,
					'email' => wp_get_current_user()->user_email,
				) : null,
			) );
		}
	}

	private function render_standalone_poll( $form_id ) {
		$form_id = intval( $form_id );
		if ( ! $form_id ) wp_die( 'Invalid Poll ID' );

		$post = get_post( $form_id );
		if ( ! $post || $post->post_type !== 'dominoform' ) {
			wp_die( 'Poll not found' );
		}

		// Treat every non-published status (draft, pending, private, trash) as unpublished.
		if ( $post->post_status !== 'publish' ) {
			$dashboard_url = admin_url( 'admin.php?page=dominoform_poll' );
			$is_editor     = current_user_can( 'edit_post', $form_id );
			?>
			<!DOCTYPE html>
			<html <?php language_attributes(); ?>>
			<head>
				<meta charset="<?php bloginfo( 'charset' ); ?>">
				<meta name="viewport" content="width=device-width, initial-scale=1">
				<title>Poll in Draft Mode - <?php bloginfo( 'name' ); ?></title>
				<style>
					body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f8fafc; display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; box-sizing: border-box; color: #1e293b; }
					.card { max-width: 500px; width: 100%; background: #ffffff; border-radius: 24px; padding: 44px 32px; text-align: center; box-shadow: 0 10px 25px -5px rgba(0,0,0,0.06); border: 1px solid #e2e8f0; }
					.icon { width: 64px; height: 64px; background: #fef3c7; color: #d97706; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px auto; font-size: 28px; }
					h2 { font-size: 22px; font-weight: 800; color: #0f172a; margin: 0 0 10px 0; }
					p { font-size: 14px; color: #64748b; line-height: 1.6; margin: 0 0 24px 0; }
					.btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; background: #3b82f6; color: #ffffff; padding: 12px 24px; border-radius: 12px; font-size: 14px; font-weight: 700; text-decoration: none; transition: background 0.2s; }
					.btn:hover { background: #2563eb; }
					.badge { display: inline-block; background: #fef3c7; color: #92400e; padding: 4px 12px; border-radius: 9999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 12px; }
				</style>
			</head>
			<body>
				<div class="card">
					<div class="icon">🔒</div>
					<span class="badge">Draft Status (Unpublished)</span>
					<h2><?php echo esc_html( $post->post_title ); ?></h2>
					<p>
						<?php if ( $is_editor ) : ?>
							Direct voting links and shortcodes are inactive while this poll is in draft status. Please use the <strong>Preview</strong> feature inside the Polls Dashboard to view this poll.
						<?php else : ?>
							This poll is currently in draft mode and is not active for voting. Please check back later once published.
						<?php endif; ?>
					</p>
					<?php if ( $is_editor ) : ?>
						<a href="<?php echo esc_url( $dashboard_url ); ?>" class="btn">
							Open Polls Dashboard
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

		$schema_raw = get_post_meta( $form_id, '_dominoform_schema', true );
		if ( is_string( $schema_raw ) ) {
			$schema = json_decode( $schema_raw, true );
			if ( is_string( $schema ) ) {
				$schema = json_decode( $schema, true );
			}
		} else {
			$schema = $schema_raw;
		}
		if ( ! is_array( $schema ) ) {
			$schema = array();
		}

		// This schema is embedded in public HTML, so strip admin-only settings (recipients, webhooks).
		$schema = DominoForm_Rest_Forms::sanitize_schema_for_public( $schema );
		$this->enqueue_frontend_assets( $form_id, $schema );

		$title = esc_html( $post->post_title );
		$options = ! empty( $schema['fields'][0]['options'] ) ? $schema['fields'][0]['options'] : array();
		$poll_question = ! empty( $schema['fields'][0]['label'] ) ? $schema['fields'][0]['label'] : $post->post_title;
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo $title; ?> - <?php bloginfo( 'name' ); ?></title>
			<?php wp_head(); ?>
			<style>
				html, body {
					margin: 0;
					padding: 0;
					min-height: 100vh;
					background-color: #f8fafc;
					font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
					color: #0f172a;
				}
				.dominoform-standalone-poll {
					padding: 48px 20px;
					background-color: #f8fafc;
					min-height: 100vh;
					display: flex;
					flex-direction: column;
					align-items: center;
					justify-content: center;
					box-sizing: border-box;
				}
				.dominoform-poll-page {
					max-width: 640px;
					width: 100%;
					margin: 0 auto;
				}
				.dominoform-frontend-root {
					width: 100%;
				}
				.dominoform-standalone-poll p,
				.dominoform-poll-page p,
				.dominoform-frontend-root p,
				.dominoform-frontend-root .chakra-text {
					margin: 0 !important;
					margin-bottom: 0 !important;
				}
			</style>
		</head>
		<body class="dominoform-standalone-poll">
			<div class="dominoform-poll-page">
				<div class="dominoform-frontend-root" data-form-id="<?php echo esc_attr( $form_id ); ?>" data-initial-schema="<?php echo esc_attr( wp_json_encode( $schema ) ); ?>">
					<!-- Instant Server-Rendered Poll Skeleton (Paints immediately with HTML) -->
					<div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:24px;padding:32px;box-shadow:0 10px 25px -5px rgba(0,0,0,0.05);max-width:640px;margin:0 auto;box-sizing:border-box;">
						<div style="font-size:18px;font-weight:800;color:#0f172a;margin-bottom:20px;line-height:1.4;">
							<?php echo esc_html( $poll_question ); ?>
						</div>
						<div style="display:flex;flex-direction:column;gap:12px;">
							<?php if ( ! empty( $options ) && is_array( $options ) ) : ?>
								<?php foreach ( array_slice( $options, 0, 6 ) as $opt ) :
									$opt_label = is_array( $opt ) ? ( $opt['label'] ?? '' ) : (string) $opt;
								?>
									<div style="padding:14px 18px;border:1.5px solid #e2e8f0;border-radius:14px;background:#f8fafc;color:#334155;font-size:14px;font-weight:600;display:flex;align-items:center;gap:12px;">
										<span style="width:18px;height:18px;border-radius:50%;border:2px solid #cbd5e1;display:inline-block;flex-shrink:0;"></span>
										<span><?php echo esc_html( $opt_label ); ?></span>
									</div>
								<?php endforeach; ?>
							<?php endif; ?>
						</div>
					</div>
				</div>
			</div>
			<?php wp_footer(); ?>
		</body>
		</html>
		<?php
	}
}
