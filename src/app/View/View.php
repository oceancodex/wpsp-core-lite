<?php

namespace WPSPCORELITE\App\View;

/**
 * Một view PHP thuần. Chỉ render khi gọi render() hoặc ép kiểu sang string.
 *
 * Trong file view, $this là đối tượng này:
 *
 *   <?php $this->extends('admin-pages.layout'); ?>
 *
 *   <?php $this->section('title', 'Tiêu đề'); ?>
 *
 *   <?php $this->section('content'); ?>
 *       <p><?php echo esc_html($name); ?></p>
 *       <?php echo $this->include('admin-pages.common.form-elements.select', ['name' => 'demo']); ?>
 *   <?php $this->endSection(); ?>
 *
 *   <?php $this->push('scripts'); ?> <script>...</script> <?php $this->endPush(); ?>
 *
 * Trong layout:
 *
 *   <?php echo $this->yield('content'); ?>
 *   <?php echo $this->stack('scripts'); ?>
 *
 * Khác với Blade, PHP thuần không tự escape: hãy dùng esc_html(), esc_attr(), esc_url() khi in biến.
 */
class View implements \Stringable {

	/** @var Factory */
	protected $factory;

	/** @var string */
	protected $name;

	/** @var string|null Đường dẫn file view. */
	protected $file;

	/** @var array */
	protected $data = [];

	/** @var string|null Nội dung có sẵn, dùng thay cho file view. */
	protected $raw;

	/** @var array|null Layout mà view này kế thừa: [tên, data]. */
	protected $layout = null;

	/** @var \stdClass|null Section và stack dùng chung giữa view, layout và các view con. */
	protected $state = null;

	/** @var array Dữ liệu đã gộp của lần render hiện tại, truyền tiếp cho layout và view con. */
	protected $rendering = [];

	public function __construct(Factory $factory, $name, $file, array $data = [], $raw = null) {
		$this->factory = $factory;
		$this->name    = (string)$name;
		$this->file    = $file;
		$this->data    = $data;
		$this->raw     = $raw;
	}

	/*
	 * API bên ngoài view.
	 */

	/**
	 * @param string|array $key
	 *
	 * @return $this
	 */
	public function with($key, $value = null) {
		$this->data = array_merge($this->data, is_array($key) ? $key : [$key => $value]);
		return $this;
	}

	public function name() {
		return $this->name;
	}

	public function getName() {
		return $this->name;
	}

	public function getPath() {
		return $this->file;
	}

	public function getData() {
		return $this->data;
	}

	/**
	 * @return string
	 * @throws \Throwable
	 */
	public function render() {
		return $this->renderWith((object)['sections' => [], 'stacks' => [], 'open' => []]);
	}

	public function __toString(): string {
		return $this->render();
	}

	/*
	 * API dùng trong file view.
	 */

	/**
	 * Kế thừa layout. Nội dung của các section sẽ được layout in ra bằng yield().
	 */
	public function extends($view, array $data = []) {
		$this->layout = [$view, $data];
	}

	/**
	 * Mở section. Khi truyền $content (văn bản, sẽ được escape) thì không cần endSection().
	 */
	public function section($name, $content = null) {
		if ($content !== null) {
			$this->state->sections[$name] ??= esc_html($content);
			return;
		}
		$this->open('sections', $name);
	}

	public function endSection() {
		[$name, $content] = $this->close('sections');
		// Section của view con được ưu tiên hơn section cùng tên trong layout.
		$this->state->sections[$name] ??= $content;
	}

	/**
	 * Lấy HTML của section. $default là văn bản, sẽ được escape.
	 */
	public function yield($name, $default = '') {
		return $this->state->sections[$name] ?? esc_html($default);
	}

	public function hasSection($name) {
		return isset($this->state->sections[$name]);
	}

	public function push($name) {
		$this->open('stacks', $name);
	}

	public function endPush() {
		[$name, $content] = $this->close('stacks');
		$this->state->stacks[$name] = ($this->state->stacks[$name] ?? '') . $content;
	}

	public function stack($name) {
		return $this->state->stacks[$name] ?? '';
	}

	/**
	 * Render view con và trả về HTML. View con nhận toàn bộ biến của view hiện tại.
	 *
	 * @param string|View $view Tên view, đối tượng View, hoặc đường dẫn tuyệt đối tới file .php.
	 */
	public function include($view, array $data = []) {
		if ($view instanceof self) {
			$child       = clone $view;
			$child->data = array_merge($this->rendering, $child->data, $data);
		}
		else {
			$data = array_merge($this->rendering, $data);
			if (is_string($view) && str_ends_with($view, '.php') && is_file($view)) {
				$child = new self($this->factory, $view, $view, $data);
			}
			else {
				$child = $this->factory->make($view, $data);
			}
		}
		return $child->renderWith($this->state);
	}

	/*
	 *
	 */

	protected function renderWith($state) {
		if ($this->raw !== null) return $this->raw;

		$this->state     = $state;
		$this->layout    = null;
		$this->rendering = $this->factory->gatherData($this);

		$content = $this->evaluate();

		if (!$this->layout) return $content;

		// Nội dung nằm ngoài section được xem là section "content" nếu view không khai báo section này.
		if (!isset($state->sections['content']) && trim($content) !== '') {
			$state->sections['content'] = $content;
		}

		return $this->include($this->layout[0], $this->layout[1]);
	}

	protected function evaluate() {
		$level = ob_get_level();
		$open  = count($this->state->open);
		ob_start();

		try {
			(function() {
				// EXTR_SKIP: biến của view không được ghi đè $this.
				extract($this->rendering, EXTR_SKIP);
				include $this->file;
			})();

			if (count($this->state->open) !== $open) {
				throw new \LogicException('View [' . $this->name . ']: section/push "' . end($this->state->open)[1] . '" chưa được đóng.');
			}
		}
		catch (\Throwable $e) {
			while (ob_get_level() > $level) {
				ob_end_clean();
			}
			array_splice($this->state->open, $open);
			throw $e;
		}

		return ob_get_clean();
	}

	protected function open($type, $name) {
		$this->state->open[] = [$type, $name];
		ob_start();
	}

	protected function close($type) {
		$last = end($this->state->open);
		if (!$last || $last[0] !== $type) {
			throw new \LogicException('View [' . $this->name . ']: đóng section/push khi chưa mở.');
		}
		array_pop($this->state->open);
		return [$last[1], ob_get_clean()];
	}

}
