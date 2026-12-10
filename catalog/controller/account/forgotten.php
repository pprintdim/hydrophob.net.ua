<?php
// Паролів на сайті немає (вхід і реєстрація — кодом на email), тож сторінки
// відновлення пароля теж немає: одним 301 ведемо на головну з попапом входу.
class ControllerAccountForgotten extends Controller {
	public function index() {
		$this->response->redirect(str_replace('&amp;', '&', $this->url->link('common/home', 'auth=login')), 301);
	}
}
