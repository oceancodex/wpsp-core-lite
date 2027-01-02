<?php

namespace WPSPCORELITE\App\Support\Facades;

use WPSPCORELITE\App\Commands;
use WPSPCORELITE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Artisan
 * @method static string outputHtml()
 * @method static void writeError(string $text)
 * @method static int call(?string $name = null, array $parameters = [])
 */
abstract class Artisan extends BaseInstances {

	private ?Commands $facade;

	/*
	 *
	 */

	public function getFacade(): ?Commands {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('commands');
	}

	/*
	 *
	 */

	public function __call($method, $arguments) {
		return static::__callStatic($method, $arguments);
	}

	public static function __callStatic($method, $arguments) {
		// Class con của plugin khai báo wpspInstance(). Không có = gọi nhầm class của core, bỏ qua thì hàm này tự gọi lại mãi.
		if ($method === 'wpspInstance') {
			throw new \RuntimeException('Use the ' . substr(strrchr(self::class, '\\'), 1) . ' facade of your plugin (App\Widen\Support\Facades) instead of [' . static::class . '].');
		}

		$instance = static::wpspInstance();

		$underlineMethod = '_' . $method;
		if (method_exists($instance, $underlineMethod)) {
			return $instance->$underlineMethod(...$arguments);
		}

		return $instance->getFacade()?->$method(...$arguments);
	}

}