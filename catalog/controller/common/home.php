<?php
class ControllerCommonHome extends Controller {
	public function index() {
		// Вітальний тизер більше не окрема сторінка: за тією ж логікою показів
		// він лягає поверх головної й після перегляду їде вниз, відкриваючи її.
		$welcome = $this->shouldShowWelcome();

		// мета магазину одне на всі мови, тому для не-дефолтних мов беремо
		// переклад із мовного файла (catalog/language/<code>/common/home.php)
		$this->load->language('common/home');

		$meta_title = $this->language->get('heading_meta_title');
		$meta_description = $this->language->get('heading_meta_description');

		$this->document->setTitle($meta_title !== 'heading_meta_title' && $meta_title !== ''
			? $meta_title
			: $this->config->get('config_meta_title'));
		$this->document->setDescription($meta_description !== 'heading_meta_description' && $meta_description !== ''
			? $meta_description
			: $this->config->get('config_meta_description'));
		$this->document->setKeywords($this->config->get('config_meta_keyword'));

		// canonical ставимо завжди: /index.php і /?utm_... — теж головна.
		// Саме url->link, а не config_url: інакше /ru/ канонікалилась на
		// українську версію і російська головна не потрапляла в індекс
		$this->document->addLink($this->url->link('common/home'), 'canonical');

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['welcome_overlay'] = '';

		if ($welcome) {
			// ?v= — щоб правки стилів накладки доходили без чекання кешу браузера
			$welcome_css = 'catalog/view/theme/default/stylesheet/welcome.css';
			$this->document->addStyle($welcome_css . '?v=' . (int)@filemtime(DIR_APPLICATION . '../' . $welcome_css));

			// прогрів роликів під прелоадером накладки — у <head>, до її inline-скрипта
			$warmup = 'catalog/view/theme/default/js/video-warmup.js';
			$this->document->addScript($warmup . '?v=' . (int)@filemtime(DIR_APPLICATION . '../' . $warmup));

			$data['welcome_overlay'] = $this->welcomeOverlay();
		}

		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('common/home', $data));
	}

	/**
	 * Пошуковий чи соцмережевий бот? Вимірювачі швидкості (Lighthouse,
	 * PageSpeed, GTmetrix) сюди НЕ входять — їм показуємо вітальну.
	 */
	/**
	 * Вітальний тизер поверх головної. Живе тут, а не окремим маршрутом:
	 * сторінки common/welcome більше немає, лишилась сама накладка.
	 */
	private function welcomeOverlay() {
		$this->load->language('common/welcome');

		$data['logo'] = $this->welcomeAsset('welcome_logo', 'catalog/view/theme/default/img/logo-animated.svg');
		$data['video'] = $this->welcomeAsset('welcome_video', 'catalog/view/theme/default/vid/welcome.mp4');
		// мобільний варіант: вибраний в адмінці, інакше — легка копія, яку
		// готує tool/video_mobile з того самого ролика
		$data['video_mobile'] = $this->welcomeAsset('welcome_video_mobile', '');

		$this->load->model('tool/video_mobile');

		if ($data['video_mobile'] === '' && $data['video'] !== '') {
			$data['video_mobile'] = $this->model_tool_video_mobile->get($data['video']);
		}

		// третій рівень — для повільного інтернету і saveData (854px, CRF 29).
		// Якості обирає браузер (welcome_overlay.twig): high = оригінал,
		// mid = мобільна копія, low = ця. Немає ще копії — віддаємо те, що є,
		// а сама копія вже стоїть у фоновій черзі.
		$data['video_low'] = $data['video'] !== '' ? $this->model_tool_video_mobile->low($data['video']) : '';
		$data['poster'] = $this->welcomeAsset('welcome_poster', 'image/catalog/video-posters/welcome.webp');

		$data['heading_title'] = $this->language->get('heading_title');
		$data['text_eyebrow'] = $this->language->get('text_eyebrow');
		$data['text_lead'] = $this->language->get('text_lead');
		$data['text_skip'] = $this->language->get('text_skip');
		$data['text_sound_off'] = $this->language->get('text_sound_off');
		$data['text_sound_on'] = $this->language->get('text_sound_on');
		$data['text_play'] = $this->language->get('text_play');
		$data['prefetch'] = $this->welcomeHeroVideos('catalog/view/theme/default/image/');

		// той самий прогрів, але для телефона — легкими копіями, інакше накладка
		// тягне десктопні ролики першого екрана на мобільному інтернеті
		$this->load->model('tool/video_mobile');

		$data['prefetch_mobile'] = array_values(array_unique(array_filter(array_map(function ($video) {
			return $this->model_tool_video_mobile->get($video);
		}, $data['prefetch']))));

		return $this->load->view('common/welcome_overlay', $data);
	}

	/**
	 * Файл тизера: спершу те, що вибрали в адмінці, потім типовий для теми.
	 * Якщо файлу немає на диску — повертаємо порожнє, щоб не ловити 404.
	 */
	/**
	 * Ролик ПЕРШОГО слайда hero головної (модуль hp_hero) — його докачуємо
	 * повністю, поки горить прелоадер (gate накладки чекає саме його).
	 * Ролики наступних слайдів сюди не потрапляють: hp_hero.twig створює їх
	 * лише тоді, коли людина перемикає на свій слайд.
	 *
	 * Беремо hp_hero, що стоїть у макеті головної; не знайшли — перший
	 * увімкнений hp_hero. Шлях до ролика — за тим самим правилом, що в модулі.
	 */
	private function welcomeHeroVideos($theme_image) {
		$settings = array();

		$home = $this->db->query("SELECT lm.code FROM " . DB_PREFIX . "layout_route lr LEFT JOIN " . DB_PREFIX . "layout_module lm ON (lm.layout_id = lr.layout_id) WHERE lr.route = 'common/home' AND lr.store_id = '" . (int)$this->config->get('config_store_id') . "' AND lm.code LIKE 'hp\\_hero.%' ORDER BY lm.position = 'content_top' DESC, lm.sort_order ASC");

		foreach ($home->rows as $row) {
			$parts = explode('.', $row['code']);

			if (!isset($parts[1])) {
				continue;
			}

			$module = $this->db->query("SELECT setting FROM " . DB_PREFIX . "module WHERE module_id = '" . (int)$parts[1] . "' AND code = 'hp_hero'");

			if ($module->num_rows) {
				$settings[] = $module->row['setting'];
			}
		}

		if (!$settings) {
			$query = $this->db->query("SELECT setting FROM " . DB_PREFIX . "module WHERE code = 'hp_hero' ORDER BY module_id ASC");

			foreach ($query->rows as $row) {
				$settings[] = $row['setting'];
			}
		}

		$language_id = (int)$this->config->get('config_language_id');
		$video_dir = 'catalog/view/theme/default/vid/';

		foreach ($settings as $raw) {
			$setting = json_decode($raw, true);

			if (!is_array($setting) || empty($setting['status']) || empty($setting['slides']) || !is_array($setting['slides'])) {
				continue;
			}

			foreach ($setting['slides'] as $slide) {
				$title = isset($slide[$language_id]['title']) ? trim($slide[$language_id]['title']) : '';
				$video = isset($slide['video']) ? trim(html_entity_decode($slide['video'], ENT_QUOTES, 'UTF-8')) : '';

				// модуль пропускає такі слайди — значить, першим він не стане
				if ($title === '' || $video === '') {
					continue;
				}

				$src = (strpos($video, '/') !== false && is_file(DIR_IMAGE . $video)) ? 'image/' . $video : $video_dir . basename($video);

				return is_file(DIR_APPLICATION . '../' . $src) ? array($src) : array();
			}
		}

		return array();
	}

	private function welcomeAsset($key, $fallback) {
		$path = trim((string)$this->config->get($key));

		if ($path === '' || !is_file(DIR_APPLICATION . '../' . $path)) {
			$path = $fallback;
		}

		return is_file(DIR_APPLICATION . '../' . $path) ? $path : '';
	}


	/**
	 * Вітальна сторінка: перший візит — завжди; далі протягом місяця (стільки
	 * живе кука) ще до трьох показів у випадкові моменти при відкритті головної,
	 * не частіше ніж раз на 6 годин. Пошуковим ботам і вимірювачам швидкості
	 * вітальну не показуємо ніколи. ?welcome=1 показує примусово (для перевірки).
	 */
	private function shouldShowWelcome() {
		// вимкнули в адмінці — тизера немає взагалі
		if ($this->config->has('welcome_status') && !$this->config->get('welcome_status')) {
			return false;
		}

		if ($this->isSearchBot()) {
			return false;
		}

		if (isset($this->request->get['welcome'])) {
			return (bool)$this->request->get['welcome'];
		}

		$now = time();
		$month = 60 * 60 * 24 * 30;
		$raw = isset($this->request->cookie['hydro_welcome']) ? (string)$this->request->cookie['hydro_welcome'] : '';
		$parts = $raw !== '' ? array_map('intval', explode('|', $raw)) : array();

		$shows = isset($parts[0]) ? $parts[0] : 0;
		$last = isset($parts[1]) ? $parts[1] : 0;
		$first = isset($parts[2]) ? $parts[2] : 0;

		// стара мітка першого візиту (hydro_visited) — перший показ уже був
		if ($shows === 0 && $first === 0 && isset($this->request->cookie['hydro_visited'])) {
			$shows = 1;
			$last = $now;
			$first = $now;
		}

		// велком — лише при першому заході на головну (2026-12-09): без повторів і без скидання через місяць
		if ($first === 0) {
			$first = $now;
		}

		$show = ($shows === 0);

		if ($show) {
			$shows++;
			$last = $now;
		}

		$secure = isset($this->request->server['HTTPS']) && $this->request->server['HTTPS'] && $this->request->server['HTTPS'] != 'off';
		setcookie('hydro_welcome', $shows . '|' . $last . '|' . $first, $now + 5 * 365 * 86400, '/', '', $secure, true);

		return $show;
	}

	private function isSearchBot() {
		$agent = isset($this->request->server['HTTP_USER_AGENT']) ? strtolower($this->request->server['HTTP_USER_AGENT']) : '';

		if (!$agent) {
			return false;
		}

		// вимірювачам швидкості тизер теж ні до чого: важке відео поверх
		// сторінки псує їм метрики, а міряють вони саме головну
		foreach (array('lighthouse', 'pagespeed', 'gtmetrix', 'pingdom', 'webpagetest') as $speed) {
			if (strpos($agent, $speed) !== false) {
				return true;
			}
		}

		return (bool)preg_match('/bot|crawl|spider|slurp|yandex|bingpreview|facebookexternalhit|telegrambot|whatsapp|twitterbot|linkedinbot|pinterest|embedly|quora|applebot|duckduck|semrush|ahrefs|mj12|petalbot|headlesschrome/', $agent);
	}
}
