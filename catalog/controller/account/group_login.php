<?php
/**
 * Вхід за одноразовою перепусткою з іншого магазину групи.
 *
 * Покупець у своєму кабінеті бачить замовлення з сусіднього магазину і тисне
 * «Відкрити в магазині». Той магазин просить у CRM перепустку, а сюди людина
 * приходить із токеном у посиланні. Ми гасимо токен (він одноразовий і живе
 * хвилину), логінимо покупця і ведемо одразу на його замовлення.
 *
 * Чому це безпечно:
 *  • токен видає CRM, а не магазин-ініціатор: він не може попросити перепустку
 *    «за когось» — CRM сама звіряє профіль, згоду і власника замовлення;
 *  • у базі CRM лежить лише хеш токена, сам токен існує тільки в посиланні;
 *  • погасити перепустку може лише цільовий магазин своїм токеном магазину;
 *  • токен одноразовий, з коротким терміном, і привʼязаний до цього магазину.
 */
class ControllerAccountGroupLogin extends Controller {
	public function index() {
		$this->load->language('account/login');

		$token = isset($this->request->get['token']) ? (string)$this->request->get['token'] : '';

		$this->load->library('group');

		$pass = $this->group->ssoConsume($token);

		if (!$pass || empty($pass['customer_id'])) {
			// протухла або вже використана — просто ведемо на звичайний вхід
			$this->session->data['error'] = $this->language->get('error_login');

			$this->response->redirect($this->url->link('account/login', '', true));

			return;
		}

		$this->load->model('account/customer');

		$customer_info = $this->model_account_customer->getCustomer($pass['customer_id']);

		if (!$customer_info || empty($customer_info['status'])) {
			$this->response->redirect($this->url->link('account/login', '', true));

			return;
		}

		// Логін без пароля: у групі паролів нема взагалі, вхід скрізь по коду.
		// Саджаємо покупця в сесію тим самим шляхом, що й OTP-вхід — через
		// override-режим стокового login().
		$this->customer->login($customer_info['email'], '', true);

		if (method_exists($this->model_account_customer, 'addLogin')) {
			$this->model_account_customer->addLogin($customer_info['customer_id'], $this->request->server['REMOTE_ADDR']);
		}

		// Кошик і обране були привʼязані до гостя — переносимо на акаунт
		unset($this->session->data['guest']);

		if (!empty($pass['order_id'])) {
			// окремої сторінки замовлення в кабінеті немає — картки
			// розкриваються просто в списку, тому ведемо по якорю
			$this->response->redirect($this->url->link('account/order', '', true) . '#order-' . (int)$pass['order_id']);

			return;
		}

		$this->response->redirect($this->url->link('account/order', '', true));
	}
}
