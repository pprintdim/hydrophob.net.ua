<?php
/**
 * Постер відео — кадр із самого ролика, а не окремо завантажена картинка.
 *
 * Уся робота — у system/library/videoposter.php (спільна з адмінкою). Тут —
 * вітринна обгортка зі старим інтерфейсом get()/thumb().
 *
 * Вітрина на ffmpeg не чекає НІКОЛИ: якщо кадру ще нема, задача йде у фонову
 * чергу під flock, а метод повертає порожній рядок, і викликач показує блок
 * без постера (або свій запасний). Адмінка ріже кадр одразу при збереженні
 * модуля, тож у нормальному житті постер на момент показу вже готовий.
 *
 * Картинка `<імʼя ролика>-poster.webp|jpg|png` поруч із роликом має перевагу
 * над автоматичним кадром — так постер можна підмінити без правок у модулі.
 */
require_once(DIR_SYSTEM . 'library/videoposter.php');

class ModelToolPoster extends Model {
	private $poster = null;

	/**
	 * @param string $video  шлях від кореня сайту: 'image/catalog/x.mp4'
	 *                       або 'catalog/view/theme/<тема>/image/video/x.mp4'
	 * @param float  $second з якої секунди брати кадр
	 * @return string        шлях до постера від кореня сайту, або ''
	 */
	public function get($video, $second = 1) {
		return $this->poster()->get($video, $second);
	}

	/**
	 * Готовий до вставки в <img>/poster: постер, прогнаний через штатний
	 * ресайзер, щоб у розмітку не йшов кадр у повному розмірі.
	 */
	public function thumb($video, $second = 1, $width = 960, $height = 0) {
		$poster = $this->get($video, $second);

		return $this->fit($poster, $width, $height);
	}

	/**
	 * Будь-яку картинку від кореня сайту (ручний постер з поля модуля теж)
	 * зменшує штатним ресайзером, якщо вона лежить у image/ і ширша за $width.
	 */
	public function fit($poster, $width = 960, $height = 0) {
		$poster = ltrim(trim(html_entity_decode((string)$poster, ENT_QUOTES, 'UTF-8')), '/');

		if ($poster === '' || strpos($poster, 'image/') !== 0) {
			return $poster;
		}

		$relative = substr($poster, strlen('image/'));
		$info = @getimagesize(DIR_IMAGE . $relative);

		if (!$info || $info[0] <= $width) {
			return $poster;
		}

		if (!$height) {
			$height = (int)round($width * $info[1] / $info[0]);
		}

		$this->load->model('tool/image');

		return $this->model_tool_image->resize($relative, $width, $height);
	}

	private function poster() {
		if ($this->poster === null) {
			$this->poster = new VideoPoster(DIR_APPLICATION . '../', DIR_IMAGE);
		}

		return $this->poster;
	}
}
