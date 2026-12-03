<?php
/**
 * Több címke PDF egy fájlba fűzése: 4 db A6 címke egy A4-es lapon, vagy címkénként külön oldal.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Labels;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class LabelMerger {
	/**
	 * Az A6 címkék bal felső sarka mm-ben az A4-es lapon.
	 */
	private const SLOTS = [[2, 2], [106, 2], [2, 150], [106, 150]];

	/**
	 * @param array<int, string> $paths PDF fájlok
	 * @param string             $layout 4up | single
	 */
	public function merge(array $paths, string $layout = '4up'): string {
		Csomagpiac::loadPdfLibrary();

		$pdf = new \setasign\Fpdi\Fpdi('P', 'mm', 'A4');
		$pdf->SetAutoPageBreak(false);
		$pdf->SetMargins(0, 0);

		$slot = 0;

		foreach ($paths as $path) {
			$pages = $pdf->setSourceFile($path);

			for ($page = 1; $page <= $pages; $page++) {
				$template = $pdf->importPage($page);
				$size = $pdf->getTemplateSize($template);

				// Címkénként külön oldal, illetve az A6-nál nagyobb (pl. A4-es) oldalak változatlanul.
				if ($layout === 'single' || $size['width'] > 150) {
					$pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
					$pdf->useTemplate($template);
					$slot = 0;

					continue;
				}

				if ($slot % 4 === 0) {
					$pdf->AddPage();
				}

				[$x, $y] = self::SLOTS[$slot % 4];
				$pdf->useTemplate($template, $x, $y, 100);
				$slot++;
			}
		}

		return $pdf->Output('S');
	}
}
