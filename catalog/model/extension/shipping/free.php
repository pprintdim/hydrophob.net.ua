<?php
// Порожня модель: поріг безкоштовної доставки застосовує спільний двигун
// extension/shipping/delivery і чекаут, окремого способу доставки тут немає.
class ModelExtensionShippingFree extends Model {
	public function getQuote($address) {
		return false;
	}
}
