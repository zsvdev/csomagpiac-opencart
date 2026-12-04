<?php
/**
 * Csomagpiac – beállítások, telepítés / eltávolítás.
 *
 * Bővítmények > Bővítmények > Szállítás > Csomagpiac.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\Admin\Controller\Extension\Csomagpiac\Shipping;

use Opencart\System\Library\Extension\Csomagpiac\Api\AccountCache;
use Opencart\System\Library\Extension\Csomagpiac\Api\ApiException;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Registry as CarrierRegistry;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac as Csp;
use Opencart\System\Library\Extension\Csomagpiac\Orders\ShipmentStatus;
use Opencart\System\Library\Extension\Csomagpiac\Points\Sync;
use Opencart\System\Library\Extension\Csomagpiac\Settings;
use Opencart\System\Library\Extension\Csomagpiac\Shipping\CostCalculator;

class Csomagpiac extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/csomagpiac/shipping/csomagpiac';

	/**
	 * További útvonalak, amelyekhez a telepítés jogosultságot ad (az adminisztrátor csoportnak).
	 */
	private const EXTRA_ROUTES = ['extension/csomagpiac/sale/csomagpiac', 'extension/csomagpiac/total/csomagpiac_cod'];

	/**
	 * Események: kód => [trigger, action, sort].
	 */
	private const EVENTS = [
		'csomagpiac_shipping_view'   => ['catalog/view/checkout/shipping_method/after', 'extension/csomagpiac/shipping/csomagpiac.eventShippingMethodView'],
		'csomagpiac_confirm_view'    => ['catalog/view/checkout/confirm/before', 'extension/csomagpiac/shipping/csomagpiac.eventConfirmView'],
		'csomagpiac_payment_confirm' => ['catalog/controller/extension/*/payment/*.confirm/before', 'extension/csomagpiac/shipping/csomagpiac.eventPaymentConfirm'],
		'csomagpiac_order_add_b'     => ['catalog/model/checkout/order.addOrder/before', 'extension/csomagpiac/shipping/csomagpiac.eventAddOrderBefore'],
		'csomagpiac_order_edit_b'    => ['catalog/model/checkout/order.editOrder/before', 'extension/csomagpiac/shipping/csomagpiac.eventEditOrderBefore'],
		'csomagpiac_order_add_a'     => ['catalog/model/checkout/order.addOrder/after', 'extension/csomagpiac/shipping/csomagpiac.eventAddOrderAfter'],
		'csomagpiac_order_edit_a'    => ['catalog/model/checkout/order.editOrder/after', 'extension/csomagpiac/shipping/csomagpiac.eventEditOrderAfter'],
		'csomagpiac_payment_methods' => ['catalog/model/checkout/payment_method.getMethods/after', 'extension/csomagpiac/shipping/csomagpiac.eventPaymentMethods'],
		'csomagpiac_admin_order'     => ['admin/view/sale/order_info/after', 'extension/csomagpiac/sale/csomagpiac.eventOrderInfo'],
		'csomagpiac_admin_menu'      => ['admin/view/common/column_left/before', 'extension/csomagpiac/sale/csomagpiac.eventMenu'],
	];

	private function csp(): Csp {
		return Csp::get($this->registry);
	}

	private function token(): string {
		return 'user_token=' . $this->session->data['user_token'];
	}

	private function json(array $json): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE));
	}

	/* ================================================================== beállítások oldal */

	public function index(): void {
		$this->load->language(self::ROUTE);

		$this->document->setTitle($this->language->get('heading_title'));

		$csp = $this->csp();

		// Régi telepítés / kézi másolás után a táblák pótlása.
		if (!$csp->schema()->isInstalled()) {
			$csp->schema()->install();
		}

		$settings = $csp->settings();

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $this->token())],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $this->token() . '&type=shipping')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $this->token())],
		];

		$data['save'] = $this->url->link(self::ROUTE . '.save', $this->token());
		$data['back'] = $this->url->link('marketplace/extension', $this->token() . '&type=shipping');
		$data['url_account'] = $this->url->link(self::ROUTE . '.account', $this->token());
		$data['url_points_start'] = $this->url->link(self::ROUTE . '.pointsStart', $this->token());
		$data['url_points_step'] = $this->url->link(self::ROUTE . '.pointsStep', $this->token());
		$data['url_status_sync'] = $this->url->link(self::ROUTE . '.statusSync', $this->token());
		$data['url_log'] = $this->url->link(self::ROUTE . '.log', $this->token());
		$data['url_log_download'] = $this->url->link(self::ROUTE . '.logDownload', $this->token());
		$data['url_log_clear'] = $this->url->link(self::ROUTE . '.logClear', $this->token());
		$data['url_shipments'] = $this->url->link('extension/csomagpiac/sale/csomagpiac', $this->token());
		$data['url_cod_total'] = $this->url->link('extension/csomagpiac/total/csomagpiac_cod', $this->token());
		$data['url_update_check'] = $this->url->link(self::ROUTE . '.updateCheck', $this->token());

		$data['version'] = Csp::VERSION;
		$data['s'] = $settings->all();
		$data['s']['token'] = '';
		$data['has_token'] = $settings->hasToken();
		$data['token_hint'] = $settings->hasToken() ? str_repeat('•', 8) . substr($settings->token(), -4) : '';
		$data['default_shop_id'] = Settings::defaultShopId($this->config);

		foreach (['cod_payments', 'status_sync_excluded', 'packeta_point_countries'] as $key) {
			$data['s'][$key] = $settings->getArray($key);
		}

		$data['status_mapping'] = $settings->statusMapping();

		// Frissítés
		$csp->updates()->maybeCheck();
		$data['update'] = $csp->updates()->banner();
		$data['update_status'] = $this->updateView();

		// Fiók
		$data['account'] = $this->accountView();

		// Szállítási módok
		$data['carriers'] = [];

		foreach ($csp->carriers()->all() as $carrier) {
			$method = $settings->method($carrier->key);
			$allowed = $csp->account()->allowsHandler($carrier->handler);

			if ($allowed !== false && $carrier->requiresService !== null && $csp->account()->hasService($carrier->requiresService) === false) {
				$allowed = false;
			}

			$data['carriers'][] = [
				'key'          => $carrier->key,
				'label'        => $carrier->label(),
				'kind'         => $carrier->kind,
				'kind_text'    => $this->language->get('text_kind_' . $carrier->kind) . ($carrier->isForeign() ? ' · ' . $this->language->get('text_abroad') : ''),
				'automata'     => $carrier->hasAutomata(),
				'rules'        => $carrier->parcelRules(),
				'allowed'      => $allowed,
				'method'       => $method + [
					'weight_rules_list' => CostCalculator::rules($method['weight_rules']),
					'total_rules_list'  => CostCalculator::rules($method['total_rules']),
				],
			];
		}

		$data['cost_by_options'] = [
			CostCalculator::BY_NONE    => $this->language->get('text_cost_by_none'),
			CostCalculator::BY_WEIGHT  => $this->language->get('text_cost_by_weight'),
			CostCalculator::BY_TOTAL   => $this->language->get('text_cost_by_total'),
			CostCalculator::BY_SMALLER => $this->language->get('text_cost_by_smaller'),
			CostCalculator::BY_BIGGER  => $this->language->get('text_cost_by_bigger'),
		];

		// Pontok
		$data['points'] = $this->pointsView();
		$packeta_countries = $csp->packeta()->countries([\Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta::MODE_POINT, \Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta::MODE_PARTNER_POINT]);
		$data['packeta_countries'] = $packeta_countries;
		$data['packeta_known'] = $csp->packeta()->options() !== null;
		$data['packeta_cod_blocked'] = $csp->packeta()->options() ? \Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta::codBlockedLabels($csp->packeta()->options()) : [];

		// Státuszok
		$data['shipment_statuses'] = [];

		foreach (ShipmentStatus::MAPPABLE as $status) {
			$data['shipment_statuses'][$status] = ShipmentStatus::label($status);
		}

		$last_run = (int)$csp->state()->get(\Opencart\System\Library\Extension\Csomagpiac\Orders\StatusSync::LAST_RUN, 0);
		$data['status_last_run'] = $last_run ? date($this->language->get('datetime_format'), $last_run) : $this->language->get('text_never');

		// OpenCart listák
		$this->load->model('localisation/tax_class');
		$data['tax_classes'] = $this->model_localisation_tax_class->getTaxClasses();

		$this->load->model('localisation/geo_zone');
		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$this->load->model('localisation/order_status');
		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$this->load->model('setting/extension');
		$data['payment_methods'] = [];

		foreach ($this->model_setting_extension->getExtensionsByType('payment') as $payment) {
			$prefix = 'csp_payment_' . $payment['code'];
			$this->load->language('extension/' . $payment['extension'] . '/payment/' . $payment['code'], $prefix);
			$name = (string)$this->language->get($prefix . '_heading_title');

			$data['payment_methods'][] = ['code' => $payment['code'], 'name' => $name !== $prefix . '_heading_title' ? strip_tags($name) : $payment['code']];
		}

		$data['sender_locations'] = $csp->account()->senderLocations();

		// Napló
		$data['log'] = $this->logRows();
		$data['log_count'] = $csp->logger()->count();

		// Utánvét díj összesítő
		$data['cod_total_installed'] = (bool)$this->model_setting_extension->getExtensionByCode('total', 'csomagpiac_cod');
		$data['cod_total_enabled'] = (bool)$this->config->get('total_csomagpiac_cod_status');

		$data['cron_command'] = 'php ' . str_replace('\\', '/', realpath(DIR_APPLICATION . '../') ?: dirname(DIR_APPLICATION)) . '/cron.php';

		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	/**
	 * A fiók-összefoglaló (kapcsolat, engedélyezett szállítók, feladási helyek).
	 *
	 * @return array<string, mixed>
	 */
	private function accountView(): array {
		$account = $this->csp()->account();
		$snapshot = $account->snapshot();

		return [
			'connected'  => $snapshot !== null,
			'error'      => $account->lastError(),
			'refreshed'  => $snapshot && !empty($snapshot['refreshed_at']) ? date($this->language->get('datetime_format'), (int)$snapshot['refreshed_at']) : '',
			'carriers'   => $snapshot ? implode(', ', array_map('strtoupper', AccountCache::carrierCodes($snapshot))) : '',
			'services'   => $snapshot ? implode(', ', (array)$snapshot['services']) : '',
			'locations'  => $snapshot ? count((array)$snapshot['sender_locations']) : 0,
			'api_url'    => $this->csp()->client()->apiUrl(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function pointsView(): array {
		$csp = $this->csp();
		$state = $csp->pointsSync()->state();
		$counts = $csp->points()->counts();
		$labels = CarrierRegistry::pointTypeLabels();
		$rows = [];

		foreach ($csp->carriers()->pointCarriers() as $carrier) {
			$total = 0;

			foreach ($carrier->pointTypes as $type) {
				$total += $counts[$type] ?? 0;
			}

			$rows[] = ['label' => $carrier->label(), 'count' => $total];
		}

		$chain = $csp->pointsSync()->chain();

		return [
			'rows'      => $rows,
			'total'     => array_sum($counts),
			'synced_at' => $state['synced_at'] ? date($this->language->get('datetime_format'), $state['synced_at']) : $this->language->get('text_never'),
			'error'     => $state['error'],
			'running'   => $chain && $chain['status'] === 'running',
			'progress'  => $chain ? Sync::progress($chain) : 0,
			'type_labels' => $labels,
		];
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	private function logRows(int $limit = 100): array {
		$rows = [];

		foreach ($this->csp()->logger()->recent($limit) as $row) {
			$rows[] = [
				'date'    => $row['date_added'],
				'level'   => $row['level'],
				'message' => $row['message'],
				'context' => (string)$row['context'],
			];
		}

		return $rows;
	}

	/* ================================================================== mentés */

	public function save(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		$csp = $this->csp();
		$post = (array)Csp::unescape($this->request->post['csomagpiac'] ?? []);
		$defaults = Settings::defaults();
		$values = [];
		$errors = [];

		$bools = ['status', 'dev_mode', 'cost_with_tax', 'disable_observation', 'tracking_history', 'tracking_notify', 'status_mapping_notify', 'pxp_sms_notification', 'pxp_insurance', 'mpl_insurance', 'update_check', 'debug_log', 'delete_data'];

		foreach ($bools as $key) {
			$values[$key] = !empty($post[$key]) ? 1 : 0;
		}

		$texts = ['pickup_loc', 'shop_id', 'tracking_text', 'map_tile_url', 'map_tile_attribution'];

		foreach ($texts as $key) {
			$values[$key] = trim((string)($post[$key] ?? ''));
		}

		$numbers = ['sort_order', 'default_weight', 'pxp_category_id', 'pxp_box_length', 'pxp_box_width', 'pxp_box_height', 'pxp_min_weight', 'packeta_size_length', 'packeta_size_width', 'packeta_size_height'];

		foreach ($numbers as $key) {
			$value = str_replace([' ', ','], ['', '.'], trim((string)($post[$key] ?? '')));

			if ($value !== '' && (!is_numeric($value) || (float)$value < 0)) {
				$errors[$key] = $this->language->get('error_number');
			}

			$values[$key] = $value;
		}

		if ($values['default_weight'] === '' || (float)$values['default_weight'] <= 0) {
			$errors['default_weight'] = $this->language->get('error_default_weight');
		}

		$packeta_size = array_filter([$values['packeta_size_length'], $values['packeta_size_width'], $values['packeta_size_height']], static fn($v) => $v !== '');

		if ($packeta_size && count($packeta_size) !== 3) {
			$errors['packeta_size_length'] = $this->language->get('error_packeta_size');
		}

		$values['tax_class_id'] = (int)($post['tax_class_id'] ?? 0);
		$values['label_format'] = in_array($post['label_format'] ?? '', ['a4', 'a6'], true) ? $post['label_format'] : 'a6';
		$values['bulk_layout'] = in_array($post['bulk_layout'] ?? '', ['4up', 'single'], true) ? $post['bulk_layout'] : '4up';
		$values['status_sync'] = in_array($post['status_sync'] ?? '', ['disabled', 'hourly', 'twice_per_day', 'once_per_day'], true) ? $post['status_sync'] : 'disabled';
		$values['cod_payments'] = array_values(array_filter(array_map(static fn($code) => preg_replace('/[^a-z0-9_]/', '', strtolower((string)$code)), (array)($post['cod_payments'] ?? []))));
		$values['status_sync_excluded'] = array_values(array_map('intval', (array)($post['status_sync_excluded'] ?? [])));
		$values['packeta_point_countries'] = array_values(array_filter(array_map(static fn($code) => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)$code), 0, 2)), (array)($post['packeta_point_countries'] ?? []))));

		$mapping = [];

		foreach ((array)($post['status_mapping'] ?? []) as $status => $order_status_id) {
			if (in_array((int)$status, ShipmentStatus::MAPPABLE, true) && (int)$order_status_id > 0) {
				$mapping[(int)$status] = (int)$order_status_id;
			}
		}

		$values['status_mapping'] = $mapping;

		if ($values['map_tile_url'] !== '' && !preg_match('#^https://#i', $values['map_tile_url'])) {
			$errors['map_tile_url'] = $this->language->get('error_tile_url');
		}

		if ($values['tracking_text'] === '') {
			$values['tracking_text'] = Settings::DEFAULT_TRACKING_TEXT;
		}

		// Szállítási módok
		$methods = [];

		foreach ($csp->carriers()->all() as $carrier) {
			$methods[$carrier->key] = $this->sanitizeMethod($carrier, (array)($post['methods'][$carrier->key] ?? []), $errors);
		}

		$values['methods'] = $methods;

		// Token: üresen hagyva a régi marad.
		$token = trim((string)($post['token'] ?? ''));
		$token_changed = false;

		if ($token !== '') {
			$values['token'] = $token;
			$token_changed = $token !== $csp->settings()->token();
		}

		$mode_changed = (int)$values['dev_mode'] !== (int)$csp->settings()->bool('dev_mode');

		if ($errors) {
			$this->json(['error' => $errors + ['warning' => $this->language->get('error_warning')]]);

			return;
		}

		$csp->settings()->update($values);

		$json = ['success' => $this->language->get('text_success')];

		// Új token vagy API-váltás: fiókadatok frissítése.
		if ($token_changed || $mode_changed) {
			$csp->account()->forget();

			if ($csp->settings()->hasToken()) {
				try {
					$csp->account()->refresh();
					$json['success'] .= ' ' . $this->language->get('text_account_ok');
				} catch (ApiException $e) {
					$json['warning'] = sprintf($this->language->get('error_account'), $e->getMessage());
				}
			}

			$json['reload'] = true;
		}

		$csp->logger()->info('Settings saved' . ($token_changed ? ' (API token changed)' : '') . ($mode_changed ? ' (API mode changed)' : ''));

		$this->json($json);
	}

	/**
	 * Az alapértelmezett nevet nem tároljuk: így a pénztárban mindig a vásárló nyelvén jelenik meg.
	 */
	private function customTitle(Carrier $carrier, string $title): string {
		$title = trim(strip_tags($title));

		return in_array($title, [$carrier->title, $carrier->defaultTitle()], true) ? '' : $title;
	}

	/**
	 * @param array<string, mixed>  $input
	 * @param array<string, string> $errors
	 * @return array<string, mixed>
	 */
	private function sanitizeMethod(Carrier $carrier, array $input, array &$errors): array {
		$id = $carrier->key;
		$number = static function (mixed $value): string {
			return str_replace([' ', ','], ['', '.'], trim((string)$value));
		};

		$method = [
			'status'      => !empty($input['status']) ? 1 : 0,
			'title'       => $this->customTitle($carrier, (string)($input['title'] ?? '')),
			'geo_zone_id' => (int)($input['geo_zone_id'] ?? 0),
			'cost'        => $number($input['cost'] ?? '0'),
			'cost_by'     => array_key_exists((string)($input['cost_by'] ?? ''), [CostCalculator::BY_NONE => 1, CostCalculator::BY_WEIGHT => 1, CostCalculator::BY_TOTAL => 1, CostCalculator::BY_SMALLER => 1, CostCalculator::BY_BIGGER => 1]) ? (string)$input['cost_by'] : CostCalculator::BY_NONE,
			'free_min'    => $number($input['free_min'] ?? ''),
			'max_weight'  => $number($input['max_weight'] ?? ''),
			'cod_cost'    => $number($input['cod_cost'] ?? '0'),
			'automata'    => $carrier->hasAutomata() && !empty($input['automata']) ? 1 : 0,
			'sort_order'  => (int)($input['sort_order'] ?? 0),
		];

		foreach (['cost', 'free_min', 'max_weight', 'cod_cost'] as $field) {
			if ($method[$field] !== '' && (!is_numeric($method[$field]) || (float)$method[$field] < 0)) {
				$errors[$id . '_' . $field] = $this->language->get('error_number');
			}
		}

		if ($method['cost'] === '') {
			$method['cost'] = '0';
		}

		if ($method['cod_cost'] === '') {
			$method['cod_cost'] = '0';
		}

		foreach (['weight_rules', 'total_rules'] as $field) {
			$rules = [];
			$limits = (array)($input[$field]['limit'] ?? []);
			$prices = (array)($input[$field]['price'] ?? []);

			foreach ($limits as $i => $limit) {
				$limit = $number($limit);
				$price = $number($prices[$i] ?? '');

				if ($limit === '' && $price === '') {
					continue;
				}

				if (!is_numeric($limit) || !is_numeric($price) || (float)$limit < 0 || (float)$price < 0) {
					$errors[$id . '_' . $field] = $this->language->get('error_rules');

					continue;
				}

				$rules[] = ['limit' => (float)$limit, 'price' => (float)$price];
			}

			usort($rules, static fn($a, $b) => $a['limit'] <=> $b['limit']);
			$method[$field] = $rules;
		}

		return $method;
	}

	/* ================================================================== AJAX műveletek */

	/**
	 * Fiókadatok frissítése (kapcsolat ellenőrzése).
	 */
	public function account(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		$csp = $this->csp();

		if (!$csp->settings()->hasToken()) {
			$this->json(['error' => \Opencart\System\Library\Extension\Csomagpiac\I18n::t('The Csomagpiac API token is not set.')]);

			return;
		}

		try {
			$csp->account()->refresh();
		} catch (ApiException $e) {
			$this->json(['error' => sprintf($this->language->get('error_account'), $e->getMessage())]);

			return;
		}

		$this->json(['success' => $this->language->get('text_account_ok'), 'account' => $this->accountView()]);
	}

	public function pointsStart(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		$csp = $this->csp();

		if (!$csp->settings()->hasToken()) {
			$this->json(['error' => \Opencart\System\Library\Extension\Csomagpiac\I18n::t('The Csomagpiac API token is not set.')]);

			return;
		}

		try {
			$chain = $csp->pointsSync()->start();
		} catch (\Throwable $e) {
			$this->json(['error' => $e->getMessage()]);

			return;
		}

		$this->json(['status' => $chain['status'], 'progress' => Sync::progress($chain)]);
	}

	public function pointsStep(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		$csp = $this->csp();
		$deadline = microtime(true) + 8;

		do {
			$chain = $csp->pointsSync()->step();
		} while (($chain['status'] ?? '') === 'running' && microtime(true) < $deadline);

		$json = ['status' => $chain['status'] ?? 'idle', 'progress' => isset($chain['phase']) ? Sync::progress($chain) : 100, 'count' => (int)($chain['count'] ?? 0)];

		if (($chain['status'] ?? '') === 'failed') {
			$json['error'] = sprintf($this->language->get('error_points_sync'), (string)$chain['error']);
		}

		if (($chain['status'] ?? '') === 'done') {
			$json['success'] = sprintf($this->language->get('text_points_done'), (int)$chain['count']);
			$json['points'] = $this->pointsView();
		}

		$this->json($json);
	}

	public function statusSync(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		$result = $this->csp()->statusSync()->runAll('manual');

		$this->json($result['success'] ? ['success' => $result['message']] : ['error' => $result['message']]);
	}

	public function log(): void {
		$this->load->language(self::ROUTE);

		$this->json(['rows' => $this->logRows(), 'count' => $this->csp()->logger()->count()]);
	}

	public function logDownload(): void {
		if (!$this->user->hasPermission('access', self::ROUTE)) {
			$this->response->redirect($this->url->link('error/permission', $this->token()));

			return;
		}

		$csp = $this->csp();
		$settings = $csp->settings();
		$snapshot = $csp->account()->snapshot();

		$text = $csp->logger()->export([
			'Plugin version'   => Csp::VERSION,
			'OpenCart version' => VERSION,
			'PHP version'      => PHP_VERSION,
			'API'              => $csp->client()->apiUrl() . ($settings->isDevMode() ? ' (demo)' : ''),
			'Token set'        => $settings->hasToken() ? 'yes' : 'no',
			'Carriers'         => $snapshot ? implode(', ', AccountCache::carrierCodes($snapshot)) : '-',
			'Pickup points'    => $csp->points()->counts(),
			'Status sync'      => $settings->string('status_sync'),
			'Debug log'        => $settings->bool('debug_log') ? 'on' : 'off',
			'Update check'     => $settings->bool('update_check') ? 'on' : 'off',
		]);

		$this->response->addHeader('Content-Type: text/plain; charset=utf-8');
		$this->response->addHeader('Content-Disposition: attachment; filename="csomagpiac-log-' . date('Ymd-His') . '.txt"');
		$this->response->setOutput($text);
	}

	public function logClear(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		$this->csp()->logger()->clear();

		$this->json(['success' => $this->language->get('text_log_cleared')]);
	}

	/**
	 * A frissítés-ellenőrzés állapota a beállítások oldalon.
	 */
	private function updateView(): array {
		$updates = $this->csp()->updates();
		$info = $updates->info();
		$available = $updates->available();

		if (!$info) {
			$text = $this->language->get('text_update_never');
			$tone = 'secondary';
		} elseif (!$info['ok']) {
			$text = sprintf($this->language->get('text_update_failed'), $info['error']);
			$tone = 'warning';
		} elseif ($available) {
			$text = sprintf($this->language->get('text_update_available'), $available['version']);
			$tone = 'info';
		} else {
			$text = sprintf($this->language->get('text_update_current'), Csp::VERSION);
			$tone = 'success';
		}

		return [
			'text'       => $text,
			'tone'       => $tone,
			'checked_at' => $info ? sprintf($this->language->get('text_update_checked'), date($this->language->get('datetime_format'), (int)$info['checked_at'])) : '',
			'releases'   => \Opencart\System\Library\Extension\Csomagpiac\UpdateChecker::RELEASES_URL,
		];
	}

	/**
	 * Új verzió keresése most (beállítások oldal, gomb).
	 */
	public function updateCheck(): void {
		$this->load->language(self::ROUTE);

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->json(['error' => $this->language->get('error_permission')]);

			return;
		}

		$updates = $this->csp()->updates();
		$info = $updates->check();
		$updates->notify();

		if (!$info['ok']) {
			$this->json(['error' => sprintf($this->language->get('text_update_failed'), $info['error'])]);

			return;
		}

		$available = $updates->available();

		$this->json(['success' => $available ? sprintf($this->language->get('text_update_available'), $available['version']) : sprintf($this->language->get('text_update_current'), Csp::VERSION)]);
	}

	/* ================================================================== telepítés */

	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/shipping')) {
			return;
		}

		$csp = $this->csp();
		$csp->schema()->install();

		// Alapértelmezett beállítások (a már meglévő értékek maradnak).
		$values = [];

		foreach (Settings::defaults() as $key => $default) {
			if (!$this->config->has(Settings::PREFIX . $key)) {
				$values[$key] = $default;
			}
		}

		if ($values) {
			if (isset($values['shop_id'])) {
				$values['shop_id'] = Settings::defaultShopId($this->config);
			}

			$csp->settings()->update($values);
		}

		// Események
		$this->load->model('setting/event');

		foreach (self::EVENTS as $code => [$trigger, $action]) {
			$this->model_setting_event->deleteEventByCode($code);
			$this->model_setting_event->addEvent([
				'code'        => $code,
				'description' => 'Csomagpiac',
				'trigger'     => $trigger,
				'action'      => $action,
				'status'      => 1,
				'sort_order'  => 0,
			]);
		}

		// Cron (óránként; a státusz- és pontszinkron maga dönti el, esedékes-e)
		$this->load->model('setting/cron');
		$this->model_setting_cron->deleteCronByCode('csomagpiac');
		$this->model_setting_cron->addCron('csomagpiac', 'Csomagpiac: shipment status and pickup point sync', 'hour', 'extension/csomagpiac/cron/csomagpiac', true);

		// Jogosultságok a további oldalakhoz
		$this->load->model('user/user_group');
		$group_id = (int)$this->user->getGroupId();

		foreach (self::EXTRA_ROUTES as $route) {
			$this->model_user_user_group->addPermission($group_id, 'access', $route);
			$this->model_user_user_group->addPermission($group_id, 'modify', $route);
		}

		// Utánvét díj összesítő
		$this->installCodTotal();

		$csp->logger()->info('Extension installed (version ' . Csp::VERSION . ')');
	}

	private function installCodTotal(): void {
		$this->load->model('setting/extension');

		if (!$this->model_setting_extension->getExtensionByCode('total', 'csomagpiac_cod')) {
			$this->model_setting_extension->install('total', 'csomagpiac', 'csomagpiac_cod');
		}

		$this->load->model('setting/setting');

		if (!$this->config->has('total_csomagpiac_cod_status')) {
			$this->model_setting_setting->editSetting('total_csomagpiac_cod', ['total_csomagpiac_cod_status' => 1, 'total_csomagpiac_cod_sort_order' => 4]);
		}
	}

	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/shipping')) {
			return;
		}

		$csp = $this->csp();
		$delete = $csp->settings()->bool('delete_data');

		$this->load->model('setting/event');

		foreach (array_keys(self::EVENTS) as $code) {
			$this->model_setting_event->deleteEventByCode($code);
		}

		$this->load->model('setting/cron');
		$this->model_setting_cron->deleteCronByCode('csomagpiac');

		$this->load->model('setting/extension');

		if ($this->model_setting_extension->getExtensionByCode('total', 'csomagpiac_cod')) {
			$this->model_setting_extension->uninstall('total', 'csomagpiac_cod');
		}

		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting('total_csomagpiac_cod');

		if ($delete) {
			$csp->schema()->drop();
			// A beállításokat az OpenCart a szállítási bővítmény eltávolításakor magától törli.
		} else {
			$csp->logger()->info('Extension uninstalled; data kept');
		}
	}
}
