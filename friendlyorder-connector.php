<?php
/**
 * Plugin Name:       FriendlyOrder Connector
 * Plugin URI:        https://friendlyorder.com/plugin/
 * Description:       Connects your WooCommerce store to the FriendlyOrder mobile app and reuses the courier and invoicing plugins already configured on your site.
 * Version:           0.6.3
 * Author:            TAG DEVELOPER SRL
 * Author URI:        https://friendlyorder.com
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       friendlyorder-connector
 */

defined( 'ABSPATH' ) || exit;

define( 'FRIENDLYORDER_CONNECTOR_VERSION', '0.6.3' );

/**
 * WooCommerce autentifică cheile API (ck_/cs_) doar pe rutele lui.
 * Adăugăm și rutele FriendlyOrder, ca aplicația să folosească aceleași chei aprobate la conectare.
 */
add_filter(
	'woocommerce_rest_is_request_to_rest_api',
	function ( $is_rest ) {
		if ( $is_rest ) {
			return true;
		}
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore
		$route = isset( $_GET['rest_route'] ) ? wp_unslash( $_GET['rest_route'] ) : ''; // phpcs:ignore
		return false !== strpos( (string) $uri, '/friendlyorder/v1' ) || 0 === strpos( (string) $route, '/friendlyorder/v1' );
	}
);

/** Pluginurile pe care le recunoaștem, după numele folderului. */
function friendlyorder_known_providers() {
	return array(
		'sameday'    => array( 'name' => 'Sameday', 'kind' => 'courier', 'pattern' => '/sameday/i' ),
		'fancourier' => array( 'name' => 'FAN Courier', 'kind' => 'courier', 'pattern' => '/fan-?courier|selfawb/i' ),
		'cargus'     => array( 'name' => 'Cargus', 'kind' => 'courier', 'pattern' => '/cargus/i' ),
		'dpd'        => array( 'name' => 'DPD', 'kind' => 'courier', 'pattern' => '/(^|[^a-z])dpd/i' ),
		'smartbill'  => array( 'name' => 'SmartBill', 'kind' => 'invoicing', 'pattern' => '/smartbill/i' ),
		'oblio'      => array( 'name' => 'Oblio', 'kind' => 'invoicing', 'pattern' => '/oblio/i' ),
	);
}

/** Ce acțiuni putem face deja prin pluginul de pe site. */
function friendlyorder_provider_actions( $id ) {
	if ( 'sameday' === $id && class_exists( '\SamedayCourier\Shipping\Infrastructure\Wordpress\Http\Factories\GenerateAwbFactory' ) ) {
		return array( 'awb', 'awb_pdf' );
	}
	if ( 'cargus' === $id && class_exists( 'Cargus_Admin' ) && method_exists( 'Cargus_Admin', 'cargus_create_awb' ) ) {
		return array( 'awb', 'awb_pdf' );
	}
	if ( 'oblio' === $id && function_exists( '_wp_oblio_generate_invoice' ) ) {
		return array( 'invoice', 'invoice_pdf' );
	}
	if ( 'smartbill' === $id && function_exists( 'smartbill_create_document' ) ) {
		return array( 'invoice', 'invoice_pdf' );
	}
	return array();
}

function friendlyorder_detect() {
	$active   = (array) get_option( 'active_plugins', array() );
	$found    = array();
	foreach ( friendlyorder_known_providers() as $id => $p ) {
		foreach ( $active as $file ) {
			$slug = dirname( $file );
			if ( preg_match( $p['pattern'], $slug ) ) {
				$found[] = array(
					'id'      => $id,
					'name'    => $p['name'],
					'kind'    => $p['kind'],
					'plugin'  => $slug,
					'actions' => friendlyorder_provider_actions( $id ),
				);
				break;
			}
		}
	}
	return $found;
}

function friendlyorder_can_manage() {
	return current_user_can( 'manage_woocommerce' );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'friendlyorder/v1',
			'/capabilities',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'friendlyorder_can_manage',
				'callback'            => function () {
					return array(
						'version'   => FRIENDLYORDER_CONNECTOR_VERSION,
						'providers' => friendlyorder_detect(),
					);
				},
			)
		);

		register_rest_route(
			'friendlyorder/v1',
			'/orders/(?P<id>\d+)/invoice',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => 'friendlyorder_can_manage',
					'callback'            => 'friendlyorder_get_invoice',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => 'friendlyorder_can_manage',
					'callback'            => 'friendlyorder_create_invoice',
				),
			)
		);

		register_rest_route(
			'friendlyorder/v1',
			'/orders/(?P<id>\d+)/invoice/pdf',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'friendlyorder_can_manage',
				'callback'            => 'friendlyorder_invoice_pdf',
			)
		);

		register_rest_route(
			'friendlyorder/v1',
			'/orders/(?P<id>\d+)/awb/pdf',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'friendlyorder_can_manage',
				'callback'            => 'friendlyorder_awb_pdf',
			)
		);

		register_rest_route(
			'friendlyorder/v1',
			'/orders/(?P<id>\d+)/awb',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => 'friendlyorder_can_manage',
					'callback'            => 'friendlyorder_get_awb',
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => 'friendlyorder_can_manage',
					'callback'            => 'friendlyorder_create_awb',
				),
			)
		);
	}
);

/** AWB-ul existent al comenzii (Sameday). */
function friendlyorder_sameday_existing_awb( $order_id ) {
	$db_class   = '\SamedayCourier\Shipping\Infrastructure\Wordpress\Handlers\DbHandler';
	$repo_class = '\SamedayCourier\Shipping\Infrastructure\Wordpress\Sql\Repository\Sameday\SamedayAwbRepository';
	if ( ! class_exists( $db_class ) || ! class_exists( $repo_class ) ) {
		return null;
	}
	$awb = ( new $repo_class( new $db_class() ) )->getAwbForOrderId( (int) $order_id );
	return null !== $awb ? $awb->getAwbNumber() : null;
}

