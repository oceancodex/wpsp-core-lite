<?php

namespace WPSPCORELITE\App\Auth;

/**
 * Binding 'auth' - đăng nhập bằng tài khoản WordPress, tên method giống Auth của Laravel.
 *
 *     Funcs::auth()->attempt(['login' => $nameOrEmail, 'password' => $password], $remember)
 *     Funcs::auth()->user()   // \WP_User|null
 */
class AuthManager {

	protected ?\WP_Error $lastError = null;

	/** WordPress chỉ có 1 cơ chế đăng nhập, giữ 2 method này để code viết theo Laravel vẫn chạy. */
	public function guard($name = null): static {
		return $this;
	}

	public function shouldUse($name): void {}

	/*
	 *
	 */

	public function user(): ?\WP_User {
		$user = wp_get_current_user();
		return $user->exists() ? $user : null;
	}

	public function id(): ?int {
		return get_current_user_id() ?: null;
	}

	public function check(): bool {
		return is_user_logged_in();
	}

	public function guest(): bool {
		return !$this->check();
	}

	/*
	 *
	 */

	/**
	 * Đăng nhập. Đi qua wp_signon() nên plugin bảo mật (2FA, chặn dò mật khẩu...) vẫn hoạt động.
	 */
	public function attempt(array $credentials, bool $remember = false): bool {
		[$login, $password] = $this->credentials($credentials);

		$user = wp_signon([
			'user_login'    => $login,
			// WordPress băm mật khẩu ở dạng đã thêm slash (giống $_POST) → phải so khớp cùng dạng với wp-login.php.
			'user_password' => wp_slash($password),
			'remember'      => $remember,
		]);

		if (is_wp_error($user)) {
			$this->lastError = $user;
			return false;
		}

		$this->lastError = null;
		wp_set_current_user($user->ID);
		return true;
	}

	/** Chỉ kiểm tra thông tin, không đăng nhập. */
	public function validate(array $credentials): bool {
		return $this->authenticate($credentials) !== null;
	}

	/** Giống validate() nhưng trả về user. */
	public function authenticate(array $credentials): ?\WP_User {
		[$login, $password] = $this->credentials($credentials);
		$user = wp_authenticate($login, wp_slash($password));
		$this->lastError = is_wp_error($user) ? $user : null;
		return $user instanceof \WP_User ? $user : null;
	}

	public function login(\WP_User $user, bool $remember = false): void {
		wp_set_current_user($user->ID);
		wp_set_auth_cookie($user->ID, $remember);
		do_action('wp_login', $user->user_login, $user);
	}

	public function logout(): void {
		wp_logout();
	}

	/** Lý do thất bại của lần attempt() / validate() gần nhất. Không hiện chi tiết này cho khách. */
	public function lastError(): ?\WP_Error {
		return $this->lastError;
	}

	/** @return array{0: string, 1: string} */
	protected function credentials(array $credentials): array {
		$login    = $credentials['login'] ?? $credentials['email'] ?? $credentials['name'] ?? '';
		$password = $credentials['password'] ?? '';
		return [is_string($login) ? $login : '', is_string($password) ? $password : ''];
	}

}
