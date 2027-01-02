<?php

namespace WPSPCORELITE\App\Validation;

use WPSPCORELITE\App\Http\Arr;

/**
 * Dữ liệu đã kiểm tra, trả về từ $request->safe() và $validator->safe().
 */
class ValidatedInput implements \ArrayAccess, \IteratorAggregate {

	public function __construct(protected array $input) {}

	public function all(): array {
		return $this->input;
	}

	public function toArray(): array {
		return $this->input;
	}

	/** @param array|string $keys Hỗ trợ "a.b". */
	public function only($keys): array {
		return Arr::only($this->input, is_array($keys) ? $keys : func_get_args());
	}

	/** @param array|string $keys Hỗ trợ "a.b". */
	public function except($keys): array {
		return Arr::except($this->input, is_array($keys) ? $keys : func_get_args());
	}

	/** Thêm dữ liệu không đến từ người gửi: $request->safe()->merge(['user_id' => 1])->all(). */
	public function merge(array $items): static {
		return new static(array_merge($this->input, $items));
	}

	public function has($key): bool {
		foreach (is_array($key) ? $key : func_get_args() as $name) {
			if (!Arr::has($this->input, $name)) return false;
		}
		return true;
	}

	public function input($key = null, $default = null) {
		return Arr::get($this->input, $key, $default);
	}

	public function __get($name) {
		return $this->input[$name] ?? null;
	}

	public function __isset($name): bool {
		return isset($this->input[$name]);
	}

	public function offsetExists(mixed $offset): bool {
		return isset($this->input[$offset]);
	}

	public function offsetGet(mixed $offset): mixed {
		return $this->input[$offset] ?? null;
	}

	public function offsetSet(mixed $offset, mixed $value): void {
		if ($offset === null) {
			$this->input[] = $value;
		}
		else {
			$this->input[$offset] = $value;
		}
	}

	public function offsetUnset(mixed $offset): void {
		unset($this->input[$offset]);
	}

	public function getIterator(): \ArrayIterator {
		return new \ArrayIterator($this->input);
	}

}