/** AWB-ul Cargus salvat de pluginul Cargus pe comandă. */
function friendlyorder_cargus_existing_awb( $order_id ) {
	$order = wc_get_order( (int) $order_id );
	$awb   = $order ? $order->get_meta( '_cargus_awb' ) : '';
	if ( '' === $awb || null === $awb ) {
		$awb = get_post_meta( (int) $order_id, '_cargus_awb', true );
	}
	return is_scalar( $awb ) && '' !== (string) $awb ? (string) $awb : null;
}

/** AWB-ul existent al comenzii, de la oricare curier suportat. */
function friendlyorder_existing_awb( $order_id ) {
	$sameday = friendlyorder_sameday_existing_awb( $order_id );
	if ( $sameday ) {
		return array( 'provider' => 'sameday', 'number' => (string) $sameday );
	}
	$cargus = friendlyorder_cargus_existing_awb( $order_id );
	if ( $cargus ) {
		return array( 'provider' => 'cargus', 'number' => $cargus );
	}
	return null;
}

/** Curierul ales de client la checkout, după metoda de livrare a comenzii. */
function friendlyorder_suggested_courier( $order ) {
	foreach ( $order->get_shipping_methods() as $method ) {
		$id = strtolower( (string) $method->get_method_id() );
		if ( false !== strpos( $id, 'cargus' ) ) {
			return 'cargus';
		}
		if ( false !== strpos( $id, 'sameday' ) ) {
			return 'sameday';
		}
		if ( false !== strpos( $id, 'fan' ) ) {
			return 'fancourier';
		}
		if ( false !== strpos( $id, 'dpd' ) ) {
			return 'dpd';
		}
	}
	return null;
}

function friendlyorder_get_awb( WP_REST_Request $request ) {
	$order_id = (int) $request['id'];
	$order    = wc_get_order( $order_id );
	if ( ! $order ) {
		return new WP_Error( 'not_found', 'Comanda nu există.', array( 'status' => 404 ) );
	}
	$awb = friendlyorder_existing_awb( $order_id );
	return array(
		'provider'  => $awb ? $awb['provider'] : null,
		'awbNumber' => $awb ? $awb['number'] : null,
		'suggested' => friendlyorder_suggested_courier( $order ),
	);
}

/**
 * Generează AWB Cargus prin pluginul Cargus, cu setările lui (punct de ridicare, ramburs, conținut colet),
 * la fel ca acțiunea „Generează AWB” din lista de comenzi.
 */
