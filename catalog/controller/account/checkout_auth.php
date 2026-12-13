<?php
/**
 * Заохочення до входу/реєстрації прямо з чекауту (порт з autochemicals, 8bbe78e).
 *
 *  check      — на blur телефону/email: чи email уже належить клієнту (просимо увійти) або чи це 3-тє+ замовлення
 *               гостя (пропонуємо створити кабінет). Відповідь без персональних даних, пошта з минулих замовлень —
 *               лише замаскована; ліміти запитів, при перевищенні — нейтральне {"action":"none"}.
 *  sendCode   — код на пошту (введену або знайдену в замовленнях — тоді адресу знає лише сервер).
 *  verifyCode — перевірка коду: вхід або створення кабінету; якщо в замовленнях розходяться ім'я/прізвище/телефон —
 *               повертає варіанти (лише після підтвердження пошти) і чекає finish.
 *  finish     — вибрані варіанти → кабінет, адреса з останнього замовлення, гостьові замовлення — в історію.
 *
 * Прив'язуються лише замовлення з підтвердженою поштою або з цим телефоном без іншої пошти.
 * Код, пошта й модалка — ті самі, що в попапі входу магазину (common/user_popup): строк дії коду 10 хв,
 * повторна відправка — через хвилину, 5 спроб на код, лист штатним Mail (config_mail_engine).
 */
class ControllerAccountCheckoutAuth extends Controller {
	const MIN_GUEST_ORDERS = 2; // пропозиція — на третьому оформленні
	const CHOICE_TTL = 900;     // скільки чекаємо вибору варіантів після коду, с
	const OTP_TTL = 600;        // строк дії коду, с — як у common/user_popup
	const OTP_RESEND = 55;      // пауза між відправками, с (у модалці — таймер 60 с)
	const OTP_HOUR = 4;         // кодів на годину (пошта / IP)
	const OTP_DAY = 30;         // кодів на добу (пошта / IP)

	public function check() {
		$json = array('action' => 'none');

		if (!$this->allowed() || $this->customer->isLogged() || !$this->cart->hasProducts()) {
			return $this->out($json);
		}

		if (!$this->hit('co_auth_check|ip|' . $this->ip(), 30, 3600) || !$this->hit('co_auth_check|sess|' . $this->session->getId(), 10, 60)) {
			return $this->out($json);
		}

		$email = $this->normEmail($this->request->post['email'] ?? '');
		$phone = $this->phoneKey($this->request->post['telephone'] ?? '');

		$this->load->model('account/customer');

		// 1. введена пошта — вже клієнт: просимо увійти
		if ($email && ($customer = $this->model_account_customer->getCustomerByEmail($email)) && $customer['status']) {
			$this->session->data['co_auth'] = array('email' => $email, 'phone' => $phone, 'mode' => 'login', 'current' => array(), 'time' => time());

			return $this->out(array('action' => 'login', 'source' => 'typed'));
		}

		if (!$email && !$phone) {
			return $this->out($json);
		}

		$orders = $this->guestOrders($email, $phone);

		if (count($orders) < self::MIN_GUEST_ORDERS) {
			return $this->out($json);
		}

		// пошта для коду: введена зараз, інакше — найсвіжіша з цих замовлень
		$found = '';

		if (!$email) {
			foreach ($orders as $order) {
				if (($e = $this->normEmail($order['email'])) !== '') {
					$found = $e;
					break;
				}
			}
		}

		$target = $email ?: $found;
		$mode = 'create';

		// пошта з замовлень уже має кабінет — це вхід, а не реєстрація
		if ($target && ($customer = $this->model_account_customer->getCustomerByEmail($target)) && $customer['status']) {
			$mode = 'login';
		}

		$this->session->data['co_auth'] = array(
			'email'   => $target,
			'phone'   => $phone,
			'mode'    => $mode,
			'current' => array(
				'firstname' => $this->clean($this->request->post['firstname'] ?? ''),
				'lastname'  => $this->clean($this->request->post['lastname'] ?? ''),
				'telephone' => $this->clean($this->request->post['telephone'] ?? ''),
			),
			'time'    => time(),
		);

		return $this->out(array(
			'action'       => $mode === 'login' ? 'login' : 'suggest',
			'source'       => $email ? 'typed' : ($found ? 'orders' : 'none'),
			'has_email'    => $target !== '',
			'masked_email' => $found ? $this->mask($found) : '',
		));
	}

