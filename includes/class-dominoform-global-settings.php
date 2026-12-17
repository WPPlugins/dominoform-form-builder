<?php
/**
 * Read access to DominoForm > Settings (the `dominoform_global_settings` option) and the
 * behaviour those settings switch on: spam challenge checks, blocked IPs / email domains,
 * the client IP used for logging and vote limits, data retention, and email branding.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DominoForm_Global_Settings {

	const PURGE_HOOK = 'dominoform_purge_old_entries';

	/** Cloudflare's published edge ranges (https://www.cloudflare.com/ips/). */
	private static $cloudflare_ranges = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
		'2a06:98c0::/29', '2c0f:f248::/32',
	);

	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'print_public_config' ), 1 );
		add_action( self::PURGE_HOOK, array( __CLASS__, 'purge_old_entries' ) );
		add_action( 'init', array( __CLASS__, 'ensure_purge_schedule' ) );
	}

	/** All settings merged over their defaults. */
	public static function all() {
		$saved    = get_option( 'dominoform_global_settings', array() );
		$defaults = class_exists( 'DominoForm_Rest_Settings' ) ? DominoForm_Rest_Settings::get_defaults() : array();
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/** Values the public form scripts need. Secret keys never leave the server. */
	public static function public_config() {
		$s    = self::all();
		$type = isset( $s['spamProtectionType'] ) ? $s['spamProtectionType'] : 'honeypot';
		$site_key = '';
		if ( in_array( $type, array( 'recaptcha_v2', 'recaptcha_v3' ), true ) ) {
			$site_key = (string) $s['recaptchaSiteKey'];
		} elseif ( $type === 'turnstile' ) {
			$site_key = (string) $s['turnstileSiteKey'];
		}
		if ( ! self::spam_challenge_active() ) {
			$type     = 'honeypot';
			$site_key = '';
		}
		return array(
			'spamProtectionType'    => $type,
			'spamSiteKey'           => $site_key,
			'enableHoneypot'        => $s['enableHoneypot'] !== false,
			'pollResultsVisibility' => $s['pollResultsVisibility'],
			'pollAnimation'         => $s['pollAnimation'] !== false,
			'enableFrontendCSS'     => $s['enableFrontendCSS'] !== false,
			'maxUploadSizeMB'       => max( 1, intval( $s['maxUploadSizeMB'] ) ),
			'allowedFileTypes'      => (string) $s['allowedFileTypes'],
			'surveyAutoAdvance'     => $s['surveyAutoAdvance'] !== false,
		);
	}

	public static function print_public_config() {
		if ( wp_script_is( 'dominoform-frontend', 'enqueued' ) ) {
			wp_add_inline_script(
				'dominoform-frontend',
				'window.dominoFormPublicConfig = ' . wp_json_encode( self::public_config() ) . ';',
				'before'
			);
		}
	}

	/** A reCAPTCHA / Turnstile check runs only when its type is chosen and both keys are filled in. */
	public static function spam_challenge_active() {
		$s    = self::all();
		$type = isset( $s['spamProtectionType'] ) ? $s['spamProtectionType'] : 'honeypot';
		if ( in_array( $type, array( 'recaptcha_v2', 'recaptcha_v3' ), true ) ) {
			return ! empty( $s['recaptchaSiteKey'] ) && ! empty( $s['recaptchaSecretKey'] );
		}
		if ( $type === 'turnstile' ) {
			return ! empty( $s['turnstileSiteKey'] ) && ! empty( $s['turnstileSecretKey'] );
		}
		return false;
	}

	/**
	 * Verifies the reCAPTCHA / Turnstile token sent with a public submission.
	 *
	 * @return true|WP_Error
	 */
	public static function verify_spam_token( $token, $ip ) {
		if ( ! self::spam_challenge_active() ) {
			return true;
		}
		$s     = self::all();
		$type  = $s['spamProtectionType'];
		$token = is_string( $token ) ? trim( $token ) : '';
		if ( $token === '' ) {
			return new WP_Error( 'captcha_required', 'Please complete the security check before submitting.', array( 'status' => 400 ) );
		}

		if ( $type === 'turnstile' ) {
			$url    = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
			$secret = $s['turnstileSecretKey'];
		} else {
			$url    = 'https://www.google.com/recaptcha/api/siteverify';
			$secret = $s['recaptchaSecretKey'];
		}

		$response = wp_remote_post( $url, array(
			'timeout' => 10,
			'body'    => array(
				'secret'   => $secret,
				'response' => $token,
				'remoteip' => $ip,
			),
		) );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'captcha_unavailable', 'The security check could not be verified right now. Please try again.', array( 'status' => 503 ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['success'] ) ) {
			return new WP_Error( 'captcha_failed', 'The security check failed. Please try again.', array( 'status' => 400 ) );
		}
		if ( $type === 'recaptcha_v3' ) {
			$threshold = (float) apply_filters( 'dominoform_recaptcha_v3_threshold', 0.5 );
			if ( isset( $body['score'] ) && (float) $body['score'] < $threshold ) {
				return new WP_Error( 'captcha_failed', 'Your submission was flagged as automated. Please try again.', array( 'status' => 400 ) );
			}
		}
		return true;
	}

	/**
	 * The visitor's IP. REMOTE_ADDR is used unless the request came through a proxy we can trust:
	 * Cloudflare's edge (CF-Connecting-IP) or a reverse proxy on a private/loopback address
	 * (X-Real-IP / first X-Forwarded-For entry). Forwarded headers from anywhere else are ignored,
	 * because any client can send them.
	 */
	public static function client_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
		$ip     = $remote;

		if ( $remote !== '' && filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::ip_in_ranges( $remote, self::$cloudflare_ranges ) ) {
				$cf = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
				if ( filter_var( $cf, FILTER_VALIDATE_IP ) ) {
					$ip = $cf;
				}
			} elseif ( ! filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				$candidates = array();
				if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
					$candidates[] = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) );
				}
				if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
					$parts        = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
					$candidates[] = $parts[0];
				}
				foreach ( $candidates as $c ) {
					$c = trim( $c );
					if ( filter_var( $c, FILTER_VALIDATE_IP ) ) {
						$ip = $c;
						break;
					}
				}
			}
		}

		if ( $ip === '' ) {
			$ip = '127.0.0.1';
		}
		return (string) apply_filters( 'dominoform_client_ip', $ip, $remote );
	}

	public static function ip_in_ranges( $ip, $ranges ) {
		foreach ( $ranges as $range ) {
			if ( self::ip_matches( $ip, $range ) ) {
				return true;
			}
		}
		return false;
	}

	/** Exact IP, trailing wildcard (203.0.113.*) or CIDR (203.0.113.0/24, 2001:db8::/32). */
	public static function ip_matches( $ip, $rule ) {
		$rule = trim( $rule );
		if ( $rule === '' ) {
			return false;
		}
		if ( strpos( $rule, '*' ) !== false ) {
			$prefix = rtrim( substr( $rule, 0, strpos( $rule, '*' ) ), '.:' );
			return $prefix !== '' && strpos( $ip, $prefix ) === 0;
		}
		if ( strpos( $rule, '/' ) === false ) {
			return strcasecmp( $ip, $rule ) === 0;
		}
		list( $subnet, $bits ) = explode( '/', $rule, 2 );
		$ip_bin     = @inet_pton( $ip );
		$subnet_bin = @inet_pton( $subnet );
		if ( $ip_bin === false || $subnet_bin === false || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}
		$bits = intval( $bits );
		$max  = strlen( $ip_bin ) * 8;
		if ( $bits < 0 || $bits > $max ) {
			return false;
		}
		$bytes = intdiv( $bits, 8 );
		$rem   = $bits % 8;
		if ( $bytes && substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
			return false;
		}
		if ( $rem ) {
			$mask = chr( ( 0xff << ( 8 - $rem ) ) & 0xff );
			return ( $ip_bin[ $bytes ] & $mask ) === ( $subnet_bin[ $bytes ] & $mask );
		}
		return true;
	}

	private static function split_list( $value ) {
		$items = preg_split( '/[\s,;]+/', (string) $value );
		return array_values( array_filter( array_map( 'trim', $items ) ) );
	}

	public static function is_ip_blocked( $ip ) {
		return self::ip_in_ranges( $ip, self::split_list( self::get( 'blockedIps', '' ) ) );
	}

	/**
	 * True when any email address in the submission uses a blocked domain. A rule matches the
	 * domain itself and its subdomains; a leading "@" or "*." is allowed.
	 */
	public static function has_blocked_email_domain( $data ) {
		$rules = array();
		foreach ( self::split_list( self::get( 'blockedDomains', '' ) ) as $r ) {
			$r = strtolower( ltrim( $r, '@*.' ) );
			if ( $r !== '' ) {
				$rules[] = $r;
			}
		}
		if ( empty( $rules ) || ! is_array( $data ) ) {
			return false;
		}
		$found = false;
		array_walk_recursive( $data, function ( $v ) use ( $rules, &$found ) {
			if ( $found || ! is_string( $v ) ) {
				return;
			}
			$v = trim( $v );
			if ( ! is_email( $v ) ) {
				return;
			}
			$domain = strtolower( substr( strrchr( $v, '@' ), 1 ) );
			foreach ( $rules as $rule ) {
				if ( $domain === $rule || substr( $domain, -strlen( '.' . $rule ) ) === '.' . $rule ) {
					$found = true;
					return;
				}
			}
		} );
		return $found;
	}

	public static function ensure_purge_schedule() {
		$days = intval( self::get( 'dataRetentionDays', 0 ) );
		$next = wp_next_scheduled( self::PURGE_HOOK );
		if ( $days > 0 && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		} elseif ( $days <= 0 && $next ) {
			wp_clear_scheduled_hook( self::PURGE_HOOK );
		}
	}

	/** Deletes form, survey and poll entries older than the retention window. */
	public static function purge_old_entries() {
		global $wpdb;
		$days = intval( self::get( 'dataRetentionDays', 0 ) );
		if ( $days <= 0 ) {
			return 0;
		}
		$table  = $wpdb->prefix . 'dominoform_entries';
		$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( $days * DAY_IN_SECONDS ) );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_at < %s", $cutoff ) );
	}

	/** From name for outgoing form emails when the form doesn't set one. */
	public static function default_from_name() {
		$name = trim( (string) self::get( 'defaultFromName', '' ) );
		return $name !== '' ? sanitize_text_field( $name ) : get_bloginfo( 'name' );
	}

	/** Adds the global logo and footer text to an HTML email body. */
	public static function brand_html_email( $html ) {
		$logo   = esc_url( (string) self::get( 'emailLogoUrl', '' ) );
		$footer = trim( (string) self::get( 'emailFooterText', '' ) );

		if ( $logo !== '' ) {
			$img  = "<div style='text-align: center; margin: 0 0 20px 0;'><img src='" . $logo . "' alt='' style='max-height: 60px; max-width: 220px;' /></div>";
			$html = preg_replace( '/(<body[^>]*>)/i', '$1' . $img, $html, 1, $count );
			if ( ! $count ) {
				$html = $img . $html;
			}
		}
		if ( $footer !== '' ) {
			$foot = "<p style='margin-top: 25px; font-size: 12px; color: #9ca3af; text-align: center;'>" . esc_html( $footer ) . "</p>";
			$html = preg_replace( '/(<\/body>)/i', $foot . '$1', $html, 1, $count );
			if ( ! $count ) {
				$html .= $foot;
			}
		}
		return $html;
	}

	public static function wants_plain_text_email() {
		return self::get( 'emailTemplateStyle', 'modern_card' ) === 'plain_text';
	}

	/** Turns one of our HTML emails into readable plain text. */
	public static function html_to_text( $html ) {
		$text = preg_replace( '/<br\s*\/?>/i', "\n", $html );
		$text = preg_replace( '/<\/(p|div|h[1-6]|tr|table)>/i', "\n", $text );
		$text = preg_replace( '/<\/td>\s*<td[^>]*>/i', ': ', $text );
		$text = preg_replace( '/<hr[^>]*>/i', "\n----\n", $text );
		$text = preg_replace_callback( '/<a [^>]*href=[\'"]([^\'"]+)[\'"][^>]*>(.*?)<\/a>/is', function ( $m ) {
			return wp_strip_all_tags( $m[2] ) . ' (' . $m[1] . ')';
		}, $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/[ \t]+/", ' ', $text );
		$text = preg_replace( "/\n\s*\n\s*\n+/", "\n\n", $text );
		return trim( $text );
	}

	/**
	 * Applies the global email style to a message about to be sent.
	 *
	 * @param string $html    Full HTML body.
	 * @param array  $headers Headers; the Content-Type line is replaced for plain text.
	 * @return array [ body, headers ]
	 */
	public static function prepare_email( $html, $headers ) {
		$html = self::brand_html_email( $html );
		if ( ! self::wants_plain_text_email() ) {
			return array( $html, $headers );
		}
		$headers = array_values( array_filter( $headers, function ( $h ) {
			return stripos( $h, 'Content-Type:' ) !== 0;
		} ) );
		$headers[] = 'Content-Type: text/plain; charset=UTF-8';
		return array( self::html_to_text( $html ), $headers );
	}
}