function friendlyorder_cargus_create_awb( $order_id ) {
	if ( ! class_exists( 'Cargus_Admin' ) || ! method_exists( 'Cargus_Admin', 'cargus_create_awb' ) ) {
		return new WP_Error( 'plugin_incompatible', 'Pluginul Cargus lipsește sau are o versiune necunoscută.', array( 'status' => 409 ) );
	}
	$existing = friendlyorder_cargus_existing_awb( $order_id );
	if ( $existing ) {
		return array( 'status' => 'exists', 'provider' => 'cargus', 'awbNumber' => $existing );
	}

	// Pluginul Cargus generează AWB doar „din admin”; îi dăm contextul ecranului de comenzi pe durata apelului.
	$had_screen = array_key_exists( 'current_screen', $GLOBALS );
	$old_screen = $had_screen ? $GLOBALS['current_screen'] : null;
	if ( ! is_admin() ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		$GLOBALS['current_screen'] = WP_Screen::get( 'woocommerce_page_wc-orders' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}
	try {
		$result = Cargus_Admin::cargus_create_awb( $order_id );
	} catch ( Throwable $e ) {
		$result = array( 'success' => false, 'message' => $e->getMessage() );
	}
	if ( $had_screen ) {
		$GLOBALS['current_screen'] = $old_screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	} else {
		unset( $GLOBALS['current_screen'] );
	}

	if ( ! is_array( $result ) || empty( $result['success'] ) ) {
		$message = is_array( $result ) && ! empty( $result['message'] ) ? wp_strip_all_tags( (string) $result['message'] ) : 'Cargus a refuzat generarea AWB.';
		return new WP_Error( 'awb_failed', $message, array( 'status' => 422 ) );
	}
	return array(
		'status'    => 'created',
		'provider'  => 'cargus',
		'awbNumber' => friendlyorder_cargus_existing_awb( $order_id ),
	);
}

/**
 * Generează AWB prin pluginul Sameday de pe site, cu setările lui (punct de ridicare, serviciu, greutate),
 * la fel ca acțiunea „Generare AWB în masă” din lista de comenzi WooCommerce.
 */
function friendlyorder_create_awb( WP_REST_Request $request ) {
	$order_id = (int) $request['id'];
	$provider = sanitize_key( (string) ( $request->get_param( 'provider' ) ?: 'sameday' ) );

	if ( ! wc_get_order( $order_id ) ) {
		return new WP_Error( 'not_found', 'Comanda nu există.', array( 'status' => 404 ) );
	}
	if ( 'cargus' === $provider ) {
		return friendlyorder_cargus_create_awb( $order_id );
	}
	if ( 'sameday' !== $provider ) {
		return new WP_Error( 'unsupported_provider', 'Curierul nu e încă suportat prin pluginul de pe site.', array( 'status' => 400 ) );
	}

	$ns = '\SamedayCourier\Shipping';
	$needed = array(
		"$ns\Infrastructure\Wordpress\Http\Factories\GenerateAwbFactory",
		"$ns\Infrastructure\Wordpress\Http\Factories\GenerateAwbRequestFactory",
		"$ns\Infrastructure\Wordpress\Http\Factories\GenerateAwbRequestFromOrderFactory",
		"$ns\Infrastructure\Woo\Services\WooGenerateAwbOrderProvider",
		"$ns\Infrastructure\Woo\Services\WooOrderWeightCalculator",
		"$ns\Infrastructure\Woo\Services\WooOpenPackageOrderDataHandler",
		"$ns\Infrastructure\Wordpress\Sql\Repository\Sameday\SamedayPickupPointRepository",
		"$ns\Infrastructure\Wordpress\Sql\Repository\Sameday\SamedayServiceRepository",
		"$ns\Domain\CarrierServiceRules",
		"$ns\Infrastructure\Wordpress\Handlers\DbHandler",
	);
	foreach ( $needed as $class ) {
		if ( ! class_exists( $class ) ) {
			return new WP_Error( 'plugin_incompatible', 'Pluginul Sameday lipsește sau are o versiune necunoscută.', array( 'status' => 409, 'missing' => $class ) );
		}
	}

	$existing = friendlyorder_sameday_existing_awb( $order_id );
	if ( $existing ) {
		return array( 'status' => 'exists', 'provider' => 'sameday', 'awbNumber' => $existing );
	}

	try {
		$db_class          = "$ns\Infrastructure\Wordpress\Handlers\DbHandler";
		$service_repo_cls  = "$ns\Infrastructure\Wordpress\Sql\Repository\Sameday\SamedayServiceRepository";
		$pickup_repo_cls   = "$ns\Infrastructure\Wordpress\Sql\Repository\Sameday\SamedayPickupPointRepository";
		$req_factory_cls   = "$ns\Infrastructure\Wordpress\Http\Factories\GenerateAwbRequestFactory";
		$from_order_cls    = "$ns\Infrastructure\Wordpress\Http\Factories\GenerateAwbRequestFromOrderFactory";
		$generate_cls      = "$ns\Infrastructure\Wordpress\Http\Factories\GenerateAwbFactory";
		$order_prov_cls    = "$ns\Infrastructure\Woo\Services\WooGenerateAwbOrderProvider";
		$weight_cls        = "$ns\Infrastructure\Woo\Services\WooOrderWeightCalculator";
		$open_pkg_cls      = "$ns\Infrastructure\Woo\Services\WooOpenPackageOrderDataHandler";
		$rules_cls         = "$ns\Domain\CarrierServiceRules";

		$db           = new $db_class();
		$service_repo = new $service_repo_cls( $db );
		$factory      = new $from_order_cls(
			new $order_prov_cls(),
			new $weight_cls(),
			new $open_pkg_cls(),
			new $pickup_repo_cls( $db ),
			$service_repo,
			new $rules_cls( $service_repo ),
			$req_factory_cls::createWithDbHandler( $db )
		);

		$result  = $generate_cls::create()->execute( $factory->fromOrderId( $order_id ) );
		$message = method_exists( $result, 'getNoticeMessage' ) ? (string) $result->getNoticeMessage() : '';
		$tr      = "$ns\Infrastructure\Wordpress\Handlers\TranslatorHandler";
		if ( $message && class_exists( $tr ) ) {
			$message = (string) $tr::translate( $message );
		}

		if ( $result->hasError() ) {
			return new WP_Error( 'awb_failed', $message ?: 'Sameday a refuzat generarea AWB.', array( 'status' => 422 ) );
		}
		return array(
			'status'    => 'created',
			'provider'  => 'sameday',
			'awbNumber' => friendlyorder_sameday_existing_awb( $order_id ),
			'message'   => $message,
		);
	} catch ( Throwable $e ) {
		return new WP_Error( 'awb_failed', $e->getMessage(), array( 'status' => 422 ) );
	}
}

/**
 * Factura Oblio existentă: pluginul Oblio salvează pe comandă seria, numărul și linkul facturii.
 */
function friendlyorder_oblio_existing_invoice( $order_id ) {
	$order = wc_get_order( (int) $order_id );
	if ( ! $order ) {
		return null;
	}
	$link = (string) $order->get_meta( 'oblio_invoice_link' );
	if ( '' === $link ) {
		return null;
	}
	return array(
		'provider' => 'oblio',
		'series'   => (string) $order->get_meta( 'oblio_invoice_series_name' ),
		'number'   => (string) $order->get_meta( 'oblio_invoice_number' ),
		'link'     => esc_url_raw( $link ),
	);
}

function friendlyorder_get_invoice( WP_REST_Request $request ) {
	$order_id = (int) $request['id'];
	if ( ! wc_get_order( $order_id ) ) {
		return new WP_Error( 'not_found', 'Comanda nu există.', array( 'status' => 404 ) );
	}
	$invoice = friendlyorder_existing_invoice( $order_id );
	return $invoice ? $invoice : array( 'provider' => null, 'link' => null );
}

/**
 * Emite factura prin pluginul Oblio de pe site, cu setările lui (serie, gestiune, trimitere pe email),
 * la fel ca butonul „Emite factura” din pagina comenzii în WooCommerce.
 */
function friendlyorder_create_invoice( WP_REST_Request $request ) {
	$order_id = (int) $request['id'];
	$provider = sanitize_key( (string) ( $request->get_param( 'provider' ) ?: 'oblio' ) );

	if ( ! wc_get_order( $order_id ) ) {
		return new WP_Error( 'not_found', 'Comanda nu există.', array( 'status' => 404 ) );
	}
	if ( 'smartbill' === $provider ) {
		return friendlyorder_smartbill_create_invoice( $order_id );
	}
	if ( 'oblio' !== $provider ) {
		return new WP_Error( 'unsupported_provider', 'Programul de facturare nu e încă suportat prin pluginul de pe site.', array( 'status' => 400 ) );
	}
	if ( ! function_exists( '_wp_oblio_generate_invoice' ) ) {
		return new WP_Error( 'plugin_incompatible', 'Pluginul Oblio lipsește sau are o versiune necunoscută.', array( 'status' => 409 ) );
	}

	$existing = friendlyorder_oblio_existing_invoice( $order_id );
	if ( $existing ) {
		return array_merge( $existing, array( 'status' => 'exists' ) );
	}

	try {
		$result = _wp_oblio_generate_invoice( $order_id, array( 'docType' => 'invoice' ) );
	} catch ( Throwable $e ) {
		return new WP_Error( 'invoice_failed', $e->getMessage(), array( 'status' => 422 ) );
	}
	if ( ! is_array( $result ) || ! empty( $result['error'] ) || empty( $result['link'] ) ) {
		$message = is_array( $result ) && ! empty( $result['error'] ) ? wp_strip_all_tags( (string) $result['error'] ) : 'Oblio nu a emis factura.';
		return new WP_Error( 'invoice_failed', $message, array( 'status' => 422 ) );
	}
	$invoice = friendlyorder_oblio_existing_invoice( $order_id );
	return array_merge(
		$invoice ? $invoice : array(
			'provider' => 'oblio',
			'series'   => (string) ( $result['seriesName'] ?? '' ),
			'number'   => (string) ( $result['number'] ?? '' ),
			'link'     => esc_url_raw( (string) $result['link'] ),
		),
		array( 'status' => 'created' )
	);
}

/** Factura SmartBill existentă: pluginul SmartBill salvează pe comandă seria, numărul și linkul. */
function friendlyorder_smartbill_existing_invoice( $order_id ) {
	$order = wc_get_order( (int) $order_id );
	if ( ! $order ) {
		return null;
	}
	$read = function ( $key ) use ( $order, $order_id ) {
		$v = $order->get_meta( $key );
		if ( '' === $v || null === $v || array() === $v ) {
			$v = get_post_meta( (int) $order_id, $key, true );
		}
		return $v;
	};

	// Pluginul SmartBill păstrează seria și numărul în „smartbill_invoice_log” (la fel le afișează și în lista de comenzi).
	$log    = $read( 'smartbill_invoice_log' );
	$log    = is_string( $log ) ? json_decode( $log, true ) : $log;
	$series = is_array( $log ) && ! empty( $log['smartbill_series'] ) ? (string) $log['smartbill_series'] : '';
	$number = is_array( $log ) && ! empty( $log['smartbill_invoice_id'] ) ? (string) $log['smartbill_invoice_id'] : '';

	// Variante mai vechi ale pluginului.
	if ( '' === $number ) {
		$number = (string) $read( 'smartbill_document_number' );
		$series = (string) $read( 'smartbill_series_name' );
	}
	if ( '' === $number ) {
		return null;
	}
	$link = (string) $read( 'smartbill_private_link' );
	if ( $link ) {
		$link = preg_replace( '/editare/', 'vizualizare', $link, 1 );
	}
	return array(
		'provider' => 'smartbill',
		'series'   => $series,
		'number'   => $number,
		'link'     => $link ? esc_url_raw( $link ) : null,
	);
}

function friendlyorder_existing_invoice( $order_id ) {
	$oblio = friendlyorder_oblio_existing_invoice( $order_id );
	if ( $oblio ) {
		return $oblio;
	}
	return friendlyorder_smartbill_existing_invoice( $order_id );
}

/**
 * Emite factura prin pluginul SmartBill de pe site, cu setările lui (serie, TVA, gestiune, email),
 * la fel ca butonul „Emite document SmartBill” din pagina comenzii.
 */
function friendlyorder_smartbill_create_invoice( $order_id ) {
	if ( ! function_exists( 'smartbill_create_document' ) ) {
		return new WP_Error( 'plugin_incompatible', 'Pluginul SmartBill lipsește sau are o versiune necunoscută.', array( 'status' => 409 ) );
	}
	$existing = friendlyorder_smartbill_existing_invoice( $order_id );
	if ( $existing ) {
		return array_merge( $existing, array( 'status' => 'exists' ) );
	}
	try {
		// 99 = tipul de document ales în setările pluginului SmartBill (la fel ca butonul din admin).
		$result = smartbill_create_document( 99, (int) $order_id );
	} catch ( Throwable $e ) {
		return new WP_Error( 'invoice_failed', $e->getMessage(), array( 'status' => 422 ) );
	}
	if ( ! is_array( $result ) || empty( $result['status'] ) ) {
		$message = is_array( $result ) && ! empty( $result['message'] ) ? wp_strip_all_tags( (string) $result['message'] ) : 'SmartBill nu a emis factura.';
		return new WP_Error( 'invoice_failed', $message, array( 'status' => 422 ) );
	}
	$invoice = friendlyorder_smartbill_existing_invoice( $order_id );
	return array_merge(
		$invoice ? $invoice : array(
			'provider' => 'smartbill',
			'series'   => (string) ( $result['series'] ?? '' ),
			'number'   => (string) ( $result['number'] ?? '' ),
			'link'     => null,
		),
		array( 'status' => 'created' )
	);
}

/**
 * Linkul facturii poate fi descărcat doar de la serviciul de facturare (HTTPS, oblio.eu sau smartbill.ro),
 * ca valorile din metadatele comenzii să nu poată trimite cereri către adrese interne.
 */
function friendlyorder_is_allowed_invoice_url( $url, $provider ) {
	$parts = wp_parse_url( (string) $url );
	if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return false;
	}
	$host    = strtolower( $parts['host'] );
	$allowed = array(
		'oblio'     => array( 'oblio.eu' ),
		'smartbill' => array( 'smartbill.ro' ),
	);
	foreach ( isset( $allowed[ $provider ] ) ? $allowed[ $provider ] : array() as $domain ) {
		if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
			return true;
		}
	}
	return false;
}

