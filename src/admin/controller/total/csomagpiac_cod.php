<?php
/**
 * Csomagpiac – utánvét díja rendelés-összesítő (Bővítmények > Rendelés összesítők).
 *
 * A díj összegét szállítási módonként a Csomagpiac beállításokban lehet megadni; itt csak a ki- / bekapcsolás
 * és a sorrend állítható. A szállítási bővítmény telepítése ezt is telepíti.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\Admin\Controller\Extension\Csomagpiac\Total;

class CsomagpiacCod extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/csomagpiac/total/csomagpiac_cod';

	public function index(): void {
		$this->load->language(self::ROUTE);

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=total')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token)],
		];

		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=total');
		$data['settings'] = $this->url->link('extension/csomagpiac/shipping/csomagpiac', $token);

		$data['total_csomagpiac_cod_status'] = $this->config->get('total_csomagpiac_cod_status');
		$data['total_csomagpiac_cod_sort_order'] = $this->config->get('total_csomagpiac_cod_sort_order');

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function save(): void {
		$this->load->language(self::ROUTE);

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error'] = $this->language->get('error_permission');
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('total_csomagpiac_cod', [
				'total_csomagpiac_cod_status'     => !empty($this->request->post['total_csomagpiac_cod_status']) ? 1 : 0,
				'total_csomagpiac_cod_sort_order' => (int)($this->request->post['total_csomagpiac_cod_sort_order'] ?? 4),
			]);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}
}
