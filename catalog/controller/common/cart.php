<?php
class ControllerCommonCart extends Controller {
	public function index() {
		$this->load->language('common/cart');

		// Totals
		$this->load->model('setting/extension');

		$totals = array();
		$taxes = $this->cart->getTaxes();
		$total = 0;

		// Because __call can not keep var references so we put them into an array.
		$total_data = array(
			'totals' => &$totals,
			'taxes'  => &$taxes,
			'total'  => &$total
		);
			
		// Display prices
		if ($this->customer->isLogged() || !$this->config->get('config_customer_price')) {
			$sort_order = array();

			$results = $this->model_setting_extension->getExtensions('total');

			foreach ($results as $key => $value) {
				$sort_order[$key] = $this->config->get('total_' . $value['code'] . '_sort_order');
			}

			array_multisort($sort_order, SORT_ASC, $results);

			foreach ($results as $result) {
				if ($this->config->get('total_' . $result['code'] . '_status')) {
					$this->load->model('extension/total/' . $result['code']);

					// We have to put the totals in an array so that they pass by reference.
					$this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
				}
			}

			$sort_order = array();

			foreach ($totals as $key => $value) {
				$sort_order[$key] = $value['sort_order'];
			}

			array_multisort($sort_order, SORT_ASC, $totals);
		}

		$data['text_items'] = sprintf($this->language->get('text_items'), $this->cart->countProducts() + (isset($this->session->data['vouchers']) ? count($this->session->data['vouchers']) : 0), $this->currency->format($total, $this->session->data['currency']));

		$this->load->model('tool/image');
		$this->load->model('tool/upload');
		$this->load->model('catalog/product');
		$data['products'] = array();

		foreach ($this->cart->getProducts() as $product) {
			if ($product['image']) {
				$image = $this->model_tool_image->resize($product['image'], $this->config->get('theme_' . $this->config->get('config_theme') . '_image_cart_width'), $this->config->get('theme_' . $this->config->get('config_theme') . '_image_cart_height'));
			} else {
				$image = $this->model_tool_image->resize('placeholder.png', $this->config->get('theme_' . $this->config->get('config_theme') . '_image_cart_width'), $this->config->get('theme_' . $this->config->get('config_theme') . '_image_cart_height'));
			}

			$option_data = array();

			foreach ($product['option'] as $option) {
				if ($option['type'] != 'file') {
					$value = $option['value'];
				} else {
					$upload_info = $this->model_tool_upload->getUploadByCode($option['value']);

					if ($upload_info) {
						$value = $upload_info['name'];
					} else {
						$value = '';
					}
				}

				$option_data[] = array(
					'name'  => $option['name'],
					'value' => (utf8_strlen($value) > 20 ? utf8_substr($value, 0, 20) . '..' : $value),
					'type'  => $option['type']
				);
			}

			// Display prices
			if ($this->customer->isLogged() || !$this->config->get('config_customer_price')) {
				$unit_price = $this->tax->calculate($product['price'], $product['tax_class_id'], $this->config->get('config_tax'));
				
				$price = $this->currency->format($unit_price, $this->session->data['currency']);
				$total = $this->currency->format($unit_price * $product['quantity'], $this->session->data['currency']);
			} else {
				$price = false;
				$total = false;
			}
$main_category = $this->model_catalog_product->getMainCategory($product['product_id']);

			$data['products'][] = array(
				'cart_id'   => $product['cart_id'],
				'thumb'     => $image,
				'name'      => $product['name'],
				'model'     => $product['model'],
				'option'    => $option_data,
				'recurring' => ($product['recurring'] ? $product['recurring']['name'] : ''),
				'quantity'  => $product['quantity'],
				'price'     => $price,
				'total'     => $total,
				'href'      => $this->url->link('product/product', 'product_id=' . $product['product_id']),
				'main_category' => $main_category, //
				'specs'     => $this->getKeySpecs($product['product_id']),
				'stock'     => !empty($product['stock'])
			);
		}

		// Gift Voucher
		$data['vouchers'] = array();

		if (!empty($this->session->data['vouchers'])) {
			foreach ($this->session->data['vouchers'] as $key => $voucher) {
				$data['vouchers'][] = array(
					'key'         => $key,
					'description' => $voucher['description'],
					'amount'      => $this->currency->format($voucher['amount'], $this->session->data['currency'])
				);
			}
		}

		$data['totals'] = array();

		foreach ($totals as $total) {
			$data['totals'][] = array(
				'title' => $total['title'],
				'text'  => $this->currency->format($total['value'], $this->session->data['currency']),
			);
		}

		$data['cart'] = $this->url->link('checkout/cart');
		$data['checkout'] = $this->url->link('checkout/checkout', '', true);

		// підписи картки товару в шухляді
		foreach (array('text_in_stock', 'text_pre_order', 'text_sku', 'text_each') as $key) {
			$data[$key] = $this->language->get($key);
		}

		// порожній стан шухляди кошика
		$data['text_empty_hint'] = $this->language->get('text_empty_hint');
		$data['button_continue'] = $this->language->get('button_continue');
		$data['cart_catalog_href'] = $this->url->link('product/category', 'path=33');

		return $this->load->view('common/cart', $data);
	}