	public function sendCode() {
		$this->load->language('common/user_popup');
		$this->load->language('account/checkout_auth');

		if (!$this->allowed()) {
			return $this->out(array('error' => $this->language->get('co_cauth_rejected')));
		}

		$ctx = $this->session->data['co_auth'] ?? null;

		if ($this->customer->isLogged()) {
			return $this->out(array('error' => $this->language->get('co_cauth_logged_already')));
		}

		if (!$ctx || time() - (int)$ctx['time'] > 3600) {
			return $this->out(array('error' => $this->language->get('co_cauth_expired')));
		}

		// «вказати іншу пошту» — тоді код на введену адресу; знайдену в замовленнях фронт не знає й не передає
		$email = $this->normEmail($this->request->post['email'] ?? '');

		if (!empty($this->request->post['email']) && !$email) {
			return $this->out(array('error' => $this->language->get('error_email')));
		}

		if ($email && $email !== $ctx['email']) {
			$this->load->model('account/customer');
			$customer = $this->model_account_customer->getCustomerByEmail($email);
			$ctx['email'] = $email;
			$ctx['mode'] = ($customer && $customer['status']) ? 'login' : 'create';
			$this->session->data['co_auth'] = $ctx;
		}

		if (!$ctx['email']) {
			return $this->out(array('error' => $this->language->get('error_email')));
		}

		$otp = $this->session->data['co_otp'] ?? null;

		if ($otp && $otp['email'] === $ctx['email'] && ($wait = self::OTP_RESEND - (time() - (int)$otp['sent'])) > 0) {
			return $this->out(array('error' => sprintf($this->language->get('co_cauth_code_wait'), $wait), 'resend' => $wait));
		}

		// ліміт кодів: окремо на пошту й на IP — 4 на годину, 30 на добу
		foreach (array('ip:' . $this->ip(), 'mail:' . $ctx['email']) as $subject) {
			if (!$this->hit('co_otp|h|' . $subject, self::OTP_HOUR, 3600) || !$this->hit('co_otp|d|' . $subject, self::OTP_DAY, 86400)) {
				return $this->out(array('error' => $this->language->get('co_cauth_limit')));
			}
		}

		$code = (string)random_int(100000, 999999);

		$this->session->data['co_otp'] = array(
			'email'    => $ctx['email'],
			'code'     => $code,
			'expires'  => time() + self::OTP_TTL,
			'attempts' => 0,
			'sent'     => time(),
		);

		if (!$this->mailCode($ctx['email'], $code)) {
			unset($this->session->data['co_otp']);

			return $this->out(array('error' => $this->language->get('co_cauth_send_failed')));
		}

		return $this->out(array(
			'success' => true,
			'ttl'     => self::OTP_TTL,
			'resend'  => self::OTP_RESEND,
			'email'   => $email ? $ctx['email'] : $this->mask($ctx['email']),
		));
	}

	public function verifyCode() {
		$this->load->language('common/user_popup');
		$this->load->language('account/checkout_auth');

		if (!$this->allowed()) {
			return $this->out(array('error' => $this->language->get('co_cauth_rejected')));
		}

		$code = trim((string)($this->request->post['code'] ?? ''));
		$otp = $this->session->data['co_otp'] ?? null;
		$ctx = $this->session->data['co_auth'] ?? null;

		// перебір кодів: 15 спроб на IP за 15 хв і 10 на пошту за годину
		if (!$this->hit('co_otp_verify|ip|' . $this->ip(), 15, 900) || !$this->hit('co_otp_verify|mail|' . ($otp['email'] ?? ''), 10, 3600)) {
			return $this->out(array('error' => $this->language->get('co_cauth_limit')));
		}

		if (!$otp || !$ctx || $otp['email'] !== $ctx['email']) {
			return $this->out(array('error' => $this->language->get('error_code_expired')));
		}

		if (time() > (int)$otp['expires']) {
			unset($this->session->data['co_otp']);

			return $this->out(array('error' => $this->language->get('error_code_expired')));
		}

		if ((int)$otp['attempts'] >= 5) {
			unset($this->session->data['co_otp']);

			return $this->out(array('error' => $this->language->get('error_code_attempts')));
		}

		if (!hash_equals((string)$otp['code'], $code)) {
			$this->session->data['co_otp']['attempts']++;

			return $this->out(array('error' => $this->language->get('error_code_wrong')));
		}

		unset($this->session->data['co_otp']);

		$email = $otp['email'];

		$this->load->model('account/customer');
		$customer = $this->model_account_customer->getCustomerByEmail($email);

		// уже клієнт — просто вхід; його гостьові замовлення з цією поштою — в історію
		if ($customer) {
			$orders = $this->guestOrders($email, '');

			return $this->out($this->login($email, $orders, $this->language->get('co_cauth_logged')));
		}

		// новий кабінет: замовлення з цією поштою або з цим телефоном без іншої пошти
		$orders = $this->ownOrders($email, $ctx['phone'] ?? '');
		$options = $this->options($orders, $ctx['current'] ?? array());

		$this->session->data['co_verified'] = array(
			'email'   => $email,
			'until'   => time() + self::CHOICE_TTL,
			'orders'  => array_column($orders, 'order_id'),
			'options' => $options,
		);

		$choose = array_filter($options, function ($values) { return count($values) > 1; });

		if ($choose) {
			return $this->out(array(
				'choose' => $choose,
				'labels' => array(
					'firstname' => $this->language->get('co_cauth_f_firstname'),
					'lastname'  => $this->language->get('co_cauth_f_lastname'),
					'telephone' => $this->language->get('co_cauth_f_telephone'),
				),
				'title'  => $this->language->get('co_cauth_choose_title'),
				'text'   => $this->language->get('co_cauth_choose_text'),
				'button' => $this->language->get('co_cauth_choose_btn'),
			));
		}

		return $this->out($this->create(array()));
	}

