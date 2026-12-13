<?php
// Фід Google Merchant Center (RSS 2.0 + простір імен g:). Увімкнення — адмінка: Розширення → Канали (Feeds) → Google Base.
// Еталон — autochemicals.com.ua; для сайтів hydrophob додано те, що вже працювало в живому фіді hydrophob.net:
// бренд за замовчуванням (feed_google_base_brand, порожньо — назва магазину), категорія Google за замовчуванням
// (feed_google_base_category), додаткові фото, фід на кожну мову і тестовий режим (feed_google_base_mode = test).
//
// Адреси:
//   index.php?route=extension/feed/google_base                     — мова магазину за замовчуванням
//   index.php?route=extension/feed/google_base&language=ru-ru      — інша мова (або префікс /ru/, де він є)
//   index.php?route=extension/feed/google_base&profile=<код>       — профіль (окремий добір товарів)
//   на hydrophob.net ще /feed/google.xml і /ru/feed/google.xml (маршрут у startup/seo_url.php)
// &refresh=<ключ> — примусова перебудова; &refresh=<ключ>&all=1 — повний фід і всі профілі мовою за замовчуванням (крон).
// &format=html / &format=xml — примусовий вигляд (браузер людини за замовчуванням бачить таблицю).
//
// Віддає лише активні товари (getProducts відкидає status=0 і недоступні за датою) з фото, ціною від 5 грн і активною категорією.
// g:google_product_category — з привʼязок категорій (oc_google_base_category_to_category): найглибша категорія товару,
// що має привʼязку сама або через батьків; без привʼязки — категорія за замовчуванням із налаштувань.
// g:product_type — повні шляхи категорій; custom_label_0 — кореневий розділ; custom_label_1 — цінова група.
class ControllerExtensionFeedGoogleBase extends Controller {
	const TTL = 21600; // 6 год

	const IMAGE_SIZE = 1200;

	// додаткових фото на товар (Merchant приймає до 10)
	const EXTRA_IMAGES = 5;

	// GD тримає розпакований растр: оригінал, більший за це і ще не зменшений сайтом, пропускаємо, щоб не впав увесь фід
	const SOURCE_LIMIT = 4194304;

	// вітринні категорії (напр. «Розпродаж»): шлях і мапінг беремо з інших категорій товару, якщо вони є
	private $showcase_ids = array();

	public function index() {
		if (!$this->config->get('feed_google_base_status')) {
			$this->response->addHeader('HTTP/1.1 404 Not Found');
			$this->response->addHeader('Content-Type: text/plain; charset=utf-8');
			$this->response->setOutput("Feed is off. Turn it on in the admin: Extensions -> Feeds -> Google Base.\n");

			return;
		}

		$this->load->model('extension/feed/google_base_profile');

		$this->switchLanguage(isset($this->request->get['language']) ? (string)$this->request->get['language'] : '');

		$language = $this->languageCode();

		// примусова перебудова — лише з ключем (кроном); без ключа будь-хто міг би безкінечно запускати важку збірку
		$refresh = isset($this->request->get['refresh']) && hash_equals(substr(hash_hmac('sha256', 'feed-refresh', DB_PASSWORD), 0, 24), (string)$this->request->get['refresh']);

		// профіль фіду: окрема вибірка товарів і окремий файл кешу; невідомий або вимкнений — 404
		$profile = null;
		$profile_id = isset($this->request->get['profile']) ? (string)$this->request->get['profile'] : '';

		if ($profile_id !== '') {
			$profile = $this->model_extension_feed_google_base_profile->getProfile($profile_id);

			if (!$profile || empty($profile['status'])) {
				$this->response->addHeader('HTTP/1.1 404 Not Found');
				$this->response->setOutput('Not Found');

				return;
			}
		}

		// ?refresh=<ключ>&all=1 — перебудувати повний фід і всі увімкнені профілі (для крона)
		if ($refresh && !empty($this->request->get['all']) && !$profile) {
			@set_time_limit(0);
			@ignore_user_abort(true);
			@ini_set('memory_limit', '1024M');

			$this->load->model('catalog/product');

			$products = $this->model_catalog_product->getProducts(array('filter_filter' => false));
			$report = array();

			@file_put_contents($this->cacheFile(null, $language), $this->render($products, null), LOCK_EX);
			$report[] = 'full';

			foreach ($this->model_extension_feed_google_base_profile->getProfiles() as $item) {
				if (!empty($item['status']) && isset($item['id']) && preg_match('/^[a-z0-9-]+$/', $item['id'])) {
					@file_put_contents($this->cacheFile($item['id'], $language), $this->render($products, $this->model_extension_feed_google_base_profile->getProductIds($item)), LOCK_EX);
					$report[] = $item['id'];
				}
			}

			$this->response->addHeader('Content-Type: text/plain; charset=utf-8');
			$this->response->addHeader('X-Robots-Tag: noindex, nofollow');
			$this->response->setOutput('OK (' . $language . '): ' . implode(', ', $report));

			return;
		}

		// Кеш готового XML (6 год): фід віддається з файлу, а перебудовується при першому запиті після протухання або кроном.
		$cache_file = $this->cacheFile($profile ? $profile['id'] : null, $language);

		if (!$refresh && is_file($cache_file) && filemtime($cache_file) > time() - self::TTL) {
			$this->send(file_get_contents($cache_file));

			return;
		}

		@set_time_limit(0);
		@ignore_user_abort(true);
		@ini_set('memory_limit', '1024M');

		$this->load->model('catalog/product');

		$output = $this->render($this->model_catalog_product->getProducts(array('filter_filter' => false)), $profile ? $this->model_extension_feed_google_base_profile->getProductIds($profile) : null);

		@file_put_contents($cache_file, $output, LOCK_EX);

		$this->send($output);
	}

