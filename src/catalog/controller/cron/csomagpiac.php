<?php
/**
 * Csomagpiac ütemezett feladatok (OpenCart cron, óránként):
 * - küldemény-státuszok szinkronja a beállított időközzel,
 * - csomagpontok napi frissítése,
 * - új bővítményverzió keresése (12 óránként, ha be van kapcsolva).
 *
 * A cron.php-t a szerver cronjából kell futtatni (pl. óránként), vagy az admin Bővítmények > Cron oldalán kézzel.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\Catalog\Controller\Extension\Csomagpiac\Cron;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac as Csp;

class Csomagpiac extends \Opencart\System\Engine\Controller {
	public function index(int $cron_id = 0, string $code = '', string $cycle = '', string $date_added = '', string $date_modified = ''): void {
		$csp = Csp::get($this->registry);

		if (!$csp->settings()->isEnabled() || !$csp->settings()->hasToken() || !$csp->schema()->isInstalled()) {
			return;
		}

		@set_time_limit(300);

		$this->statusSync($csp);
		$this->pointsSync($csp);
		$csp->updates()->maybeCheck();
	}

	private function statusSync(Csp $csp): void {
		$sync = $csp->statusSync();

		if (!$sync->isDue() || !$csp->state()->lock('status_sync', 600)) {
			return;
		}

		try {
			$sync->runAll('scheduled');
		} catch (\Throwable $e) {
			$csp->logger()->exception($e, 'Scheduled status sync');
		} finally {
			$csp->state()->unlock('status_sync');
		}
	}

	private function pointsSync(Csp $csp): void {
		$sync = $csp->pointsSync();

		if (!$sync->isDue() || !$csp->state()->lock('points_sync', 600)) {
			return;
		}

		try {
			$sync->runAll(240);
		} catch (\Throwable $e) {
			$csp->logger()->exception($e, 'Scheduled pickup point sync');
		} finally {
			$csp->state()->unlock('points_sync');
		}
	}
}
