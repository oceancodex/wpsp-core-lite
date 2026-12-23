<?php

namespace WPSPCORELITE\App\Validation;

/**
 * Binding 'validation' - tạo Validator, giống Illuminate\Validation\Factory.
 */
class Factory {

	/** @var array<string, array{0: callable, 1: string}> */
	protected array $extensions = [];

	public function make(array $data, array $rules, array $messages = [], array $attributes = []): Validator {
		return new Validator($data, $rules, $messages, $attributes, $this->extensions);
	}

	/**
	 * Kiểm tra và trả về các trường đã hợp lệ, ném ValidationException nếu sai.
	 */
	public function validate(array $data, array $rules, array $messages = [], array $attributes = []): array {
		return $this->make($data, $rules, $messages, $attributes)->validate();
	}

	/**
	 * Thêm rule riêng: extend('phone_vn', fn($attribute, $value, $parameters) => bool, 'Số điện thoại không hợp lệ.')
	 */
	public function extend(string $rule, callable $callback, string $message = 'The :attribute field is invalid.'): static {
		$this->extensions[strtolower($rule)] = [$callback, $message];
		return $this;
	}

}