	public function finish() {
		$this->load->language('common/user_popup');
		$this->load->language('account/checkout_auth');

		if (!$this->allowed()) {
			return $this->out(array('error' => $this->language->get('co_cauth_rejected')));
		}

		$choice = $this->request->post['choice'] ?? array();

		return $this->out($this->create(is_array($choice) ? $choice : array()));
	}

	// --- службове -------------------------------------------------------------------------------------------

	private function create(array $choice) {
		$verified = $this->session->data['co_verified'] ?? null;

		if (!$verified || time() > (int)$verified['until']) {
			unset($this->session->data['co_verified']);

			return array('error' => $this->language->get('co_cauth_expired'));
		}

		$data = array();

		foreach (array('firstname', 'lastname', 'telephone') as $field) {
			$values = $verified['options'][$field] ?? array();
			$picked = isset($choice[$field]) && is_scalar($choice[$field]) ? (string)$choice[$field] : '';
			// приймаємо лише один із запропонованих варіантів
			$data[$field] = in_array($picked, $values, true) ? $picked : ($values[0] ?? '');
		}

		// телефон — одним правилом магазину (+380…)
		if ($data['telephone'] !== '') {
			$this->load->library('group');
			$data['telephone'] = Group::normalizePhone($data['telephone']) ?: $data['telephone'];
		}

		$email = $verified['email'];

		$this->load->model('account/customer');

		if (!$this->model_account_customer->getTotalCustomersByEmail($email)) {
			$this->model_account_customer->addCustomer(array(
				'customer_group_id' => (int)$this->config->get('config_customer_group_id'),
				'firstname'         => $data['firstname'] !== '' ? $data['firstname'] : $this->language->get('co_cauth_default_name'),
				'lastname'          => $data['lastname'] !== '-' ? $data['lastname'] : '',
				'email'             => $email,
				'telephone'         => $data['telephone'],
				'password'          => token(20),
				'newsletter'        => 0,
				'custom_field'      => array(),
			));
		}

		unset($this->session->data['co_verified']);

		$orders = array();

		if ($verified['orders']) {
			$orders = $this->db->query("SELECT order_id, shipping_firstname, shipping_lastname, shipping_address_1, shipping_city, shipping_postcode, shipping_country_id, shipping_zone_id FROM `" . DB_PREFIX . "order` WHERE customer_id = '0' AND order_id IN (" . implode(',', array_map('intval', $verified['orders'])) . ") ORDER BY date_added DESC")->rows;
		}

		return $this->login($email, $orders, $this->language->get('co_cauth_created'), $data);
	}

