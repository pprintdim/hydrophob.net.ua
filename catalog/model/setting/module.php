<?php
class ModelSettingModule extends Model {
	public function getModule($module_id) {
		$query = $this->db->query("SELECT * FROM " . DB_PREFIX . "module WHERE module_id = '" . (int)$module_id . "'");
		
		if ($query->row) {
			return json_decode($query->row['setting'], true);
		} else {
			return array();	
		}
	}		

	/**
	 * Перший увімкнений інстанс модуля за кодом — щоб секцію можна було
	 * показати ще десь (напр. вкладка «Галерея» в каталозі), не прибиваючи
	 * module_id цвяхами в шаблон.
	 */
	public function getFirstModuleByCode($code) {
		$query = $this->db->query("SELECT setting FROM " . DB_PREFIX . "module WHERE code = '" . $this->db->escape($code) . "' ORDER BY module_id ASC");

		foreach ($query->rows as $row) {
			$setting = json_decode($row['setting'], true);

			if (!is_array($setting) || empty($setting['status'])) {
				continue;
			}

			// інстанс без наповнення показувати нема сенсу
			foreach (array('items', 'slides', 'rows') as $key) {
				if (!empty($setting[$key]) && is_array($setting[$key])) {
					return $setting;
				}
			}
		}

		return array();
	}
}
