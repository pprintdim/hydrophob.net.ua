<?php
// Hero-відеослайдер головної: слайди з репітера модуля (Design->Layouts).
class ControllerExtensionModuleHpHero extends Controller {
	public function index($setting) {
		$this->load->language('extension/module/hp_hero');

		$data['text_sound_on'] = $this->language->get('text_sound_on');
		$data['text_sound_off'] = $this->language->get('text_sound_off');
		$data['text_slide'] = $this->language->get('text_slide');

		$language_id = (int)$this->config->get('config_language_id');

		$video_dir = 'catalog/view/theme/default/vid/';

		$this->load->model('tool/poster');

		$data['slides'] = array();

		if (!empty($setting['slides']) && is_array($setting['slides'])) {
			foreach ($setting['slides'] as $slide) {
				$title = isset($slide[$language_id]['title']) ? trim($slide[$language_id]['title']) : '';
				// відео або з медіатеки (шлях із текою), або з теки теми
				$video = isset($slide['video']) ? trim(html_entity_decode($slide['video'], ENT_QUOTES, 'UTF-8')) : '';

				if ($title === '' || $video === '') {
					continue;
				}

				$src = (strpos($video, '/') !== false && is_file(DIR_IMAGE . $video)) ? 'image/' . $video : $video_dir . basename($video);

				// постер: ручний з поля слайда → кадр із самого ролика на заданій
				// секунді (ріже адмінка при збереженні, або фонова черга)
				$poster = '';
				$manual = isset($slide['poster_image']) ? trim(html_entity_decode($slide['poster_image'], ENT_QUOTES, 'UTF-8')) : '';

				if ($manual !== '') {
					// медіатека дає шлях відносно image/, тека теми — від кореня
					if (strpos($manual, 'image/') !== 0 && is_file(DIR_IMAGE . $manual)) {
						$manual = 'image/' . $manual;
					}

					if (is_file(DIR_APPLICATION . '../' . $manual)) {
						$poster = $this->model_tool_poster->fit($manual, 1280);
					}
				}

				if ($poster === '') {
					$poster = $this->model_tool_poster->thumb($src, isset($slide['second']) ? $slide['second'] : 1, 1280);
				}

				$data['slides'][] = array(
					'h'        => (isset($slide['h']) && $slide['h'] == 'h1') ? 'h1' : 'h2',
					'title'    => $title,
					'descr'    => isset($slide[$language_id]['descr']) ? $slide[$language_id]['descr'] : '',
					'note'     => isset($slide[$language_id]['note']) ? $slide[$language_id]['note'] : '',
					'btn_text' => isset($slide[$language_id]['btn_text']) ? $slide[$language_id]['btn_text'] : '',
					'btn_href' => isset($slide['btn_href']) ? $slide['btn_href'] : '',
					'video'    => $src,
					'poster'   => $poster
				);
			}
		}

		if (!$data['slides']) {
			return '';
		}

		// schema.org VideoObject на кожен ролик: пошуковики бачать hero як відео,
		// а не як фон. thumbnailUrl обовʼязковий — слайди без постера пропускаємо.
		$store = $this->config->get('config_url') ?: HTTP_SERVER;

		$data['schema'] = array();

		foreach ($data['slides'] as $slide) {
			if (!$slide['poster']) {
				continue;
			}

			$description = trim(strip_tags(html_entity_decode($slide['descr'], ENT_QUOTES, 'UTF-8')));

			if ($description === '') {
				$description = trim(strip_tags(html_entity_decode($slide['note'], ENT_QUOTES, 'UTF-8')));
			}

			if ($description === '') {
				$description = sprintf($this->language->get('text_video_description'), $slide['title']);
			}

			$file = DIR_APPLICATION . '../' . $slide['video'];

			$data['schema'][] = array(
				'@context'     => 'https://schema.org',
				'@type'        => 'VideoObject',
				'name'         => html_entity_decode($slide['title'], ENT_QUOTES, 'UTF-8'),
				'description'  => $description,
				'thumbnailUrl' => $store . $slide['poster'],
				'contentUrl'   => $store . $slide['video'],
				'uploadDate'   => date('c', is_file($file) ? filemtime($file) : time())
			);
		}

		return $this->load->view('extension/module/hp_hero', $data);
	}
}