	private function login($email, array $orders, $message, array $data = array()) {
		unset($this->session->data['guest'], $this->session->data['co_auth']);

		if (!$this->customer->login($email, '', true)) {
			return array('error' => $this->language->get('co_cauth_login_failed'));
		}

		$customer_id = (int)$this->customer->getId();

		if ($orders) {
			$this->db->query("UPDATE `" . DB_PREFIX . "order` SET customer_id = '" . $customer_id . "', customer_group_id = '" . (int)$this->customer->getGroupId() . "' WHERE customer_id = '0' AND order_id IN (" . implode(',', array_map(function ($o) { return (int)$o['order_id']; }, $orders)) . ")");
		}

		// адреса доставки з останнього замовлення — щоб чекаут підставив її (якщо в кабінеті адреси ще нема)
		$last = $orders[0] ?? null;

		if (!$this->customer->getAddressId() && $last && trim((string)($last['shipping_address_1'] ?? '')) !== '') {
			$this->load->model('account/address');
			$this->model_account_address->addAddress($customer_id, array(
				'firstname'    => isset($data['firstname']) && $data['firstname'] !== '' ? $data['firstname'] : $last['shipping_firstname'],
				'lastname'     => isset($data['lastname']) && $data['lastname'] !== '' ? $data['lastname'] : $last['shipping_lastname'],
				'company'      => '',
				'address_1'    => $last['shipping_address_1'],
				'address_2'    => '',
				'postcode'     => (string)$last['shipping_postcode'],
				'city'         => $last['shipping_city'],
				'zone_id'      => (int)$last['shipping_zone_id'],
				'country_id'   => (int)$last['shipping_country_id'],
				'custom_field' => array(),
				'default'      => true,
			));
		}

		// Привʼязка до єдиного профілю групи — так само, як після коду в попапі
		// входу (згода — текст під полем коду в тій самій модалці).
		$this->load->library('group');

		if ($this->group->enabled()) {
			$this->group->link($customer_id, array(
				'email'     => $this->customer->getEmail(),
				'telephone' => $this->customer->getTelephone(),
				'firstname' => $this->customer->getFirstName(),
				'lastname'  => $this->customer->getLastName()
			), true);
		}

		return array('success' => $message, 'linked' => count($orders));
	}

	/** Гостьові замовлення (дійсні статуси) за поштою та/або телефоном, найсвіжіші першими. */
	private function guestOrders($email, $phone) {
		$where = array();

		if ($email) {
			$where[] = "LOWER(TRIM(email)) = '" . $this->db->escape($email) . "'";
		}

		if ($phone) {
			// телефон у замовленнях записаний по-різному (+380…, 0…, з пробілами) — грубий відбір LIKE, точний — у PHP
			$where[] = "telephone LIKE '%" . $this->db->escape(implode('%', str_split($phone))) . "'";
		}

		if (!$where) {
			return array();
		}

		$statuses = array_map('intval', array_merge((array)$this->config->get('config_processing_status'), (array)$this->config->get('config_complete_status')));
		$statuses = array_filter($statuses);

		if (!$statuses) {
			return array();
		}

		$rows = $this->db->query("SELECT order_id, firstname, lastname, email, telephone, shipping_firstname, shipping_lastname, shipping_address_1, shipping_city, shipping_postcode, shipping_country_id, shipping_zone_id FROM `" . DB_PREFIX . "order` WHERE customer_id = '0' AND store_id = '" . (int)$this->config->get('config_store_id') . "' AND order_status_id IN (" . implode(',', $statuses) . ") AND (" . implode(' OR ', $where) . ") ORDER BY date_added DESC LIMIT 200")->rows;

		return array_values(array_filter($rows, function ($row) use ($email, $phone) {
			return ($email && $this->normEmail($row['email']) === $email) || ($phone && $this->phoneKey($row['telephone']) === $phone);
		}));
	}

	/** Замовлення, які можна віддати новому кабінету: та сама пошта або цей телефон без іншої пошти. */
	private function ownOrders($email, $phone) {
		return array_values(array_filter($this->guestOrders($email, $phone), function ($row) use ($email) {
			$e = $this->normEmail($row['email']);

			return $e === '' || $e === $email;
		}));
	}

	/** Унікальні варіанти полів: спершу те, що введено зараз у чекауті, далі — з замовлень від найсвіжішого. */
	private function options(array $orders, array $current) {
		$options = array();

		foreach (array('firstname', 'lastname', 'telephone') as $field) {
			$seen = array();
			$list = array();
			$values = array_merge(array($current[$field] ?? ''), array_column($orders, $field));

			foreach ($values as $value) {
				$value = $this->clean($value);
				$key = $field === 'telephone' ? $this->phoneKey($value) : mb_strtolower($value);

				// прочерк «-» — це «прізвище не вказано», а не варіант
				if ($value === '' || $value === '-' || $key === '' || isset($seen[$key])) {
					continue;
				}

				$seen[$key] = true;
				$list[] = $value;
			}

			$options[$field] = array_slice($list, 0, 4);
		}

		return $options;
	}