/** PDF-ul facturii, ca base64 (aplicația îl deschide pe telefon). */
function friendlyorder_invoice_pdf( WP_REST_Request $request ) {
	$order_id = (int) $request['id'];
	$invoice  = friendlyorder_existing_invoice( $order_id );
	if ( ! $invoice ) {
		return new WP_Error( 'no_invoice', 'Comanda nu are factură.', array( 'status' => 404 ) );
	}
	$pdf = null;
	if ( 'smartbill' === $invoice['provider'] && class_exists( 'SmartBill_Cloud_REST_Client' ) ) {
		$opts = (array) get_option( 'smartbill_plugin_options' );
		if ( ! empty( $opts['username'] ) && ! empty( $opts['password'] ) && ! empty( $opts['vat_code'] ) ) {
			try {
				$client = new SmartBill_Cloud_REST_Client( $opts['username'], $opts['password'] );
				$res    = $client->pdf_invoice( $opts['vat_code'], $invoice['series'], $invoice['number'] );
				$pdf    = is_string( $res ) ? $res : ( is_array( $res ) && isset( $res['body'] ) ? (string) $res['body'] : null );
			} catch ( Throwable $e ) {
				return new WP_Error( 'pdf_failed', $e->getMessage(), array( 'status' => 422 ) );
			}
		}
	} elseif ( ! empty( $invoice['link'] ) ) {
		if ( ! friendlyorder_is_allowed_invoice_url( $invoice['link'], $invoice['provider'] ) ) {
			return new WP_Error( 'pdf_failed', 'Linkul facturii nu este de la serviciul de facturare.', array( 'status' => 422 ) );
		}
		$res = wp_safe_remote_get( $invoice['link'], array( 'timeout' => 20, 'redirection' => 0 ) );
		if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
			$pdf = (string) wp_remote_retrieve_body( $res );
		}
	}
	if ( ! $pdf || 0 !== strpos( $pdf, '%PDF' ) ) {
		return new WP_Error( 'pdf_failed', 'Nu am putut descărca PDF-ul facturii.', array( 'status' => 422 ) );
	}
	return array(
		'filename' => sanitize_file_name( 'factura-' . $invoice['series'] . $invoice['number'] . '.pdf' ),
		'data'     => base64_encode( $pdf ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	);
}

