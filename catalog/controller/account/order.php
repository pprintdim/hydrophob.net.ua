<?php
class ControllerAccountOrder extends Controller {
	public function index() {
		if (!$this->customer->isLogged()) {
			$this->session->data['redirect'] = $this->url->link('account/order', '', true);

			$this->response->redirect($this->url->link('account/login', '', true));
		}

		$this->load->language('account/order');

		$this->document->setTitle($this->language->get('heading_title'));
		
		$url = '';

		if (isset($this->request->get['page'])) {
			$url .= '&page=' . $this->request->get['page'];
		}
		
		$data['breadcrumbs'] = array();

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/home')
		);

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_account'),
			'href' => $this->url->link('account/account', '', true)
		);
		
		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('account/order', $url, true)
		);

		if (isset($this->request->get['page'])) {
			$page = (int)$this->request->get['page'];
		} else {
			$page = 1;
		}

		$limit = 10;

		$data['orders'] = array();

		$this->load->model('account/order');

		$order_total = $this->model_account_order->getTotalOrders();

		$results = $this->model_account_order->getOrders(($page - 1) * $limit, $limit);

		foreach ($results as $result) {
			$product_total = $this->model_account_order->getTotalOrderProductsByOrderId($result['order_id']);
			$voucher_total = $this->model_account_order->getTotalOrderVouchersByOrderId($result['order_id']);

			$data['orders'][] = array(
				'order_id'   => $result['order_id'],
				'name'       => $result['firstname'] . ' ' . $result['lastname'],
				'status'     => $result['status'],
				'status_kind' => $this->statusKind($result['order_status_id'], $result['status']),
				'date_added' => date($this->language->get('date_format_short'), strtotime($result['date_added'])),
				'products'   => ($product_total + $voucher_total),
				'total'      => $this->currency->format($result['total'], $result['currency_code'], $result['currency_value']),
				'details'    => $this->url->link('account/order/details', 'order_id=' . $result['order_id'], true),
			);
		}

		$pagination = new Pagination();
		$pagination->total = $order_total;
		$pagination->page = $page;
		$pagination->limit = $limit;
		$pagination->url = $this->url->link('account/order', 'page={page}', true);

		$data['pagination'] = $pagination->render();

		$data['results'] = sprintf($this->language->get('text_pagination'), ($order_total) ? (($page - 1) * $limit) + 1 : 0, ((($page - 1) * $limit) > ($order_total - $limit)) ? $order_total : ((($page - 1) * $limit) + $limit), $order_total, ceil($order_total / $limit));

		$data['continue'] = $this->url->link('account/account', '', true);
		$data['catalog_link'] = $this->url->link('product/category', 'path=33');
		$data['button_catalog'] = $this->language->get('button_catalog');
		$data['column_order_id'] = $this->language->get('column_order_id');
		$data['column_date_added'] = $this->language->get('column_date_added');
		$data['column_total'] = $this->language->get('column_total');

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		// Замовлення цієї ж людини в інших магазинах групи — окремими
		// вкладками поруч із вкладкою цього магазину.
		$data['group_sites'] = array();
		$data['group_page_size'] = $limit;

		$this->load->library('group');

		if ($this->customer->isLogged() && $this->group->enabled()) {
			$this->load->language('extension/module/group_identity');

			foreach ($this->group->ordersBySite($this->customer->getId()) as $site) {
				$orders = array();

				foreach ($site['orders'] as $order) {
					$currency = !empty($order['currency']) ? $order['currency'] : 'UAH';

					// склад замовлення приходить зі спільної бази — картка
					// чужого магазину розгортається так само, як своя
					$products = array();

					if (!empty($order['items']) && is_array($order['items'])) {
						foreach ($order['items'] as $item) {
							$products[] = array(
								'name'     => isset($item['name']) ? $item['name'] : '',
								'model'    => isset($item['model']) ? $item['model'] : '',
								'image'    => isset($item['image']) ? $item['image'] : '',
								'quantity' => isset($item['quantity']) ? (int)$item['quantity'] : 1,
								'total'    => $this->currency->format((float)(isset($item['total']) ? $item['total'] : 0), $currency, 1),
							);
						}
					}

					$orders[] = array(
						'order_id'   => (int)$order['order_id'],
						'products'   => $products,
						'status_kind' => $this->statusKind(isset($order['order_status_id']) ? $order['order_status_id'] : 0, isset($order['status_name']) ? $order['status_name'] : ''),
						// перехід у той магазин уже залогіненим — через одноразову
						// перепустку, яку видає CRM у момент кліку
						'open_href'  => $this->url->link('account/group_open', 'site=' . urlencode($site['site_key']) . '&order_id=' . (int)$order['order_id'], true),
						'date_added' => !empty($order['date_added']) ? date($this->language->get('date_format_short'), strtotime($order['date_added'])) : '',
						'total'      => $this->currency->format((float)$order['total'], $currency, 1),
						'status'     => isset($order['status_name']) ? $order['status_name'] : '',
						'items_count' => (int)$order['items_count'],
						'href'       => isset($order['order_url']) ? $order['order_url'] : '',
					);
				}

				$data['group_sites'][] = array(
					'key'         => $site['key'],
					'site_key'    => $site['site_key'],
					'name'        => $site['name'],
					'domain'      => $site['domain'],
					'badge_color' => $site['badge_color'],
					'total'       => $site['total'],
					'orders'      => $orders,
				);
			}

			$this->load->language('account/order');
		}

		$data['text_this_store'] = $this->language->get('text_this_store');
		$data['text_open_on_site'] = $this->language->get('text_open_on_site');
		$data['text_group_empty'] = $this->language->get('text_group_empty');
		$data['text_remote_note'] = $this->language->get('text_remote_note');
		$data['text_qty_short'] = $this->language->get('text_qty_short');

		$this->response->setOutput($this->load->view('account/order_list', $data));
	}

	// окремої сторінки замовлення немає: деталі розкриваються прямо в списку
	public function info() {
		$this->response->redirect($this->url->link('account/order', '', true));
	}

	public function details() {
		$this->load->language('account/order');
		$this->load->model('account/order');

		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$order_info = $this->model_account_order->getOrder($order_id);

		if (!$order_info) {
			$this->response->setOutput('');

			return;
		}

		$this->load->model('tool/upload');
		$this->load->model('tool/image');
		$this->load->model('catalog/product');

		$data['products'] = array();

		foreach ($this->model_account_order->getOrderProducts($order_id) as $product) {
			$option_data = array();

			foreach ($this->model_account_order->getOrderOptions($order_id, $product['order_product_id']) as $option) {
				if ($option['type'] != 'file') {
					$value = $option['value'];
				} else {
					$upload_info = $this->model_tool_upload->getUploadByCode($option['value']);
					$value = $upload_info ? $upload_info['name'] : '';
				}

				$option_data[] = array(
					'name'  => $option['name'],
					'value' => (utf8_strlen($value) > 20 ? utf8_substr($value, 0, 20) . '..' : $value)
				);
			}

			$product_info = $this->model_catalog_product->getProduct($product['product_id']);
			$image = ($product_info && $product_info['image']) ? $product_info['image'] : 'placeholder.png';

			$data['products'][] = array(
				'name'     => $product['name'],
				'model'    => $product['model'],
				'option'   => $option_data,
				'quantity' => $product['quantity'],
				'thumb'    => $this->model_tool_image->resize($image, 96, 96),
				'href'     => $product_info ? $this->url->link('product/product', 'product_id=' . $product['product_id']) : '',
				'price'    => $this->currency->format($product['price'], $order_info['currency_code'], $order_info['currency_value']),
				'total'    => $this->currency->format($product['total'], $order_info['currency_code'], $order_info['currency_value'])
			);
		}

		$data['totals'] = $this->model_account_order->getOrderTotals($order_id);

		foreach ($data['totals'] as $key => $total) {
			$data['totals'][$key]['text'] = $this->currency->format($total['value'], $order_info['currency_code'], $order_info['currency_value']);
		}

		$data['comment'] = nl2br($order_info['comment']);
		$data['shipping_address'] = trim($order_info['shipping_city'] . ($order_info['shipping_address_1'] ? ', ' . $order_info['shipping_address_1'] : ''), ', ');
		$data['payment_method'] = $order_info['payment_method'];
		$data['shipping_method'] = $order_info['shipping_method'];

		$data['column_name'] = $this->language->get('column_name');
		$data['column_quantity'] = $this->language->get('column_quantity');
		$data['column_price'] = $this->language->get('column_price');
		$data['column_total'] = $this->language->get('column_total');
		$data['text_shipping_address'] = $this->language->get('text_shipping_address');
		$data['text_shipping_method'] = $this->language->get('text_shipping_method');
		$data['text_payment_method'] = $this->language->get('text_payment_method');
		$data['text_comment'] = $this->language->get('text_comment');

		$this->response->setOutput($this->load->view('account/order_details', $data));
	}


	public function reorder() {
		$this->load->language('account/order');

		if (isset($this->request->get['order_id'])) {
			$order_id = $this->request->get['order_id'];
		} else {
			$order_id = 0;
		}

		$this->load->model('account/order');

		$order_info = $this->model_account_order->getOrder($order_id);

		if ($order_info) {
			if (isset($this->request->get['order_product_id'])) {
				$order_product_id = $this->request->get['order_product_id'];
			} else {
				$order_product_id = 0;
			}

			$order_product_info = $this->model_account_order->getOrderProduct($order_id, $order_product_id);

			if ($order_product_info) {
				$this->load->model('catalog/product');

				$product_info = $this->model_catalog_product->getProduct($order_product_info['product_id']);

				if ($product_info) {
					$option_data = array();

					$order_options = $this->model_account_order->getOrderOptions($order_product_info['order_id'], $order_product_id);

					foreach ($order_options as $order_option) {
						if ($order_option['type'] == 'select' || $order_option['type'] == 'radio' || $order_option['type'] == 'image') {
							$option_data[$order_option['product_option_id']] = $order_option['product_option_value_id'];
						} elseif ($order_option['type'] == 'checkbox') {
							$option_data[$order_option['product_option_id']][] = $order_option['product_option_value_id'];
						} elseif ($order_option['type'] == 'text' || $order_option['type'] == 'textarea' || $order_option['type'] == 'date' || $order_option['type'] == 'datetime' || $order_option['type'] == 'time') {
							$option_data[$order_option['product_option_id']] = $order_option['value'];
						} elseif ($order_option['type'] == 'file') {
							$option_data[$order_option['product_option_id']] = $order_option['value'];
						}
					}

					$this->cart->add($order_product_info['product_id'], $order_product_info['quantity'], $option_data);

					$this->session->data['success'] = sprintf($this->language->get('text_success'), $this->url->link('product/product', 'product_id=' . $product_info['product_id']), $product_info['name'], $this->url->link('checkout/cart'));

					unset($this->session->data['shipping_method']);
					unset($this->session->data['shipping_methods']);
					unset($this->session->data['payment_method']);
					unset($this->session->data['payment_methods']);
				} else {
					$this->session->data['error'] = sprintf($this->language->get('error_reorder'), $order_product_info['name']);
				}
			}
		}

		$this->response->redirect($this->url->link('account/order/info', 'order_id=' . $order_id));
	}

	/**
	 * Вигляд плашки статусу — однаковий на всіх сайтах групи.
	 * Рахуємо за order_status_id (надійніше за текст, який перекладається):
	 *   ok   — замовлення дійшло до покупця
	 *   fail — скасоване, відхилене, повернене
	 *   wait — усе інше (очікує, в обробці)
	 */
	private function statusKind($order_status_id, $status_text = '') {
		$ok = array(3, 5, 15);
		$fail = array(7, 8, 10, 11, 12, 13, 14, 16);

		$id = (int)$order_status_id;

		if (in_array($id, $ok, true)) {
			return 'ok';
		}

		if (in_array($id, $fail, true)) {
			return 'fail';
		}

		if ($id) {
			return 'wait';
		}

		// із чужого магазину міг прийти лише текст статусу
		foreach (array('Виконано', 'Complete', 'Відправлено', 'Shipped', 'Оброблено') as $word) {
			if ($status_text !== '' && mb_stripos($status_text, $word) !== false) {
				return 'ok';
			}
		}

		foreach (array('Скасовано', 'Canceled', 'Відхилено', 'Denied', 'Повернено', 'Refunded', 'Помилка', 'Failed') as $word) {
			if ($status_text !== '' && mb_stripos($status_text, $word) !== false) {
				return 'fail';
			}
		}

		return 'wait';
	}
}
