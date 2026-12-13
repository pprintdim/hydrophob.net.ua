<?php
/**
 * Перехід у сусідній магазин групи «як я».
 *
 * Кнопка «Відкрити в магазині» веде сюди, а не напряму на чужий домен: тут ми
 * просимо в CRM одноразову перепустку і вже з нею відправляємо покупця. Так
 * токен ніде не світиться заздалегідь — він народжується в момент кліку і
 * живе хвилину.
 */
class ControllerAccountGroupOpen extends Controller {
	public function index() {
		if (!$this->customer->isLogged()) {
			$this->session->data['redirect'] = $this->url->link('account/order', '', true);

			$this->response->redirect($this->url->link('account/login', '', true));

			return;
		}

		$site = isset($this->request->get['site']) ? (string)$this->request->get['site'] : '';
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;

		$this->load->library('group');

		$pass = $this->group->ssoLink($this->customer->getId(), $site, $order_id);

		if ($pass && !empty($pass['url'])) {
			$this->response->redirect($pass['url']);

			return;
		}

		// не вийшло (нема згоди, профілю або магазин вимкнений) — лишаємось у себе
		$this->response->redirect($this->url->link('account/order', '', true));
	}
}