/** PDF-ul AWB-ului Cargus, prin API-ul Cargus cu contul din pluginul Cargus (la fel ca „Printează AWB”). */
function friendlyorder_cargus_awb_pdf( $order_id, $awb ) {
	if ( ! class_exists( 'Cargus_Api' ) ) {
		return new WP_Error( 'plugin_incompatible', 'Pluginul Cargus lipsește sau are o versiune necunoscută.', array( 'status' => 409 ) );
	}
	$options = (array) get_option( 'woocommerce_cargus_settings', array() );
	$token   = get_option( 'cargus_login_token' );
	$format  = isset( $options['print_format'] ) ? (string) $options['print_format'] : '0';
	$once    = ( isset( $options['print_twice'] ) && 'yes' === $options['print_twice'] ) ? 0 : 1;
	try {
		$result = Cargus_Api::get_instance()->call_method(
			'AwbDocuments?barCodes=' . rawurlencode( wp_json_encode( array( $awb ) ) ) . '&type=PDF&format=' . rawurlencode( $format ) . '&printMainOnce=' . $once,
			'GET',
			'',
			$token
		);
	} catch ( Throwable $e ) {
		return new WP_Error( 'pdf_failed', $e->getMessage(), array( 'status' => 422 ) );
	}
	$pdf = is_string( $result ) ? base64_decode( $result, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	if ( ! $pdf || 0 !== strpos( $pdf, '%PDF' ) ) {
		return new WP_Error( 'pdf_failed', 'Nu am putut descărca PDF-ul AWB-ului de la Cargus.', array( 'status' => 422 ) );
	}
	return array(
		'filename' => 'awb-cargus-' . sanitize_file_name( $awb ) . '.pdf',
		'data'     => base64_encode( $pdf ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	);
}

/** PDF-ul AWB-ului: Sameday prin pluginul Sameday („Afișează AWB ca PDF”), Cargus prin pluginul Cargus. */
function friendlyorder_awb_pdf( WP_REST_Request $request ) {
	$order_id = (int) $request['id'];
	$existing = friendlyorder_existing_awb( $order_id );
	if ( $existing && 'cargus' === $existing['provider'] ) {
		return friendlyorder_cargus_awb_pdf( $order_id, $existing['number'] );
	}
	$ns       = '\SamedayCourier\Shipping';
	$factory  = "$ns\Infrastructure\Wordpress\Http\Factories\ShowAsPdfAwbFactory";
	$req_cls  = "$ns\Application\UseCases\Awb\ShowAsPdf\ShowAsPdfAwbRequest";
	if ( ! class_exists( $factory ) || ! class_exists( $req_cls ) ) {
		return new WP_Error( 'plugin_incompatible', 'Pluginul Sameday lipsește sau are o versiune necunoscută.', array( 'status' => 409 ) );
	}
	try {
		$result = $factory::create()->execute( new $req_cls( $order_id ) );
	} catch ( Throwable $e ) {
		return new WP_Error( 'pdf_failed', $e->getMessage(), array( 'status' => 422 ) );
	}
	if ( ! $result || ! $result->hasPdf() ) {
		return new WP_Error( 'pdf_failed', 'Nu am putut descărca PDF-ul AWB-ului.', array( 'status' => 422 ) );
	}
	return array(
		'filename' => 'awb-' . $order_id . '.pdf',
		'data'     => base64_encode( $result->getPdf() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	);
}

/* =====================================================================
 * Conversii: Google Ads, GA4 și Meta Pixel, configurate din aplicație.
 * ===================================================================== */

/** Setările de tracking, salvate din aplicația FriendlyOrder. */
function friendlyorder_tracking_settings() {
	$defaults = array(
		'google_ads_id'    => '',   // AW-123456789
		'google_ads_label' => '',   // eticheta conversiei „Achiziție”
		'ga4_id'           => '',   // G-XXXXXXX
		'meta_pixel_id'    => '',   // 15-16 cifre
		'meta_browser'     => 'all', // Purchase din browser: all = toate comenzile, paid = doar cele plătite online, none = deloc (îl trimite serverul)
		'consent'          => 'cmp', // codurile se încarcă doar după acordul vizitatorului, dat din bannerul de cookie-uri
	);
	$saved = get_option( 'friendlyorder_tracking', array() );
	return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
}

function friendlyorder_tracking_sanitize( $input ) {
	$s   = friendlyorder_tracking_settings();
	$out = array();
	$out['google_ads_id']    = preg_match( '/^AW-\d{6,15}$/', (string) ( $input['google_ads_id'] ?? '' ) ) ? $input['google_ads_id'] : '';
	$out['google_ads_label'] = preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string) ( $input['google_ads_label'] ?? '' ) ) ? $input['google_ads_label'] : '';
	$out['ga4_id']           = preg_match( '/^G-[A-Z0-9]{4,15}$/', (string) ( $input['ga4_id'] ?? '' ) ) ? $input['ga4_id'] : '';
	$out['meta_pixel_id']    = preg_match( '/^\d{10,20}$/', (string) ( $input['meta_pixel_id'] ?? '' ) ) ? $input['meta_pixel_id'] : '';
	$out['meta_browser']     = in_array( $input['meta_browser'] ?? '', array( 'all', 'paid', 'none' ), true ) ? $input['meta_browser'] : $s['meta_browser'];
	$out['consent']          = 'cmp'; // fără excepții: nimic nu pleacă din browser înainte de acordul vizitatorului
	return $out;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'friendlyorder/v1',
			'/tracking',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => 'friendlyorder_can_manage',
					'callback'            => function () {
						return friendlyorder_tracking_settings();
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => 'friendlyorder_can_manage',
					'callback'            => function ( WP_REST_Request $request ) {
						$clean = friendlyorder_tracking_sanitize( (array) $request->get_json_params() );
						update_option( 'friendlyorder_tracking', $clean, true );
						return $clean;
					},
				),
			)
		);
		register_rest_route(
			'friendlyorder/v1',
			'/orders/(?P<id>\d+)/attribution',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'friendlyorder_can_manage',
				'callback'            => function ( WP_REST_Request $request ) {
					$order = wc_get_order( (int) $request['id'] );
					if ( ! $order ) {
						return new WP_Error( 'not_found', 'Comanda nu există.', array( 'status' => 404 ) );
					}
					return array(
						'fbp'        => (string) $order->get_meta( '_friendlyorder_fbp' ),
						'fbc'        => (string) $order->get_meta( '_friendlyorder_fbc' ),
						'gclid'      => (string) $order->get_meta( '_friendlyorder_gclid' ),
						'ip'         => (string) $order->get_customer_ip_address(),
						'user_agent' => (string) $order->get_customer_user_agent(),
						'source_url' => home_url( '/' ),
					);
				},
			)
		);
	}
);

