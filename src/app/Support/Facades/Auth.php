<?php

namespace WPSPCORELITE\App\Support\Facades;

use WPSPCORELITE\App\Auth\AuthManager;
use WPSPCORELITE\BaseInstances;

/**
 * Facade cho 'auth' - đăng nhập bằng tài khoản WordPress.
 *
 * @method static \WP_User|null user()
 * @method static int|null id()
 * @method static bool check()
 * @method static bool guest()
 * @method static bool attempt(array $credentials, bool $remember = false)
 * @method static bool validate(array $credentials)
 * @method static void login(\WP_User $user, bool $remember = false)
 * @method static void logout()
 * @method static \WPSPCORELITE\App\Auth\AuthManager guard(string|null $name = null)
 *
 * @see \WPSPCORELITE\App\Auth\AuthManager
 */
abstract class Auth extends BaseInstances {

	public function getFacade(): AuthManager {
		return $this->funcs->_getApplication('auth');
	}

	public function setFacade() {}

	public function __call($method, $arguments) {
		return static::__callStatic($method, $arguments);
	}

	public static function __callStatic($method, $arguments) {
		// Class con của plugin khai báo wpspInstance(). Không có = gọi nhầm class của core, bỏ qua thì hàm này tự gọi lại mãi.
		if ($method === 'wpspInstance') {
			throw new \RuntimeException('Use the ' . substr(strrchr(self::class, '\\'), 1) . ' facade of your plugin (App\Widen\Support\Facades) instead of [' . static::class . '].');
		}

		return static::wpspInstance()->getFacade()->$method(...$arguments);
	}

}
