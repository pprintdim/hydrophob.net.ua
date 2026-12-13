<?php
// Одностраничне оформлення: вигляд з нашої верстки (checkout__block), логіка —
// як на hydrophob.net: одна форма, дані летять ланцюжком стокових ajax-кроків
// (guest/address → shipping_method → payment_method → confirm).
class ControllerCheckoutCheckout extends Controller {
	public function index() {
		// порожній кошик — на сторінку кошика, там уже є оформлений стан
		if (!$this->cart->hasProducts() && empty($this->session->data['vouchers'])) {
			$this->response->redirect($this->url->link('checkout/cart'));
		}

		// мінімальна кількість по кожній позиції
		$products = $this->cart->getProducts();

		foreach ($products as $product) {
			$product_total = 0;

			foreach ($products as $product_2) {
				if ($product_2['product_id'] == $product['product_id']) {
					$product_total += $product_2['quantity'];
				}
			}

			if ($product['minimum'] > $product_total) {
				$this->response->redirect($this->url->link('checkout/cart'));
			}
		}

		$this->load->language('checkout/checkout');
		$this->load->language('extension/shipping/delivery');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = array();

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/home')
		);

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_cart'),
			'href' => $this->url->link('checkout/cart')
		);

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('checkout/checkout', '', true)
		);

		$data['logged'] = $this->customer->isLogged();

		// спільні для групи підписи: отримувач, згода
		$data['text_other_recipient'] = $this->language->get('text_other_recipient');
		$data['entry_recipient_firstname'] = $this->language->get('entry_recipient_firstname');
		$data['entry_recipient_lastname'] = $this->language->get('entry_recipient_lastname');
		$data['entry_recipient_phone'] = $this->language->get('entry_recipient_phone');
		$data['text_agreement_link'] = $this->language->get('text_agreement_link');
		$data['cart_link'] = $this->url->link('checkout/cart');
		$data['catalog_link'] = $this->url->link('product/category', 'path=33');
		$data['login_link'] = $this->url->link('account/login', '', true);

		$data['customer_firstname'] = $this->customer->getFirstName() ?: '';
		$data['customer_lastname'] = $this->customer->getLastName() ?: '';
		$data['customer_email'] = $this->customer->getEmail() ?: '';
		$data['customer_telephone'] = $this->customer->getTelephone() ?: '';

		// Доставка — лише Нова Пошта (відділення / поштомат), оплата — лише
		// при отриманні (як на autochemicals, 2026-12-13). Інших перевізників
		// і платіжок чекаут не показує, а confirm() їх не приймає.
		$data['carriers'] = array(
			array('code' => 'delivery.novaposhta', 'key' => 'novaposhta', 'title' => $this->language->get('text_novaposhta'), 'warehouse' => true)
		);

		$this->load->language('extension/payment/cod');

		$data['payment_methods'] = array(
			array('code' => 'cod', 'title' => $this->language->get('text_title'))
		);

		// мовний файл платіжки перетирає спільні ключі — повертаємо словник чекаута
		$this->load->language('checkout/checkout');

		// Підказки міст і відділень — живі довідники (checkout/novaposhta,
		// checkout/meest), як на autochemicals. Статичний data/warehouses.json
		// і старі tool/city + warehouse_suggest чекаут більше не читає.
		$data['pickup_address'] = $this->config->get('config_address');

		// адреса залогіненого покупця підставляється в поля
		$data['default_city'] = '';
		$data['default_address'] = '';
		$data['default_dest_type'] = '';

		if ($this->customer->isLogged() && $this->customer->getAddressId()) {
			$this->load->model('account/address');

			$address = $this->model_account_address->getAddress($this->customer->getAddressId());

			if ($address) {
				$data['default_city'] = $address['city'];
				$data['default_address'] = $address['address_1'];

				// зі збереженої адреси видно, що це було: відділення чи поштомат.
				// Курʼєрської доставки більше нема — стара адреса курʼєра не
				// підставляється (відділення все одно обирають зі списку).
				if (mb_stripos($address['address_1'], 'поштомат') !== false || mb_stripos($address['address_1'], 'почтомат') !== false) {
					$data['default_dest_type'] = 'postomat';
				} elseif (mb_stripos($address['address_1'], 'відділення') !== false || mb_stripos($address['address_1'], 'отделение') !== false) {
					$data['default_dest_type'] = 'branch';
				} else {
					$data['default_dest_type'] = 'branch';
					$data['default_address'] = '';
				}
			}
		}

		// склад замовлення для бічної панелі
		$this->load->model('tool/image');

		$data['products'] = array();

		foreach ($this->cart->getProducts() as $product) {
			$data['products'][] = array(
				'name'     => $product['name'],
				'thumb'    => $this->model_tool_image->resize($product['image'] ? $product['image'] : 'placeholder.png', 74, 74),
				'quantity' => $product['quantity'],
				'price'    => $this->currency->format($product['price'], $this->session->data['currency']),
				'total'    => $this->currency->format($product['total'], $this->session->data['currency']),
				'href'     => $this->url->link('product/product', 'product_id=' . $product['product_id'])
			);
		}

		$data['totals'] = $this->cartTotals();

		// GA4 begin_checkout: склад кошика в поточній валюті покупця
		$ga_currency = isset($this->session->data['currency']) ? $this->session->data['currency'] : $this->config->get('config_currency');
		$ga_items = array();
		$ga_value = 0;

		foreach ($this->cart->getProducts() as $product) {
			$ga_items[] = array(
				'item_id'    => (int)$product['product_id'],
				'item_name'  => $product['name'],
				'item_brand' => 'Hydrophob',
				'price'      => round((float)$this->currency->convert($product['price'], $this->config->get('config_currency'), $ga_currency), 2),
				'quantity'   => (int)$product['quantity']
			);

			$ga_value += (float)$this->currency->convert($product['total'], $this->config->get('config_currency'), $ga_currency);
		}

		$data['ga_checkout'] = $ga_items ? array(
			'currency' => $ga_currency,
			'value'    => round($ga_value, 2),
			'items'    => $ga_items
		) : array();

		// «також купують» у бічній панелі — той самий модуль, компактний вигляд
		$data['cart_related'] = $this->load->controller('extension/module/hp_cart_related/aside');

		// автокомпліт: Нова Пошта (міста для НП, Укрпошти й курʼєра + відділення/поштомати НП)
		// і Meest (свої міста й відділення) — живі API через проксі магазину
		$data['np_url'] = $this->url->link('checkout/novaposhta');
		$data['meest_url'] = $this->url->link('checkout/meest');

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		// версія статики для скриптів шаблону — щоб правки доходили без ручного ?v=
		$data['asset_version'] = ControllerCommonHeader::assetVersion();

		$this->response->setOutput($this->load->view('checkout/checkout', $data));
	}

	private function cartTotals() {
		$this->load->model('setting/extension');

		$totals = array();
		$taxes = $this->cart->getTaxes();
		$total = 0;

		$total_data = array(
			'totals' => &$totals,
			'taxes'  => &$taxes,
			'total'  => &$total
		);

		$sort_order = array();
		$results = $this->model_setting_extension->getExtensions('total');

		foreach ($results as $key => $value) {
			$sort_order[$key] = $this->config->get('total_' . $value['code'] . '_sort_order');
		}

		array_multisort($sort_order, SORT_ASC, $results);

		foreach ($results as $result) {
			if ($this->config->get('total_' . $result['code'] . '_status')) {
				$this->load->model('extension/total/' . $result['code']);
				$this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
			}
		}

		$sort_order = array();

		foreach ($totals as $key => $value) {
			$sort_order[$key] = $value['sort_order'];
		}

		array_multisort($sort_order, SORT_ASC, $totals);

		$out = array();

		foreach ($totals as $item) {
			$out[] = array(
				'title' => $item['title'],
				'text'  => $this->currency->format($item['value'], $this->session->data['currency'])
			);
		}

		return $out;
	}

	// ── Єдине підтвердження замовлення (спільний контракт групи) ────────────
	// Одна POST-відповідь замість ланцюжка стокових кроків (guest → address →
	// shipping_method → payment_method → confirm). Той самий контракт на
	// hydrophob.net / hydrophob.ua / hydrophob.net.ua:
	//   успіх   → {"success":"<url>","order_id":N[,"payment":"wayforpay"]}
	//   помилка → {"error":"<загальний текст>","errors":{"<поле>":"<текст>"}}
	// Ключі полів у errors — спільний словник: name, phone, email, city,
	// pickup, shipping, payment, agreement, recipient_firstname, recipient_phone.
	public function confirm() {
		$this->load->language('checkout/checkout');

		$json = array();
		$post = $this->request->post;

		if (!$this->cart->hasProducts()) {
			$json['error'] = $this->language->get('error_cart');
		}

		// Приймаємо обидва набори імен полів: name/phone (hydrophob.ua) і
		// firstname+lastname/telephone (решта тем) — щоб не ламати верстки.
		$firstname_in = isset($post['firstname']) ? $this->cleanName($post['firstname']) : '';
		$lastname_in = isset($post['lastname']) ? $this->cleanName($post['lastname']) : '';
		$split_name = isset($post['firstname']);

		$name = isset($post['name']) ? trim((string)$post['name']) : '';

		if ($name === '') {
			$name = trim($firstname_in . ' ' . $lastname_in);
		}

		$phone = '';

		foreach (array('phone', 'telephone') as $key) {
			if (!empty($post[$key])) {
				$phone = (string)$post[$key];
				break;
			}
		}

		$email = isset($post['email']) ? trim((string)$post['email']) : '';

		// Дозаповнення зі спільного профілю групи: відоме поле не має давати
		// помилку «обовʼязкове» — те саме правило, що й у формах магазину.
		$this->load->library('group');

		if ($split_name) {
			$completed = $this->group->complete(array('firstname' => $firstname_in, 'lastname' => $lastname_in, 'telephone' => $phone, 'email' => $email));

			$firstname_in = $this->cleanName($completed['firstname']);
			$lastname_in = $this->cleanName($completed['lastname']);
			$name = trim($firstname_in . ' ' . $lastname_in);
		} else {
			$completed = $this->group->complete(array('firstname' => $name, 'telephone' => $phone, 'email' => $email));

			if ($name === '') {
				$name = trim($completed['firstname'] . ' ' . $completed['lastname']);
			}
		}

		$phone = $completed['telephone'];
		$email = $completed['email'];

		$city = isset($post['city']) ? trim((string)$post['city']) : '';

		// відділення / поштомат / адреса курʼєра — під різними іменами в темах
		$pickup = '';

		foreach (array('pickup', 'destination', 'warehouse', 'address_1') as $key) {
			if (!empty($post[$key])) {
				$pickup = trim((string)$post[$key]);
				break;
			}
		}

		$shipping_key = '';

		foreach (array('shipping', 'shipping_method') as $key) {
			if (!empty($post[$key])) {
				$shipping_key = str_replace('delivery.', '', (string)$post[$key]);
				break;
			}
		}

		$payment_key = '';

		foreach (array('payment', 'payment_method') as $key) {
			if (!empty($post[$key])) {
				$payment_key = (string)$post[$key];
				break;
			}
		}

		// Помилки по кожному полю окремо: фронт підсвічує саме ці інпути,
		// а загальний текст показує тим самим тостом, що й «додано в кошик».
		$errors = array();

		// Оформлення без реєстрації (як на autochemicals, 2026-12-08): пошта
		// необовʼязкова — без неї в замовлення йде прочерк «-», лист покупцю
		// не шлеться (mail/order), менеджер звʼязується телефоном.
		// Сервер перевіряє все наново (як autochemicals 7bada47/926efb7/91d5b6b):
		// імʼя обовʼязкове, прізвище — за бажанням, обидва лише з літер
		// (укр/рос/лат) з апострофом і дефісом; телефон — повний міжнародний
		// номер (+380…); пошта — необовʼязкова, але коректна; доставка — лише
		// Нова Пошта у відділення чи поштомат; оплата — лише при отриманні.
		if ($split_name) {
			if (!$this->validName($firstname_in)) {
				$errors['firstname'] = $this->language->get('error_field_firstname');
			}

			if ($lastname_in !== '' && !$this->validName($lastname_in)) {
				$errors['lastname'] = $this->language->get('error_field_lastname');
			}
		} elseif ($name === '') {
			$errors['name'] = $this->language->get('error_field_name');
		}

		$values = array('phone' => $phone, 'city' => $city);

		foreach ($values as $field => $value) {
			if ($value === '') {
				$errors[$field] = $this->language->get('error_field_' . $field);
			}
		}

		$phone = $this->normalizePhone($phone);

		if (!isset($errors['phone']) && !$this->validPhone($phone)) {
			$errors['phone'] = $this->language->get('error_field_phone_format');
		}

		if ($email !== '' && (utf8_strlen($email) > 96 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
			$errors['email'] = $this->language->get('error_field_email_format');
		}

		// лише Нова Пошта — будь-який інший код (Укрпошта, Meest, курʼєр,
		// самовивіз, підроблений POST) відхиляємо, а не підміняємо мовчки
		if ($shipping_key !== 'novaposhta') {
			$errors['shipping'] = $this->language->get('error_field_shipping_np');
		}

		// у відділення або поштомат — курʼєрської доставки нема
		if (!in_array(isset($post['dest_type']) ? (string)$post['dest_type'] : '', array('branch', 'postomat'), true)) {
			$errors['dest_type'] = $this->language->get('error_field_dest_type');
		}

		// лише оплата при отриманні (накладений платіж)
		if ($payment_key !== 'cod' && $payment_key !== 'cash') {
			$errors['payment'] = $this->language->get('error_field_payment_cod');
		}

		// відділення / поштомат обовʼязкові
		if ($pickup === '') {
			$errors['pickup'] = $this->language->get('error_field_pickup');
		}

		// місто й відділення/поштомат — лише обрані з підказок (ref звіряємо з довідником)
		if ($shipping_key === 'novaposhta' && !isset($errors['dest_type'])) {
			$destination = $this->verifyDestination($shipping_key, $post);

			foreach ($destination['errors'] as $field => $text) {
				if (!isset($errors[$field])) {
					$errors[$field] = $text;
				}
			}

			// назва міста з довідника, якщо в полі щось інше (опис відділення
			// лишаємо з форми — там уже стоїть підпис способу отримання)
			if ($destination['city'] !== '' && mb_stripos($city, $destination['city']) === false) {
				$city = $destination['city'];
			}
		}

		if (!empty($post['other_recipient'])) {
			if (!$this->validName($this->cleanName($post['recipient_firstname'] ?? ''))) {
				$errors['recipient_firstname'] = $this->language->get('error_field_firstname');
			}

			$recipient_last_in = $this->cleanName($post['recipient_lastname'] ?? '');

			if ($recipient_last_in !== '' && !$this->validName($recipient_last_in)) {
				$errors['recipient_lastname'] = $this->language->get('error_field_lastname');
			}

			if (!$this->validPhone($this->normalizePhone($post['recipient_phone'] ?? ''))) {
				$errors['recipient_phone'] = $this->language->get('error_field_phone_format');
			}
		}

		if (empty($post['agreement'])) {
			$errors['agreement'] = $this->language->get('error_agreement');
		}

		if ($errors && !$json) {
			$json['error'] = (isset($errors['agreement']) && count($errors) == 1) ? $this->language->get('error_agreement') : $this->language->get('error_required');
			$json['errors'] = $errors;
		}

		if (!$json) {
			$this->load->model('checkout/order');

			$methods = $this->shippingMethods();
			$shipping = isset($methods[$shipping_key]) ? $methods[$shipping_key] : reset($methods);

			$payment = $this->resolvePayment($payment_key);

			// мовні файли платіжок і доставки перетирають text_title —
			// повертаємо словник чекаута перед формуванням замовлення
			$this->load->language('checkout/checkout');

			// wayforpay/confirm та інші платіжні контролери читають вибір із сесії
			$this->session->data['payment_method'] = array(
				'code'  => $payment['code'],
				'title' => $payment['title']
			);

			$this->session->data['shipping_method'] = array(
				'code'  => 'delivery.' . $shipping['code'],
				'title' => $shipping['title'],
				'cost'  => $shipping['cost'],
				'tax_class_id' => $this->config->get('shipping_delivery_tax_class_id'),
				'text'  => $this->currency->format($shipping['cost'], $this->session->data['currency'])
			);

			if ($split_name) {
				$firstname = $firstname_in;
				$lastname = $lastname_in !== '' ? $lastname_in : '-';
			} else {
				$name_parts = preg_split('/\s+/u', trim($name), 2);
				$firstname = $name_parts[0];
				$lastname = isset($name_parts[1]) && $name_parts[1] !== '' ? $name_parts[1] : '-';
			}

			// «Інший отримувач»: у доставку йдуть його ПІБ і телефон,
			// платник (контакти для звʼязку) лишається замовником
			$recipient_first = $firstname;
			$recipient_last = $lastname;
			$recipient_phone = $phone;

			if (!empty($post['other_recipient'])) {
				if (!empty($post['recipient_firstname'])) {
					$recipient_first = trim((string)$post['recipient_firstname']);
				}

				if (!empty($post['recipient_lastname'])) {
					$recipient_last = trim((string)$post['recipient_lastname']);
				}

				if (!empty($post['recipient_phone'])) {
					$recipient_phone = $this->normalizePhone($post['recipient_phone']);
				}
			}

			$address = trim($city . ($pickup !== '' ? ($city !== '' ? ', ' : '') . $pickup : ''));

			$sub_total = $this->cart->getSubTotal();
			$total = $sub_total + $shipping['cost'];

			$totals = array(
				array('code' => 'sub_total', 'title' => $this->language->get('text_subtotal'), 'value' => $sub_total, 'sort_order' => 1),
				array('code' => 'shipping', 'title' => $shipping['title'], 'value' => $shipping['cost'], 'sort_order' => 3),
				array('code' => 'total', 'title' => $this->language->get('text_total'), 'value' => $total, 'sort_order' => 9)
			);

			$products = array();

			foreach ($this->cart->getProducts() as $product) {
				$products[] = array(
					'product_id' => $product['product_id'],
					'name'       => $product['name'],
					'model'      => $product['model'],
					'option'     => $product['option'],
					'download'   => $product['download'],
					'quantity'   => $product['quantity'],
					'subtract'   => $product['subtract'],
					'price'      => $product['price'],
					'total'      => $product['total'],
					'tax'        => $this->tax->getTax($product['price'], $product['tax_class_id']),
					'reward'     => $product['reward']
				);
			}

			$comment = trim((isset($post['comment']) ? trim((string)$post['comment']) . ' ' : '')
				. (!empty($post['other_recipient']) ? sprintf($this->language->get('text_recipient_note'), trim($recipient_first . ' ' . $recipient_last), $recipient_phone) : ''));

			$order_data = array(
				'invoice_prefix'          => $this->config->get('config_invoice_prefix'),
				'store_id'                => $this->config->get('config_store_id'),
				'store_name'              => $this->config->get('config_name'),
				'store_url'               => $this->config->get('config_url'),
				'customer_id'             => $this->customer->getId(),
				'customer_group_id'       => $this->config->get('config_customer_group_id'),
				'firstname'               => $firstname,
				'lastname'                => $lastname,
				'email'                   => $email !== '' ? $email : '-',
				'telephone'               => $phone,
				'custom_field'            => array(),
				'payment_firstname'       => $firstname,
				'payment_lastname'        => $lastname,
				'payment_company'         => '',
				'payment_address_1'       => $address,
				'payment_address_2'       => '',
				'payment_city'            => $city,
				'payment_postcode'        => '',
				'payment_zone'            => '',
				'payment_zone_id'         => 0,
				'payment_country'         => 'Україна',
				'payment_country_id'      => 220,
				'payment_address_format'  => '',
				'payment_custom_field'    => array(),
				'payment_method'          => $payment['title'],
				'payment_code'            => $payment['code'],
				'shipping_firstname'      => $recipient_first,
				'shipping_lastname'       => $recipient_last,
				'shipping_company'        => '',
				'shipping_address_1'      => $address,
				'shipping_address_2'      => '',
				'shipping_city'           => $city,
				'shipping_postcode'       => '',
				'shipping_zone'           => '',
				'shipping_zone_id'        => 0,
				'shipping_country'        => 'Україна',
				'shipping_country_id'     => 220,
				'shipping_address_format' => '',
				'shipping_custom_field'   => array(),
				'shipping_method'         => $shipping['title'],
				'shipping_code'           => 'delivery.' . $shipping['code'],
				'comment'                 => $comment,
				'total'                   => $total,
				'affiliate_id'            => 0,
				'commission'              => 0,
				'marketing_id'            => 0,
				'tracking'                => '',
				'language_id'             => $this->config->get('config_language_id'),
				'currency_id'             => $this->currency->getId($this->session->data['currency']),
				'currency_code'           => $this->session->data['currency'],
				'currency_value'          => $this->currency->getValue($this->session->data['currency']),
				'ip'                      => $this->request->server['REMOTE_ADDR'],
				'forwarded_ip'            => '',
				'user_agent'              => isset($this->request->server['HTTP_USER_AGENT']) ? $this->request->server['HTTP_USER_AGENT'] : '',
				'accept_language'         => isset($this->request->server['HTTP_ACCEPT_LANGUAGE']) ? $this->request->server['HTTP_ACCEPT_LANGUAGE'] : '',
				'products'                => $products,
				'vouchers'                => array(),
				'totals'                  => $totals
			);

			// Залогінений змінив імʼя/телефон у чекауті — оновлюємо профіль
			// (email міняється лише кодом, тому його не чіпаємо).
			if ($this->customer->isLogged()) {
				// прізвище необовʼязкове: прочерк «-» у профіль не пишемо
				$profile_lastname = ($lastname === '-') ? (string)$this->customer->getLastName() : $lastname;

				if ($firstname !== $this->customer->getFirstName() || $profile_lastname !== $this->customer->getLastName() || $phone !== $this->customer->getTelephone()) {
					$this->db->query("UPDATE " . DB_PREFIX . "customer SET firstname = '" . $this->db->escape($firstname) . "', lastname = '" . $this->db->escape($profile_lastname) . "', telephone = '" . $this->db->escape($phone) . "' WHERE customer_id = '" . (int)$this->customer->getId() . "'");
				}
			}

			$order_id = $this->model_checkout_order->addOrder($order_data);

			// Телефон отримувача — окремою колонкою, щоб адмінка показала
			// його явно, а не лише в коментарі. Колонка є не в кожному
			// магазині групи, тому пишемо лише якщо вона справді існує.
			$column = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "order` LIKE 'shipping_telephone'");

			if ($column->num_rows) {
				$this->db->query("UPDATE " . DB_PREFIX . "order SET shipping_telephone = '" . $this->db->escape($recipient_phone) . "' WHERE order_id = '" . (int)$order_id . "'");
			}

			$this->session->data['order_id'] = $order_id;

			// оплата лише при отриманні — замовлення одразу отримує статус
			$this->model_checkout_order->addOrderHistory($order_id, $this->config->get('config_order_status_id'));

			$this->cart->clear();
			unset($this->session->data['coupon']);

			$json['order_id'] = (int)$order_id;
			$json['success'] = $this->url->link('checkout/success');
		}

		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE));
	}

	// Місто й відділення/поштомат — лише обрані з підказок (як на autochemicals, 2026-12-10).
	// Фронт шле ref із довідника: city_ref (місто) і warehouse_ref (відділення/поштомат),
	// тут вони звіряються з довідником перевізника (checkout/novaposhta|meest → verify).
	// Місто для Укрпошти й курʼєра — з довідника НП; відділення Укрпошти й адреса курʼєра
	// вводяться вручну (довідника нема). Збій API довідника (null) замовлення не блокує.
	// Повертає array('errors' => [поле => текст], 'city' => назва з довідника, 'address' => опис відділення).
	private function verifyDestination($carrier, $post) {
		$result = array('errors' => array(), 'city' => '', 'address' => '');

		if (!in_array($carrier, array('novaposhta', 'ukrposhta', 'meest', 'courier'), true)) {
			return $result;
		}

		$dest_type = isset($post['dest_type']) ? (string)$post['dest_type'] : '';
		$by_directory = ($dest_type !== 'courier') && in_array($carrier, array('novaposhta', 'meest'), true);
		$point_key = ($carrier == 'meest') ? 'br_ref' : 'wh_ref';

		$args = array(
			'city_ref' => isset($post['city_ref']) ? trim((string)$post['city_ref']) : '',
			'city'     => isset($post['city']) ? trim((string)$post['city']) : '',
			'type'     => in_array($dest_type, array('branch', 'postomat'), true) ? $dest_type : 'all'
		);

		if ($by_directory) {
			$args[$point_key] = isset($post['warehouse_ref']) ? trim((string)$post['warehouse_ref']) : '';
		}

		$check = $this->load->controller(($carrier == 'meest') ? 'checkout/meest/verify' : 'checkout/novaposhta/verify', $args);

		if (!is_array($check)) {
			return $result;
		}

		if (empty($check['ok'])) {
			if (isset($check['field']) && $check['field'] == 'city') {
				$result['errors']['city'] = $this->language->get('error_field_city_list');

				// відділення без обраного міста теж не обране
				if ($by_directory && $args[$point_key] === '') {
					$result['errors']['pickup'] = $this->language->get('error_field_pickup_list');
				}
			} else {
				$result['errors']['pickup'] = $this->language->get('error_field_pickup_list');
			}

			return $result;
		}

		$result['city'] = isset($check['city']) ? (string)$check['city'] : '';
		$result['address'] = isset($check['address']) ? (string)$check['address'] : '';

		return $result;
	}

	// Телефон у міжнародний формат — одне правило на всі форми магазину
	// і на спільну базу групи.
	private function normalizePhone($phone) {
		$this->load->library('group');

		return Group::normalizePhone($phone) ?: trim((string)$phone);
	}

	// Тарифи доставки з налаштувань модуля delivery; ключ — код перевізника
	// без префікса «delivery.».
	private function shippingMethods() {
		$this->load->language('extension/shipping/delivery');

		$methods = array();

		// безкоштовна доставка перекриває тарифи, коли сума кошика
		// досягла порога з налаштувань модуля shipping free
		$free_active = $this->config->get('shipping_free_status')
			&& $this->cart->getSubTotal() >= (float)$this->config->get('shipping_free_total');

		// лише Нова Пошта (відділення / поштомат); інші перевізники вимкнені
		$cost = $this->config->get('shipping_delivery_novaposhta_cost');

		$methods['novaposhta'] = array(
			'code'  => 'novaposhta',
			'title' => $this->language->get('text_novaposhta'),
			'cost'  => $free_active ? 0.0 : (float)$cost
		);

		return $methods;
	}

	// Лише оплата при отриманні (cod). Ключ із форми вже перевірений у confirm().
	private function resolvePayment($key) {
		$this->load->language('extension/payment/cod');

		return array('code' => 'cod', 'title' => $this->language->get('text_title'));
	}

	// Імʼя/прізвище: зайві пробіли геть, довжина в межах колонки
	private function cleanName($value) {
		$value = is_scalar($value) ? (string)$value : '';

		return trim(mb_substr(preg_replace('/\s+/u', ' ', strip_tags($value)), 0, 32));
	}

	// Літери (укр/рос/лат) з апострофом, дефісом і пробілом — «Мар'яна», «Анна-Марія», «Ґудзь»; від 2 літер
	private function validName($value) {
		return (bool)preg_match("/^[A-Za-zА-ЯЁІЇЄҐа-яёіїєґ][A-Za-zА-ЯЁІЇЄҐа-яёіїєґ'’ʼ`\\- ]{0,30}[A-Za-zА-ЯЁІЇЄҐа-яёіїєґ]$/u", (string)$value);
	}

	// Повний міжнародний номер після normalizePhone(): +380 і 9 цифр для України,
	// для інших країн — від 10 до 15 цифр
	private function validPhone($phone) {
		$phone = (string)$phone;

		if (!preg_match('/^\+\d{10,15}$/', $phone)) {
			return false;
		}

		return strpos($phone, '+380') === 0 ? strlen($phone) === 13 : true;
	}
}