/** E configurat vreun cod de măsurare? Fără ID-uri setate din aplicație, pluginul nu adaugă nimic pe site. */
function friendlyorder_tracking_enabled() {
	$s = friendlyorder_tracking_settings();
	return (bool) ( $s['google_ads_id'] || $s['ga4_id'] || $s['meta_pixel_id'] );
}

/**
 * Măsurarea vânzărilor pe site. Scriptul nu încarcă nimic de la Google sau Meta și nu trimite nimic
 * până când vizitatorul nu își dă acordul pentru cookie-uri de marketing în bannerul de cookie-uri al site-ului
 * (WP Consent API, Complianz, CookieYes, Cookiebot sau evenimentul „friendlyorder_consent”).
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! friendlyorder_tracking_enabled() ) {
			return;
		}
		$s = friendlyorder_tracking_settings();
		wp_enqueue_script(
			'friendlyorder-tracking',
			plugins_url( 'assets/fo-tracking.js', __FILE__ ),
			array(),
			FRIENDLYORDER_CONNECTOR_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'friendlyorder-tracking',
			'friendlyorderTracking',
			array(
				'adsId'      => $s['google_ads_id'],
				'ga4Id'      => $s['ga4_id'],
				'pixelId'    => $s['meta_pixel_id'],
				'thankYou'   => friendlyorder_is_thankyou_request() ? 1 : 0,
				'pendingUrl' => esc_url_raw( rest_url( 'friendlyorder/v1/pending' ) ),
			)
		);
	}
);

/** La plasarea comenzii păstrăm datele de atribuire (cookie-urile Meta și clicul Google), pentru trimiterea de pe server. */
/**
 * La plasarea comenzii: păstrează cookie-urile de atribuire (Meta, Google) și ține minte comanda în browserul clientului,
 * ca vânzarea să fie trimisă și când magazinul folosește o pagină de mulțumire personalizată.
 *
 * @param WC_Order $order Comanda nou creată.
 */
