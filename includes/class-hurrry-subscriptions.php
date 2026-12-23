<?php
/**
 * Product subscriptions ("subscribe and save") billed by Hurrry.
 *
 * WooCommerce has no subscriptions of its own, so the plan lives here: a product
 * is given one or more delivery frequencies and an optional discount, the
 * shopper picks "one-time" or a frequency on the product page, and the choice
 * travels with the cart line to the Hurrry checkout. From then on Hurrry owns
 * the subscription: it charges every renewal, sends each one back as a paid
 * order (the same order sync as any other sale) and gives the shopper a page to
 * pause, change or cancel it. Nothing here schedules or charges anything.
 *
 * The cart line carries the plan in the shape Shopify uses in /cart.js
 * (selling_plan_allocation), plus the interval as data, so the browser script
 * and the server guard build the same payload as the Shopify integration.
 *
 * Has no effect on products without a frequency, and none at all until the
 * store turns product subscriptions on for this shop in its Hurrry panel: until
 * then Hurrry treats a line with a plan as a one-time purchase.
 *
 * Not related to the "WooCommerce Subscriptions" extension, which this does not
 * need and does not integrate with.
 *
 * @package hurrry-checkout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Hurrry_Subscriptions {

	const META_ENABLED     = '_hurrry_sub_enabled';
	const META_FREQUENCIES = '_hurrry_sub_frequencies';
	const META_DISCOUNT    = '_hurrry_sub_discount';
	const META_REQUIRED    = '_hurrry_sub_required';

	const META_ORDER_SUBSCRIPTION = '_hurrry_subscription_id';
	const META_ORDER_NUMBER       = '_hurrry_subscription_order';

	const FIELD         = 'hurrry_sub_plan';
	const CART_KEY      = 'hurrry_sub';
	const MAX_PLANS     = 6;
	const MAX_DISCOUNT  = 90;

	/** @var Hurrry_Subscriptions|null */
	private static $instance = null;

	/** @var array<string,array> Per-request cache of product plans. */
	private $cache = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Product editor.
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'render_product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_fields' ) );

		// Product page and cart.
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render_selector' ), 5 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 10, 3 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'add_cart_item_data' ), 10, 3 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_prices' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'cart_item_label' ), 10, 2 );
		add_filter( 'woocommerce_product_supports', array( $this, 'no_ajax_add_when_required' ), 10, 3 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'product_page_when_required' ), 10, 2 );

		// What travels to Hurrry, and what comes back.
		add_filter( 'hurrry_cart_item', array( $this, 'cart_item_plan' ), 10, 3 );
		add_action( 'hurrry_sync_before_payment_complete', array( $this, 'tag_order' ), 10, 2 );
	}

	// ------------------------------------------------------------------
	// Plans of a product
	// ------------------------------------------------------------------

	/**
	 * "2w, 1m,6W ,x" -> array( array( 'code' => '2w', 'count' => 2, 'unit' => 'WEEK' ), ... ).
	 * Unknown or out-of-range entries are dropped, duplicates too.
	 *
	 * @param string $raw What the merchant typed.
	 * @return array
	 */
	public static function parse_frequencies( $raw ) {
		$units = array( 'd' => 'DAY', 'w' => 'WEEK', 'm' => 'MONTH', 'y' => 'YEAR' );
		$max   = array( 'DAY' => 365, 'WEEK' => 52, 'MONTH' => 24, 'YEAR' => 2 );
		$out   = array();
		foreach ( preg_split( '/[\s,;]+/', strtolower( (string) $raw ) ) as $part ) {
			if ( ! preg_match( '/^(\d{1,3})([dwmy])$/', $part, $m ) ) {
				continue;
			}
			$count = (int) $m[1];
			$unit  = $units[ $m[2] ];
			if ( $count < 1 || $count > $max[ $unit ] ) {
				continue;
			}
			$code = $count . $m[2];
			if ( isset( $out[ $code ] ) ) {
				continue;
			}
			$out[ $code ] = array( 'code' => $code, 'count' => $count, 'unit' => $unit );
			if ( count( $out ) >= self::MAX_PLANS ) {
				break;
			}
		}
		return array_values( $out );
	}

	/**
	 * Subscription setup of a product (variations use their parent's):
	 * array( 'frequencies' => [...], 'discount' => int, 'required' => bool ), or null.
	 *
	 * @param int $product_id Product (not variation) id.
	 * @return array|null
	 */
	public function plans_of( $product_id ) {
		$product_id = (int) $product_id;
		if ( isset( $this->cache[ $product_id ] ) ) {
			return $this->cache[ $product_id ] ? $this->cache[ $product_id ] : null;
		}
		$setup   = false;
		$product = $product_id > 0 ? wc_get_product( $product_id ) : false;
		if ( $product instanceof WC_Product && 'yes' === $product->get_meta( self::META_ENABLED, true ) ) {
			$frequencies = self::parse_frequencies( $product->get_meta( self::META_FREQUENCIES, true ) );
			if ( $frequencies ) {
				$setup = array(
					'frequencies' => $frequencies,
					'discount'    => max( 0, min( self::MAX_DISCOUNT, (int) $product->get_meta( self::META_DISCOUNT, true ) ) ),
					'required'    => 'yes' === $product->get_meta( self::META_REQUIRED, true ),
				);
			}
		}
		$this->cache[ $product_id ] = $setup;
		return $setup ? $setup : null;
	}

	/**
	 * The chosen plan of a product, or null if that frequency is not one of its own.
	 *
	 * @param int    $product_id Product id.
	 * @param string $code       Frequency code ("2w").
	 * @return array|null array( code, count, unit, discount )
	 */
	private function plan( $product_id, $code ) {
		$setup = $this->plans_of( $product_id );
		if ( ! $setup ) {
			return null;
		}
		foreach ( $setup['frequencies'] as $f ) {
			if ( $f['code'] === $code ) {
				$f['discount'] = $setup['discount'];
				return $f;
			}
		}
		return null;
	}

	/**
	 * Id of the plan in Hurrry: one per frequency and discount, shared by every
	 * product that offers that combination.
	 *
	 * @param array $plan Plan.
	 * @return string
	 */
	public static function plan_id( $plan ) {
		return 'wc-' . $plan['code'] . '-' . (int) $plan['discount'];
	}

	// ------------------------------------------------------------------
	// Texts (storefront texts follow the site language)
	// ------------------------------------------------------------------

	/**
	 * @return array<string,string>
	 */
	private static function texts() {
		$all = array(
			'en' => array(
				'legend'     => 'Purchase options',
				'one_time'   => 'One-time purchase',
				'subscribe'  => 'Subscribe',
				'save'       => 'Subscribe and save %d%%',
				'label'      => 'Subscription',
				'choose'     => 'Please choose a delivery frequency.',
				'note'       => 'Charged automatically on each delivery. Pause or cancel at any time.',
				'DAY'        => array( 'every day', 'every %d days' ),
				'WEEK'       => array( 'every week', 'every %d weeks' ),
				'MONTH'      => array( 'every month', 'every %d months' ),
				'YEAR'       => array( 'every year', 'every %d years' ),
			),
			'es' => array(
				'legend'     => 'Opciones de compra',
				'one_time'   => 'Compra única',
				'subscribe'  => 'Suscríbete',
				'save'       => 'Suscríbete y ahorra un %d%%',
				'label'      => 'Suscripción',
				'choose'     => 'Elige cada cuánto quieres recibirlo.',
				'note'       => 'Se cobra automáticamente en cada envío. Pausa o cancela cuando quieras.',
				'DAY'        => array( 'cada día', 'cada %d días' ),
				'WEEK'       => array( 'cada semana', 'cada %d semanas' ),
				'MONTH'      => array( 'cada mes', 'cada %d meses' ),
				'YEAR'       => array( 'cada año', 'cada %d años' ),
			),
			'fr' => array(
				'legend'     => "Options d'achat",
				'one_time'   => 'Achat unique',
				'subscribe'  => "S'abonner",
				'save'       => 'Abonnez-vous et économisez %d%%',
				'label'      => 'Abonnement',
				'choose'     => 'Choisissez une fréquence de livraison.',
				'note'       => 'Débité automatiquement à chaque livraison. Suspendez ou annulez à tout moment.',
				'DAY'        => array( 'chaque jour', 'tous les %d jours' ),
				'WEEK'       => array( 'chaque semaine', 'toutes les %d semaines' ),
				'MONTH'      => array( 'chaque mois', 'tous les %d mois' ),
				'YEAR'       => array( 'chaque année', 'tous les %d ans' ),
			),
			'it' => array(
				'legend'     => 'Opzioni di acquisto',
				'one_time'   => 'Acquisto singolo',
				'subscribe'  => 'Abbonati',
				'save'       => 'Abbonati e risparmia il %d%%',
				'label'      => 'Abbonamento',
				'choose'     => 'Scegli una frequenza di consegna.',
				'note'       => 'Addebito automatico a ogni consegna. Metti in pausa o annulla quando vuoi.',
				'DAY'        => array( 'ogni giorno', 'ogni %d giorni' ),
				'WEEK'       => array( 'ogni settimana', 'ogni %d settimane' ),
				'MONTH'      => array( 'ogni mese', 'ogni %d mesi' ),
				'YEAR'       => array( 'ogni anno', 'ogni %d anni' ),
			),
			'de' => array(
				'legend'     => 'Kaufoptionen',
				'one_time'   => 'Einmaliger Kauf',
				'subscribe'  => 'Abonnieren',
				'save'       => 'Abonnieren und %d%% sparen',
				'label'      => 'Abonnement',
				'choose'     => 'Bitte wähle ein Lieferintervall.',
				'note'       => 'Wird bei jeder Lieferung automatisch abgebucht. Jederzeit pausieren oder kündigen.',
				'DAY'        => array( 'jeden Tag', 'alle %d Tage' ),
				'WEEK'       => array( 'jede Woche', 'alle %d Wochen' ),
				'MONTH'      => array( 'jeden Monat', 'alle %d Monate' ),
				'YEAR'       => array( 'jedes Jahr', 'alle %d Jahre' ),
			),
			'pt' => array(
				'legend'     => 'Opções de compra',
				'one_time'   => 'Compra única',
				'subscribe'  => 'Subscrever',
				'save'       => 'Subscreva e poupe %d%%',
				'label'      => 'Subscrição',
				'choose'     => 'Escolha a frequência de entrega.',
				'note'       => 'Cobrado automaticamente em cada entrega. Pause ou cancele quando quiser.',
				'DAY'        => array( 'todos os dias', 'a cada %d dias' ),
				'WEEK'       => array( 'todas as semanas', 'a cada %d semanas' ),
				'MONTH'      => array( 'todos os meses', 'a cada %d meses' ),
				'YEAR'       => array( 'todos os anos', 'a cada %d anos' ),
			),
		);
		$lang = strtolower( substr( (string) determine_locale(), 0, 2 ) );
		$t    = isset( $all[ $lang ] ) ? $all[ $lang ] : $all['en'];
		/**
		 * Storefront texts of the subscription selector, for stores that want their own wording.
		 *
		 * @param array  $t    Texts.
		 * @param string $lang Two-letter site language.
		 */
		return (array) apply_filters( 'hurrry_subscription_texts', $t, $lang );
	}

	/**
	 * "every 2 weeks" in the site language.
	 *
	 * @param int    $count Interval count.
	 * @param string $unit  DAY, WEEK, MONTH or YEAR.
	 * @return string
	 */
	public static function frequency_label( $count, $unit ) {
		$t = self::texts();
		if ( ! isset( $t[ $unit ] ) || ! is_array( $t[ $unit ] ) ) {
			return $count . ' ' . strtolower( $unit );
		}
		return 1 === (int) $count ? $t[ $unit ][0] : sprintf( $t[ $unit ][1], (int) $count );
	}

	// ------------------------------------------------------------------
	// Product editor
	// ------------------------------------------------------------------

	public function render_product_fields() {
		echo '<div class="options_group show_if_simple show_if_variable">';
		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_ENABLED,
				'label'       => __( 'Hurrry subscription', 'hurrry-checkout' ),
				'description' => __( 'Offer this product on subscription. Hurrry charges each renewal and creates its order. Product subscriptions must also be turned on for this shop in your Hurrry panel.', 'hurrry-checkout' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => self::META_FREQUENCIES,
				'label'       => __( 'Delivery frequencies', 'hurrry-checkout' ),
				'placeholder' => '2w, 1m, 2m',
				'desc_tip'    => true,
				'description' => __( 'Comma separated: a number and d (days), w (weeks), m (months) or y (years). Example: 2w, 1m, 2m. Up to 6.', 'hurrry-checkout' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => self::META_DISCOUNT,
				'label'             => __( 'Subscription discount (%)', 'hurrry-checkout' ),
				'type'              => 'number',
				'custom_attributes' => array( 'min' => '0', 'max' => (string) self::MAX_DISCOUNT, 'step' => '1' ),
				'desc_tip'          => true,
				'description'       => __( 'Taken off the product price on every subscription order, the first one included. 0 = same price.', 'hurrry-checkout' ),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_REQUIRED,
				'label'       => __( 'Subscription only', 'hurrry-checkout' ),
				'description' => __( 'Do not offer a one-time purchase of this product.', 'hurrry-checkout' ),
			)
		);
		echo '</div>';
	}

	/**
	 * @param WC_Product $product Product being saved.
	 */
	public function save_product_fields( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product nonce.
		$frequencies = isset( $_POST[ self::META_FREQUENCIES ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_FREQUENCIES ] ) ) : '';
		$parsed      = self::parse_frequencies( $frequencies );
		$codes       = array();
		foreach ( $parsed as $f ) {
			$codes[] = $f['code'];
		}
		$discount = isset( $_POST[ self::META_DISCOUNT ] ) ? (int) $_POST[ self::META_DISCOUNT ] : 0;

		// Enabled only with at least one valid frequency: a product "on subscription" with no
		// frequency would show nothing and confuse the merchant.
		$product->update_meta_data( self::META_ENABLED, isset( $_POST[ self::META_ENABLED ] ) && $parsed ? 'yes' : 'no' );
		$product->update_meta_data( self::META_FREQUENCIES, implode( ', ', $codes ) );
		$product->update_meta_data( self::META_DISCOUNT, max( 0, min( self::MAX_DISCOUNT, $discount ) ) );
		$product->update_meta_data( self::META_REQUIRED, isset( $_POST[ self::META_REQUIRED ] ) ? 'yes' : 'no' );
		// phpcs:enable
		unset( $this->cache[ (int) $product->get_id() ] );
	}

	// ------------------------------------------------------------------
	// Product page
	// ------------------------------------------------------------------

	public function render_selector() {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$setup = $this->plans_of( $product->get_id() );
		if ( ! $setup ) {
			return;
		}
		$t        = self::texts();
		$discount = (int) $setup['discount'];
		$heading  = $discount > 0 ? sprintf( $t['save'], $discount ) : $t['subscribe'];
		$first    = true;

		echo '<fieldset class="hurrry-sub" style="border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:12px 14px;margin:0 0 16px">';
		echo '<legend style="padding:0 6px;font-weight:600">' . esc_html( $t['legend'] ) . '</legend>';
		if ( ! $setup['required'] ) {
			echo '<label style="display:block;margin:4px 0;cursor:pointer"><input type="radio" name="' . esc_attr( self::FIELD ) . '" value="" checked> ' . esc_html( $t['one_time'] ) . '</label>';
			$first = false;
		}
		foreach ( $setup['frequencies'] as $f ) {
			echo '<label style="display:block;margin:4px 0;cursor:pointer"><input type="radio" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( $f['code'] ) . '"' . ( $first ? ' checked' : '' ) . '> ';
			echo esc_html( $heading . ' - ' . self::frequency_label( $f['count'], $f['unit'] ) ) . '</label>';
			$first = false;
		}
		echo '<p style="margin:8px 0 0;font-size:.85em;opacity:.75">' . esc_html( $t['note'] ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * Frequency sent with the add-to-cart form, or '' for a one-time purchase.
	 *
	 * @return string
	 */
	private static function posted_code() {
		// phpcs:ignore WordPress.Security.NonceVerification -- the add-to-cart form has no nonce; the value only selects one of the product's own options.
		$raw = isset( $_REQUEST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ self::FIELD ] ) ) : '';
		return preg_match( '/^\d{1,3}[dwmy]$/', $raw ) ? $raw : '';
	}

	/**
	 * A subscription-only product cannot enter the cart without a frequency.
	 *
	 * @param bool $passed     Result so far.
	 * @param int  $product_id Product id.
	 * @param int  $quantity   Quantity.
	 * @return bool
	 */
	public function validate_add_to_cart( $passed, $product_id, $quantity ) {
		$setup = $this->plans_of( $product_id );
		if ( $passed && $setup && $setup['required'] && ! $this->plan( $product_id, self::posted_code() ) ) {
			$t = self::texts();
			wc_add_notice( $t['choose'], 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * @param array $data         Cart item data.
	 * @param int   $product_id   Product id.
	 * @param int   $variation_id Variation id.
	 * @return array
	 */
	public function add_cart_item_data( $data, $product_id, $variation_id ) {
		$plan = $this->plan( $product_id, self::posted_code() );
		if ( $plan ) {
			// Part of the cart item key: the same product bought once and on subscription are two lines.
			$data[ self::CART_KEY ] = $plan;
		}
		return $data;
	}

	/**
	 * Subscription lines are charged at the product price minus the plan's discount.
	 * The price is recomputed from the catalog on every pass, never from the line itself,
	 * so recalculating the cart twice does not discount twice.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public function apply_prices( $cart ) {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( empty( $item[ self::CART_KEY ] ) || empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			// A frequency removed from the product after it was added falls back to a one-time line.
			$plan = $this->plan( (int) $item['product_id'], (string) $item[ self::CART_KEY ]['code'] );
			if ( ! $plan ) {
				unset( $cart->cart_contents[ $key ][ self::CART_KEY ] );
				continue;
			}
			$cart->cart_contents[ $key ][ self::CART_KEY ] = $plan;
			if ( $plan['discount'] <= 0 ) {
				continue;
			}
			$source = wc_get_product( ! empty( $item['variation_id'] ) ? (int) $item['variation_id'] : (int) $item['product_id'] );
			if ( ! $source instanceof WC_Product ) {
				continue;
			}
			$base = (float) $source->get_price();
			$item['data']->set_price( round( $base * ( 100 - $plan['discount'] ) / 100, wc_get_price_decimals() ) );
		}
	}

	/**
	 * "Subscription: every 2 weeks" under the line in the cart and mini-cart.
	 *
	 * @param array $rows Item data rows.
	 * @param array $item Cart item.
	 * @return array
	 */
	public function cart_item_label( $rows, $item ) {
		if ( ! empty( $item[ self::CART_KEY ] ) ) {
			$t      = self::texts();
			$plan   = $item[ self::CART_KEY ];
			$rows[] = array(
				'key'   => $t['label'],
				'value' => self::frequency_label( $plan['count'], $plan['unit'] ) . ( $plan['discount'] > 0 ? ' (-' . (int) $plan['discount'] . '%)' : '' ),
			);
		}
		return $rows;
	}

	/**
	 * A subscription-only product needs its page: no one-click add from the shop grid.
	 *
	 * @param bool       $supports Whether the feature is supported.
	 * @param string     $feature  Feature name.
	 * @param WC_Product $product  Product.
	 * @return bool
	 */
	public function no_ajax_add_when_required( $supports, $feature, $product ) {
		if ( 'ajax_add_to_cart' === $feature && $supports && $product instanceof WC_Product ) {
			$setup = $this->plans_of( $product->get_id() );
			if ( $setup && $setup['required'] ) {
				return false;
			}
		}
		return $supports;
	}

	/**
	 * @param string     $url     Add-to-cart URL.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public function product_page_when_required( $url, $product ) {
		if ( $product instanceof WC_Product && $product->is_type( 'simple' ) ) {
			$setup = $this->plans_of( $product->get_id() );
			if ( $setup && $setup['required'] ) {
				return get_permalink( $product->get_id() );
			}
		}
		return $url;
	}

	// ------------------------------------------------------------------
	// To Hurrry and back
	// ------------------------------------------------------------------

	/**
	 * Adds the plan to the cart line the script and the server guard read, in the shape
	 * Shopify uses in /cart.js, plus the interval as data (WooCommerce knows it; Shopify
	 * only gives it as text).
	 *
	 * @param array      $item      Line in /cart.js shape.
	 * @param array      $cart_item WooCommerce cart item.
	 * @param WC_Product $product   Line product.
	 * @return array
	 */
	public function cart_item_plan( $item, $cart_item, $product ) {
		if ( empty( $cart_item[ self::CART_KEY ] ) || ! is_array( $item ) ) {
			return $item;
		}
		$plan = $this->plan( (int) $cart_item['product_id'], (string) $cart_item[ self::CART_KEY ]['code'] );
		if ( ! $plan ) {
			return $item;
		}
		$qty      = max( 1, (int) $item['quantity'] );
		$unit     = (int) round( (int) $item['line_price'] / $qty );
		$discount = (int) $plan['discount'];
		// Price of one unit without the plan, in the same terms (tax, currency) as the line.
		$base  = $discount > 0 && $discount < 100 ? (int) round( $unit * 100 / ( 100 - $discount ) ) : $unit;
		$label = self::frequency_label( $plan['count'], $plan['unit'] );

		$item['selling_plan_allocation'] = array(
			'price'              => $unit,
			'compare_at_price'   => $base,
			'per_delivery_price' => $unit,
			'selling_plan'       => array(
				'id'                   => self::plan_id( $plan ),
				'name'                 => $label . ( $discount > 0 ? ' (-' . $discount . '%)' : '' ),
				'options'              => array( array( 'name' => 'Frequency', 'position' => 1, 'value' => $label ) ),
				'recurring_deliveries' => true,
				'fixed_selling_plan'   => false,
				'interval_count'       => (int) $plan['count'],
				'interval_unit'        => (string) $plan['unit'],
				'price_adjustments'    => $discount > 0 ? array( array( 'order_count' => null, 'position' => 1, 'value_type' => 'percentage', 'value' => $discount ) ) : array(),
			),
		);
		return $item;
	}

	/**
	 * Marks a synced order as part of a Hurrry subscription: the one that started it or
	 * one of its renewals. The order itself is created by Hurrry_Order_Sync like any other.
	 *
	 * @param WC_Order $order Order being created.
	 * @param array    $data  Event data.
	 */
	public function tag_order( $order, $data ) {
		if ( ! $order instanceof WC_Order || empty( $data['subscription'] ) || ! is_array( $data['subscription'] ) ) {
			return;
		}
		$sub    = $data['subscription'];
		$id     = isset( $sub['id'] ) ? sanitize_text_field( (string) $sub['id'] ) : '';
		$number = isset( $sub['orderNumber'] ) ? (int) $sub['orderNumber'] : 0;
		if ( '' !== $id ) {
			$order->update_meta_data( self::META_ORDER_SUBSCRIPTION, $id );
		}
		$order->update_meta_data( self::META_ORDER_NUMBER, $number );
		$order->save();

		if ( ! empty( $sub['renewal'] ) ) {
			/* translators: %d: number of the order inside the subscription */
			$order->add_order_note( sprintf( __( 'Subscription renewal: order no. %d of a Hurrry subscription, charged automatically to the saved card.', 'hurrry-checkout' ), $number ) );
		} else {
			$order->add_order_note( __( 'This order starts a Hurrry subscription: the following ones will be charged and created automatically.', 'hurrry-checkout' ) );
		}
	}
}
