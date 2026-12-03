<?php
/**
 * Küldemény műveletek egy rendeléshez: rögzítés (címkével vagy csak adat), véglegesítés, címke,
 * törlés, állapottörténet, átvételi pont módosítása és a feladási adatok mentése.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Api\ApiException;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use Opencart\System\Library\Extension\Csomagpiac\I18n;

class ShipmentService {
	private ParcelPayload $parcel_payload;

	private LargePayload $large_payload;

	public function __construct(private Csomagpiac $csp) {
		$this->parcel_payload = new ParcelPayload($csp);
		$this->large_payload = new LargePayload($csp);
	}

	public function parcelPayload(): ParcelPayload {
		return $this->parcel_payload;
	}

	public function largePayload(): LargePayload {
		return $this->large_payload;
	}

	public function insurance(): Insurance {
		return new Insurance($this->csp);
	}

	/**
	 * A rendelés, a Csomagpiac sora és a szállítási mód.
	 *
	 * @return array{0: array, 1: Shipment, 2: Carrier}|null
	 */
	public function context(int $order_id): ?array {
		$order = $this->csp->orderData()->order($order_id, true);

		if (!$order) {
			return null;
		}

		$shipment = $this->csp->shipments()->forOrder($order_id);
		$carrier = $this->csp->orderData()->carrier($order, $shipment);

		if (!$carrier) {
			return null;
		}

		if ($shipment->method() === '') {
			$shipment->data['method'] = $carrier->key;
		}

		return [$order, $shipment, $carrier];
	}

	/**
	 * Küldemény rögzítése; $data_only esetén címke nélkül.
	 *
	 * @return array{success: bool, message: string}
	 */
	public function create(int $order_id, bool $data_only = false): array {
		$context = $this->context($order_id);

		if (!$context) {
			return self::fail(I18n::t('This order has no Csomagpiac shipping method.'));
		}

		[$order, $shipment, $carrier] = $context;

		if ($shipment->hasLabel()) {
			return self::fail(I18n::t('The label has already been created for this order.'));
		}

		$action = $data_only ? 'send data' : 'create label';

		// Csak adatként már elküldött csomag: újabb adatküldés nem kell. Címkénél a rögzítést
		// nyomtatással megismételjük (a Csomagpiac a forráskulcs alapján ugyanahhoz a csomaghoz rendeli).
		if ($data_only && $shipment->exists() && !$carrier->isLarge()) {
			return self::fail(I18n::t('The shipment data has already been sent.'));
		}

		try {
			$result = $carrier->isLarge() ? $this->createLarge($order, $shipment, $data_only) : $this->createParcel($order, $shipment, $carrier, $data_only);
		} catch (ApiException $e) {
			$message = $e->fullMessage();
			$this->note($order_id, I18n::t('Csomagpiac: the shipment could not be created. %s', $message));
			$this->saveError($shipment, $message);
			$this->logResult($order_id, $carrier->key, $action, self::fail($message), ['http_status' => $e->status(), 'errors' => $e->errors()]);

			return self::fail($message);
		} catch (\InvalidArgumentException | \RuntimeException $e) {
			$this->saveError($shipment, $e->getMessage());
			$this->logResult($order_id, $carrier->key, $action, self::fail($e->getMessage()));

			return self::fail($e->getMessage());
		} catch (\Throwable $e) {
			$this->csp->logger()->exception($e, sprintf('Order #%d: %s', $order_id, $action), ['order_id' => $order_id]);

			return self::fail(I18n::t('Unexpected error. Details are in the Csomagpiac log.'));
		}

		$this->logResult($order_id, $carrier->key, $action, $result);

		return $result;
	}

	/**
	 * @throws ApiException API hibánál.
	 */
	private function createParcel(array $order, Shipment $shipment, Carrier $carrier, bool $data_only): array {
		$payload = $this->parcel_payload->build($order, $carrier, $shipment, $data_only);
		$response = $this->csp->parcelApi()->create($payload);
		$ident = (string)($response['cspIdentifier'] ?? '');

		if ($ident === '') {
			throw new ApiException(I18n::t('Csomagpiac did not return a shipment identifier.'));
		}

		$handler_ident = (string)($response['handlerIdentifier'] ?? '');

		$shipment->data['identifier'] = $ident;
		$shipment->data['handler_identifier'] = $handler_ident;
		$shipment->data['kind'] = 'parcel';
		$shipment->data['tracking_url'] = $this->csp->client()->trackingUrl($handler_ident !== '' ? $handler_ident : $ident);
		$shipment->data['last_error'] = null;

		if (isset($response['costPrediction'])) {
			$shipment->data['cost'] = (string)$response['costPrediction'];
		}

		// A ténylegesen feladott csomagsúlyok megőrzése (pl. ha automatikusak voltak).
		$shipment->data['packages'] = $payload['weights'];

		if ($data_only) {
			$shipment->data['datasync_date'] = date('Y-m-d H:i:s');
			$shipment->setStatus(ShipmentStatus::RECORDED);
			$this->csp->shipments()->save($shipment);
			$this->note($shipment->orderId(), I18n::t('Csomagpiac: shipment data sent (%s).', $handler_ident ?: $ident));
			$this->csp->statusSync()->applyOrderStatus($shipment->orderId(), ShipmentStatus::RECORDED);

			return self::ok(I18n::t('The shipment data has been sent to Csomagpiac.'));
		}

		$this->csp->shipments()->save($shipment);

		return $this->storeLabel($shipment, fn() => $this->csp->parcelApi()->label($ident, $this->csp->settings()->labelFormat()));
	}

	/**
	 * @throws ApiException API hibánál.
	 */
	private function createLarge(array $order, Shipment $shipment, bool $data_only): array {
		// Már rögzített, de még nem véglegesített küldemény: véglegesítés.
		if ($shipment->exists()) {
			if ($data_only) {
				return self::fail(I18n::t('The shipment data has already been sent.'));
			}

			return $this->finalize($shipment->orderId());
		}

		$boxes = $this->large_payload->boxes($order, $shipment);
		$shipment->data['large_items'] = $boxes;

		$response = $this->csp->largeApi()->create($this->large_payload->build($order, $shipment, $boxes, !$data_only));
		$this->storeLargeResponse($shipment, $response);

		if (!empty($response['duplicate'])) {
			$this->note($shipment->orderId(), I18n::t('Csomagpiac: this order had already been recorded; the existing shipment was linked.'));
		}

		if (!empty($response['finalizeError'])) {
			$message = I18n::t('The shipment was recorded, but Pannon XP did not accept it yet: %s You can retry with "Hand over to carrier and create label".', (string)$response['finalizeError']);
			$shipment->data['last_error'] = $message;
			$this->csp->shipments()->save($shipment);
			$this->note($shipment->orderId(), 'Csomagpiac: ' . $message);

			return self::fail($message);
		}

		if ($data_only || empty($response['printable'])) {
			$this->csp->shipments()->save($shipment);
			$this->note($shipment->orderId(), I18n::t('Csomagpiac: Pannon XP shipment recorded (%s).', (string)($response['cspIdentifier'] ?? '')));
			$this->csp->statusSync()->applyOrderStatus($shipment->orderId(), ShipmentStatus::RECORDED);

			return self::ok(I18n::t('The shipment has been recorded in Csomagpiac. Create the label to hand it over to Pannon XP.'));
		}

		$this->csp->shipments()->save($shipment);

		return $this->storeLabel($shipment, fn() => $this->csp->largeApi()->label((string)$response['cspIdentifier'], $this->csp->settings()->labelFormat()));
	}

	/**
	 * Egy rögzített (de még nem véglegesített) Pannon XP küldemény átadása a szállítónak, majd címke.
	 */
	public function finalize(int $order_id): array {
		$shipment = $this->csp->shipments()->find($order_id);

		if (!$shipment || !$shipment->exists() || !$shipment->isLarge()) {
			return self::fail(I18n::t('There is no recorded Pannon XP shipment for this order.'));
		}

		try {
			$response = $this->csp->largeApi()->finalize($shipment->identifier());
		} catch (ApiException $e) {
			// Időközben (pl. a Csomagpiac felületén) véglegesítették: a címkét letöltjük.
			try {
				$status = $this->csp->largeApi()->status($shipment->identifier());
			} catch (ApiException $ignored) {
				$status = [];
			}

			if (empty($status['printable'])) {
				$this->note($order_id, I18n::t('Csomagpiac: the shipment could not be created. %s', $e->fullMessage()));
				$this->saveError($shipment, $e->fullMessage());

				return self::fail($e->fullMessage());
			}

			$response = $status;
		}

		try {
			$this->storeLargeResponse($shipment, $response);
		} catch (ApiException $e) {
			return self::fail($e->getMessage());
		}

		$shipment->data['last_error'] = null;
		$this->csp->shipments()->save($shipment);

		return $this->storeLabel($shipment, fn() => $this->csp->largeApi()->label($shipment->identifier(), $this->csp->settings()->labelFormat()));
	}

	/**
	 * @throws ApiException Ha a válaszban nincs azonosító.
	 */
	private function storeLargeResponse(Shipment $shipment, array $response): void {
		$ident = (string)($response['cspIdentifier'] ?? '');

		if ($ident === '') {
			throw new ApiException(I18n::t('Csomagpiac did not return a shipment identifier.'));
		}

		$handler_ident = (string)($response['handlerIdentifier'] ?? '');
		$tracking = (string)($response['trackingUrl'] ?? '');

		$shipment->data['identifier'] = $ident;
		$shipment->data['handler_identifier'] = $handler_ident;
		$shipment->data['kind'] = 'large';
		$shipment->data['tracking_url'] = $tracking !== '' ? $tracking : $this->csp->client()->trackingUrl($handler_ident !== '' ? $handler_ident : $ident);

		if (isset($response['costPrediction'])) {
			$shipment->data['cost'] = (string)$response['costPrediction'];
		}

		$shipment->setStatus(ShipmentStatus::fromLarge((string)($response['status']['id'] ?? 'new')));
	}

	/**
	 * A címke letöltése és mentése, majd a rendelésstátusz / követési értesítés.
	 *
	 * @param callable():string $download
	 */
	private function storeLabel(Shipment $shipment, callable $download): array {
		$order_id = $shipment->orderId();

		try {
			$file = $this->csp->labels()->save($order_id, $shipment->identifier(), $download());
		} catch (ApiException | \RuntimeException $e) {
			$this->note($order_id, I18n::t('Csomagpiac: the shipment was recorded, but the label could not be downloaded. %s', $e->getMessage()));
			$this->saveError($shipment, $e->getMessage());

			return self::fail(I18n::t('The shipment was recorded, but the label could not be downloaded: %s Try "Create label" again later.', $e->getMessage()));
		}

		$shipment->data['label_file'] = $file;
		$shipment->data['last_error'] = null;
		$shipment->setStatus(ShipmentStatus::PRINTED);
		$this->csp->shipments()->save($shipment);

		$this->note($order_id, I18n::t('Csomagpiac: label created (%s).', $shipment->displayIdentifier()));
		$this->csp->statusSync()->applyOrderStatus($order_id, ShipmentStatus::PRINTED, $this->trackingComment($shipment));

		return self::ok(I18n::t('The label is ready.'));
	}

	/**
	 * A vásárlónak szóló követési szöveg (ha a beállítás kéri), különben üres.
	 */
	public function trackingComment(Shipment $shipment): string {
		$settings = $this->csp->settings();

		if (!$settings->bool('tracking_history') || (string)$shipment->data['tracking_url'] === '') {
			return '';
		}

		$text = $settings->trackingText();
		$url = (string)$shipment->data['tracking_url'];

		return str_contains($text, '{trackinglink}') ? str_replace('{trackinglink}', $url, $text) : trim($text . ' ' . $url);
	}

	/**
	 * A meglévő küldemény címkéjének (újbóli) letöltése, pl. elveszett fájl esetén.
	 *
	 * @throws ApiException|\RuntimeException Hibánál.
	 */
	public function downloadLabel(int $order_id): Shipment {
		$shipment = $this->csp->shipments()->find($order_id);

		if (!$shipment || !$shipment->exists()) {
			throw new \RuntimeException(I18n::t('There is no shipment for this order.'));
		}

		$format = $this->csp->settings()->labelFormat();
		$pdf = $shipment->isLarge() ? $this->csp->largeApi()->label($shipment->identifier(), $format) : $this->csp->parcelApi()->label($shipment->identifier(), $format);
		$old = (string)$shipment->data['label_file'];
		$file = $this->csp->labels()->save($order_id, $shipment->identifier(), $pdf);

		if ($old !== '' && $old !== $file) {
			$this->csp->labels()->deleteFile($old);
		}

		$shipment->data['label_file'] = $file;

		if ($shipment->status() < ShipmentStatus::PRINTED) {
			$shipment->setStatus(ShipmentStatus::PRINTED);
		}

		$this->csp->shipments()->save($shipment);

		return $shipment;
	}

	/**
	 * A címke PDF tartalma; ha a fájl elveszett, újra lekéri.
	 *
	 * @throws ApiException|\RuntimeException Hibánál.
	 */
	public function labelPdf(int $order_id): string {
		$shipment = $this->csp->shipments()->find($order_id);

		if (!$shipment || !$shipment->exists()) {
			throw new \RuntimeException(I18n::t('There is no shipment for this order.'));
		}

		$path = $shipment->hasLabel() ? $this->csp->labels()->path((string)$shipment->data['label_file']) : null;

		if ($path === null) {
			$shipment = $this->downloadLabel($order_id);
			$path = $this->csp->labels()->path((string)$shipment->data['label_file']);
		}

		if ($path === null) {
			throw new \RuntimeException(I18n::t('The label could not be downloaded.'));
		}

		return (string)file_get_contents($path);
	}

	/**
	 * A küldemény törlése a Csomagpiacból és a rendelésből.
	 */
	public function delete(int $order_id): array {
		$shipment = $this->csp->shipments()->find($order_id);

		if (!$shipment || !$shipment->exists()) {
			return self::fail(I18n::t('There is no shipment for this order.'));
		}

		try {
			if ($shipment->isLarge()) {
				$this->csp->largeApi()->delete($shipment->identifier());
			} else {
				$this->csp->parcelApi()->delete($shipment->identifier());
			}
		} catch (ApiException $e) {
			// A Csomagpiacban már nem létező küldemény a rendelésből is törölhető.
			if (!$e->isNotFound()) {
				$this->csp->logger()->warning(sprintf('Order #%d: delete shipment FAILED – %s', $order_id, $e->fullMessage()));

				return self::fail($e->fullMessage());
			}
		}

		$identifier = $shipment->displayIdentifier();

		if ($shipment->hasLabel()) {
			$this->csp->labels()->deleteFile((string)$shipment->data['label_file']);
		}

		foreach (['identifier', 'handler_identifier', 'label_file', 'tracking_url', 'cost', 'kind'] as $field) {
			$shipment->data[$field] = '';
		}

		$shipment->data['status'] = 0;
		$shipment->data['status_date'] = null;
		$shipment->data['datasync_date'] = null;
		$shipment->data['last_error'] = null;
		$this->csp->shipments()->save($shipment);

		$this->note($order_id, I18n::t('Csomagpiac: shipment %s deleted.', $identifier));
		$this->csp->logger()->info(sprintf('Order #%d: shipment %s deleted', $order_id, $identifier));

		return self::ok(I18n::t('The shipment has been deleted.'));
	}

	/**
	 * A küldemény állapottörténete (csak csomagoknál érhető el az API-n).
	 *
	 * @return array<int, array{date: string, status: string}>
	 * @throws ApiException API hibánál.
	 */
	public function history(int $order_id): array {
		$shipment = $this->csp->shipments()->find($order_id);

		if (!$shipment || !$shipment->exists() || $shipment->isLarge()) {
			return [];
		}

		$response = $this->csp->parcelApi()->history($shipment->identifier());
		$items = (array)($response['history'] ?? []);

		foreach ((array)($response['packages'] ?? []) as $package) {
			$items = array_merge($items, (array)(is_array($package) ? ($package['history'] ?? []) : []));
		}

		$events = [];

		foreach ($items as $event) {
			if (!is_array($event)) {
				continue;
			}

			$text = trim((string)($event['msg'] ?? $event['status'] ?? ''));

			if ($text !== '') {
				$events[$text . '|' . ($event['created_at'] ?? '')] = ['date' => (string)($event['created_at'] ?? ''), 'status' => $text];
			}
		}

		$events = array_values($events);
		usort($events, static fn($a, $b) => strcmp($b['date'], $a['date']));

		return $events;
	}

	/**
	 * Az átvételi pont módosítása (feladás előtt).
	 */
	public function changePoint(int $order_id, string $point_id): array {
		$context = $this->context($order_id);

		if (!$context || !$context[2]->isPoint()) {
			return self::fail(I18n::t('This order is not shipped to a pickup point.'));
		}

		[, $shipment, $carrier] = $context;

		if (!$shipment->isEditable()) {
			return self::fail(I18n::t('The pickup point cannot be changed after the shipment has been sent.'));
		}

		$point = $this->csp->points()->find($point_id, $carrier->pointTypes);

		if (!$point) {
			return self::fail(I18n::t('This pickup point is not available for the selected shipping method.'));
		}

		$previous = $shipment->point();
		$shipment->data['method'] = $carrier->key;
		$shipment->setPoint($point);
		$this->csp->shipments()->save($shipment);
		$this->renameShippingMethod($order_id, $carrier, $previous, $point);
		$this->note($order_id, I18n::t('Csomagpiac: pickup point changed to %s.', $point['name']));

		return self::ok(I18n::t('The pickup point has been changed.')) + ['point' => $point];
	}

	/**
	 * A rendelés szállítási módjának nevében a csomagpont frissítése (vásárlói e-mail, számla, fiók).
	 *
	 * @param array<string, mixed>|null $previous
	 * @param array<string, mixed>      $point
	 */
	private function renameShippingMethod(int $order_id, Carrier $carrier, ?array $previous, array $point): void {
		$db = $this->csp->db();
		$query = $db->query("SELECT `shipping_method` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "'");
		$method = json_decode((string)($query->row['shipping_method'] ?? ''), true);

		if (!is_array($method)) {
			return;
		}

		$name = (string)($method['name'] ?? '');
		$suffix = $previous ? ' – ' . \Opencart\System\Library\Extension\Csomagpiac\Checkout\CheckoutState::describe($previous) : '';

		if ($suffix !== '' && str_ends_with($name, $suffix)) {
			$base = substr($name, 0, -strlen($suffix));
		} else {
			$base = (string)$this->csp->settings()->method($carrier->key)['title'];
		}

		$method['name'] = $base . ' – ' . \Opencart\System\Library\Extension\Csomagpiac\Checkout\CheckoutState::describe($point);

		$db->query("UPDATE `" . DB_PREFIX . "order` SET `shipping_method` = '" . $db->escape((string)json_encode($method)) . "' WHERE `order_id` = '" . (int)$order_id . "'");
	}

	/**
	 * A feladási adatok mentése a rendelés dobozából (feladás előtt).
	 *
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException Érvénytelen adatnál.
	 */
	public function saveFields(int $order_id, array $fields): Shipment {
		$context = $this->context($order_id);

		if (!$context) {
			throw new \InvalidArgumentException(I18n::t('This order has no Csomagpiac shipping method.'));
		}

		[$order, $shipment, $carrier] = $context;

		if (!$shipment->isEditable()) {
			return $shipment;
		}

		if (array_key_exists('pickup_loc', $fields)) {
			$shipment->data['pickup_loc'] = preg_replace('/[^0-9A-Za-z_-]/', '', (string)$fields['pickup_loc']);
		}

		if (array_key_exists('cod_override', $fields)) {
			$value = trim(str_replace([' ', ','], ['', '.'], (string)$fields['cod_override']));

			if ($value !== '' && (!is_numeric($value) || (float)$value < 0)) {
				throw new \InvalidArgumentException(I18n::t('The cash on delivery amount must be a positive number.'));
			}

			$shipment->data['cod_override'] = $value === '' ? '' : (string)(int)round((float)$value);
		}

		if (array_key_exists('insured_value', $fields) && Insurance::supports($carrier)) {
			$value = trim(str_replace([' ', ','], ['', '.'], (string)$fields['insured_value']));
			$automata = $this->parcel_payload->usesAutomata($carrier, $shipment);

			if ($value !== '') {
				Insurance::resolve($value, 0, false, $this->insurance()->limit($carrier, $shipment, $automata));
			}

			$shipment->data['insured_value'] = $value === '' ? '' : (string)max(0, (int)round((float)$value));
		}

		if (array_key_exists('automata', $fields) && $carrier->hasAutomata()) {
			$shipment->data['automata'] = $fields['automata'] === '' || $fields['automata'] === null ? null : (int)(bool)$fields['automata'];
		}

		if (array_key_exists('packages', $fields) && is_array($fields['packages'])) {
			$weights = [];

			foreach (array_slice(array_values($fields['packages']), 0, Shipment::MAX_PACKAGES) as $weight) {
				$weight = trim(str_replace(',', '.', (string)$weight));
				$weights[] = $weight === '' ? null : max(0.01, round((float)$weight, 2));
			}

			$shipment->data['packages'] = $weights ?: null;
		}

		if (array_key_exists('package_size', $fields) && $carrier->handler === Packeta::HANDLER) {
			$size = is_array($fields['package_size']) ? $fields['package_size'] : [];
			$filled = array_filter($size, static fn($value) => trim((string)$value) !== '');

			if ($filled && Shipment::normalizeSize($size) === null) {
				throw new \InvalidArgumentException(I18n::t('Enter all three package dimensions (length, width, height) or leave them all empty.'));
			}

			$shipment->data['package_size'] = $filled ? Shipment::normalizeSize($size) : '';
		}

		if (array_key_exists('large_items', $fields) && $carrier->isLarge() && is_array($fields['large_items'])) {
			$boxes = [];

			foreach (array_values($fields['large_items']) as $item) {
				if (!is_array($item)) {
					continue;
				}

				$boxes[] = [
					'weight' => round((float)str_replace(',', '.', (string)($item['weight'] ?? 0)), 2),
					'length' => (int)($item['length'] ?? 0),
					'width'  => (int)($item['width'] ?? 0),
					'height' => (int)($item['height'] ?? 0),
				];
			}

			$this->large_payload->validateBoxes($boxes, $this->large_payload->handler());
			$shipment->data['large_items'] = $boxes;
		}

		$this->csp->shipments()->save($shipment);

		return $shipment;
	}

	/**
	 * A pénztárban választott mód és pont rögzítése a rendeléshez (rendelés létrehozásakor / módosításakor).
	 */
	public function recordCheckoutChoice(int $order_id, Carrier $carrier, ?array $point): void {
		$shipment = $this->csp->shipments()->forOrder($order_id);

		if ($shipment->exists()) {
			return;
		}

		$shipment->data['method'] = $carrier->key;

		if ($carrier->isPoint()) {
			$shipment->setPoint($point);
		} else {
			$shipment->setPoint(null);
		}

		$this->csp->shipments()->save($shipment);
	}

	private function note(int $order_id, string $text): void {
		$this->csp->orderHistory()->note($order_id, $text);
	}

	private function saveError(Shipment $shipment, string $message): void {
		try {
			$shipment->data['last_error'] = $message;
			$this->csp->shipments()->save($shipment);
		} catch (\Throwable $e) {
			// A hibaüzenet mentése nem akaszthatja meg a választ.
		}
	}

	private function logResult(int $order_id, string $method, string $action, array $result, array $context = []): void {
		$shipment = $this->csp->shipments()->find($order_id);
		$message = sprintf('Order #%d (%s): %s %s – %s', $order_id, $method, $action, $result['success'] ? 'OK' : 'FAILED', $result['message']);
		$context += ['order_id' => $order_id, 'identifier' => $shipment ? $shipment->identifier() : ''];

		if ($result['success']) {
			$this->csp->logger()->info($message, $context);
		} else {
			$this->csp->logger()->error($message, $context);
		}
	}

	public static function ok(string $message): array {
		return ['success' => true, 'message' => $message];
	}

	public static function fail(string $message): array {
		return ['success' => false, 'message' => $message];
	}
}