function friendlyorder_on_checkout_order( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$fbp   = isset( $_COOKIE['_fbp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) : '';
	$fbc   = isset( $_COOKIE['_fbc'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) : '';
	$gclid = '';
	if ( isset( $_COOKIE['_gcl_aw'] ) ) {
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE['_gcl_aw'] ) ) );
		$gclid = (string) end( $parts );
	}
	if ( $fbp ) {
		$order->update_meta_data( '_friendlyorder_fbp', $fbp );
	}
	if ( $fbc ) {
		$order->update_meta_data( '_friendlyorder_fbc', $fbc );
	}
	if ( $gclid ) {
		$order->update_meta_data( '_friendlyorder_gclid', $gclid );
	}
	$order->save();
	if ( friendlyorder_tracking_enabled() && ! headers_sent() ) {
		setcookie(
			'fo_pending',
			$order->get_id() . '.' . substr( hash_hmac( 'sha256', (string) $order->get_order_key(), wp_salt( 'auth' ) ), 0, 16 ),
			array(
				'expires'  => time() + DAY_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'secure'   => is_ssl(),
				'httponly' => false, // citit de scriptul din pagină; conține doar ID-ul comenzii și o semnătură
				'samesite' => 'Lax',
			)
		);
	}
}
add_action( 'woocommerce_checkout_order_created', 'friendlyorder_on_checkout_order' );
add_action( 'woocommerce_store_api_checkout_order_processed', 'friendlyorder_on_checkout_order' );


/** Achiziția pe pagina de mulțumire: conversie Google Ads (cu Enhanced Conversions), GA4 purchase și Meta Purchase. */
/**
 * Evenimentele de achiziție pentru o comandă (Google Ads, GA4, Meta), cu valoarea și produsele ei.
 *
 * @param WC_Order $order Comanda.
 * @return array Evenimentele de trimis din browser; gol dacă nu e configurat nimic.
 */
function friendlyorder_purchase_payload( $order ) {
	$s = friendlyorder_tracking_settings();
	if ( ! $s['google_ads_id'] && ! $s['ga4_id'] && ! $s['meta_pixel_id'] ) {
		return array();
	}
	$value    = (float) $order->get_total();
	$currency = $order->get_currency();
	$items    = array();
	foreach ( $order->get_items() as $item ) {
		$items[] = array(
			'item_id'   => (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
			'item_name' => $item->get_name(),
			'quantity'  => (int) $item->get_quantity(),
			'price'     => $item->get_quantity() ? round( (float) $item->get_total() / $item->get_quantity(), 2 ) : 0,
		);
	}
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	$phone = preg_replace( '/[^0-9+]/', '', (string) $order->get_billing_phone() );
	if ( $phone && '0' === $phone[0] && 'RO' === $order->get_billing_country() ) {
		$phone = '+4' . $phone; // 07xx → +407xx
	}
	$tid = (string) $order->get_order_number();
	$out = array();
	if ( $s['google_ads_id'] || $s['ga4_id'] ) {
		$out['user_data'] = array_filter(
			array(
				'email'        => $email,
				'phone_number' => $phone,
			)
		);
	}
	if ( $s['google_ads_id'] && $s['google_ads_label'] ) {
		$out['conversion'] = array(
			'send_to'        => $s['google_ads_id'] . '/' . $s['google_ads_label'],
			'value'          => $value,
			'currency'       => $currency,
			'transaction_id' => $tid,
		);
	}
	if ( $s['ga4_id'] ) {
		$out['purchase'] = array(
			'transaction_id' => $tid,
			'value'          => $value,
			'currency'       => $currency,
			'shipping'       => (float) $order->get_shipping_total(),
			'items'          => $items,
		);
	}
	$meta_browser = 'all' === $s['meta_browser'] || ( 'paid' === $s['meta_browser'] && 'cod' !== $order->get_payment_method() );
	if ( $s['meta_pixel_id'] && $meta_browser ) {
		$out['meta'] = array(
			'data'    => array(
				'value'        => $value,
				'currency'     => $currency,
				'content_type' => 'product',
				'content_ids'  => array_column( $items, 'item_id' ),
			),
			'eventID' => 'order_' . $order->get_id(),
		);
	}
	return $out;
}

/** Marchează comanda ca trimisă: o vânzare se trimite o singură dată, oricare ar fi pagina pe care ajunge clientul. */
function friendlyorder_mark_tracked( $order ) {
	$order->update_meta_data( '_friendlyorder_tracked', time() );
	$order->save();
}

/**
 * Comanda ținută minte în cookie-ul fo_pending, dacă e a acestui browser, plătită sau confirmată și încă netrimisă.
 *
 * @return WC_Order|null
 */
function friendlyorder_pending_order() {
	if ( empty( $_COOKIE['fo_pending'] ) ) {
		return null;
	}
	$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE['fo_pending'] ) ) );
	if ( 2 !== count( $parts ) ) {
		return null;
	}
	$order = wc_get_order( absint( $parts[0] ) );
	if ( ! $order || ! hash_equals( substr( hash_hmac( 'sha256', (string) $order->get_order_key(), wp_salt( 'auth' ) ), 0, 16 ), $parts[1] ) ) {
		return null;
	}
	if ( $order->get_meta( '_friendlyorder_tracked' ) ) {
		return null;
	}
	// Doar comenzile plătite sau confirmate (ramburs, transfer): nu trimitem o vânzare dacă plata cu cardul a fost abandonată.
	if ( ! in_array( $order->get_status(), array( 'processing', 'completed', 'on-hold' ), true ) ) {
		return null;
	}
	return $order;
}

