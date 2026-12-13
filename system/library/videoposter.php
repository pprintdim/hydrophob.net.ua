<?php
/**
 * Постер відео — спільне ядро для вітрини й адмінки.
 *
 * Постер — це кадр із самого ролика. Він ріжеться один раз і лягає в
 * image/catalog/video-posters/ (або image/cache/video-posters/, якщо в
 * image/catalog PHP писати не може). Імʼя містить відбиток шляху, секунди й
 * часу зміни ролика: перезалили відео або змінили секунду — зʼявиться новий
 * кадр, старий просто перестане використовуватись.
 *
 * Пріоритет постера:
 *   1. вручну заданий (поле «Постер» у модулі — це вирішує викликач);
 *   2. картинка поруч із роликом: <імʼя>-poster.webp|jpg|png;
 *   3. автоматичний кадр із ролика;
 *   4. нічого — тег лишається без poster, сторінка від цього не ламається.
 *
 * Вітрина НІКОЛИ не чекає на ffmpeg: якщо кадру ще нема, задача йде у фонову
 * чергу (один flock на теку — ffmpeg не працює паралельно), а сторінка
 * віддається без постера. Адмінка ж при збереженні модуля ріже кадр одразу
 * (make()), тож до першого показу постер уже лежить на місці.
 */
class VideoPoster {
	// скільки адмінка чекає на один кадр при збереженні модуля
	const TIMEOUT = 15;

	// стеля фонової задачі та очікування в черзі
	const BACKGROUND = 120;
	const QUEUE = 300;

	// задача вже в черзі — повторно не ставимо стільки секунд
	const LOCK = 600;

	private $root = '';
	private $image = '';
	private $extensions = array('mp4', 'webm', 'mov', 'm4v');

	/**
	 * @param string $root  корінь сайту (з / у кінці)
	 * @param string $image DIR_IMAGE
	 */
	public function __construct($root, $image) {
		$this->root = rtrim((string)$root, '/') . '/';
		$this->image = rtrim((string)$image, '/') . '/';
	}