	// файл кешу: google_base[-<профіль>]-<мова>.xml (адмінка при збереженні налаштувань стирає google_base*.xml)
	private function cacheFile($profile_id, $language) {
		return DIR_CACHE . 'google_base' . ($profile_id !== null && $profile_id !== '' ? '-' . $profile_id : '') . '-' . preg_replace('/[^a-z-]/', '', $language) . '.xml';
	}

	// &language=ru-ru — інша мова фіду (лише увімкнені мови магазину)
	private function switchLanguage($code) {
		$code = preg_replace('/[^a-z-]/', '', strtolower($code));

		if ($code === '') {
			return;
		}

		$this->load->model('localisation/language');

		foreach ($this->model_localisation_language->getLanguages() as $language) {
			if ($language['code'] === $code && $language['status']) {
				// сайт, де мову задає префікс адреси (hydrophob.net: registry language_prefix), — посилання теж з /ru/
				if ($this->registry->has('language_prefix')) {
					$default = $this->db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE store_id = '0' AND `key` = 'config_language' LIMIT 1");

					$this->registry->set('language_prefix', ($default->num_rows && $default->row['value'] === $code) ? '' : substr($code, 0, 2));
				}

				$this->config->set('config_language_id', $language['language_id']);
				$this->config->set('config_language', $language['code']);

				return;
			}
		}
	}

	// мовний префікс (/ru/) міняє config_language_id, а config_language лишає як є — тому код беремо за id
	private function languageCode() {
		$this->load->model('localisation/language');

		$language = $this->model_localisation_language->getLanguage((int)$this->config->get('config_language_id'));

		return $language ? (string)$language['code'] : (string)$this->config->get('config_language');
	}

	// Браузер людини (Chrome/Firefox/Safari, Accept: text/html) бачить таблицю; Merchant, боти й скрипти — XML.
	// Примусово: &format=html / &format=xml. Тестовий режим (feed_google_base_mode = test) — лише таблиця, XML не віддається.
	private function send($xml_string) {
		$test = $this->config->get('feed_google_base_mode') === 'test';
		$format = isset($this->request->get['format']) ? (string)$this->request->get['format'] : '';
		$ua = isset($this->request->server['HTTP_USER_AGENT']) ? (string)$this->request->server['HTTP_USER_AGENT'] : '';
		$accept = isset($this->request->server['HTTP_ACCEPT']) ? (string)$this->request->server['HTTP_ACCEPT'] : '';
		$browser = preg_match('~Mozilla/5\.0.*(Chrome|Firefox|Safari|Edg)/~', $ua) && !preg_match('~google|bot|crawl|spider|feed|fetch|curl|python|wget~i', $ua) && strpos($accept, 'text/html') !== false;

		$this->response->addHeader('Vary: Accept, User-Agent');
		$this->response->addHeader('X-Robots-Tag: noindex, nofollow');

		if ($test || $format === 'html' || ($format !== 'xml' && $browser)) {
			$this->response->addHeader('Content-Type: text/html; charset=utf-8');
			$this->response->setOutput($this->htmlView($xml_string, $test));

			return;
		}

		$this->response->addHeader('Content-Type: application/xml; charset=utf-8');
		$this->response->setOutput($xml_string);
	}

