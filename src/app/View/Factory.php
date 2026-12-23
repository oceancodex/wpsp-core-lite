<?php

namespace WPSPCORELITE\App\View;

/**
 * Bộ render view bằng PHP thuần, không dùng Blade và không dùng Illuminate.
 *
 * Funcs::view() tự dùng class này khi container không bind "view".
 * Tên view dạng "folder.file" tương ứng với file /resources/views/folder/file.php.
 *
 *   Funcs::view('admin-pages.demo.main', ['title' => 'Demo'])->with('user', $user);
 */
class Factory {

	/** @var \WPSPCORELITE\Funcs|null */
	protected $funcs;

	/** @var string[] Các thư mục chứa view, ưu tiên theo thứ tự. */
	protected $paths = [];

	/** @var array Biến dùng chung cho tất cả view. */
	protected $shared = [];

	/** @var array[] Danh sách [pattern, callback]. */
	protected $composers = [];

	public function __construct($paths, $funcs = null) {
		$this->funcs = $funcs;
		foreach ((array)$paths as $path) {
			$this->addPath($path);
		}
		if ($funcs) {
			$this->share('funcs', $funcs);
		}
	}

	public function addPath($path) {
		$this->paths[] = rtrim($path, '/\\');
		return $this;
	}

	/*
	 *
	 */

	/**
	 * Tạo view (chưa render). Báo lỗi ngay nếu file view không tồn tại.
	 *
	 * @return View
	 */
	public function make($view, $data = [], $mergeData = []) {
		return new View($this, $view, $this->find($view), array_merge((array)$mergeData, (array)$data));
	}

	/**
	 * Tạo view từ chuỗi HTML có sẵn, để nơi gọi vẫn dùng được ->with() và ->render().
	 *
	 * @return View
	 */
	public function raw($html) {
		return new View($this, '', null, [], (string)$html);
	}

	public function exists($view) {
		return $this->locate($view) !== null;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function find($view) {
		$file = $this->locate($view);
		if ($file === null) {
			throw new \InvalidArgumentException('View [' . (is_scalar($view) ? $view : gettype($view)) . '] not found.');
		}
		return $file;
	}

	protected function locate($view) {
		if (!is_string($view) || trim($view) === '') return null;

		// "errors::minimal" và "errors/minimal" đều được hiểu là "errors.minimal".
		// Mọi dấu chấm đều thành "/", nên tên view không thể đi ra ngoài thư mục view.
		$relative = str_replace(['::', '.', '\\'], '/', $view);

		foreach ($this->paths as $path) {
			$file = $path . '/' . $relative . '.php';
			if (is_file($file)) return $file;
		}

		return null;
	}

	/*
	 *
	 */

	/**
	 * @param string|array $key
	 */
	public function share($key, $value = null) {
		foreach (is_array($key) ? $key : [$key => $value] as $k => $v) {
			$this->shared[$k] = $v;
		}
		return $value;
	}

	public function shared($key, $default = null) {
		return $this->shared[$key] ?? $default;
	}

	public function getShared() {
		return $this->shared;
	}

	/**
	 * Đăng ký callback chạy trước mỗi lần view được render. Hỗ trợ wildcard "*".
	 *
	 * @param string|array    $views
	 * @param callable|string $callback Callable, hoặc tên class có method compose($view).
	 */
	public function composer($views, $callback) {
		foreach ((array)$views as $view) {
			$this->composers[] = [str_replace(['::', '/'], '.', $view), $callback];
		}
	}

	/**
	 * Gộp dữ liệu cho view, thứ tự ưu tiên giống Laravel: shared < data truyền vào < composer.
	 */
	public function gatherData(View $view) {
		$name = str_replace(['::', '/'], '.', $view->getName());

		foreach ($this->composers as [$pattern, $callback]) {
			$regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#';
			if (!preg_match($regex, $name)) continue;

			if (is_string($callback) && !is_callable($callback)) {
				$callback = [new $callback(), 'compose'];
			}
			call_user_func($callback, $view);
		}

		return array_merge($this->shared, $view->getData());
	}

}
