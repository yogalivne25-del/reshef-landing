<?php
/**
 * Plugin Name: Z-Credit – תשלום הרשמה לקורס
 * Description: טופס הרשמה לקורס עם תשלום בעמוד המאובטח של Z-Credit (WebCheckout). שורטקוד: [zcredit_course_form]
 * Version: 1.0.3
 * Requires PHP: 7.4
 * Text Domain: zcp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZCP_Course_Payment {

	const OPT      = 'zcp_settings';
	const CPT      = 'zcp_order';
	const API_BASE = 'https://pci.zcredit.co.il/webcheckout/api/WebCheckout/';

	private static $last_http = '';

	private static function log( $msg ) {
		$log = (array) get_option( 'zcp_log', array() );
		array_unshift( $log, current_time( 'mysql' ) . ' – ' . $msg );
		update_option( 'zcp_log', array_slice( $log, 0, 10 ), false );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt' ) );
		add_shortcode( 'zcredit_course_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_nopriv_zcp_pay', array( __CLASS__, 'handle_pay' ) );
		add_action( 'admin_post_zcp_pay', array( __CLASS__, 'handle_pay' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'manage_' . self::CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::CPT . '_posts_custom_column', array( __CLASS__, 'column_value' ), 10, 2 );
	}

	/* ---------- settings ---------- */

	public static function defaults() {
		return array(
			'key'              => '',
			'course_name'      => 'קורס ליטיגציה מעשית',
			'price'            => '',
			'max_installments' => 1,
			'success_url'      => '',
			'failure_url'      => '',
			'notify_email'     => get_option( 'admin_email' ),
			'create_invoice'   => 0,
			'button_text'      => 'להרשמה ותשלום',
		);
	}

	public static function opt( $name ) {
		$o = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		if ( 'key' === $name && defined( 'ZCREDIT_KEY' ) && ZCREDIT_KEY ) {
			return ZCREDIT_KEY; // מומלץ: להגדיר את המפתח ב-wp-config.php
		}
		return isset( $o[ $name ] ) ? $o[ $name ] : '';
	}

	public static function admin_menu() {
		add_options_page( 'תשלום Z-Credit', 'תשלום Z-Credit', 'manage_options', 'zcp', array( __CLASS__, 'settings_page' ) );
	}

	public static function register_settings() {
		register_setting( 'zcp', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$old = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		$out = array();
		// שדה ריק = לא לשנות את המפתח השמור.
		$out['key']              = ( isset( $in['key'] ) && '' !== trim( $in['key'] ) ) ? sanitize_text_field( $in['key'] ) : $old['key'];
		$out['course_name']      = sanitize_text_field( $in['course_name'] ?? '' );
		$out['price']            = is_numeric( $in['price'] ?? '' ) ? round( (float) $in['price'], 2 ) : '';
		$out['max_installments'] = max( 1, min( 36, (int) ( $in['max_installments'] ?? 1 ) ) );
		$out['success_url']      = esc_url_raw( $in['success_url'] ?? '' );
		$out['failure_url']      = esc_url_raw( $in['failure_url'] ?? '' );
		$out['notify_email']     = sanitize_email( $in['notify_email'] ?? '' );
		$out['create_invoice']   = empty( $in['create_invoice'] ) ? 0 : 1;
		$out['button_text']      = sanitize_text_field( $in['button_text'] ?? '' );
		return $out;
	}

	public static function settings_page() {
		$o        = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		$has_key  = '' !== self::opt( 'key' );
		$callback = rest_url( 'zcp/v1/callback' );
		?>
		<div class="wrap" dir="rtl">
			<h1>תשלום Z-Credit – הרשמה לקורס</h1>
			<p>שורטקוד לעמוד ההרשמה: <code>[zcredit_course_form]</code> &nbsp;|&nbsp; כתובת Callback (נשלחת אוטומטית): <code><?php echo esc_html( $callback ); ?></code></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'zcp' ); ?>
				<table class="form-table">
					<tr><th>מפתח WebCheckout (Key)</th><td>
						<?php if ( defined( 'ZCREDIT_KEY' ) && ZCREDIT_KEY ) : ?>
							<em>מוגדר ב-wp-config.php ✓</em>
						<?php else : ?>
							<input type="password" name="<?php echo esc_attr( self::OPT ); ?>[key]" value="" class="regular-text" autocomplete="off" placeholder="<?php echo $has_key ? 'שמור. השאר ריק כדי לא לשנות' : ''; ?>">
							<p class="description">מומלץ במקום זה: <code>define( 'ZCREDIT_KEY', '...' );</code> ב-wp-config.php</p>
						<?php endif; ?>
					</td></tr>
					<tr><th>שם הקורס (יופיע בעמוד התשלום)</th><td><input name="<?php echo esc_attr( self::OPT ); ?>[course_name]" value="<?php echo esc_attr( $o['course_name'] ); ?>" class="regular-text"></td></tr>
					<tr><th>מחיר בש"ח (כולל מע"מ)</th><td><input name="<?php echo esc_attr( self::OPT ); ?>[price]" value="<?php echo esc_attr( $o['price'] ); ?>" type="number" step="0.01" min="0"></td></tr>
					<tr><th>מקסימום תשלומים</th><td><input name="<?php echo esc_attr( self::OPT ); ?>[max_installments]" value="<?php echo esc_attr( $o['max_installments'] ); ?>" type="number" min="1" max="36"> <span class="description">1 = תשלום אחד</span></td></tr>
					<tr><th>עמוד תודה אחרי תשלום</th><td><input name="<?php echo esc_attr( self::OPT ); ?>[success_url]" value="<?php echo esc_attr( $o['success_url'] ); ?>" class="regular-text" placeholder="https://reshef-adv.co.il/..."></td></tr>
					<tr><th>עמוד אחרי כישלון (רשות)</th><td><input name="<?php echo esc_attr( self::OPT ); ?>[failure_url]" value="<?php echo esc_attr( $o['failure_url'] ); ?>" class="regular-text"></td></tr>
					<tr><th>מייל להתראה על הרשמה</th><td><input name="<?php echo esc_attr( self::OPT ); ?>[notify_email]" value="<?php echo esc_attr( $o['notify_email'] ); ?>" class="regular-text"></td></tr>
					<tr><th>הפקת חשבונית אוטומטית</th><td><label><input type="checkbox" name="<?php echo esc_attr( self::OPT ); ?>[create_invoice]" value="1" <?php checked( $o['create_invoice'], 1 ); ?>> רק אם מודול החשבוניות פעיל במסוף</label></td></tr>
					<tr><th>טקסט הכפתור</th><td><input name="<?php echo esc_attr( self::OPT ); ?>[button_text]" value="<?php echo esc_attr( $o['button_text'] ); ?>" class="regular-text"></td></tr>
				</table>
				<?php submit_button( 'שמירה' ); ?>
			</form>
			<h2>יומן שגיאות אחרונות</h2>
			<?php $log = (array) get_option( 'zcp_log', array() ); ?>
			<?php if ( $log ) : ?><ul><?php foreach ( $log as $l ) : ?><li><?php echo esc_html( $l ); ?></li><?php endforeach; ?></ul><?php else : ?><p>אין שגיאות.</p><?php endif; ?>
			<p>ההרשמות נשמרות תחת <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . self::CPT ) ); ?>">הרשמות לקורס</a>.</p>
		</div>
		<?php
	}

	/* ---------- orders (registrations) ---------- */

	public static function register_cpt() {
		register_post_type(
			self::CPT,
			array(
				'labels'          => array( 'name' => 'הרשמות לקורס', 'singular_name' => 'הרשמה' ),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'menu_icon'       => 'dashicons-money-alt',
				'supports'        => array( 'title', 'custom-fields' ),
				'capability_type' => 'post',
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'    => true,
			)
		);
	}

	public static function columns( $cols ) {
		return array(
			'cb'         => $cols['cb'],
			'title'      => 'שם',
			'zcp_phone'  => 'טלפון',
			'zcp_email'  => 'מייל',
			'zcp_status' => 'סטטוס',
			'zcp_total'  => 'סכום',
			'date'       => 'תאריך',
		);
	}

	public static function column_value( $col, $id ) {
		$map = array(
			'zcp_phone'  => '_zcp_phone',
			'zcp_email'  => '_zcp_email',
			'zcp_total'  => '_zcp_total',
		);
		if ( 'zcp_status' === $col ) {
			$s = get_post_meta( $id, '_zcp_status', true );
			echo 'paid' === $s ? '<strong style="color:#0a7d2c">שולם ✓</strong>' : esc_html( 'pending' === $s ? 'ממתין לתשלום' : $s );
		} elseif ( isset( $map[ $col ] ) ) {
			echo esc_html( get_post_meta( $id, $map[ $col ], true ) );
		}
	}

	/* ---------- front-end form ---------- */

	public static function shortcode() {
		if ( '' === self::opt( 'key' ) || ! is_numeric( self::opt( 'price' ) ) || (float) self::opt( 'price' ) <= 0 ) {
			return current_user_can( 'manage_options' ) ? '<p>[Z-Credit: חסר מפתח או מחיר בהגדרות]</p>' : '';
		}
		$err = isset( $_GET['zcp_error'] ) ? '<p class="zcp-error" role="alert">לא הצלחנו לפתוח את עמוד התשלום. נסה שוב, או צור איתנו קשר.</p>' : '';
		ob_start();
		?>
		<form class="zcp-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" dir="rtl">
			<?php echo $err; // phpcs:ignore ?>
			<input type="hidden" name="action" value="zcp_pay">
			<?php wp_nonce_field( 'zcp_pay', 'zcp_nonce' ); ?>
			<p><label>שם מלא<br><input type="text" name="zcp_name" required maxlength="80" autocomplete="name"></label></p>
			<p><label>טלפון<br><input type="tel" name="zcp_phone" required maxlength="20" autocomplete="tel" inputmode="tel"></label></p>
			<p><label>מייל<br><input type="email" name="zcp_email" required maxlength="120" autocomplete="email"></label></p>
			<div style="display:none" aria-hidden="true"><input type="text" name="zcp_hp_x7" value="" tabindex="-1" autocomplete="new-password"></div>
			<input type="hidden" name="zcp_back" value="<?php echo esc_url( get_permalink() ); ?>">
			<p><button type="submit"><?php echo esc_html( self::opt( 'button_text' ) ); ?></button></p>
			<p class="zcp-note">התשלום מתבצע בעמוד המאובטח של Z-Credit.</p>
		</form>
		<?php
		return ob_get_clean();
	}

	public static function handle_pay() {
		$back = isset( $_POST['zcp_back'] ) ? esc_url_raw( wp_unslash( $_POST['zcp_back'] ) ) : home_url( '/' );
		$back = wp_validate_redirect( $back, home_url( '/' ) );
		$fail = add_query_arg( 'zcp_error', '1', $back );

		if ( ! isset( $_POST['zcp_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['zcp_nonce'] ) ), 'zcp_pay' ) ) {
			self::log( 'nonce לא תקין (כנראה קאש בעמוד ההרשמה)' );
			wp_safe_redirect( $fail );
			exit;
		}
		if ( ! empty( $_POST['zcp_hp_x7'] ) ) { // honeypot
			self::log( 'honeypot: נחסם כבוט' );
			wp_safe_redirect( $back );
			exit;
		}

		$name  = sanitize_text_field( wp_unslash( $_POST['zcp_name'] ?? '' ) );
		$phone = preg_replace( '/[^0-9+\-]/', '', wp_unslash( $_POST['zcp_phone'] ?? '' ) );
		$email = sanitize_email( wp_unslash( $_POST['zcp_email'] ?? '' ) );
		$price = (float) self::opt( 'price' );
		$key   = self::opt( 'key' );

		if ( '' === $name || strlen( $phone ) < 9 || ! is_email( $email ) || $price <= 0 || '' === $key ) {
			self::log( 'נתונים חסרים/לא תקינים (שם, טלפון 9+ ספרות, מייל, מחיר או מפתח)' );
			wp_safe_redirect( $fail );
			exit;
		}

		$order_id = wp_insert_post(
			array(
				'post_type'   => self::CPT,
				'post_status' => 'publish',
				'post_title'  => $name,
			),
			true
		);
		if ( is_wp_error( $order_id ) ) {
			wp_safe_redirect( $fail );
			exit;
		}
		update_post_meta( $order_id, '_zcp_phone', $phone );
		update_post_meta( $order_id, '_zcp_email', $email );
		update_post_meta( $order_id, '_zcp_price', $price );
		update_post_meta( $order_id, '_zcp_status', 'pending' );

		$max  = (int) self::opt( 'max_installments' );
		$body = array(
			'Key'           => $key,
			'Local'         => 'He',
			'UniqueId'      => 'zcp-' . $order_id,
			'SuccessUrl'    => self::opt( 'success_url' ) ? self::opt( 'success_url' ) : home_url( '/' ),
			'CallbackUrl'   => rest_url( 'zcp/v1/callback' ),
			'PaymentType'   => 'regular',
			'CreateInvoice' => (bool) self::opt( 'create_invoice' ),
			'ShowCart'      => true,
			'Installments'  => $max > 1
				? array( 'Type' => 'regular', 'MinQuantity' => 1, 'MaxQuantity' => $max )
				: array( 'Type' => 'none' ),
			'Customer'      => array(
				'Name'        => $name,
				'Email'       => $email,
				'PhoneNumber' => $phone,
				'Attributes'  => array(
					'HolderId'    => 'required',
					'Name'        => 'required',
					'PhoneNumber' => 'required',
					'Email'       => 'required',
				),
			),
			'CartItems'     => array(
				array(
					'Amount'   => $price,
					'Currency' => 'ILS',
					'Name'     => self::opt( 'course_name' ),
					'Quantity' => 1,
				),
			),
		);
		if ( self::opt( 'failure_url' ) ) {
			$body['FailureRedirectUrl'] = self::opt( 'failure_url' );
			$body['NumberOfFailures']   = 3;
		}

		$res = self::api( 'CreateSession', $body );
		if ( ! $res || ! empty( $res['HasError'] ) || empty( $res['SessionUrl'] ) || empty( $res['SessionId'] ) ) {
			update_post_meta( $order_id, '_zcp_status', 'error' );
			$why = ( $res ? ( ( $res['ReturnCode'] ?? '' ) . ' ' . ( $res['ReturnMessage'] ?? '' ) . ' ' ) : 'אין תשובה תקינה. ' ) . '[' . self::$last_http . ']';
			update_post_meta( $order_id, '_zcp_error', $why );
			self::log( 'CreateSession נכשל: ' . $why );
			wp_safe_redirect( $fail );
			exit;
		}

		update_post_meta( $order_id, '_zcp_session', sanitize_text_field( $res['SessionId'] ) );
		wp_redirect( esc_url_raw( $res['SessionUrl'] ) ); // עמוד התשלום של Z-Credit (דומיין חיצוני)
		exit;
	}

	/* ---------- callback from Z-Credit ---------- */

	public static function register_routes() {
		register_rest_route(
			'zcp/v1',
			'/callback',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'callback' ),
				'permission_callback' => '__return_true', // אין חתימה: מאמתים מול GetSessionStatus
			)
		);
	}

	public static function callback( WP_REST_Request $req ) {
		$data = $req->get_json_params();
		if ( empty( $data ) ) {
			$data = json_decode( $req->get_body(), true );
		}
		if ( empty( $data ) ) {
			$data = $req->get_body_params();
		}
		$session = sanitize_text_field( $data['SessionId'] ?? '' );
		if ( '' === $session ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}

		$orders = get_posts(
			array(
				'post_type'      => self::CPT,
				'post_status'    => 'any',
				'meta_key'       => '_zcp_session',
				'meta_value'     => $session,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( empty( $orders ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 404 );
		}
		$order_id = (int) $orders[0];
		if ( 'paid' === get_post_meta( $order_id, '_zcp_status', true ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 ); // כבר טופל (Z-Credit שולח שוב עד 5 פעמים)
		}

		// אימות אמיתי מול Z-Credit. לא סומכים על גוף ה-callback.
		$st = self::api( 'GetSessionStatus', array( 'Key' => self::opt( 'key' ), 'SessionId' => $session ) );
		if ( ! $st || ! empty( $st['HasError'] ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 502 ); // יגרום ל-Z-Credit לנסות שוב
		}
		if ( empty( $st['TransactionSuccess'] ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'paid' => false ), 200 );
		}

		$cb    = ! empty( $st['CallBackJSON'] ) ? json_decode( $st['CallBackJSON'], true ) : array();
		$cb    = is_array( $cb ) ? $cb : array();
		$total = isset( $cb['Total'] ) ? (float) $cb['Total'] : 0.0;
		$price = (float) get_post_meta( $order_id, '_zcp_price', true );

		update_post_meta( $order_id, '_zcp_total', $total );
		update_post_meta( $order_id, '_zcp_reference', sanitize_text_field( $cb['ReferenceNumber'] ?? '' ) );
		update_post_meta( $order_id, '_zcp_approval', sanitize_text_field( $cb['ApprovalNumber'] ?? '' ) );
		update_post_meta( $order_id, '_zcp_installments', (int) ( $cb['Installments'] ?? 1 ) );
		update_post_meta( $order_id, '_zcp_card_last4', sanitize_text_field( $cb['CardNum'] ?? '' ) );
		update_post_meta( $order_id, '_zcp_transaction', sanitize_text_field( $st['TransactionID'] ?? '' ) );

		if ( abs( $total - $price ) > 0.01 ) {
			update_post_meta( $order_id, '_zcp_status', 'amount_mismatch' );
			self::notify( $order_id, 'אזהרה: סכום ששולם שונה מהמחיר' );
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		update_post_meta( $order_id, '_zcp_status', 'paid' );
		update_post_meta( $order_id, '_zcp_paid_at', current_time( 'mysql' ) );
		self::notify( $order_id, 'הרשמה חדשה לקורס – שולם' );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/* ---------- helpers ---------- */

	private static function api( $method, array $body ) {
		$r = wp_remote_post(
			self::API_BASE . $method,
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			self::$last_http = $r->get_error_message();
			return null;
		}
		$raw             = wp_remote_retrieve_body( $r );
		self::$last_http = 'HTTP ' . wp_remote_retrieve_response_code( $r ) . ' | ' . mb_substr( wp_strip_all_tags( $raw ), 0, 400 );
		$json            = json_decode( $raw, true );
		if ( is_string( $json ) ) { // לפעמים התשובה עטופה כמחרוזת JSON
			$json = json_decode( $json, true );
		}
		if ( ! is_array( $json ) ) {
			return null;
		}
		// CreateSession מחזיר את התוצאה בתוך "Data"
		if ( isset( $json['Data'] ) && is_array( $json['Data'] ) ) {
			$outer_error = ! empty( $json['HasError'] );
			$json        = $json['Data'];
			if ( $outer_error ) {
				$json['HasError'] = true;
			}
		}
		// מפתחות לא תלויי רישיות (SessionUrl / sessionUrl)
		$norm = array();
		$want = array( 'HasError', 'ReturnCode', 'ReturnMessage', 'SessionId', 'SessionUrl', 'CallBackJSON', 'TransactionID', 'TransactionSuccess' );
		foreach ( $json as $k => $v ) {
			$norm[ $k ] = $v;
			foreach ( $want as $w ) {
				if ( strcasecmp( $k, $w ) === 0 ) {
					$norm[ $w ] = $v;
				}
			}
		}
		return $norm;
	}

	private static function notify( $order_id, $subject ) {
		$to = self::opt( 'notify_email' );
		if ( ! is_email( $to ) ) {
			return;
		}
		$m    = function ( $k ) use ( $order_id ) {
			return get_post_meta( $order_id, $k, true );
		};
		$body = implode(
			"\n",
			array(
				'שם: ' . get_the_title( $order_id ),
				'טלפון: ' . $m( '_zcp_phone' ),
				'מייל: ' . $m( '_zcp_email' ),
				'סכום: ' . $m( '_zcp_total' ) . ' ₪',
				'תשלומים: ' . $m( '_zcp_installments' ),
				'אסמכתא: ' . $m( '_zcp_reference' ),
				'',
				admin_url( 'post.php?post=' . $order_id . '&action=edit' ),
			)
		);
		wp_mail( $to, $subject, $body );
	}
}

ZCP_Course_Payment::init();
