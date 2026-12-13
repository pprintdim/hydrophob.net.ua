<?php
// Hero-відеослайдер головної: репітер слайдів, підвʼязка через Design->Layouts.
class ControllerExtensionModuleHpHero extends Controller {
	private $error = array();

	public function index() {
		$this->load->language('extension/module/hp_hero');

		$this->document->setTitle($this->language->get('heading_title'));

		$this->load->model('setting/module');

		if (($this->request->server['REQUEST_METHOD'] == 'POST') && $this->validate()) {
			if (!isset($this->request->get['module_id'])) {
				$this->model_setting_module->addModule('hp_hero', $this->request->post);
			} else {
				$this->model_setting_module->editModule($this->request->get['module_id'], $this->request->post);
			}

			// постери роликів ріжемо одразу, щоб вітрина з першого показу
			// віддала кадр, а не порожній прямокутник
			if (!empty($this->request->post['slides']) && is_array($this->request->post['slides'])) {
				foreach ($this->request->post['slides'] as $slide) {
					if (is_array($slide)) {
						$this->slidePoster($slide, true);
					}
				}
			}

			$this->session->data['success'] = $this->language->get('text_success');

			$this->response->redirect($this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true));
		}

		$data['error_warning'] = isset($this->error['warning']) ? $this->error['warning'] : '';
		$data['error_name'] = isset($this->error['name']) ? $this->error['name'] : '';

		$data['breadcrumbs'] = array();

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true)
		);

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true)
		);

		if (!isset($this->request->get['module_id'])) {
			$data['action'] = $this->url->link('extension/module/hp_hero', 'user_token=' . $this->session->data['user_token'], true);
		} else {
			$data['action'] = $this->url->link('extension/module/hp_hero', 'user_token=' . $this->session->data['user_token'] . '&module_id=' . $this->request->get['module_id'], true);
		}

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('heading_title'),
			'href' => $data['action']
		);

		$data['cancel'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true);

		if (isset($this->request->get['module_id']) && ($this->request->server['REQUEST_METHOD'] != 'POST')) {
			$module_info = $this->model_setting_module->getModule($this->request->get['module_id']);
		}

		$data['name'] = $this->value('name', isset($module_info) ? $module_info : array(), '');
		$data['status'] = $this->value('status', isset($module_info) ? $module_info : array(), 0);
		$data['slides'] = $this->value('slides', isset($module_info) ? $module_info : array(), array());

		// прев'ю постера кожного слайда — те, що реально покаже вітрина
		$data['slide_previews'] = array();

		if (is_array($data['slides'])) {
			foreach ($data['slides'] as $index => $slide) {
				$data['slide_previews'][$index] = is_array($slide) ? $this->previewUrl($this->slidePoster($slide, false)) : '';
			}
		}

		$this->load->model('localisation/language');
		$this->load->model('tool/image');

		$data['languages'] = $this->model_localisation_language->getLanguages();

		$data['placeholder'] = $this->model_tool_image->resize('no_image.png', 84, 84);

		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/module/hp_hero', $data));
	}

	// Спершу значення з POST (невдале збереження), потім збережене, потім дефолт.
	private function value($key, $module_info, $default) {
		if (isset($this->request->post[$key])) {
			return $this->request->post[$key];
		}

		if (isset($module_info[$key])) {
			return $module_info[$key];
		}

		return $default;
	}

	/**
	 * Постер слайда так само, як його обирає вітрина
	 * (catalog/controller/extension/module/hp_hero.php): ручний → кадр із
	 * ролика. $make = true — ріже кадр, якщо його ще нема.
	 */
	private function slidePoster($slide, $make) {
		$video = isset($slide['video']) ? trim(html_entity_decode((string)$slide['video'], ENT_QUOTES, 'UTF-8')) : '';

		if ($video === '') {
			return '';
		}

		$manual = isset($slide['poster_image']) ? trim(html_entity_decode((string)$slide['poster_image'], ENT_QUOTES, 'UTF-8')) : '';

		if ($manual !== '') {
			if (strpos($manual, 'image/') !== 0 && is_file(DIR_IMAGE . $manual)) {
				$manual = 'image/' . $manual;
			}

			if (is_file(DIR_CATALOG . '../' . $manual)) {
				return $manual;
			}
		}

		// відео або з медіатеки (шлях із текою), або з теки теми
		$src = (strpos($video, '/') !== false && is_file(DIR_IMAGE . $video)) ? 'image/' . $video : 'catalog/view/theme/default/vid/' . basename($video);
		$second = isset($slide['second']) ? $slide['second'] : 1;

		return $make ? $this->posterTool()->make($src, $second) : $this->posterTool()->find($src, $second);
	}

	private function previewUrl($path) {
		if ($path === '') {
			return '';
		}

		$base = defined('HTTPS_CATALOG') ? HTTPS_CATALOG : HTTP_CATALOG;

		return $base . ltrim($path, '/');
	}

	private function posterTool() {
		static $tool = null;

		if ($tool === null) {
			require_once(DIR_SYSTEM . 'library/videoposter.php');

			$tool = new VideoPoster(DIR_CATALOG . '../', DIR_IMAGE);
		}

		return $tool;
	}

	// language_id української — дефолтної мови, її поля обов'язкові
	private function ukLanguageId() {
		$this->load->model('localisation/language');

		foreach ($this->model_localisation_language->getLanguages() as $language) {
			if ($language['code'] == 'uk-ua') {
				return (int)$language['language_id'];
			}
		}

		return 0;
	}

	protected function validate() {
		if (!$this->user->hasPermission('modify', 'extension/module/hp_hero')) {
			$this->error['warning'] = $this->language->get('error_permission');
		}

		if ((utf8_strlen($this->request->post['name']) < 3) || (utf8_strlen($this->request->post['name']) > 64)) {
			$this->error['name'] = $this->language->get('error_name');
		}

		$uk = $this->ukLanguageId();

		if ($uk && !empty($this->request->post['slides'])) {
			foreach ($this->request->post['slides'] as $slide) {
				if (empty($slide[$uk]['title'])) {
					$this->error['warning'] = $this->language->get('error_slide_title');

					break;
				}
			}
		}

		return !$this->error;
	}
}
