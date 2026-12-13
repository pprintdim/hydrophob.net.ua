<?php
/**
 * Налаштування вітального тизера — того відео, що лягає поверх головної
 * на перших відвідинах. Раніше всі ці числа були зашиті в коді кожного
 * магазину, тепер ними керує адміністратор.
 *
 * Зберігаємо звичайним oc_setting з кодом `welcome`, тому на фронті все
 * читається через $this->config->get('welcome_*').
 */
class ControllerDesignWelcome extends Controller {
	private $error = array();

	public function index() {
		$this->load->language('design/welcome');

		$this->document->setTitle($this->language->get('heading_title'));

		$this->load->model('setting/setting');

		if (($this->request->server['REQUEST_METHOD'] == 'POST') && $this->validate()) {
			$this->model_setting_setting->editSetting('welcome', $this->request->post);

			$this->session->data['success'] = $this->language->get('text_success');

			$this->response->redirect($this->url->link('design/welcome', 'user_token=' . $this->session->data['user_token'], true));
		}

		$this->getForm();
	}

	private function getForm() {
		$data['heading_title'] = $this->language->get('heading_title');
		$data['text_edit'] = $this->language->get('text_edit');
		$data['text_enabled'] = $this->language->get('text_enabled');
		$data['text_disabled'] = $this->language->get('text_disabled');
		$data['text_shows_hint'] = $this->language->get('text_shows_hint');
		$data['text_chance_hint'] = $this->language->get('text_chance_hint');
		$data['text_interval_hint'] = $this->language->get('text_interval_hint');
		$data['text_video_hint'] = $this->language->get('text_video_hint');

		$data['entry_status'] = $this->language->get('entry_status');
		$data['entry_shows'] = $this->language->get('entry_shows');
		$data['entry_chance'] = $this->language->get('entry_chance');
		$data['entry_interval'] = $this->language->get('entry_interval');
		$data['entry_video'] = $this->language->get('entry_video');
		$data['entry_video_mobile'] = $this->language->get('entry_video_mobile');
		$data['entry_poster'] = $this->language->get('entry_poster');
		$data['entry_logo'] = $this->language->get('entry_logo');

		$data['button_save'] = $this->language->get('button_save');
		$data['button_back'] = $this->language->get('button_back');

		$data['error_warning'] = isset($this->error['warning']) ? $this->error['warning'] : '';

		if (isset($this->session->data['success'])) {
			$data['success'] = $this->session->data['success'];
			unset($this->session->data['success']);
		} else {
			$data['success'] = '';
		}

		$data['breadcrumbs'] = array(
			array(
				'text' => $this->language->get('text_home'),
				'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true)
			),
			array(
				'text' => $this->language->get('heading_title'),
				'href' => $this->url->link('design/welcome', 'user_token=' . $this->session->data['user_token'], true)
			)
		);

		$data['action'] = $this->url->link('design/welcome', 'user_token=' . $this->session->data['user_token'], true);
		$data['cancel'] = $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true);

		// значення форми: свіжий POST важливіший за збережене
		foreach (array('welcome_status', 'welcome_shows', 'welcome_chance', 'welcome_interval', 'welcome_video', 'welcome_video_mobile', 'welcome_poster', 'welcome_logo') as $field) {
			if (isset($this->request->post[$field])) {
				$data[$field] = $this->request->post[$field];
			} else {
				$data[$field] = $this->config->get($field);
			}
		}

		// перший раз сторінку відкрили — показуємо ті значення, за якими
		// тизер працював досі, щоб нічого не змінилось непомітно
		if ($data['welcome_shows'] === null) {
			$data['welcome_shows'] = 4;
		}

		if ($data['welcome_chance'] === null) {
			$data['welcome_chance'] = 20;
		}

		if ($data['welcome_interval'] === null) {
			$data['welcome_interval'] = 6;
		}

		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('design/welcome', $data));
	}

	private function validate() {
		if (!$this->user->hasPermission('modify', 'design/welcome')) {
			$this->error['warning'] = $this->language->get('error_permission');
		}

		return !$this->error;
	}
}
