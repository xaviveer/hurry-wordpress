<?php
/**
 * Creates the orders paid in the Hurrry checkout as WooCommerce orders.
 *
 * Hurrry already has outbound webhooks (signed, queued, retried). This class is
 * their receiver inside the store, plus the handshake that registers it
 * without the owner copying keys around:
 *
 *  1. connect() stores a one-time nonce and asks Hurrry to link this store,
 *     sending the store host, the URL of the receiver below and the nonce.
 *  2. Hurrry answers by POSTing the signing secret to the receiver, server to
 *     server, together with the nonce. The receiver only takes it when the
 *     nonce is the one just generated, so nobody else can plant a secret, and
 *     Hurrry only sends it to the host the store is registered with.
 *  3. From then on every "order.paid" arrives signed with that secret and
 *     becomes a WooCommerce order; "refund.created" becomes a refund on it.
 *
 * In the other direction, completing the order in WooCommerce marks it as
 * shipped in Hurrry (with the tracking number when a shipment tracking plugin
 * stored one), signed with the same secret.
 *
 * @package hurrry-checkout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Hurrry_Order_Sync {

	const ROUTE          = '/webhook';
	const LINK_OPTION    = 'hurrry_sync_link';
	const STATUS_OPTION  = 'hurrry_sync_status';
	const NONCE_KEY      = 'hurrry_sync_nonce';
	const PENDING_PREFIX = 'hurrry_sync_p_';
	const META_ORDER     = '_hurrry_order_id';
	const META_PAYMENT   = '_hurrry_payment_id';
	const META_NAME      = '_hurrry_order_name';
	const META_REFUNDS   = '_hurrry_refund_ids';
	const META_SHIPPED   = '_hurrry_shipped_sent';
	const TOLERANCE      = 600;
	const API_PATH       = '/api/integrations/woocommerce/';

	private static $instance = null;

	/** True while this class is creating an order, so its own status changes are not reported back. */
	private static $creating = false;

	/** Lines of the order being created that matched no product of the store. */
	private $unmatched = 0;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'update_option_' . HURRRY_OPTION_KEY, array( $this, 'on_settings_saved' ), 20, 2 );
		add_action( 'add_option_' . HURRRY_OPTION_KEY, array( $this, 'on_settings_added' ), 20, 2 );
		add_action( 'admin_post_hurrry_sync_connect', array( $this, 'action_connect' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_completed' ), 20, 1 );
	}

	// ------------------------------------------------------------------
	// Link with Hurrry
	// ------------------------------------------------------------------

	/**
	 * @return array|null endpoint_id, secret, linked_at, api_base. Null when not linked.
	 */
	public static function link() {
		$link = get_option( self::LINK_OPTION, null );
		if ( ! is_array( $link ) || empty( $link['secret'] ) || empty( $link['endpoint_id'] ) ) {
			return null;
		}
		return $link;
	}

	/**
	 * @return array|null Last connection attempt: t, ok, msg.
	 */
	public static function status() {
		$status = get_option( self::STATUS_OPTION, null );
		return is_array( $status ) ? $status : null;
	}

	/**
	 * Base of the Hurrry API, taken from the configured endpoint
	 * (https://app.hurrypayments.com/api/orders -> https://app.hurrypayments.com).
	 *
	 * @return string '' when no usable endpoint is configured.
	 */
	public static function api_base() {
		$endpoint = (string) Hurrry_Settings::get( 'endpoint', '' );
		$parts    = '' !== $endpoint ? wp_parse_url( $endpoint ) : false;
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$base   = $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		return (string) apply_filters( 'hurrry_api_base', $base );
	}

	/**
	 * @return string URL Hurrry posts the events to.
	 */
	public static function webhook_url() {
		return (string) apply_filters( 'hurrry_sync_webhook_url', rest_url( Hurrry_Cart_Rest::NAMESPACE_V1 . self::ROUTE ) );
	}

	/**
	 * @param array $old Previous settings.
	 * @param array $new Saved settings.
	 */
	public function on_settings_saved( $old, $new ) {
		$old     = is_array( $old ) ? $old : array();
		$new     = is_array( $new ) ? $new : array();
		$was_on  = isset( $old['sync_orders'] ) && 'yes' === $old['sync_orders'];
		$is_on   = isset( $new['sync_orders'] ) && 'yes' === $new['sync_orders'];
		$moved   = ( isset( $old['endpoint'] ) ? $old['endpoint'] : '' ) !== ( isset( $new['endpoint'] ) ? $new['endpoint'] : '' );

		if ( $is_on && ( ! $was_on || $moved || null === self::link() ) ) {
			$this->connect();
		} elseif ( ! $is_on && $was_on ) {
			$this->disconnect();
		}
	}

	/**
	 * @param string $option Option name.
	 * @param array  $value  Saved settings.
	 */
	public function on_settings_added( $option, $value ) {
		$this->on_settings_saved( array(), $value );
	}

	public function action_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'hurrry-checkout' ) );
		}
		check_admin_referer( 'hurrry_sync_connect' );
		$this->connect();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => 'hurrry-checkout',
					'hurrry_notice' => 'sync',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Asks Hurrry to link this store. Hurrry calls the receiver back while
	 * this request is still open, so the secret is already stored (under a
	 * key derived from the nonce) when the answer arrives.
	 *
	 * @return bool
	 */
	public function connect() {
		$base = self::api_base();
		if ( '' === $base ) {
			return $this->remember( false, 'No endpoint configured.' );
		}

		$nonce = wp_generate_password( 40, false, false );
		set_transient( self::NONCE_KEY, $nonce, 5 * MINUTE_IN_SECONDS );

		$response = wp_remote_post(
			$base . self::API_PATH . 'connect',
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode(
					array(
						'shopUrl'    => Hurrry_Payload::shop_url(),
						'webhookUrl' => self::webhook_url(),
						'nonce'      => $nonce,
						'plugin'     => HURRRY_VERSION,
					)
				),
			)
		);

		$pending_key = self::pending_key( $nonce );
		$secret      = get_transient( $pending_key );
		delete_transient( $pending_key );
		delete_transient( self::NONCE_KEY );

		if ( is_wp_error( $response ) ) {
			return $this->remember( false, 'Hurrry could not be reached: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $json ) || empty( $json['ok'] ) || empty( $json['endpointId'] ) ) {
			$error = is_array( $json ) && ! empty( $json['error'] ) ? (string) $json['error'] : 'http_' . $code;
			return $this->remember( false, self::explain( $error ) );
		}
		if ( ! is_string( $secret ) || '' === $secret ) {
			return $this->remember( false, 'Hurrry accepted the link but its confirmation never reached this site.' );
		}

		update_option(
			self::LINK_OPTION,
			array(
				'endpoint_id' => sanitize_text_field( (string) $json['endpointId'] ),
				'secret'      => $secret,
				'linked_at'   => time(),
				'api_base'    => $base,
			),
			false
		);
		return $this->remember( true, 'Linked with Hurrry.' );
	}

	/**
	 * Tells Hurrry to stop sending orders here and forgets the secret.
	 */
	public function disconnect() {
		$link = self::link();
		if ( null !== $link ) {
			$this->signed_post( $link, 'disconnect', array( 'reason' => 'disabled' ) );
		}
		delete_option( self::LINK_OPTION );
		$this->remember( true, 'Order creation switched off.' );
	}

	/**
	 * @param string $error Error code answered by Hurrry.
	 * @return string
	 */
	private static function explain( $error ) {
		$map = array(
			'shop_not_found'    => 'This store is not registered in Hurrry as a WordPress store with the URL shown above.',
			'host_mismatch'     => 'The address of this site does not match the store URL registered in Hurrry.',
			'bad_url'           => 'Hurrry cannot call this site: it needs a public https address.',
			'handshake_failed'  => 'Hurrry could not reach this site to confirm the link. A firewall, a security plugin or a maintenance page may be blocking the REST API.',
			'too_many_requests' => 'Too many attempts in a row. Wait a few seconds and try again.',
			'http_404'          => 'This Hurrry server does not support order creation yet.',
		);
		return isset( $map[ $error ] ) ? $map[ $error ] : 'Hurrry refused the link (' . $error . ').';
	}

	/**
	 * @param bool   $ok  Outcome.
	 * @param string $msg Message for the settings screen.
	 * @return bool $ok
	 */
	private function remember( $ok, $msg ) {
		update_option(
			self::STATUS_OPTION,
			array(
				't'   => time(),
				'ok'  => (bool) $ok,
				'msg' => (string) $msg,
			),
			false
		);
		if ( ! $ok ) {
			self::log( 'link: ' . $msg, 'warning' );
		}
		return (bool) $ok;
	}

	private static function pending_key( $nonce ) {
		return self::PENDING_PREFIX . substr( md5( (string) $nonce ), 0, 16 );
	}

	// ------------------------------------------------------------------
	// Receiver
	// ------------------------------------------------------------------

	public function register_routes() {
		register_rest_route(
			Hurrry_Cart_Rest::NAMESPACE_V1,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'receive' ),
				// Authenticated by the handshake nonce or by the HMAC signature.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function receive( $request ) {
		$raw  = (string) $request->get_body();
		$json = strlen( $raw ) <= 262144 ? json_decode( $raw, true ) : null;
		if ( ! is_array( $json ) ) {
			return self::answer( 400, 'bad_request' );
		}
		$type = isset( $json['type'] ) && is_string( $json['type'] ) ? $json['type'] : '';

		if ( 'link' === $type ) {
			return $this->receive_link( $json );
		}

		$link = self::link();
		if ( null === $link || ! self::verify( $link['secret'], (string) $request->get_header( 'x_hurry_signature' ), $raw ) ) {
			return self::answer( 401, 'bad_signature' );
		}
		if ( ! Hurrry_Settings::is_yes( 'sync_orders' ) ) {
			return self::answer( 200, 'ignored' );
		}

		$data = isset( $json['data'] ) && is_array( $json['data'] ) ? $json['data'] : array();
		try {
			if ( 'order.paid' === $type ) {
				return self::answer( 200, $this->create_order( $data ) );
			}
			if ( 'refund.created' === $type ) {
				return self::answer( 200, $this->create_refund( $data ) );
			}
		} catch ( \Throwable $e ) {
			self::log( $type . ' failed: ' . $e->getMessage(), 'error' );
			// A 5xx makes Hurrry retry later; both handlers are idempotent.
			return self::answer( 500, 'failed' );
		}
		return self::answer( 200, 'ignored' );
	}

	/**
	 * Second step of the handshake: keep the secret, but only for the nonce
	 * connect() generated a moment ago.
	 *
	 * @param array $json Body.
	 * @return WP_REST_Response
	 */
	private function receive_link( $json ) {
		$expected = get_transient( self::NONCE_KEY );
		$nonce    = isset( $json['nonce'] ) && is_string( $json['nonce'] ) ? $json['nonce'] : '';
		$secret   = isset( $json['secret'] ) && is_string( $json['secret'] ) ? $json['secret'] : '';
		if ( ! is_string( $expected ) || '' === $expected || '' === $nonce || ! hash_equals( $expected, $nonce ) ) {
			return self::answer( 403, 'bad_nonce' );
		}
		if ( strlen( $secret ) < 20 || strlen( $secret ) > 200 ) {
			return self::answer( 400, 'bad_request' );
		}
		delete_transient( self::NONCE_KEY );
		set_transient( self::pending_key( $nonce ), $secret, 5 * MINUTE_IN_SECONDS );
		return self::answer( 200, 'linked' );
	}

	/**
	 * X-Hurry-Signature: t=<unix seconds>,v1=<hex hmac-sha256 of "t.body">.
	 *
	 * @param string $secret Signing secret.
	 * @param string $header Header value.
	 * @param string $body   Raw body.
	 * @return bool
	 */
	public static function verify( $secret, $header, $body ) {
		$t  = 0;
		$v1 = '';
		foreach ( explode( ',', (string) $header ) as $part ) {
			$part = trim( $part );
			if ( 0 === strpos( $part, 't=' ) ) {
				$t = (int) substr( $part, 2 );
			} elseif ( 0 === strpos( $part, 'v1=' ) ) {
				$v1 = substr( $part, 3 );
			}
		}
		if ( $t <= 0 || '' === $v1 || abs( time() - $t ) > self::TOLERANCE ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $t . '.' . $body, (string) $secret ), $v1 );
	}

	/**
	 * @param int    $status HTTP status.
	 * @param string $result Short result code.
	 * @return WP_REST_Response
	 */
	private static function answer( $status, $result ) {
		$response = new WP_REST_Response(
			array(
				'ok'     => $status >= 200 && $status < 300,
				'result' => $result,
			),
			$status
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	// ------------------------------------------------------------------
	// order.paid -> WooCommerce order
	// ------------------------------------------------------------------

	/**
	 * @param array $data "data" node of the event.
	 * @return string created | exists | skipped
	 */
	private function create_order( $data ) {
		$o = isset( $data['order'] ) && is_array( $data['order'] ) ? $data['order'] : null;
		if ( null === $o || empty( $o['id'] ) || empty( $o['paid'] ) ) {
			return 'skipped';
		}
		$hurrry_id = (string) $o['id'];
		$order_key = self::order_key( $hurrry_id );

		$existing_id = wc_get_order_id_by_order_key( $order_key );
		if ( $existing_id ) {
			// A previous delivery may have died between saving the order and
			// marking it as paid: finish it instead of leaving it pending.
			$existing = wc_get_order( $existing_id );
			if ( $existing instanceof WC_Order && $existing->has_status( 'pending' ) && ! $existing->is_paid() ) {
				self::$creating = true;
				try {
					$existing->payment_complete( (string) $existing->get_meta( self::META_PAYMENT, true ) );
				} finally {
					self::$creating = false;
				}
				return 'created';
			}
			return 'exists';
		}
		// Two deliveries of the same event must not both get past the check above.
		$lock = 'hurrry_sync_lock_' . md5( $hurrry_id );
		if ( ! add_option( $lock, time(), '', 'no' ) ) {
			if ( time() - (int) get_option( $lock, 0 ) < 120 ) {
				return 'exists';
			}
			update_option( $lock, time(), false );
		}

		self::$creating = true;
		$order          = null;
		$saved          = false;
		$this->unmatched = 0;
		$quiet          = ! Hurrry_Settings::is_yes( 'sync_emails' );
		if ( $quiet ) {
			$this->customer_emails( false );
		}

		try {
			$payment  = isset( $data['payment'] ) && is_array( $data['payment'] ) ? $data['payment'] : array();
			$customer = isset( $data['customer'] ) && is_array( $data['customer'] ) ? $data['customer'] : array();
			$amounts  = self::amounts( $o );

			$order = wc_create_order(
				array(
					'status'      => 'pending',
					'created_via' => 'hurrry',
				)
			);
			if ( is_wp_error( $order ) ) {
				throw new \RuntimeException( $order->get_error_message() );
			}

			$order->set_order_key( $order_key );
			$order->set_currency( $amounts['currency'] );
			$order->set_prices_include_tax( false );
			$this->fill_customer( $order, $customer, $payment );

			foreach ( (array) ( isset( $o['items'] ) ? $o['items'] : array() ) as $item ) {
				if ( is_array( $item ) ) {
					$this->add_line( $order, $item );
				}
			}

			if ( $amounts['shipping'] > 0 ) {
				$shipping = new WC_Order_Item_Shipping();
				$shipping->set_method_title( ! empty( $o['shippingOption'] ) ? sanitize_text_field( (string) $o['shippingOption'] ) : __( 'Shipping', 'hurrry-checkout' ) );
				$shipping->set_method_id( 'hurrry' );
				$shipping->set_total( $amounts['shipping'] );
				$order->add_item( $shipping );
			}
			if ( $amounts['discount'] > 0 ) {
				$label = __( 'Discount', 'hurrry-checkout' );
				if ( ! empty( $o['discountCode'] ) ) {
					$label .= ' (' . sanitize_text_field( (string) $o['discountCode'] ) . ')';
				}
				$this->add_fee( $order, $label, -1 * $amounts['discount'] );
			}

			// Lines, shipping and discount should add up to what was charged. Whatever
			// does not (an upsell taken in the checkout, tax added by the gateway) goes
			// in one explicit line, so the WooCommerce total is the charged total.
			$order->calculate_totals( false );
			$gap = round( $amounts['total'] - (float) $order->get_total(), 2 );
			if ( abs( $gap ) >= 0.01 ) {
				$this->add_fee( $order, $amounts['upsells'] > 0 && $gap > 0 ? __( 'Checkout extras', 'hurrry-checkout' ) : __( 'Checkout adjustment', 'hurrry-checkout' ), $gap );
				$order->calculate_totals( false );
			}

			$payment_id = ! empty( $payment['id'] ) ? sanitize_text_field( (string) $payment['id'] ) : '';
			$order->set_payment_method( 'hurrry' );
			$order->set_payment_method_title( (string) apply_filters( 'hurrry_sync_payment_title', 'Hurrry', $data ) );
			$order->update_meta_data( self::META_ORDER, $hurrry_id );
			$order->update_meta_data( self::META_PAYMENT, $payment_id );
			$order->update_meta_data( self::META_NAME, isset( $o['name'] ) ? sanitize_text_field( (string) $o['name'] ) : '' );
			$order->save();
			$saved = true;

			$order->add_order_note(
				sprintf(
					/* translators: 1: Hurrry order name, 2: Hurrry order id */
					__( 'Paid in the Hurrry checkout. Hurrry order %1$s (%2$s).', 'hurrry-checkout' ),
					isset( $o['name'] ) ? sanitize_text_field( (string) $o['name'] ) : '',
					$hurrry_id
				)
			);

			do_action( 'hurrry_sync_before_payment_complete', $order, $data );
			// WooCommerce completes on its own an order with nothing to ship, and a line
			// that matched no product looks like that: keep it waiting for the store.
			$hold = $this->unmatched > 0;
			if ( $hold ) {
				add_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'keep_processing' ), 99 );
			}
			try {
				$order->payment_complete( $payment_id );
			} finally {
				if ( $hold ) {
					remove_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'keep_processing' ), 99 );
				}
			}
			do_action( 'hurrry_sync_order_created', $order, $data );
		} catch ( \Throwable $e ) {
			// Nothing half-built stays behind: the retry starts from scratch.
			if ( ! $saved && $order instanceof WC_Order ) {
				$order->delete( true );
			}
			throw $e;
		} finally {
			if ( $quiet ) {
				$this->customer_emails( true );
			}
			self::$creating = false;
			delete_option( $lock );
		}

		return 'created';
	}

	/**
	 * @return string Status for a paid order that has lines without a product.
	 */
	public static function keep_processing() {
		return 'processing';
	}

	/**
	 * The order key is how a Hurrry order finds its WooCommerce order again:
	 * it is a first-class, indexed field in both order storages. WooCommerce
	 * cuts order keys at 22 characters, so the key is exactly that long.
	 *
	 * @param string $hurrry_id Hurrry order id.
	 * @return string
	 */
	public static function order_key( $hurrry_id ) {
		return 'wc_hy_' . substr( md5( (string) $hurrry_id ), 0, 16 );
	}

	/**
	 * What the shopper was shown and charged, in major units. The cart was
	 * priced in the store currency, which Hurrry keeps as "displayAmounts".
	 *
	 * @param array $o Order node.
	 * @return array currency, total, shipping, discount, upsells.
	 */
	private static function amounts( $o ) {
		$display = isset( $o['displayAmounts'] ) && is_array( $o['displayAmounts'] ) ? $o['displayAmounts'] : array();
		$charged = isset( $o['amounts'] ) && is_array( $o['amounts'] ) ? $o['amounts'] : array();
		$src     = ! empty( $display['currency'] ) && ! empty( $display['total'] ) ? $display : $charged;

		$currency = ! empty( $src['currency'] ) ? strtoupper( (string) $src['currency'] ) : get_woocommerce_currency();
		return array(
			'currency' => $currency,
			'total'    => self::major( isset( $src['total'] ) ? $src['total'] : 0 ),
			'shipping' => self::major( isset( $src['shipping'] ) ? $src['shipping'] : 0 ),
			'discount' => self::major( isset( $src['discount'] ) ? $src['discount'] : 0 ),
			'upsells'  => self::major( isset( $src['upsells'] ) ? $src['upsells'] : 0 ),
		);
	}

	/**
	 * Inverse of Hurrry_Cart_Rest::to_minor_units().
	 *
	 * @param mixed $minor Amount in minor units.
	 * @return float
	 */
	private static function major( $minor ) {
		$multiplier = (int) apply_filters( 'hurrry_amount_multiplier', 100 );
		$multiplier = $multiplier > 0 ? $multiplier : 100;
		return round( ( (float) $minor ) / $multiplier, 6 );
	}

	/**
	 * @param WC_Order $order Order.
	 * @param array    $item  Item of the event.
	 */
	private function add_line( $order, $item ) {
		$qty   = isset( $item['quantity'] ) ? max( 1, (int) $item['quantity'] ) : 1;
		$total = self::major( ( isset( $item['unitAmount'] ) ? (float) $item['unitAmount'] : 0 ) * $qty );
		$name  = isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : '';

		$product = self::find_product( $item );
		$line    = new WC_Order_Item_Product();
		if ( $product instanceof WC_Product ) {
			$line->set_product( $product );
			if ( $product->is_type( 'variation' ) ) {
				$line->set_variation( $product->get_variation_attributes() );
			}
		} else {
			$this->unmatched++;
		}
		if ( '' !== $name || ! $product instanceof WC_Product ) {
			$line->set_name( '' !== $name ? $name : __( 'Product', 'hurrry-checkout' ) );
		}
		$line->set_quantity( $qty );
		$line->set_subtotal( $total );
		$line->set_total( $total );
		$order->add_item( $line );
	}

	/**
	 * The product a line was bought as: the variation the cart carried, then
	 * the SKU, then the product id (which is what the payload sends as
	 * productId when there is no SKU).
	 *
	 * @param array $item Item of the event.
	 * @return WC_Product|null
	 */
	private static function find_product( $item ) {
		$candidates = array();
		if ( ! empty( $item['variantId'] ) && ctype_digit( (string) $item['variantId'] ) ) {
			$candidates[] = (int) $item['variantId'];
		}
		if ( ! empty( $item['sku'] ) ) {
			$by_sku = wc_get_product_id_by_sku( (string) $item['sku'] );
			if ( $by_sku ) {
				$candidates[] = (int) $by_sku;
			}
		}
		if ( ! empty( $item['productId'] ) && ctype_digit( (string) $item['productId'] ) ) {
			$candidates[] = (int) $item['productId'];
		}
		foreach ( $candidates as $id ) {
			$product = $id > 0 ? wc_get_product( $id ) : false;
			if ( $product instanceof WC_Product ) {
				return apply_filters( 'hurrry_sync_line_product', $product, $item );
			}
		}
		return apply_filters( 'hurrry_sync_line_product', null, $item );
	}

	/**
	 * @param WC_Order $order  Order.
	 * @param string   $label  Fee name.
	 * @param float    $amount Amount, negative for a discount.
	 */
	private function add_fee( $order, $label, $amount ) {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( $label );
		$fee->set_tax_status( 'none' );
		$fee->set_amount( $amount );
		$fee->set_total( $amount );
		$order->add_item( $fee );
	}

	/**
	 * @param WC_Order $order    Order.
	 * @param array    $customer Customer node.
	 * @param array    $payment  Payment node.
	 */
	private function fill_customer( $order, $customer, $payment ) {
		$email = ! empty( $customer['email'] ) ? $customer['email'] : ( ! empty( $payment['email'] ) ? $payment['email'] : '' );
		$email = sanitize_email( (string) $email );
		$phone = ! empty( $customer['phone'] ) ? $customer['phone'] : ( ! empty( $payment['phone'] ) ? $payment['phone'] : '' );
		$name  = isset( $customer['name'] ) ? trim( sanitize_text_field( (string) $customer['name'] ) ) : '';
		$parts = '' !== $name ? preg_split( '/\s+/', $name, 2 ) : array();
		$addr  = isset( $customer['address'] ) && is_array( $customer['address'] ) ? $customer['address'] : array();

		$address = array(
			'first_name' => isset( $parts[0] ) ? $parts[0] : '',
			'last_name'  => isset( $parts[1] ) ? $parts[1] : '',
			'address_1'  => isset( $addr['line1'] ) ? sanitize_text_field( (string) $addr['line1'] ) : '',
			'address_2'  => isset( $addr['line2'] ) ? sanitize_text_field( (string) $addr['line2'] ) : '',
			'city'       => isset( $addr['city'] ) ? sanitize_text_field( (string) $addr['city'] ) : '',
			'state'      => isset( $addr['state'] ) ? sanitize_text_field( (string) $addr['state'] ) : '',
			'postcode'   => isset( $addr['postalCode'] ) ? sanitize_text_field( (string) $addr['postalCode'] ) : '',
			'country'    => isset( $addr['country'] ) ? strtoupper( sanitize_text_field( (string) $addr['country'] ) ) : '',
		);

		$order->set_address( $address, 'shipping' );
		$address['email'] = $email;
		$address['phone'] = sanitize_text_field( (string) $phone );
		$order->set_address( $address, 'billing' );

		if ( '' !== $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$order->set_customer_id( (int) $user->ID );
			}
		}
	}

	/**
	 * Hurrry already confirms the purchase to the shopper; unless the owner
	 * asked for them, the WooCommerce customer emails stay quiet while the
	 * order is being created. The "new order" email to the store is not touched.
	 *
	 * @param bool $restore True to remove the mute again.
	 */
	private function customer_emails( $restore ) {
		$ids = (array) apply_filters( 'hurrry_sync_muted_emails', array( 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'customer_refunded_order', 'customer_partially_refunded_order' ) );
		foreach ( $ids as $id ) {
			if ( $restore ) {
				remove_filter( 'woocommerce_email_enabled_' . $id, '__return_false', 99 );
			} else {
				add_filter( 'woocommerce_email_enabled_' . $id, '__return_false', 99 );
			}
		}
	}

	// ------------------------------------------------------------------
	// refund.created -> WooCommerce refund
	// ------------------------------------------------------------------

	/**
	 * @param array $data "data" node of the event.
	 * @return string refunded | exists | skipped
	 */
	private function create_refund( $data ) {
		$o      = isset( $data['order'] ) && is_array( $data['order'] ) ? $data['order'] : array();
		$refund = isset( $data['refund'] ) && is_array( $data['refund'] ) ? $data['refund'] : array();
		if ( empty( $o['id'] ) || empty( $refund['id'] ) ) {
			return 'skipped';
		}
		$status = isset( $refund['status'] ) ? strtoupper( (string) $refund['status'] ) : '';
		if ( ! in_array( $status, array( 'SUCCEEDED', 'PENDING' ), true ) ) {
			return 'skipped';
		}

		$order_id = wc_get_order_id_by_order_key( self::order_key( (string) $o['id'] ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			return 'skipped';
		}

		$done = $order->get_meta( self::META_REFUNDS, true );
		$done = is_array( $done ) ? $done : array();
		if ( in_array( (string) $refund['id'], $done, true ) ) {
			return 'exists';
		}

		// The refund is in the currency of the charge; the WooCommerce order is in
		// the store currency. When they differ, refund the same share of the total.
		$payment  = isset( $data['payment'] ) && is_array( $data['payment'] ) ? $data['payment'] : array();
		$amount   = self::major( isset( $refund['amount'] ) ? $refund['amount'] : 0 );
		$currency = isset( $refund['currency'] ) ? strtoupper( (string) $refund['currency'] ) : '';
		$charged  = self::major( isset( $payment['amount'] ) ? $payment['amount'] : 0 );
		if ( '' !== $currency && $currency !== strtoupper( (string) $order->get_currency() ) && $charged > 0 ) {
			$amount = (float) $order->get_total() * ( $amount / $charged );
		}
		$amount = min( round( $amount, wc_get_price_decimals() ), (float) $order->get_remaining_refund_amount() );
		if ( $amount <= 0 ) {
			return 'skipped';
		}

		$quiet = ! Hurrry_Settings::is_yes( 'sync_emails' );
		if ( $quiet ) {
			$this->customer_emails( false );
		}
		try {
			$created = wc_create_refund(
				array(
					'amount'         => $amount,
					'reason'         => ! empty( $refund['reason'] ) ? sanitize_text_field( (string) $refund['reason'] ) : __( 'Refunded in Hurrry', 'hurrry-checkout' ),
					'order_id'       => $order->get_id(),
					// The money already went back through Hurrry.
					'refund_payment' => false,
					'restock_items'  => false,
				)
			);
		} finally {
			if ( $quiet ) {
				$this->customer_emails( true );
			}
		}
		if ( is_wp_error( $created ) ) {
			throw new \RuntimeException( $created->get_error_message() );
		}

		$done[] = (string) $refund['id'];
		$order  = wc_get_order( $order->get_id() );
		$order->update_meta_data( self::META_REFUNDS, $done );
		$order->save();
		return 'refunded';
	}

	// ------------------------------------------------------------------
	// WooCommerce -> Hurrry: shipped
	// ------------------------------------------------------------------

	/**
	 * @param int $order_id Order that was just completed.
	 */
	public function on_order_completed( $order_id ) {
		if ( self::$creating || ! Hurrry_Settings::is_yes( 'sync_orders' ) ) {
			return;
		}
		$link  = self::link();
		$order = wc_get_order( $order_id );
		if ( null === $link || ! $order instanceof WC_Order ) {
			return;
		}
		$hurrry_id = (string) $order->get_meta( self::META_ORDER, true );
		if ( '' === $hurrry_id || $order->get_meta( self::META_SHIPPED, true ) ) {
			return;
		}

		$tracking = self::tracking_of( $order );
		$ok       = $this->signed_post(
			$link,
			'shipment',
			array(
				'orderId'        => $hurrry_id,
				'shipped'        => true,
				'trackingNumber' => $tracking['number'],
				'trackingUrl'    => $tracking['url'],
			)
		);
		if ( $ok ) {
			$order->update_meta_data( self::META_SHIPPED, time() );
			$order->save();
			$order->add_order_note( __( 'Marked as shipped in Hurrry.', 'hurrry-checkout' ) );
		} else {
			$order->add_order_note( __( 'Hurrry could not be told that this order was shipped.', 'hurrry-checkout' ) );
		}
	}

	/**
	 * Tracking stored by the shipment tracking plugins (WooCommerce Shipment
	 * Tracking and Advanced Shipment Tracking share the same order meta).
	 *
	 * @param WC_Order $order Order.
	 * @return array number, url ('' when unknown).
	 */
	private static function tracking_of( $order ) {
		$out   = array(
			'number' => '',
			'url'    => '',
		);
		$items = $order->get_meta( '_wc_shipment_tracking_items', true );
		if ( is_array( $items ) && $items ) {
			$last = end( $items );
			if ( is_array( $last ) ) {
				$out['number'] = isset( $last['tracking_number'] ) ? sanitize_text_field( (string) $last['tracking_number'] ) : '';
				$out['url']    = isset( $last['custom_tracking_link'] ) ? esc_url_raw( (string) $last['custom_tracking_link'] ) : '';
			}
		}
		$out = apply_filters( 'hurrry_sync_tracking', $out, $order );
		return array(
			'number' => isset( $out['number'] ) ? (string) $out['number'] : '',
			'url'    => isset( $out['url'] ) ? (string) $out['url'] : '',
		);
	}

	/**
	 * POST to the Hurrry API signed with the link secret, the same way Hurrry
	 * signs what it sends here.
	 *
	 * @param array  $link Link option.
	 * @param string $path connect sibling: disconnect | shipment.
	 * @param array  $body Payload.
	 * @return bool True on a 2xx answer.
	 */
	private function signed_post( $link, $path, $body ) {
		$base = ! empty( $link['api_base'] ) ? (string) $link['api_base'] : self::api_base();
		if ( '' === $base ) {
			return false;
		}
		$json     = wp_json_encode( $body );
		$t        = time();
		$response = wp_remote_post(
			$base . self::API_PATH . $path,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'        => 'application/json',
					'Accept'              => 'application/json',
					'X-Hurry-Endpoint-Id' => (string) $link['endpoint_id'],
					'X-Hurry-Signature'   => 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $json, (string) $link['secret'] ),
				),
				'body'        => $json,
			)
		);
		if ( is_wp_error( $response ) ) {
			self::log( $path . ': ' . $response->get_error_message(), 'warning' );
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			self::log( $path . ': HTTP ' . $code, 'warning' );
			return false;
		}
		return true;
	}

	/**
	 * @param string $message Message.
	 * @param string $level   Logger level.
	 */
	private static function log( $message, $level = 'info' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, 'order sync | ' . $message, array( 'source' => 'hurrry-checkout' ) );
		}
	}
}
