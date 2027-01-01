<?php

namespace WPSPCORELITE\App\Support;

/**
 * Tập thông báo lỗi theo trường, cùng API với Illuminate\Support\MessageBag.
 *
 *     $errors = $validator->errors();
 *     $errors->has('email');  $errors->first('email');  $errors->get('items.*');  $errors->all();  $errors->toArray();
 */
class MessageBag implements \Countable, \JsonSerializable, \Stringable {

	/** @var array<string, string[]> */
	protected array $messages = [];

	public function __construct(array $messages = []) {
		foreach ($messages as $key => $value) {
			$this->messages[$key] = array_values(array_unique((array)$value));
		}
	}

	public function add($key, $message): static {
		if (!in_array($message, $this->messages[$key] ?? [], true)) {
			$this->messages[$key][] = $message;
		}
		return $this;
	}

	public function merge($messages): static {
		$messages = $messages instanceof self ? $messages->toArray() : (array)$messages;
		foreach ($messages as $key => $items) {
			foreach ((array)$items as $message) {
				$this->add($key, $message);
			}
		}
		return $this;
	}

	public function keys(): array {
		return array_keys($this->messages);
	}

	/** Tất cả các trường đều có lỗi. Không truyền tham số → có bất kỳ lỗi nào. */
	public function has($key = null): bool {
		if ($key === null) {
			return $this->any();
		}
		foreach (is_array($key) ? $key : func_get_args() as $name) {
			if ($this->first($name) === '') {
				return false;
			}
		}
		return $this->any();
	}

	public function hasAny($keys = []): bool {
		foreach (is_array($keys) ? $keys : func_get_args() as $key) {
			if ($this->has($key)) {
				return true;
			}
		}
		return false;
	}

	public function missing($key): bool {
		return !$this->hasAny(is_array($key) ? $key : func_get_args());
	}

	/** Lỗi đầu tiên của trường (hoặc của tất cả). Không có → chuỗi rỗng. Xem $format ở get(). */
	public function first($key = null, $format = null): string {
		$messages = $key === null ? $this->all($format) : $this->get($key, $format);
		$first    = $messages ? reset($messages) : '';

		return (string)(is_array($first) ? reset($first) : $first);
	}

	/**
	 * Lỗi của 1 trường. Có "*" → mảng theo tên trường.
	 *
	 * $format: mẫu của từng thông báo, vd: '<li>:message</li>' (":key" là tên trường). Thông báo không được escape.
	 */
	public function get($key, $format = null): array {
		if (isset($this->messages[$key]) || !str_contains((string)$key, '*')) {
			return $this->transform($this->messages[$key] ?? [], $format, $key);
		}

		$pattern = '/^' . str_replace('\*', '.*', preg_quote($key, '/')) . '$/su';
		$found   = array_filter($this->messages, fn($name) => (bool)preg_match($pattern, (string)$name), ARRAY_FILTER_USE_KEY);

		foreach ($found as $name => $messages) {
			$found[$name] = $this->transform($messages, $format, $name);
		}
		return $found;
	}

	/** Mọi thông báo, không kèm tên trường. */
	public function all($format = null): array {
		$all = [];
		foreach ($this->messages as $key => $messages) {
			$all = array_merge($all, $this->transform($messages, $format, $key));
		}
		return $all;
	}

	/** Đặt từng thông báo vào mẫu. */
	protected function transform(array $messages, $format, $key): array {
		if (!$format || $format === ':message') {
			return $messages;
		}
		return array_map(fn($message) => str_replace([':message', ':key'], [$message, $key], $format), $messages);
	}

	public function messages(): array {
		return $this->messages;
	}

	public function getMessages(): array {
		return $this->messages;
	}

	public function toArray(): array {
		return $this->messages;
	}

	public function isEmpty(): bool {
		return !$this->any();
	}

	public function isNotEmpty(): bool {
		return $this->any();
	}

	public function any(): bool {
		return $this->count() > 0;
	}

	public function count(): int {
		return count($this->messages, COUNT_RECURSIVE) - count($this->messages);
	}

	public function jsonSerialize(): array {
		return $this->messages;
	}

	public function toJson($options = 0): string {
		return (string)json_encode($this->messages, $options);
	}

	public function __toString(): string {
		return $this->toJson();
	}

}