	// HTML-таблиця для людини. Свідомо без закривальних </body></html> (у HTML5 вони необовʼязкові): кеш сторінок
	// у index.php hydrophob.net зберігає лише відповіді з «</html>» — інакше таблиця потрапила б у кеш адреси
	// /feed/google.xml і Merchant отримав би HTML замість XML.
	private function htmlView($xml_string, $test = false) {
		$e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$doc = @simplexml_load_string($xml_string, 'SimpleXMLElement', LIBXML_NOCDATA);
		$items = $doc && isset($doc->channel->item) ? $doc->channel->item : array();
		$rows = ''; $total = 0; $sale = 0; $out = 0; $n = 0;
		foreach ($items as $item) {
			$g = $item->children('http://base.google.com/ns/1.0');
			$total++; $n++;
			$has_sale = trim((string)$g->sale_price) !== '';
			if ($has_sale) $sale++;
			$in = (string)$g->availability === 'in_stock';
			if (!$in) $out++;
			$price = $has_sale ? '<span class="sale">' . $e($g->sale_price) . '</span><s>' . $e($g->price) . '</s>' : $e($g->price);
			$rows .= '<tr><td class="n">' . $n . '</td><td class="img"><img loading="lazy" alt="" src="' . $e($g->image_link) . '"></td>'
				. '<td><a href="' . $e($item->link) . '" target="_blank" rel="noopener">' . $e($item->title) . '</a><div class="id">id ' . $e($g->id) . (count($g->additional_image_link) ? ' · фото: ' . (count($g->additional_image_link) + 1) : '') . '</div></td>'
				. '<td class="price">' . $price . '</td><td>' . ($in ? '<span class="badge in">в наявності</span>' : '<span class="badge out">немає</span>') . '</td>'
				. '<td class="c-brand">' . $e($g->brand) . '</td><td class="c-type type">' . $e($g->product_type) . ((string)$g->google_product_category !== '' ? '<div class="id">Google: ' . $e($g->google_product_category) . '</div>' : '') . '</td></tr>';
		}
		$title = $doc ? $e($doc->channel->title) : '';
		$uri = isset($this->request->server['REQUEST_URI']) ? (string)$this->request->server['REQUEST_URI'] : '';
		$uri = preg_replace('~([?&])format=[^&]*&?~', '$1', $uri);
		$xml_url = $e(rtrim($uri, '?&') . (strpos($uri, '?') === false ? '?' : '&') . 'format=xml');

		return '<!doctype html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
			. '<title>Фід Merchant — ' . $total . ' товарів</title><style>'
			. ':root{color-scheme:light dark;--bg:#f6f7f9;--card:#fff;--ink:#1b1f24;--muted:#6b7280;--line:#e5e7eb;--brand:#0077a6;--sale:#d92d20}'
			. '@media (prefers-color-scheme:dark){:root{--bg:#12171c;--card:#1b232b;--ink:#e8edf1;--muted:#9aa5b1;--line:#2c3842;--brand:#4cc3ec}}'
			. '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
			. 'header{position:sticky;top:0;z-index:2;background:var(--card);border-bottom:1px solid var(--line);padding:12px 20px;display:flex;flex-wrap:wrap;gap:8px 20px;align-items:center}'
			. 'h1{margin:0;font-size:18px}header span{color:var(--muted)}header input{margin-left:auto;min-width:260px;height:38px;padding:0 12px;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--ink);font:inherit}'
			. 'header input:focus{border-color:var(--brand);outline:1px solid var(--brand);outline-offset:-1px;box-shadow:none}'
			. '.test{background:#fff4d6;color:#7a5200;padding:10px 20px;border-bottom:1px solid #f0d58a}'
			. 'main{padding:16px 20px 40px}table{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--line)}'
			. 'th,td{padding:8px 10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}th{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}'
			. 'tr:hover td{background:rgba(0,119,166,.05)}td.n{color:var(--muted);width:1%}td.img{width:72px}td.img img{width:60px;height:60px;object-fit:contain;background:#fff;border-radius:6px;border:1px solid var(--line);display:block}'
			. 'td.price{white-space:nowrap;font-weight:600}td.price s{color:var(--muted);font-weight:400;margin-left:6px}.sale{color:var(--sale)}'
			. '.badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;white-space:nowrap}.in{background:rgba(31,157,85,.14);color:#1f9d55}.out{background:rgba(217,45,32,.12);color:var(--sale)}'
			. 'a{color:var(--brand);text-decoration:none}a:hover{text-decoration:underline}.type{color:var(--muted);font-size:13px}.id{color:var(--muted);font-size:12px}'
			. '@media (max-width:767px){.c-type,.c-brand{display:none}main{padding:12px}header input{min-width:0;width:100%;margin-left:0}}</style></head><body>'
			. '<header><h1>' . $title . ' — фід Google Merchant</h1><span>Товарів: <b>' . $total . '</b></span><span>З акційною ціною: <b>' . $sale . '</b></span><span>Немає в наявності: <b>' . $out . '</b></span>'
			. ($test ? '' : '<a href="' . $xml_url . '">XML для Merchant</a>') . '<input type="search" placeholder="Пошук у фіді…" aria-label="Пошук у фіді" oninput="var q=this.value.toLowerCase();document.querySelectorAll(\'tbody tr\').forEach(function(r){r.style.display=r.textContent.toLowerCase().indexOf(q)>-1?\'\':\'none\'})"></header>'
			. ($test ? '<div class="test">Тестовий режим: XML не віддається нікому, Merchant нічого не імпортує. Перемкніть режим на «Бойовий» в адмінці, коли список нижче вас влаштовує.</div>' : '')
			. '<main><table><thead><tr><th>#</th><th>Фото</th><th>Товар</th><th>Ціна</th><th>Наявність</th><th class="c-brand">Бренд</th><th class="c-type">Категорія</th></tr></thead><tbody>' . $rows . '</tbody></table></main>';
	}