/**
 * Pagina de mulțumire a magazinului, oricare ar fi ea: cea standard WooCommerce sau una personalizată
 * („Mulțumim”, CartFlows, FunnelKit). Nu facem pagini noi: recunoaștem pagina pe care magazinul o are deja.
 */
function friendlyorder_thankyou_paths() {
	$paths = get_transient( 'friendlyorder_thankyou_paths' );
	if ( is_array( $paths ) ) {
		return $paths;
	}
	$paths  = array();
	$orders = wc_get_orders(
		array(
			'limit'   => 5,
			'orderby' => 'date',
			'order'   => 'DESC',
			'status'  => array( 'processing', 'completed', 'on-hold' ),
			'type'    => 'shop_order', // fără rambursări
		)
	);
	foreach ( $orders as $o ) {
		if ( ! $o instanceof WC_Order ) {
			continue;
		}
		$path = (string) wp_parse_url( (string) $o->get_checkout_order_received_url(), PHP_URL_PATH );
		// Fără ID-ul comenzii din cale: /checkout/order-received/123/ → /checkout/order-received/.
		$path = preg_replace( '#/\d+/?$#', '/', $path );
		if ( $path && '/' !== $path ) {
			$paths[] = trailingslashit( $path );
		}
	}
	$paths = array_values( array_unique( $paths ) );
	set_transient( 'friendlyorder_thankyou_paths', $paths, DAY_IN_SECONDS );
	return $paths;
}

/** E pagina de mulțumire? Standard, cu cheia comenzii în adresă, sau calea personalizată folosită de magazin. */
function friendlyorder_is_thankyou_request() {
	if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
		return true;
	}
	if ( isset( $_GET['key'] ) && 0 === strpos( sanitize_text_field( wp_unslash( $_GET['key'] ) ), 'wc_order_' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return true;
	}
	$current = trailingslashit( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH ) );
	foreach ( friendlyorder_thankyou_paths() as $path ) {
		if ( 0 === strpos( $current, $path ) ) {
			return true;
		}
	}
	return false;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'friendlyorder/v1',
			'/pending',
			array(
				'methods'             => 'GET',
				// Public: răspunde doar browserului care are cookie-ul semnat al propriei comenzi.
				'permission_callback' => '__return_true',
				'callback'            => function () {
					nocache_headers();
					$order = friendlyorder_pending_order();
					if ( ! $order ) {
						return array( 'events' => null );
					}
					$payload = friendlyorder_purchase_payload( $order );
					friendlyorder_mark_tracked( $order );
					return array( 'events' => $payload ? $payload : null );
				},
			)
		);
		register_rest_route(
			'friendlyorder/v1',
			'/thankyou',
			array(
				'methods'             => 'GET',
				'permission_callback' => 'friendlyorder_can_manage',
				'callback'            => 'friendlyorder_thankyou_info',
			)
		);
	}
);

/**
 * Cum arată finalul comenzii pe acest site: pagina de mulțumire (standard sau personalizată) și pluginurile care pun coduri de urmărire.
 * Nu încarcă nicio pagină și nu trimite nimic: doar citește setările.
 */
function friendlyorder_thankyou_info() {
	$orders   = wc_get_orders(
		array(
			'limit'   => 1,
			'orderby' => 'date',
			'order'   => 'DESC',
			'status'  => array( 'processing', 'completed', 'on-hold' ),
			'type'    => 'shop_order', // fără rambursări
		)
	);
	$standard = wc_get_endpoint_url( 'order-received', '', wc_get_checkout_url() );
	$actual   = '';
	if ( $orders && $orders[0] instanceof WC_Order ) {
		$url    = (string) $orders[0]->get_checkout_order_received_url();
		$actual = (string) wp_parse_url( $url, PHP_URL_PATH );
	}
	$std_path = (string) wp_parse_url( $standard, PHP_URL_PATH );
	$custom   = $actual && $std_path && 0 !== strpos( $actual, rtrim( $std_path, '/' ) );

	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$tracking  = array();
	$thank_you = array();
	foreach ( get_plugins() as $file => $data ) {
		if ( ! is_plugin_active( $file ) || 0 === strpos( $file, 'friendlyorder-connector/' ) ) {
			continue;
		}
		$hay = strtolower( $file . ' ' . $data['Name'] );
		if ( preg_match( '/thank|thankyou|multumi|cartflows|funnel|nextmove|checkout-?wc|fluid-checkout/', $hay ) ) {
			$thank_you[] = $data['Name'];
		}
		if ( preg_match( '/pixel|analytics|gtag|tag-?manager|gtm|conversion|tracking|site-kit|google-listings|google-for-woo|facebook|meta-for|tiktok|conversios|enhanced-e-commerce|insert-headers|wpcode|header-footer/', $hay ) ) {
			$tracking[] = $data['Name'];
		}
	}
	return array(
		'standard_path' => $std_path,
		'actual_path'   => $actual,
		'custom'        => (bool) $custom,
		'thank_you_plugins' => array_values( array_unique( $thank_you ) ),
		'tracking_plugins'  => array_values( array_unique( $tracking ) ),
		'paths'         => friendlyorder_thankyou_paths(),
		'safety_net'    => true,
	);
}
