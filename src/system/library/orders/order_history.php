<?php
/**
 * Rendelési jegyzetek (csak az adminban látszanak) és rendelésstátusz-váltás az OpenCart saját
 * folyamatán keresztül (így a vásárló a beállítás szerint e-mailt is kap).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class OrderHistory {
	private ?\Opencart\System\Engine\Registry $store = null;

	public function __construct(private Csomagpiac $csp) {}

	public static function table(): string {
		return DB_PREFIX . 'csomagpiac_note';
	}

	/**
	 * Belső jegyzet a rendeléshez (a vásárló nem látja).
	 */
	public function note(int $order_id, string $text): void {
		$db = $this->csp->db();
		$db->query("INSERT INTO `" . self::table() . "` SET `order_id` = '" . (int)$order_id . "', `note` = '" . $db->escape(mb_substr($text, 0, 2000)) . "', `date_added` = NOW()");
	}

	/**
	 * @return array<int, array{note: string, date_added: string}>
	 */
	public function notes(int $order_id, int $limit = 50): array {
		return $this->csp->db()->query("SELECT `note`, `date_added` FROM `" . self::table() . "` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `note_id` DESC LIMIT " . (int)$limit)->rows;
	}

	public function currentStatusId(int $order_id): int {
		$query = $this->csp->db()->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "'");

		return $query->num_rows ? (int)$query->row['order_status_id'] : 0;
	}

	/**
	 * Új előzmény a rendeléshez (státuszváltás és / vagy a vásárlónak szóló megjegyzés) az OpenCart
	 * vásárlói oldali rendelésmodelljén keresztül, hogy a szokásos események (e-mail, készlet) lefussanak.
	 */
	public function addHistory(int $order_id, int $order_status_id, string $comment, bool $notify): bool {
		if ($order_status_id <= 0) {
			return false;
		}

		try {
			$model = $this->catalogOrderModel();

			if ($model) {
				$model->addHistory($order_id, $order_status_id, $comment, $notify);

				return true;
			}
		} catch (\Throwable $e) {
			$this->csp->logger()->exception($e, sprintf('Order #%d: order history', $order_id));
		}

		// Tartalék: közvetlen írás (e-mail nélkül).
		$db = $this->csp->db();
		$db->query("UPDATE `" . DB_PREFIX . "order` SET `order_status_id` = '" . (int)$order_status_id . "', `date_modified` = NOW() WHERE `order_id` = '" . (int)$order_id . "'");
		$db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET `order_id` = '" . (int)$order_id . "', `order_status_id` = '" . (int)$order_status_id . "', `notify` = '0', `comment` = '" . $db->escape($comment) . "', `date_added` = NOW()");

		return true;
	}

	/**
	 * A vásárlói oldal rendelésmodellje: a vásárlói oldalon / cronban közvetlenül, az adminban egy
	 * áruház-példányon keresztül.
	 */
	private function catalogOrderModel(): ?object {
		$registry = $this->csp->registry();

		if (defined('APPLICATION') && APPLICATION !== 'Admin') {
			$registry->get('load')->model('checkout/order');

			return $registry->get('model_checkout_order');
		}

		if ($this->store === null) {
			$registry->get('load')->model('setting/store');
			$this->store = $registry->get('model_setting_store')->createStoreInstance(0, (string)$this->csp->config()->get('config_language'));
		}

		$this->store->get('load')->model('checkout/order');

		return $this->store->get('model_checkout_order');
	}

	public function __destruct() {
		if ($this->store !== null && $this->store->has('session')) {
			try {
				$this->store->get('session')->destroy();
			} catch (\Throwable $e) {
				// Nem kritikus.
			}
		}
	}
}