	// мініатюра потрібного розміру; оригінал-велетень, якого сайт ще не зменшував, пропускаємо
	private function image($file) {
		$file = (string)$file;

		if ($file === '' || !is_file(DIR_IMAGE . $file)) {
			return '';
		}

		$dot = utf8_strrpos($file, '.');
		$cached = 'cache/' . ($dot !== false ? utf8_substr($file, 0, $dot) : $file) . '-' . self::IMAGE_SIZE . 'x' . self::IMAGE_SIZE . '.' . pathinfo($file, PATHINFO_EXTENSION);

		if (!is_file(DIR_IMAGE . $cached) && filesize(DIR_IMAGE . $file) > self::SOURCE_LIMIT) {
			return '';
		}

		return (string)$this->model_tool_image->resize($file, self::IMAGE_SIZE, self::IMAGE_SIZE);
	}

	// Збірка XML. $allowed — набір product_id профілю (product_id => true) або null для повного фіду
	private function render($products, $allowed) {
		$this->load->model('extension/feed/google_base');
		$this->load->model('catalog/category');
		$this->load->model('catalog/product');
		$this->load->model('tool/image');

		$currency_code = 'UAH'; // фід завжди в гривнях: ціни в базі в UAH, Merchant Center — Україна
		$base = rtrim((string)($this->config->get('config_ssl') ?: $this->config->get('config_url')), '/') . '/';

		$https = function ($url) {
			return preg_replace('~^http://~i', 'https://', (string)$url);
		};

		$xml = function ($value) {
			return htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
		};

		// чистий текст без HTML, із зведеними пробілами й обмеженням довжини
		$text = function ($value, $limit) {
			$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string)$value);
			$value = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($value, ENT_QUOTES, 'UTF-8'))));

			return utf8_strlen($value) > $limit ? rtrim(utf8_substr($value, 0, $limit - 1)) . '…' : $value;
		};

		$cdata = function ($value) {
			return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', (string)$value) . ']]>';
		};

		// бренд за замовчуванням — для товарів без виробника (у магазинах одного бренду виробників у базі нема)
		$default_brand = $text($this->config->get('feed_google_base_brand'), 70);

		if ($default_brand === '') {
			$default_brand = $text($this->config->get('config_name'), 70);
		}

		$default_google = preg_replace('/[^0-9]/', '', (string)$this->config->get('feed_google_base_category'));

		$output  = '<?xml version="1.0" encoding="UTF-8" ?>';
		$output .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">';
		$output .= '<channel>';
		$output .= '<title>' . $cdata($text($this->config->get('config_name'), 150)) . '</title>';
		$output .= '<description>' . $cdata($text($this->config->get('config_meta_description'), 500)) . '</description>';
		$output .= '<link>' . $xml($https($base)) . '</link>';

		// дерево активних категорій і привʼязки до категорій Google (category_id => google_base_category_id)
		$tree = $this->model_extension_feed_google_base->getCategoryTree();
		$product_categories = $this->model_extension_feed_google_base->getProductCategoryIds();
		$product_images = $this->model_extension_feed_google_base->getProductImages();
		$google_map = array();

		foreach ($this->model_extension_feed_google_base->getCategories() as $row) {
			$google_map[(int)$row['category_id']] = (int)$row['google_base_category_id'];
		}

		// ланцюг від кореня до категорії: [id, ...]; порожній, якщо категорія неактивна
		$chain = function ($category_id) use ($tree) {
			$ids = array();

			while ($category_id && isset($tree[$category_id]) && !in_array($category_id, $ids, true)) {
				array_unshift($ids, $category_id);
				$category_id = $tree[$category_id]['parent_id'];
			}

			return $ids;
		};

		$group = function ($amount) {
			if ($amount < 300) {
				return 'до 300 грн';
			}

			return $amount < 1000 ? '300–1000 грн' : '1000+ грн';
		};

		foreach ($products as $product) {
			$product_id = (int)$product['product_id'];

			if ($allowed !== null && !isset($allowed[$product_id])) {
				continue;
			}

			$price_value = (float)$product['price'];
			$special_value = (float)$product['special'] > 0 ? (float)$product['special'] : 0;
			$final = $this->tax->calculate($special_value ?: $price_value, $product['tax_class_id'], $this->config->get('config_tax'));

			// без фото або дешевше 5 грн — Merchant Center такі все одно відхилить
			if ($price_value < 5 || $final < 5 || !$product['image']) {
				continue;
			}

			$image_link = $this->image($product['image']);

			if ($image_link === '') {
				continue;
			}

			// без жодної активної категорії — не пускаємо в жоден фід (як і в price_feeds)
			$candidates = array();

			foreach (isset($product_categories[$product_id]) ? $product_categories[$product_id] : array() as $category_id) {
				$ids = $chain($category_id);

				if ($ids) {
					$candidates[$category_id] = $ids;
				}
			}

			if (!$candidates) {
				continue;
			}

			$title = $text($product['name'], 150);

			// опис; порожній — meta description; і його нема — назва (Merchant вимагає непорожній опис)
			$description = $text($product['description'], 5000);

			if ($description === '') {
				$description = $text(isset($product['meta_description']) ? $product['meta_description'] : '', 5000);
			}

			if ($description === '') {
				$description = $title;
			}

			$brand = $text($product['manufacturer'], 70);

			if ($brand === '') {
				$brand = $default_brand;
			}

			// MPN — власний mpn, інакше модель (у своєму бренді модель і є артикулом виробника)
			$mpn = $text($product['mpn'], 70);

			if ($mpn === '') {
				$mpn = $text($product['model'], 70);
			}

			$gtin = '';

			foreach (array('ean', 'upc', 'jan', 'isbn') as $code) {
				$value = isset($product[$code]) ? preg_replace('/\s+/', '', (string)$product[$code]) : '';

				if ($value !== '' && preg_match('/^\d{8,14}$/', $value)) {
					$gtin = $value;
					break;
				}
			}

			$output .= '<item>';
			$output .= '<g:id>' . $product_id . '</g:id>';
			$output .= '<title>' . $cdata($title) . '</title>';
			$output .= '<description>' . $cdata($description) . '</description>';
			// канонічне посилання (ЧПУ, якщо увімкнене), завжди https
			$output .= '<link>' . $xml($https(html_entity_decode($this->url->link('product/product', 'product_id=' . $product_id), ENT_QUOTES, 'UTF-8'))) . '</link>';
			$output .= '<g:image_link>' . $xml($https($image_link)) . '</g:image_link>';

			// додаткові фото без повтору головного
			$extra = 0;

			foreach (isset($product_images[$product_id]) ? $product_images[$product_id] : array() as $file) {
				if ($extra >= self::EXTRA_IMAGES) {
					break;
				}

				$link = $this->image($file);

				if ($link === '' || $link === $image_link) {
					continue;
				}

				$output .= '<g:additional_image_link>' . $xml($https($link)) . '</g:additional_image_link>';
				$extra++;
			}

			$output .= '<g:condition>new</g:condition>';
			$output .= '<g:availability>' . ((int)$product['quantity'] > 0 ? 'in_stock' : 'out_of_stock') . '</g:availability>';

			// ціна з податком; акційна — окремим полем
			$output .= '<g:price>' . number_format($this->tax->calculate($price_value, $product['tax_class_id'], $this->config->get('config_tax')), 2, '.', '') . ' ' . $currency_code . '</g:price>';

			if ($special_value > 0 && $special_value < $price_value) {
				$output .= '<g:sale_price>' . number_format($final, 2, '.', '') . ' ' . $currency_code . '</g:sale_price>';
			}

			if ($brand !== '') {
				$output .= '<g:brand>' . $cdata($brand) . '</g:brand>';
			}

			if ($gtin !== '') {
				$output .= '<g:gtin>' . $gtin . '</g:gtin>';
			}

			if ($mpn !== '') {
				$output .= '<g:mpn>' . $cdata($mpn) . '</g:mpn>';
			}

			// без бренду або без GTIN/MPN Google вимагає явного identifier_exists=false
			if ($brand === '' || ($gtin === '' && $mpn === '')) {
				$output .= '<g:identifier_exists>false</g:identifier_exists>';
			}

			// найглибша категорія (без вітринних, якщо є інші) задає шлях і розділ
			$main = $candidates;

			if (count($main) > 1 && $this->showcase_ids) {
				$main = array_diff_key($main, array_flip($this->showcase_ids)) ?: $main;
			}

			$best_id = 0;
			$best_depth = 0;

			foreach ($main as $category_id => $ids) {
				if (count($ids) > $best_depth || (count($ids) == $best_depth && $category_id < $best_id)) {
					$best_id = $category_id;
					$best_depth = count($ids);
				}
			}

			// google_product_category: найглибша категорія з мапінгом (сама або найближчий батько), інакше — за замовчуванням
			$google_id = 0;
			$google_depth = 0;

			foreach ($main as $ids) {
				for ($i = count($ids) - 1; $i >= 0; $i--) {
					if (isset($google_map[$ids[$i]])) {
						if ($i + 1 > $google_depth) {
							$google_depth = $i + 1;
							$google_id = $google_map[$ids[$i]];
						}

						break;
					}
				}
			}

			if ($google_id) {
				$output .= '<g:google_product_category>' . $google_id . '</g:google_product_category>';
			} elseif ($default_google !== '') {
				$output .= '<g:google_product_category>' . $default_google . '</g:google_product_category>';
			}

			// product_type — повні шляхи категорій магазину: головний першим, далі до 4 інших, без повторів
			$types = array();

			foreach (array($best_id => $candidates[$best_id]) + $candidates as $ids) {
				$names = array();

				foreach ($ids as $path_id) {
					$names[] = $text($tree[$path_id]['name'], 100);
				}

				$types[implode(' > ', $names)] = true;
			}

			foreach (array_slice(array_keys($types), 0, 5) as $type) {
				$output .= '<g:product_type>' . $cdata($type) . '</g:product_type>';
			}

			// custom_label_0 — кореневий розділ каталогу, custom_label_1 — цінова група
			$output .= '<g:custom_label_0>' . $cdata($text($tree[$candidates[$best_id][0]]['name'], 100)) . '</g:custom_label_0>';
			$output .= '<g:custom_label_1>' . $cdata($group($final)) . '</g:custom_label_1>';

			$output .= '</item>';
		}

		$output .= '</channel>';
		$output .= '</rss>';

		return $output;
	}
}
