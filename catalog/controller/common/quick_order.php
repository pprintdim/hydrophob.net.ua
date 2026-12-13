<?php
// «Купити в один клік» — стандарт групи (еталон hydrophob.ua common/quick_order):
// попап з імʼям і телефоном (маска intl-tel-input), ajax-валідація і лист
// менеджеру штатним Mail (config_mail_engine = brevo). Замовлення в oc_order
// НЕ створюється — менеджер передзвонює й оформлює сам.
//   index() — попап для карток товару (рендериться з common/footer);
//   order() — ajax-обробник і для попапа карток, і для попапа сторінки товару.
class ControllerCommonQuickOrder extends Controller {
	public function index() {
		$this->load->language('common/quick_order');

		foreach (array('heading_title', 'text_sub', 'entry_name', 'entry_phone', 'button_send', 'text_close') as $key) {
			$data[$key] = $this->language->get($key);
		}

		$data['action'] = $this->url->link('common/quick_order/order', '', true);

		return $this->load->view('common/quick_order', $data);
	}

	public function order() {
		$this->load->language('common/quick_order');

		$json = array();

		if (!isset($this->request->server['REQUEST_METHOD']) || $this->request->server['REQUEST_METHOD'] != 'POST') {
			$json['error']['warning'] = $this->language->get('error_send');

			$this->respond($json);

			return;
		}

		$post = $this->request->post;

		// попап сторінки товару шле firstname/telephone, попап карток — так само;
		// name/phone лишаємо як запасні імена полів (еталон hydrophob.ua)
		$name = trim((string)(isset($post['firstname']) ? $post['firstname'] : (isset($post['name']) ? $post['name'] : '')));
		$phone = trim((string)(isset($post['telephone']) ? $post['telephone'] : (isset($post['phone']) ? $post['phone'] : '')));
		$product_id = isset($post['product_id']) ? (int)$post['product_id'] : 0;
		$quantity = isset($post['quantity']) ? (int)$post['quantity'] : 1;

		// дозаповнення з профілю групи / залогіненого покупця; телефон одним правилом
		$this->load->library('group');

		$completed = $this->group->complete(array('firstname' => $name, 'telephone' => $phone));

		$name = $name !== '' ? $name : trim($completed['firstname'] . ' ' . (isset($completed['lastname']) ? $completed['lastname'] : ''));
		$phone = Group::normalizePhone($completed['telephone']) ?: trim((string)$completed['telephone']);

		// поле-пастка для ботів: людина його не бачить і не заповнює
		$trap = !empty($post['company_website']) || !empty($post['website']);

		if (utf8_strlen($name) < 2 || utf8_strlen($name) > 32) {
			$json['error']['firstname'] = $this->language->get('error_name');
		}

		if (strlen(preg_replace('/\D/', '', $phone)) < 9 || utf8_strlen($phone) > 32) {
			$json['error']['telephone'] = $this->language->get('error_phone');
		}

		// не частіше однієї заявки на 20 секунд з однієї сесії
		if (!$json && !$trap && isset($this->session->data['quick_order_time']) && (time() - (int)$this->session->data['quick_order_time']) < 20) {
			$json['error']['warning'] = $this->language->get('error_too_often');
		}

		$product_info = false;

		if (!$json) {
			$this->load->model('catalog/product');

			// getProduct віддає лише активні товари (status = 1)
			$product_info = $this->model_catalog_product->getProduct($product_id);

			if (!$product_info) {
				$json['error']['warning'] = $this->language->get('error_product');
			} elseif ((int)$product_info['quantity'] <= 0 && !$this->config->get('config_stock_checkout')) {
				$json['error']['warning'] = $this->language->get('error_stock');
			}
		}

		if (!$json && $trap) {
			$json['success'] = $this->language->get('text_success');
		} elseif (!$json && $product_info) {
			$quantity = max(1, min(999, $quantity));

			if ($quantity < (int)$product_info['minimum']) {
				$quantity = max(1, (int)$product_info['minimum']);
			}

			$price_value = (float)$product_info['special'] > 0 ? (float)$product_info['special'] : (float)$product_info['price'];
			$price = $this->currency->format($this->tax->calculate($price_value, $product_info['tax_class_id'], $this->config->get('config_tax')), $this->session->data['currency']);

			$href = str_replace('&amp;', '&', $this->url->link('product/product', 'product_id=' . (int)$product_info['product_id']));

			$subject = sprintf($this->language->get('text_mail_subject'), $product_info['name']);

			$fields = array(
				$this->language->get('text_mail_product')  => html_entity_decode($product_info['name'], ENT_QUOTES, 'UTF-8'),
				$this->language->get('text_mail_model')    => $product_info['model'],
				$this->language->get('text_mail_quantity') => $quantity,
				$this->language->get('text_mail_options')  => $this->describeOptions((int)$product_info['product_id'], isset($post['option']) ? (array)$post['option'] : array()),
				$this->language->get('text_mail_price')    => $price,
				$this->language->get('text_mail_link')     => $href,
				$this->language->get('text_mail_customer') => $name,
				$this->language->get('text_mail_phone')    => $phone
			);

			$this->load->model('tool/lead');

			try {
				$this->model_tool_lead->send($subject, $fields);

				$json['success'] = $this->language->get('text_success');
			} catch (\Throwable $e) {
				$this->log->write('Quick order mail error: ' . $e->getMessage());

				$json['error']['warning'] = $this->language->get('error_send');
			}

			// журнал заявок в адмінці: лід не губиться, навіть якщо лист не пішов
			try {
				$this->model_tool_lead->store('quick_order', array(
					'name'      => $name,
					'telephone' => $phone,
					'enquiry'   => implode("\n", array_map(function ($label, $value) {
						return $label . ' ' . $value;
					}, array_keys($fields), $fields))
				), $subject);
			} catch (\Throwable $e) {
				$this->log->write('Quick order lead log error: ' . $e->getMessage());
			}

			$this->session->data['quick_order_time'] = time();

			if (isset($json['success'])) {
				$json['ga'] = array(
					'form_name'   => 'quick_order',
					'lead_type'   => 'quick_order',
					'item_id'     => (int)$product_info['product_id'],
					'item_name'   => html_entity_decode($product_info['name'], ENT_QUOTES, 'UTF-8')
				);
			}
		}

		$this->respond($json);
	}

	// Обрані на сторінці товару опції — текстом для листа менеджеру.
	private function describeOptions($product_id, $selected) {
		if (!$selected) {
			return '';
		}

		$lines = array();

		foreach ($this->model_catalog_product->getProductOptions($product_id) as $option) {
			if (!isset($selected[$option['product_option_id']]) || $selected[$option['product_option_id']] === '' || $selected[$option['product_option_id']] === array()) {
				continue;
			}

			$value = $selected[$option['product_option_id']];
			$names = array();

			if (!empty($option['product_option_value'])) {
				foreach ($option['product_option_value'] as $option_value) {
					if (in_array((string)$option_value['product_option_value_id'], array_map('strval', (array)$value), true)) {
						$names[] = $option_value['name'];
					}
				}
			} else {
				$names[] = is_array($value) ? implode(', ', $value) : (string)$value;
			}

			if ($names) {
				$lines[] = $option['name'] . ': ' . implode(', ', $names);
			}
		}

		return html_entity_decode(implode('; ', $lines), ENT_QUOTES, 'UTF-8');
	}

	private function respond($json) {
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		// спільна форма відповіді для всіх ajax-форм групи
		$this->load->library('group');
		$this->response->setOutput(json_encode(Group::formJson($json), JSON_UNESCAPED_UNICODE));
	}
}
