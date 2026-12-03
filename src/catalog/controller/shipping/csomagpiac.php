<?php
/**
 * Csomagpiac – pénztári végpontok (pontlista, pontválasztás) és eseménykezelők.
 *
 * Események (a telepítő regisztrálja):
 * - catalog/view/checkout/shipping_method/after       → a pontválasztó kártya és a szkriptek
 * - catalog/view/checkout/confirm/before              → pont nélkül nincs „Megerősítés” gomb
 * - catalog/model/checkout/order.addOrder/before      → a pont a szállítási mód nevébe kerül
 * - catalog/model/checkout/order.editOrder/before     → ugyanez a rendelés frissítésekor
 * - catalog/model/checkout/order.addOrder/after       → a választás rögzítése a küldeménytáblába
 * - catalog/model/checkout/order.editOrder/after      → ugyanez
 * - catalog/model/checkout/payment_method.getMethods/after → Packetánál, ahol nem kérhető, nincs utánvét
 * - catalog/controller/extension/ * /payment/ * .confirm/before → szerveroldali védelem a véglegesítéskor
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\Catalog\Controller\Extension\Csomagpiac\Shipping;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Registry as CarrierRegistry;
use Opencart\System\Library\Extension\Csomagpiac\Checkout\CheckoutState;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac as Csp;

class Csomagpiac extends \Opencart\System\Engine\Controller {
	private function csp(): Csp {
		return Csp::get($this->registry);
	}

	private function json(array $json): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * A pontválasztó szövegei és beállításai.
	 *
	 * @return array<string, mixed>
	 */
	private function pickerConfig(): array {
		$this->load->language('extension/csomagpiac/shipping/csomagpiac');

		$days = [];

		foreach (['hetfo', 'kedd', 'szerda', 'csutortok', 'pentek', 'szombat', 'vasarnap'] as $day) {
			$days[$day] = $this->language->get('text_day_' . $day);
		}

		$settings = $this->csp()->settings();

		return [
			'assetBase'   => 'extension/csomagpiac/catalog/view/javascript/',
			'tileUrl'     => $settings->tileUrl(),
			'attribution' => strip_tags($settings->tileAttribution(), '<a>'),
			'i18n'        => [
				'title'             => $this->language->get('text_picker_title'),
				'fieldLabel'        => $this->language->get('text_pickup_point'),
				'chooseCta'         => $this->language->get('text_choose_cta'),
				'change'            => $this->language->get('text_change'),
				'required'          => $this->language->get('error_point_required'),
				'searchPlaceholder' => $this->language->get('text_search'),
				'searchLabel'       => $this->language->get('text_search_label'),
				'locate'            => $this->language->get('text_locate'),
				'locateError'       => $this->language->get('text_locate_error'),
				'close'             => $this->language->get('text_close'),
				'loading'           => $this->language->get('text_loading'),
				'loadError'         => $this->language->get('text_load_error'),
				'empty'             => $this->language->get('text_empty'),
				'noResults'         => $this->language->get('text_no_results'),
				'noneInView'        => $this->language->get('text_none_in_view'),
				'resultsCount'      => $this->language->get('text_results'),
				'inViewCount'       => $this->language->get('text_in_view'),
				'firstShown'        => $this->language->get('text_first_shown'),
				'choose'            => $this->language->get('text_choose'),
				'chooseNamed'       => $this->language->get('text_choose_named'),
				'chooseThis'        => $this->language->get('text_choose_this'),
				'showOnMap'         => $this->language->get('text_show_on_map'),
				'selected'          => $this->language->get('text_selected'),
				'saving'            => $this->language->get('text_saving'),
				'saveError'         => $this->language->get('text_save_error'),
				'openingHours'      => $this->language->get('text_opening_hours'),
				'closed'            => $this->language->get('text_closed'),
				'days'              => $days,
			],
		];
	}

	/**
	 * A pont a választóhoz (JS) használt formában.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function publicPoint(?array $point): ?array {
		if (!$point) {
			return null;
		}

		$types = CarrierRegistry::pointTypeLabels();

		return [
			'id'       => (string)$point['id'],
			'typeId'   => (int)($point['type_id'] ?? 0),
			'typeName' => (string)(($point['type_name'] ?? '') !== '' ? $point['type_name'] : ($types[(int)($point['type_id'] ?? 0)] ?? '')),
			'name'     => (string)($point['name'] ?? ''),
			'zip'      => (string)($point['zip'] ?? ''),
			'city'     => (string)($point['city'] ?? ''),
			'address'  => (string)($point['address'] ?? ''),
		];
	}

	/**
	 * GET: a szállítási mód pontjai ({types, points, postcode}).
	 */
	public function points(): void {
		$csp = $this->csp();
		$carrier = $csp->carriers()->get((string)($this->request->get['method'] ?? ''));

		if (!$carrier || !$carrier->isPoint()) {
			$this->load->language('extension/csomagpiac/shipping/csomagpiac');
			$this->json(['error' => $this->language->get('error_method')]);

			return;
		}

		$country = null;

		if ($carrier->isForeign()) {
			$country = $csp->checkout()->shippingCountry() ?: strtoupper((string)($this->request->get['country'] ?? ''));
		}

		$types = CarrierRegistry::pointTypeLabels();
		$type_names = [];

		foreach ($carrier->pointTypes as $type_id) {
			$type_names[$type_id] = $types[$type_id] ?? '';
		}

		$type_names = array_replace($type_names, $csp->points()->typeNames($carrier->pointTypes));

		$this->response->addHeader('Cache-Control: private, max-age=600');
		$this->json([
			'types'    => (object)$type_names,
			'points'   => $csp->points()->compactForTypes($carrier->pointTypes, $country),
			'postcode' => (string)($this->session->data['shipping_address']['postcode'] ?? ''),
		]);
	}

	/**
	 * GET: a pénztár állapota (választott mód, pont).
	 */
	public function state(): void {
		$csp = $this->csp();
		$carrier = $csp->checkout()->carrier();

		if (!$carrier || !$carrier->isPoint()) {
			$this->json(['point_method' => false]);

			return;
		}

		$title = (string)($this->session->data['shipping_method']['name'] ?? $carrier->defaultTitle());

		$this->json([
			'point_method' => true,
			'key'          => $carrier->key,
			'label'        => $title,
			'point'        => self::publicPoint($csp->checkout()->point($carrier)),
			'postcode'     => (string)($this->session->data['shipping_address']['postcode'] ?? ''),
		]);
	}

	/**
	 * POST: pont választása (method, point_id).
	 */
	public function select(): void {
		$this->load->language('extension/csomagpiac/shipping/csomagpiac');

		$csp = $this->csp();
		$carrier = $csp->carriers()->get((string)($this->request->post['method'] ?? ''));

		if (!$carrier || !$carrier->isPoint()) {
			$this->json(['error' => $this->language->get('error_method')]);

			return;
		}

		$point = $csp->checkout()->validPoint($carrier, trim((string)Csp::unescape($this->request->post['point_id'] ?? '')));

		if (!$point) {
			$this->json(['error' => $this->language->get('error_point_invalid')]);

			return;
		}

		$csp->checkout()->remember($carrier, $point);

		$this->json(['success' => true, 'point' => self::publicPoint($point)]);
	}

	/**
	 * A véglegesítés tiltott (pont nélkül / nem engedélyezett utánvéttel): hibaüzenet JSON-ban.
	 */
	public function blocked(): void {
		$this->load->language('extension/csomagpiac/shipping/csomagpiac');

		$message = $this->csp()->checkout()->isPointMissing()
			? $this->language->get('error_point_required')
			: \Opencart\System\Library\Extension\Csomagpiac\I18n::t('Cash on delivery is not available with Packeta to this country / delivery method. The order needs a prepaid payment method or a different shipping method.');

		$this->json(['error' => $message]);
	}

	/* ------------------------------------------------------------------ események */

	/**
	 * A szállítási mód blokk alá a pontválasztó kártya, a stílus és a szkriptek.
	 */
	public function eventShippingMethodView(string &$route, array &$data, string &$output): void {
		if (!$this->csp()->settings()->isEnabled()) {
			return;
		}

		$language = (string)$this->config->get('config_language');
		$checkout = [
			'stateUrl'   => 'index.php?route=extension/csomagpiac/shipping/csomagpiac.state&language=' . $language,
			'selectUrl'  => 'index.php?route=extension/csomagpiac/shipping/csomagpiac.select&language=' . $language,
			'pointsUrl'  => 'index.php?route=extension/csomagpiac/shipping/csomagpiac.points&language=' . $language,
			'confirmUrl' => 'index.php?route=checkout/confirm.confirm&language=' . $language,
		];
		$version = rawurlencode(Csp::VERSION);
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP;

		$output .= '<div id="csomagpiac-point-box" class="csp-checkout mt-3" hidden></div>'
			. '<link rel="stylesheet" href="extension/csomagpiac/catalog/view/stylesheet/csomagpiac.css?v=' . $version . '"/>'
			. '<script>window.cspPicker = ' . json_encode($this->pickerConfig(), $flags) . '; window.cspCheckout = ' . json_encode($checkout, $flags) . ';</script>'
			. '<script src="extension/csomagpiac/catalog/view/javascript/csomagpiac/picker.js?v=' . $version . '"></script>'
			. '<script src="extension/csomagpiac/catalog/view/javascript/csomagpiac/checkout.js?v=' . $version . '"></script>';
	}

	/**
	 * Megerősítés blokk: pont nélkül (vagy nem engedélyezett utánvéttel) a fizetési gomb helyett figyelmeztetés.
	 */
	public function eventConfirmView(string &$route, array &$data, string &$code, string &$output): void {
		$csp = $this->csp();

		if (!$csp->settings()->isEnabled() || empty($data['payment'])) {
			return;
		}

		$this->load->language('extension/csomagpiac/shipping/csomagpiac');

		$message = '';

		if ($csp->checkout()->isPointMissing()) {
			$message = $this->language->get('error_point_required');
		} elseif (!$this->codPermitted()) {
			$message = \Opencart\System\Library\Extension\Csomagpiac\I18n::t('Cash on delivery is not available with Packeta to this country / delivery method. The order needs a prepaid payment method or a different shipping method.');
		}

		if ($message !== '') {
			$data['payment'] = '<div class="alert alert-warning csp-checkout__blocked"><i class="fa-solid fa-location-dot"></i> ' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>'
				. '<div class="text-end"><button type="button" class="btn btn-primary" disabled>' . htmlspecialchars((string)($data['button_confirm'] ?? 'Confirm'), ENT_QUOTES, 'UTF-8') . '</button></div>';
		}
	}

	/**
	 * Utánvétes fizetés választható-e a jelenlegi móddal.
	 */
	private function codPermitted(): bool {
		$payment = (string)($this->session->data['payment_method']['code'] ?? '');
		$csp = $this->csp();

		return $payment === '' || !$csp->settings()->isCodPayment($payment) || $csp->checkout()->codAllowed();
	}

	/**
	 * Fizetési mód véglegesítése előtt (pl. extension/opencart/payment/cod.confirm): ha hiányzik a pont, a kérés
	 * a blocked() végpontra kerül, így a rendelés nem kap státuszt.
	 */
	public function eventPaymentConfirm(string &$route, array &$args): void {
		$csp = $this->csp();

		if (!$csp->settings()->isEnabled() || !isset($this->session->data['shipping_method'])) {
			return;
		}

		if ($csp->checkout()->isPointMissing() || !$this->codPermitted()) {
			$csp->logger()->warning(sprintf('Checkout blocked at %s: %s', $route, $csp->checkout()->isPointMissing() ? 'pickup point missing' : 'cash on delivery not allowed'));
			$route = 'extension/csomagpiac/shipping/csomagpiac.blocked';
		}
	}

	/**
	 * A rendelés szállítási módjának nevébe a választott pont (így az e-mailben és a fiókban is látszik).
	 */
	public function eventAddOrderBefore(string &$route, array &$args): void {
		if (isset($args[0]) && is_array($args[0])) {
			$this->appendPointToName($args[0]);
		}
	}

	public function eventEditOrderBefore(string &$route, array &$args): void {
		if (isset($args[1]) && is_array($args[1])) {
			$this->appendPointToName($args[1]);
		}
	}

	private function appendPointToName(array &$order): void {
		$csp = $this->csp();
		$carrier = $csp->carriers()->fromShippingCode((string)($order['shipping_method']['code'] ?? ''));

		if (!$carrier || !$carrier->isPoint()) {
			return;
		}

		$point = $csp->checkout()->point($carrier);

		if ($point) {
			$this->load->language('extension/csomagpiac/shipping/csomagpiac');
			$order['shipping_method']['name'] = sprintf($this->language->get('text_point_suffix'), (string)$order['shipping_method']['name'], CheckoutState::describe($point));
		}
	}

	public function eventAddOrderAfter(string &$route, array &$args, mixed &$output): void {
		if ((int)$output > 0 && isset($args[0]) && is_array($args[0])) {
			$this->recordChoice((int)$output, $args[0]);
		}
	}

	public function eventEditOrderAfter(string &$route, array &$args, mixed &$output): void {
		if (isset($args[0], $args[1]) && is_array($args[1])) {
			$this->recordChoice((int)$args[0], $args[1]);
		}
	}

	private function recordChoice(int $order_id, array $order): void {
		$csp = $this->csp();
		$carrier = $csp->carriers()->fromShippingCode((string)($order['shipping_method']['code'] ?? ''));

		if (!$carrier || $order_id <= 0) {
			return;
		}

		try {
			$csp->shipmentService()->recordCheckoutChoice($order_id, $carrier, $carrier->isPoint() ? $csp->checkout()->point($carrier) : null);
		} catch (\Throwable $e) {
			$csp->logger()->exception($e, sprintf('Order #%d: checkout choice', $order_id));
		}
	}

	/**
	 * Packetánál, ahol nem kérhető utánvét, az utánvétes fizetési módok elrejtése.
	 */
	public function eventPaymentMethods(string &$route, array &$args, mixed &$output): void {
		if (!is_array($output) || !$output) {
			return;
		}

		$csp = $this->csp();

		if (!$csp->settings()->isEnabled() || $csp->checkout()->codAllowed()) {
			return;
		}

		foreach (array_keys($output) as $code) {
			if ($csp->settings()->isCodPayment((string)$code)) {
				unset($output[$code]);
			}
		}
	}
}