	public function info() {
		$this->response->setOutput($this->index());
	}

	/**
	 * Головні характеристики товару для картки в шухляді кошика — ті самі
	 * «Обʼєм» і «Тип засобу», що показує шапка сторінки товару. Шукаємо їх
	 * серед атрибутів за назвою, тому працює для всіх мов одразу.
	 */
	private function getKeySpecs($product_id) {
		$wanted = array(
			$this->language->get('text_spec_volume'),
			$this->language->get('text_spec_type')
		);

		$found = array();

		foreach ($this->model_catalog_product->getProductAttributes($product_id) as $group) {
			foreach ($group['attribute'] as $attribute) {
				$key = array_search($attribute['name'], $wanted);

				if ($key !== false && trim($attribute['text']) !== '') {
					$found[$key] = trim($attribute['text']);
				}
			}
		}

		ksort($found);

		return array_values($found);
	}
	
public function updateQuantity() {
    $this->load->language('common/cart');

    if (isset($this->request->post['quantity']) && is_array($this->request->post['quantity'])) {
        foreach ($this->request->post['quantity'] as $cart_id => $quantity) {
            $this->cart->update($cart_id, (int)$quantity);
        }
    }

    $totals = [];
    $taxes = $this->cart->getTaxes();
    $total = 0;
    $total_data = ['totals' => &$totals, 'taxes' => &$taxes, 'total' => &$total];

    $this->load->model('setting/extension');
    $results = $this->model_setting_extension->getExtensions('total');

    foreach ($results as $result) {
        if ($this->config->get('total_' . $result['code'] . '_status')) {
            $this->load->model('extension/total/' . $result['code']);
            $this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
        }
    }

    $products_json = [];
    foreach ($this->cart->getProducts() as $product) {
        $products_json[$product['cart_id']] = [
            'total' => $this->currency->format($product['price'] * $product['quantity'], $this->session->data['currency']),
            'quantity' => $product['quantity']
        ];
    }

    $totals_json = [];
    foreach ($totals as $total_item) {
        $totals_json[] = [
            'title' => $total_item['title'],
            'text'  => $this->currency->format($total_item['value'], $this->session->data['currency'])
        ];
    }

    $json = [
        'success' => true,
        'products' => $products_json,
        'totals' => $totals_json,
        'text_items' => sprintf(
            $this->language->get('text_items'),
            $this->cart->countProducts() + (isset($this->session->data['vouchers']) ? count($this->session->data['vouchers']) : 0),
            $this->currency->format($total, $this->session->data['currency'])
        )
    ];

    $this->response->addHeader('Content-Type: application/json');
    $this->response->setOutput(json_encode($json));
}


	// Список id товарів у кошику — фронт позначає ними кнопки «В кошику»
	// Що зараз у кошику: id товару, ключ позиції та кількість.
	// Потрібно фронту, щоб позначати кнопки «В кошику» і оновлювати кількість
	// прямо зі сторінки товару.
	public function ids() {
		$items = array();
		$ids = array();

		foreach ($this->cart->getProducts() as $product) {
			$ids[] = (int)$product['product_id'];

			$items[] = array(
				'product_id' => (int)$product['product_id'],
				'key'        => $product['cart_id'],
				'quantity'   => (int)$product['quantity']
			);
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(array(
			'ids'   => array_values(array_unique($ids)),
			'items' => $items
		)));
	}
}

