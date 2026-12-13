<?php
class ControllerErrorNotFound extends Controller {
	public function index() {
		$this->load->language('error/not_found');

		// Сторінку 404 не індексуємо: реєстр читає common/header (він
		// рендериться нижче), заголовок дублює правило для ботів, які
		// дивляться тільки хедери.
		$this->registry->set('seo_meta_robots', 'noindex, follow');
		$this->registry->set('seo_404', true);

		if (!headers_sent()) {
			header('X-Robots-Tag: noindex, follow', true);
		}

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = array();

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/home')
		);

		if (isset($this->request->get['route'])) {
			$url_data = $this->request->get;

			unset($url_data['_route_']);

			$route = $url_data['route'];

			unset($url_data['route']);

			$url = '';

			if ($url_data) {
				$url = '&' . urldecode(http_build_query($url_data, '', '&'));
			}

			$data['breadcrumbs'][] = array(
				'text' => $this->language->get('heading_title'),
				'href' => $this->url->link($route, $url, $this->request->server['HTTPS'])
			);
		}

		$data['continue'] = $this->url->link('common/home');

		// пошук по каталогу з 404 — на ту саму сторінку пошуку (GET search=)
		$data['search_action'] = html_entity_decode($this->url->link('product/search'), ENT_QUOTES, 'UTF-8');

		// популярні розділи: кореневі категорії з позначкою «У головному меню» (top), до 4
		$this->load->model('catalog/category');

		$data['categories'] = array();

		foreach ($this->model_catalog_category->getCategories(0) as $category) {
			if (empty($category['top'])) {
				continue;
			}

			$data['categories'][] = array(
				'name' => $category['name'],
				'href' => $this->url->link('product/category', 'path=' . $category['category_id'])
			);

			if (count($data['categories']) >= 4) {
				break;
			}
		}

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 404 Not Found');

		$this->response->setOutput($this->load->view('error/not_found', $data));
	}
}