	/**
	 * Шлях до ролика від кореня сайту так, як його передає викликач. Саме цей
	 * рядок іде у відбиток, тому його не чіпаємо (лише декодуємо сутності).
	 */
	public function clean($video) {
		return trim(html_entity_decode((string)$video, ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * Абсолютний шлях до файлу ролика або '' — якщо його нема, це не відео,
	 * або шлях виглядає підозріло.
	 */
	public function source($video) {
		$video = preg_replace('/[?#].*$/', '', $this->clean($video));

		if ($video === '' || strpos($video, '..') !== false || preg_match('~^[a-z]+:~i', $video)) {
			return '';
		}

		if (!in_array(strtolower(pathinfo($video, PATHINFO_EXTENSION)), $this->extensions)) {
			return '';
		}

		$file = $this->root . ltrim($video, '/');

		return is_file($file) ? $file : '';
	}

	/**
	 * Картинка поруч із роликом: <імʼя>-poster.webp|jpg|png. Легкі копії
	 * (`-mobile-…`, `-low-…`) шукають постер свого оригіналу не тут — їм його
	 * дає розмітка, бо атрибут poster при підміні джерела не змінюється.
	 *
	 * @return string шлях від кореня сайту або ''
	 */
	public function manual($video) {
		$video = ltrim(preg_replace('/[?#].*$/', '', $this->clean($video)), '/');

		if ($video === '' || strpos($video, '..') !== false) {
			return '';
		}

		$base = substr($video, 0, -strlen(pathinfo($video, PATHINFO_EXTENSION)) - 1);

		foreach (array('webp', 'jpg', 'jpeg', 'png') as $extension) {
			$candidate = $base . '-poster.' . $extension;

			if (is_file($this->root . $candidate)) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Шлях автоматичного кадру відносно image/ — незалежно від того, чи він
	 * уже нарізаний. '' — якщо ролика нема.
	 */
	public function relative($video, $second = 1) {
		$source = $this->source($video);

		if ($source === '') {
			return '';
		}

		$video = $this->clean($video);
		$second = $this->second($second);

		$name = preg_replace('/[^a-z0-9._-]+/i', '-', basename($video));
		$name = pathinfo($name, PATHINFO_FILENAME);
		// формула відбитка та сама, що й раніше: уже нарізані кадри лишаються дійсними
		$stamp = substr(md5($video . '|' . $second . '|' . filemtime($source)), 0, 8);

		return $this->folder() . $name . '-' . $stamp . '.webp';
	}

	/**
	 * Готовий постер (ручна картинка поруч або нарізаний кадр) — шлях від
	 * кореня сайту. Нічого не ріже і не ставить у чергу.
	 */
	public function find($video, $second = 1) {
		$manual = $this->manual($video);

		if ($manual !== '') {
			return $manual;
		}

		$relative = $this->relative($video, $second);

		if ($relative !== '' && $this->ready($this->image . $relative)) {
			return 'image/' . $relative;
		}

		return '';
	}

	/**
	 * Для вітрини: готовий постер або '' + задача у фоновій черзі.
	 */
	public function get($video, $second = 1) {
		$found = $this->find($video, $second);

		if ($found !== '') {
			return $found;
		}

		$relative = $this->relative($video, $second);

		if ($relative !== '') {
			$this->queue($this->source($video), $this->image . $relative, $this->second($second));
		}

		return '';
	}

	/**
	 * Для адмінки й консолі: ріже кадр одразу (з обмеженням часу).
	 *
	 * @return string шлях від кореня сайту або ''
	 */
	public function make($video, $second = 1) {
		$found = $this->find($video, $second);

		if ($found !== '') {
			return $found;
		}

		$relative = $this->relative($video, $second);

		if ($relative === '') {
			return '';
		}

		$target = $this->image . $relative;

		if (!$this->prepare(dirname($target)) || !function_exists('exec')) {
			return '';
		}

		@exec('timeout ' . self::TIMEOUT . ' ' . $this->command($this->source($video), $target, $this->second($second)) . ' >/dev/null 2>&1');

		return $this->ready($target) ? 'image/' . $relative : '';
	}

	// секунда з форми: порожнє поле, кома замість крапки, відʼємне значення
	public function second($value) {
		$value = str_replace(',', '.', trim((string)$value));

		if ($value === '' || !is_numeric($value)) {
			return 1.0;
		}

		return max(0, (float)$value);
	}

	/**
	 * Куди складати кадри. Штатне місце — image/catalog/video-posters/, але
	 * на частині сайтів тека image/catalog належить не тому користувачу, під
	 * яким працює PHP. Тоді йдемо в image/cache/, куди пише штатний ресайзер.
	 */
	private function folder() {
		foreach (array('catalog/video-posters/', 'cache/video-posters/') as $place) {
			$dir = $this->image . $place;

			if (is_dir($dir) && is_writable($dir)) {
				return $place;
			}

			$parent = dirname(rtrim($dir, '/'));

			if (!is_dir($dir) && is_dir($parent) && is_writable($parent)) {
				return $place;
			}
		}

		return 'cache/video-posters/';
	}

	private function prepare($dir) {
		if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
			return false;
		}

		return is_writable($dir);
	}

	private function ready($target) {
		clearstatcache(true, $target);

		return is_file($target) && filesize($target) > 0;
	}

	/**
	 * Кадр пишеться в тимчасовий файл і переноситься на місце лише цілим —
	 * обірваний ffmpeg не залишить на сайті порожній чи битий постер.
	 * -ss перед -i: перемотка по ключових кадрах, це швидко навіть на
	 * важкому ролику. Розмір — як у самого ролика, якість webp ≈ 80.
	 */
	private function command($source, $target, $second) {
		$temp = substr($target, 0, -5) . '.part.webp';

		return '/bin/sh -c ' . escapeshellarg(
			'ffmpeg -y -hide_banner -loglevel error -ss ' . escapeshellarg((string)$second)
			. ' -i ' . escapeshellarg($source)
			. ' -frames:v 1 -an -c:v libwebp -quality 80 ' . escapeshellarg($temp)
			. ' && [ -s ' . escapeshellarg($temp) . ' ] && mv -f ' . escapeshellarg($temp) . ' ' . escapeshellarg($target)
			. '; rm -f ' . escapeshellarg($temp)
		);
	}

	/**
	 * Фонова черга: один flock на теку кадрів, найнижчий пріоритет, запит
	 * відпускається одразу. `.lock` поруч із майбутнім кадром не дає ставити
	 * ту саму задачу на кожному показі сторінки.
	 */
	private function queue($source, $target, $second) {
		if ($source === '' || !function_exists('exec')) {
			return;
		}

		$dir = dirname($target);

		if (!$this->prepare($dir)) {
			return;
		}

		$lock = substr($target, 0, -5) . '.lock';

		if (is_file($lock)) {
			if (time() - filemtime($lock) < self::LOCK) {
				return;
			}

			@unlink($lock);
		}

		if (!@touch($lock)) {
			return;
		}

		$script = 'timeout ' . self::BACKGROUND . ' ' . $this->command($source, $target, $second)
			. ' >/dev/null 2>&1; rm -f ' . escapeshellarg($lock);

		@exec('nohup nice -n 15 flock -w ' . self::QUEUE . ' ' . escapeshellarg($dir . '/.queue')
			. ' /bin/sh -c ' . escapeshellarg($script) . ' >/dev/null 2>&1 &');
	}
}