	// лист із кодом — так само, як у попапі входу (common/user_popup): штатний Mail, відправник config_email
	private function mailCode($email, $code) {
		try {
			$mail = new Mail($this->config->get('config_mail_engine'));
			$mail->parameter = $this->config->get('config_mail_parameter');
			$mail->smtp_hostname = $this->config->get('config_mail_smtp_hostname');
			$mail->smtp_username = $this->config->get('config_mail_smtp_username');
			$mail->smtp_password = html_entity_decode((string)$this->config->get('config_mail_smtp_password'), ENT_QUOTES, 'UTF-8');
			$mail->smtp_port = $this->config->get('config_mail_smtp_port');
			$mail->smtp_timeout = $this->config->get('config_mail_smtp_timeout');

			$mail->setTo($email);
			$mail->setFrom($this->config->get('config_email'));
			$mail->setSender(html_entity_decode((string)$this->config->get('config_name'), ENT_QUOTES, 'UTF-8'));
			$mail->setSubject(html_entity_decode(sprintf($this->language->get('text_mail_subject'), $code), ENT_QUOTES, 'UTF-8'));
			$mail->setText(sprintf($this->language->get('text_mail_body'), $code));
			$mail->send();
		} catch (\Throwable $e) {
			return false;
		}

		return true;
	}

	/**
	 * Лише POST зі своєї сторінки: браузер підписує запит заголовком Sec-Fetch-Site —
	 * запити з чужих сайтів (cross-site) відхиляємо; старі браузери без заголовка пропускаємо.
	 */
	private function allowed() {
		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
			return false;
		}

		$site = strtolower((string)($this->request->server['HTTP_SEC_FETCH_SITE'] ?? ''));

		return $site === '' || $site === 'same-origin' || $site === 'none';
	}

	// IP для лімітів; IPv6 — за підмережею /64
	private function ip() {
		$ip = (string)($this->request->server['REMOTE_ADDR'] ?? '0.0.0.0');

		if (strpos($ip, ':') !== false && ($bin = @inet_pton($ip)) !== false && strlen($bin) === 16) {
			return bin2hex(substr($bin, 0, 8)) . '::/64';
		}

		return $ip;
	}

	/**
	 * Лічильник «N спроб за T секунд» у DIR_CACHE (переживає зміну сесії/кукі, тому
	 * перебір коду новими сесіями не працює). true — у межах ліміту.
	 */
	private function hit($key, $max, $seconds) {
		$dir = DIR_CACHE . 'checkout_auth/';

		if (!is_dir($dir)) {
			@mkdir($dir, 0770, true);
		}

		$handle = @fopen($dir . hash('sha256', mb_strtolower($key)) . '.json', 'c+');

		if (!$handle) {
			return true; // не можемо рахувати — не блокуємо покупця
		}

		flock($handle, LOCK_EX);

		$now = time();
		$data = json_decode((string)stream_get_contents($handle), true);

		if (!is_array($data) || (int)($data['until'] ?? 0) <= $now) {
			$data = array('count' => 0, 'until' => $now + $seconds);
		}

		$data['count']++;

		ftruncate($handle, 0);
		rewind($handle);
		fwrite($handle, json_encode($data));
		fflush($handle);
		flock($handle, LOCK_UN);
		fclose($handle);

		// зрідка прибираємо прострочені лічильники
		if (mt_rand(1, 200) === 1) {
			foreach ((array)glob($dir . '*.json') as $file) {
				if (is_file($file) && filemtime($file) < $now - 86400) {
					@unlink($file);
				}
			}
		}

		return $data['count'] <= $max;
	}

	private function normEmail($value) {
		$value = mb_strtolower(trim(is_scalar($value) ? (string)$value : ''));

		return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : '';
	}

	/** Останні 9 цифр номера — так +380 67…, 067… і 38067… збігаються. */
	private function phoneKey($value) {
		$digits = preg_replace('/\D+/', '', is_scalar($value) ? (string)$value : '');

		return strlen($digits) >= 9 ? substr($digits, -9) : '';
	}

	private function clean($value) {
		return trim(mb_substr(preg_replace('/\s+/u', ' ', strip_tags(is_scalar($value) ? (string)$value : '')), 0, 64));
	}

	/** o***@gmail.com */
	private function mask($email) {
		list($local, $domain) = explode('@', $email, 2) + array('', '');

		return mb_substr($local, 0, 1) . '***@' . $domain;
	}

	private function out(array $json) {
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE));
	}
}
