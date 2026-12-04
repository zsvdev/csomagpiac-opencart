<?php
/**
 * Csomagpiac – rendeléskezelés az adminban:
 * - Értékesítés > Csomagpiac küldemények lista tömeges műveletekkel,
 * - Csomagpiac panel a rendelés oldalán (címke, adatküldés, pont módosítása, státusz, követés),
 * - címke PDF-ek (egyenként és összefűzve).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\Admin\Controller\Extension\Csomagpiac\Sale;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Registry as CarrierRegistry;
use Opencart\System\Library\Extension\Csomagpiac\Checkout\CheckoutState;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac as Csp;
use Opencart\System\Library\Extension\Csomagpiac\I18n;
use Opencart\System\Library\Extension\Csomagpiac\Labels\LabelMerger;
use Opencart\System\Library\Extension\Csomagpiac\Orders\Insurance;
use Opencart\System\Library\Extension\Csomagpiac\Orders\Shipment;
use Opencart\System\Library\Extension\Csomagpiac\Orders\ShipmentService;
use Opencart\System\Library\Extension\Csomagpiac\Orders\ShipmentStatus;

class Csomagpiac extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/csomagpiac/sale/csomagpiac';

	private const LIMIT = 25;

	private function csp(): Csp {
		return Csp::get($this->registry);
	}

	private function token(): string {
		return 'user_token=' . $this->session->data['user_token'];
	}

	private function link(string $route, string $args = ''): string {
		return str_replace('&amp;', '&', $this->url->link($route, $this->token() . ($args !== '' ? '&' . $args : '')));
	}

	private function json(array $json): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE));
	}

	private function canModify(): bool {
		return $this->user->hasPermission('modify', self::ROUTE);
	}

	private function orderId(): int {
		return (int)($this->request->post['order_id'] ?? $this->request->get['order_id'] ?? 0);
	}

	/* ================================================================== lista */

	public function index(): void {
		$this->load->language(self::ROUTE);

		$this->document->setTitle($this->language->get('heading_title'));

		$csp = $this->csp();

		if (!$csp->schema()->isInstalled()) {
			$csp->schema()->install();
		}

		$csp->updates()->maybeCheck();
		$data['update'] = $csp->updates()->banner();

		$filter = [
			'status'   => (string)Csp::unescape($this->request->get['filter_status'] ?? ''),
			'method'   => (string)Csp::unescape($this->request->get['filter_method'] ?? ''),
			'order_id' => (string)Csp::unescape($this->request->get['filter_order_id'] ?? ''),
			'customer' => (string)Csp::unescape($this->request->get['filter_customer'] ?? ''),
		];
		$page = max(1, (int)($this->request->get['page'] ?? 1));

		[$rows, $total] = $this->queryOrders($filter, $page);

		$data['orders'] = [];

		foreach ($rows as $row) {
			$data['orders'][] = $this->listRow($row);
		}

		$url = '';

		foreach ($filter as $key => $value) {
			if ($value !== '') {
				$url .= '&filter_' . $key . '=' . urlencode($value);
			}
		}

		$data['pagination'] = $this->load->controller('common/pagination', [
			'total' => $total,
			'page'  => $page,
			'limit' => self::LIMIT,
			'url'   => $this->url->link(self::ROUTE, $this->token() . $url . '&page={page}'),
		]);

		$data['results'] = sprintf($this->language->get('text_pagination'), $total ? (($page - 1) * self::LIMIT) + 1 : 0, ((($page - 1) * self::LIMIT) > ($total - self::LIMIT)) ? $total : ((($page - 1) * self::LIMIT) + self::LIMIT), $total, (int)ceil($total / self::LIMIT));

		$data['filter'] = $filter;
		$data['methods'] = [];

		foreach ($csp->carriers()->all() as $carrier) {
			$data['methods'][$carrier->key] = $carrier->label();
		}

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $this->token())],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $this->token())],
		];

		$data['action'] = $this->url->link(self::ROUTE, $this->token());
		$data['settings'] = $this->url->link('extension/csomagpiac/shipping/csomagpiac', $this->token());
		$data['urls'] = [
			'create'   => $this->link(self::ROUTE . '.create'),
			'dataOnly' => $this->link(self::ROUTE . '.dataOnly'),
			'refresh'  => $this->link(self::ROUTE . '.refresh'),
			'print'    => $this->link(self::ROUTE . '.print'),
		];
		$data['has_token'] = $csp->settings()->hasToken();
		$data['dev_mode'] = $csp->settings()->isDevMode();
		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE . '_list', $data));
	}

	/**
	 * @param array<string, string> $filter
	 * @return array{0: array<int, array<string, mixed>>, 1: int}
	 */
	private function queryOrders(array $filter, int $page): array {
		$db = $this->db;
		$p = DB_PREFIX;
		$where = ["o.`order_status_id` > '0'", "o.`shipping_method` LIKE '%\"code\":\"csomagpiac.%'"];

		if ($filter['method'] !== '') {
			$where[] = "(s.`method` = '" . $db->escape($filter['method']) . "' OR (s.`method` IS NULL AND o.`shipping_method` LIKE '%\"code\":\"csomagpiac." . $db->escape($filter['method']) . "\"%'))";
		}

		if ($filter['order_id'] !== '') {
			$where[] = "o.`order_id` = '" . (int)$filter['order_id'] . "'";
		}

		if ($filter['customer'] !== '') {
			$where[] = "CONCAT(o.`firstname`, ' ', o.`lastname`) LIKE '%" . $db->escape($filter['customer']) . "%'";
		}

		$where[] = match ($filter['status']) {
			'pending' => "(s.`identifier` IS NULL OR s.`identifier` = '')",
			'sent'    => "s.`identifier` <> ''",
			'nolabel' => "s.`identifier` <> '' AND s.`label_file` = ''",
			'error'   => "(s.`identifier` IS NULL OR s.`identifier` = '') AND s.`last_error` IS NOT NULL AND s.`last_error` <> ''",
			default   => '1',
		};

		$sql = " FROM `{$p}order` o LEFT JOIN `{$p}csomagpiac_shipment` s ON (s.`order_id` = o.`order_id`) LEFT JOIN `{$p}country` sc ON (sc.`country_id` = o.`shipping_country_id`) WHERE " . implode(' AND ', $where);

		$total = (int)$db->query("SELECT COUNT(*) AS `total`" . $sql)->row['total'];

		$rows = $db->query("SELECT s.*, o.`order_id`, o.`firstname`, o.`lastname`, o.`shipping_city`, o.`shipping_postcode`, sc.`iso_code_2` AS `shipping_iso_code_2`, o.`total`, o.`currency_code`, o.`currency_value`, o.`date_added`, o.`order_status_id`, o.`shipping_method`, o.`payment_method`, (SELECT os.`name` FROM `{$p}order_status` os WHERE os.`order_status_id` = o.`order_status_id` AND os.`language_id` = '" . (int)$this->config->get('config_language_id') . "') AS `order_status`" . $sql . " ORDER BY o.`order_id` DESC LIMIT " . (($page - 1) * self::LIMIT) . "," . self::LIMIT)->rows;

		return [$rows, $total];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function listRow(array $row): array {
		$csp = $this->csp();
		$order_id = (int)$row['order_id'];
		$shipping = json_decode((string)$row['shipping_method'], true) ?: [];
		$payment = json_decode((string)$row['payment_method'], true) ?: [];
		$carrier = $csp->carriers()->get((string)($row['method'] ?? '') ?: (string)($shipping['code'] ?? ''));
		$shipment = $row['identifier'] === null ? null : new Shipment(['order_id' => $order_id] + $row);
		$status = $shipment ? $shipment->status() : 0;
		$point = $shipment ? $shipment->point() : null;

		return [
			'order_id'     => $order_id,
			'customer'     => trim($row['firstname'] . ' ' . $row['lastname']),
			'address'      => trim($row['shipping_postcode'] . ' ' . $row['shipping_city'] . ($row['shipping_iso_code_2'] && $row['shipping_iso_code_2'] !== 'HU' ? ' (' . $row['shipping_iso_code_2'] . ')' : '')),
			'date'         => date($this->language->get('date_format_short'), strtotime((string)$row['date_added'])),
			'total'        => $this->currency->format((float)$row['total'], (string)$row['currency_code'], (float)$row['currency_value']),
			'order_status' => (string)$row['order_status'],
			'method'       => $carrier ? $carrier->label() : (string)($shipping['name'] ?? ''),
			'point'        => $point ? (string)($point['name'] ?? '') : '',
			'cod'          => $csp->settings()->isCodPayment((string)($payment['code'] ?? '')),
			'identifier'   => $shipment ? $shipment->displayIdentifier() : '',
			'tracking'     => $shipment ? (string)$shipment->data['tracking_url'] : '',
			'status'       => $shipment && $shipment->exists() ? ShipmentStatus::label($status) : I18n::t('Not shipped yet'),
			'tone'         => $shipment && $shipment->exists() ? ShipmentStatus::tone($status) : 'secondary',
			'has_label'    => $shipment ? $shipment->hasLabel() : false,
			'exists'       => $shipment ? $shipment->exists() : false,
			'large'        => $carrier ? $carrier->isLarge() : false,
			'error'        => $shipment && !$shipment->exists() ? (string)($row['last_error'] ?? '') : '',
			'href'         => $this->url->link('sale/order.info', $this->token() . '&order_id=' . $order_id),
			'label'        => $shipment && $shipment->exists() ? $this->link(self::ROUTE . '.label', 'order_id=' . $order_id) : '',
		];
	}

	/* ================================================================== rendelés panel */

	/**
	 * admin/view/sale/order_info/after: a Csomagpiac panel a rendelés oldalán, az előzmények elé.
	 */
	public function eventOrderInfo(string &$route, array &$data, string &$output): void {
		$order_id = (int)($data['order_id'] ?? 0);

		if ($order_id <= 0 || !$this->user->hasPermission('access', self::ROUTE)) {
			return;
		}

		try {
			$panel = $this->renderPanel($order_id);
		} catch (\Throwable $e) {
			$this->csp()->logger()->exception($e, sprintf('Order #%d: order panel', $order_id));

			return;
		}

		if ($panel === '') {
			return;
		}

		$anchor = '<i class="fa-solid fa-comment"></i>';
		$pos = strpos($output, $anchor);
		$card = $pos !== false ? strrpos(substr($output, 0, $pos), '<div class="card') : false;

		if ($card !== false) {
			$output = substr($output, 0, $card) . $panel . substr($output, $card);
		} else {
			$output = str_replace('{{ footer }}', '', $output) . $panel;
		}
	}

	/**
	 * GET: a panel HTML-je (frissítéshez).
	 */
	public function panel(): void {
		$this->response->setOutput($this->renderPanel($this->orderId()));
	}

	private function renderPanel(int $order_id): string {
		$csp = $this->csp();

		if (!$csp->schema()->isInstalled()) {
			return '';
		}

		$context = $csp->shipmentService()->context($order_id);

		if (!$context) {
			return '';
		}

		[$order, $shipment, $carrier] = $context;

		$this->load->language(self::ROUTE);

		$service = $csp->shipmentService();
		$automata = $service->parcelPayload()->usesAutomata($carrier, $shipment);
		$editable = $shipment->isEditable();
		$status = $shipment->status();
		$point = $shipment->point();

		$data = [];
		$data['order_id'] = $order_id;
		$data['carrier'] = [
			'key'      => $carrier->key,
			'label'    => $carrier->label(),
			'kind'     => $carrier->kind,
			'point'    => $carrier->isPoint(),
			'large'    => $carrier->isLarge(),
			'automata' => $carrier->hasAutomata(),
			'single'   => $carrier->singlePackage,
			'packeta'  => $carrier->handler === Packeta::HANDLER,
			'rules'    => $carrier->parcelRules(),
		];
		$data['editable'] = $editable;
		$data['exists'] = $shipment->exists();
		$data['has_label'] = $shipment->hasLabel();
		$data['identifier'] = $shipment->displayIdentifier();
		$data['csp_identifier'] = $shipment->identifier();
		$data['tracking_url'] = (string)$shipment->data['tracking_url'];
		$data['cost'] = is_numeric($shipment->data['cost']) ? I18n::number((float)$shipment->data['cost']) : (string)$shipment->data['cost'];
		$data['status'] = $shipment->exists() ? ShipmentStatus::label($status) : I18n::t('Not shipped yet');
		$data['tone'] = $shipment->exists() ? ShipmentStatus::tone($status) : 'secondary';
		$data['status_date'] = (string)($shipment->data['status_date'] ?? '');
		$data['last_error'] = (string)($shipment->data['last_error'] ?? '');
		$data['can_finalize'] = $shipment->exists() && $shipment->isLarge() && !$shipment->hasLabel();
		$data['can_label'] = !$shipment->hasLabel();
		$data['can_data_only'] = !$shipment->exists();
		$data['can_delete'] = $shipment->exists() && !ShipmentStatus::isFinal($status);
		$data['modify'] = $this->canModify();
		$data['has_token'] = $csp->settings()->hasToken();

		// Pont
		$data['point'] = $point ? $this->publicPoint($point) : null;
		$data['point_text'] = $point ? CheckoutState::describe($point) : '';

		// Feladási hely
		$locations = $csp->account()->senderLocations();
		$data['sender_locations'] = $locations;
		$data['pickup_loc'] = (string)$shipment->data['pickup_loc'];
		$data['pickup_loc_default'] = $csp->settings()->string('pickup_loc');

		// Utánvét
		$data['cod_override'] = (string)$shipment->data['cod_override'];
		$data['cod_amount'] = $csp->orderData()->codAmount($order, $shipment);
		$data['cod_default'] = $csp->settings()->isCodPayment($csp->orderData()->paymentCode($order)) ? (int)round($csp->orderData()->toHuf((float)$order['total'])) : 0;
		$data['cod_text'] = $data['cod_amount'] > 0 ? I18n::number($data['cod_amount']) . ' Ft' : $this->language->get('text_no_cod');

		// Biztosítás
		$data['insurance'] = Insurance::supports($carrier);

		if ($data['insurance']) {
			$data['insured_value'] = (string)$shipment->data['insured_value'];
			$data['insured_default'] = $service->insurance()->defaultValue($order, $carrier, $shipment, $automata);
			$data['insured_limit'] = I18n::number($service->insurance()->limit($carrier, $shipment, $automata));
		}

		// Automata
		$override = $shipment->automata();
		$data['automata_value'] = $override === null ? '' : ($override ? '1' : '0');
		$data['automata_default'] = (bool)(int)$csp->settings()->method($carrier->key)['automata'];

		// Csomagok
		if (!$carrier->isLarge()) {
			$weights = $service->parcelPayload()->weights($order, $shipment, $carrier->singlePackage);
			$stored = $shipment->packageWeights();
			$data['packages'] = [];

			foreach ($weights as $index => $weight) {
				$data['packages'][] = ['value' => $stored[$index + 1] ?? '', 'placeholder' => $weight];
			}

			$data['max_packages'] = $carrier->singlePackage ? 1 : Shipment::MAX_PACKAGES;
		}

		if ($data['carrier']['packeta']) {
			$size = $shipment->packageSize();
			$auto = $service->parcelPayload()->packetaAutomaticSize($order) ?? $service->parcelPayload()->defaultPacketaSize();
			$data['package_size'] = $size ?? ['length' => '', 'width' => '', 'height' => ''];
			$data['package_size_auto'] = $auto;
			$data['package_size_required'] = $point && Packeta::requiresSize((string)$point['id']);
		}

		if ($carrier->isLarge()) {
			$data['boxes'] = $service->largePayload()->boxes($order, $shipment);
			$data['box_limit'] = I18n::number(\Opencart\System\Library\Extension\Csomagpiac\Orders\LargePayload::maxBoxWeightKg($service->largePayload()->handler()));
		}

		$data['notes'] = $csp->orderHistory()->notes($order_id, 20);

		$data['urls'] = [
			'panel'       => $this->link(self::ROUTE . '.panel', 'order_id=' . $order_id),
			'save'        => $this->link(self::ROUTE . '.save'),
			'create'      => $this->link(self::ROUTE . '.create'),
			'dataOnly'    => $this->link(self::ROUTE . '.dataOnly'),
			'finalize'    => $this->link(self::ROUTE . '.finalize'),
			'delete'      => $this->link(self::ROUTE . '.delete'),
			'refresh'     => $this->link(self::ROUTE . '.refresh'),
			'history'     => $this->link(self::ROUTE . '.history', 'order_id=' . $order_id),
			'changePoint' => $this->link(self::ROUTE . '.changePoint'),
			'points'      => $this->link(self::ROUTE . '.points', 'method=' . $carrier->key . '&order_id=' . $order_id),
			'label'       => $this->link(self::ROUTE . '.label', 'order_id=' . $order_id),
			'settings'    => $this->link('extension/csomagpiac/shipping/csomagpiac'),
		];

		$data['picker'] = $carrier->isPoint() ? $this->pickerConfig() : null;
		$data['catalog'] = HTTP_CATALOG;
		$data['user_token'] = $this->session->data['user_token'];
		$data['version'] = Csp::VERSION;

		return $this->load->view(self::ROUTE . '_order', $data);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function publicPoint(array $point): array {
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
	 * A pontválasztó beállításai (a vásárlói oldal szkriptje és stílusa töltődik be).
	 *
	 * @return array<string, mixed>
	 */
	private function pickerConfig(): array {
		$settings = $this->csp()->settings();
		$days = [];

		foreach (['hetfo', 'kedd', 'szerda', 'csutortok', 'pentek', 'szombat', 'vasarnap'] as $day) {
			$days[$day] = $this->language->get('text_day_' . $day);
		}

		$keys = ['title' => 'text_picker_title', 'chooseCta' => 'text_choose_cta', 'change' => 'text_change', 'searchPlaceholder' => 'text_search', 'searchLabel' => 'text_search_label', 'locate' => 'text_locate', 'locateError' => 'text_locate_error', 'close' => 'text_close', 'loading' => 'text_loading', 'loadError' => 'text_load_error', 'empty' => 'text_empty', 'noResults' => 'text_no_results_points', 'noneInView' => 'text_none_in_view', 'resultsCount' => 'text_results', 'inViewCount' => 'text_in_view', 'firstShown' => 'text_first_shown', 'choose' => 'text_choose', 'chooseNamed' => 'text_choose_named', 'chooseThis' => 'text_choose_this', 'showOnMap' => 'text_show_on_map', 'selected' => 'text_selected', 'saving' => 'text_saving', 'saveError' => 'text_save_error', 'openingHours' => 'text_opening_hours', 'closed' => 'text_closed'];
		$i18n = ['days' => $days];

		foreach ($keys as $js => $key) {
			$i18n[$js] = $this->language->get($key);
		}

		return [
			'assetBase'   => HTTP_CATALOG . 'extension/csomagpiac/catalog/view/javascript/',
			'tileUrl'     => $settings->tileUrl(),
			'attribution' => strip_tags($settings->tileAttribution(), '<a>'),
			'i18n'        => $i18n,
		];
	}

	/* ================================================================== műveletek */

	/**
	 * A panel űrlapjának mezői (mentés és címkekészítés előtt).
	 *
	 * @return array<string, mixed>
	 */
	private function postedFields(): array {
		$post = (array)Csp::unescape($this->request->post);
		$fields = [];

		foreach (['pickup_loc', 'cod_override', 'insured_value', 'automata'] as $key) {
			if (array_key_exists($key, $post)) {
				$fields[$key] = $post[$key];
			}
		}

		foreach (['packages', 'package_size', 'large_items'] as $key) {
			if (isset($post[$key]) && is_array($post[$key])) {
				$fields[$key] = $post[$key];
			}
		}

		return $fields;
	}

	private function saveFieldsIfPosted(int $order_id): ?string {
		$fields = $this->postedFields();

		if (!$fields) {
			return null;
		}

		try {
			$this->csp()->shipmentService()->saveFields($order_id, $fields);
		} catch (\InvalidArgumentException $e) {
			return $e->getMessage();
		}

		return null;
	}

	private function guard(): ?array {
		$this->load->language(self::ROUTE);

		if (!$this->canModify()) {
			return ShipmentService::fail($this->language->get('error_permission'));
		}

		if ($this->orderId() <= 0) {
			return ShipmentService::fail($this->language->get('error_order'));
		}

		return null;
	}

	public function save(): void {
		if ($error = $this->guard()) {
			$this->json($error);

			return;
		}

		$message = $this->saveFieldsIfPosted($this->orderId());

		$this->json($message === null ? ShipmentService::ok($this->language->get('text_saved')) : ShipmentService::fail($message));
	}

	public function create(): void {
		$this->runCreate(false);
	}

	public function dataOnly(): void {
		$this->runCreate(true);
	}

	private function runCreate(bool $data_only): void {
		if ($error = $this->guard()) {
			$this->json($error);

			return;
		}

		$order_id = $this->orderId();
		$message = $this->saveFieldsIfPosted($order_id);

		if ($message !== null) {
			$this->json(ShipmentService::fail($message));

			return;
		}

		$result = $this->csp()->shipmentService()->create($order_id, $data_only);
		$result['order_id'] = $order_id;
		$result['label'] = $result['success'] && !$data_only ? $this->link(self::ROUTE . '.label', 'order_id=' . $order_id) : '';

		$this->json($result);
	}

	public function finalize(): void {
		if ($error = $this->guard()) {
			$this->json($error);

			return;
		}

		$this->json($this->csp()->shipmentService()->finalize($this->orderId()));
	}

	public function delete(): void {
		if ($error = $this->guard()) {
			$this->json($error);

			return;
		}

		$this->json($this->csp()->shipmentService()->delete($this->orderId()));
	}

	/**
	 * POST: státusz frissítése (order_id vagy order_ids[]).
	 */
	public function refresh(): void {
		$this->load->language(self::ROUTE);

		if (!$this->canModify()) {
			$this->json(ShipmentService::fail($this->language->get('error_permission')));

			return;
		}

		$ids = array_values(array_filter(array_map('intval', (array)($this->request->post['order_ids'] ?? [$this->orderId()]))));

		if (!$ids) {
			$this->json(ShipmentService::fail($this->language->get('error_order')));

			return;
		}

		$this->json($this->csp()->statusSync()->sync($ids));
	}

	public function history(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('access', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		try {
			$events = $this->csp()->shipmentService()->history($this->orderId());
		} catch (\Throwable $e) {
			$this->json(['error' => $e->getMessage()]);

			return;
		}

		$this->json(['events' => $events]);
	}

	public function changePoint(): void {
		if ($error = $this->guard()) {
			$this->json($error);

			return;
		}

		$result = $this->csp()->shipmentService()->changePoint($this->orderId(), trim((string)Csp::unescape($this->request->post['point_id'] ?? '')));

		if (!empty($result['point'])) {
			$result['point'] = $this->publicPoint($result['point']);
		}

		$this->json($result);
	}

	/**
	 * GET: a mód pontjai a pontválasztóhoz (Packetánál a rendelés szállítási országáé).
	 */
	public function points(): void {
		$csp = $this->csp();
		$carrier = $csp->carriers()->get((string)($this->request->get['method'] ?? ''));

		if (!$carrier || !$carrier->isPoint() || !$this->user->hasPermission('access', self::ROUTE)) {
			$this->json(['error' => 'Invalid method']);

			return;
		}

		$country = null;
		$postcode = '';
		$order = $csp->orderData()->order($this->orderId());

		if ($order) {
			$postcode = (string)$order['shipping_postcode'];

			if ($carrier->isForeign()) {
				$country = strtoupper((string)($order['shipping_iso'] ?? ''));
			}
		}

		$labels = CarrierRegistry::pointTypeLabels();
		$types = [];

		foreach ($carrier->pointTypes as $type_id) {
			$types[$type_id] = $labels[$type_id] ?? '';
		}

		$this->json([
			'types'    => (object)array_replace($types, $csp->points()->typeNames($carrier->pointTypes)),
			'points'   => $csp->points()->compactForTypes($carrier->pointTypes, $country),
			'postcode' => $postcode,
		]);
	}

	/**
	 * GET: egy rendelés címkéje (PDF).
	 */
	public function label(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('access', self::ROUTE)) {
			$this->response->setOutput($this->language->get('error_permission'));

			return;
		}

		$order_id = $this->orderId();

		try {
			$pdf = $this->csp()->shipmentService()->labelPdf($order_id);
		} catch (\Throwable $e) {
			$this->response->setOutput(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));

			return;
		}

		$this->pdf($pdf, 'csomagpiac-' . $order_id . '.pdf');
	}

	/**
	 * GET: több rendelés címkéi egy PDF-ben (order_ids=1,2,3).
	 */
	public function print(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('access', self::ROUTE)) {
			$this->response->setOutput($this->language->get('error_permission'));

			return;
		}

		$csp = $this->csp();
		$ids = array_values(array_filter(array_map('intval', explode(',', (string)($this->request->get['order_ids'] ?? '')))));
		$paths = [];
		$missing = [];

		foreach ($ids as $order_id) {
			try {
				$csp->shipmentService()->labelPdf($order_id);
				$shipment = $csp->shipments()->find($order_id);
				$path = $shipment ? $csp->labels()->path((string)$shipment->data['label_file']) : null;

				if ($path) {
					$paths[] = $path;
				} else {
					$missing[] = $order_id;
				}
			} catch (\Throwable $e) {
				$missing[] = $order_id;
			}
		}

		if (!$paths) {
			$this->response->setOutput($this->language->get('error_no_labels'));

			return;
		}

		try {
			$pdf = (new LabelMerger())->merge($paths, $csp->settings()->bulkLayout());
		} catch (\Throwable $e) {
			$csp->logger()->exception($e, 'Bulk label print');
			$this->response->setOutput(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));

			return;
		}

		if ($missing) {
			$csp->logger()->warning(sprintf('Bulk label print: no label for orders %s', implode(', ', $missing)));
		}

		$this->pdf($pdf, 'csomagpiac-labels-' . date('Ymd-His') . '.pdf');
	}

	private function pdf(string $pdf, string $filename): void {
		$this->response->addHeader('Content-Type: application/pdf');
		$this->response->addHeader('Content-Disposition: inline; filename="' . $filename . '"');
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->setOutput($pdf);
	}

	/* ================================================================== menü */

	/**
	 * admin/view/common/column_left/before: „Csomagpiac küldemények” az Értékesítés menüben.
	 */
	public function eventMenu(string &$route, array &$data, string &$code, string &$output): void {
		if (!isset($data['menus']) || !is_array($data['menus']) || !$this->user->hasPermission('access', self::ROUTE)) {
			return;
		}

		$this->load->language(self::ROUTE, 'csomagpiac_menu');

		// Új verzió keresése (legfeljebb 12 óránként); a hiba nem akaszthatja meg az admin oldalt.
		try {
			$csp = $this->csp();

			if ($csp->schema()->isInstalled()) {
				$csp->updates()->maybeCheck();
			}
		} catch (\Throwable $e) {
			// csendben kihagyjuk
		}

		foreach ($data['menus'] as &$menu) {
			if (($menu['id'] ?? '') === 'menu-sale') {
				$menu['children'][] = [
					'name'     => $this->language->get('csomagpiac_menu_text_menu'),
					'href'     => $this->url->link(self::ROUTE, $this->token()),
					'children' => [],
				];
			}
		}
	}
}
