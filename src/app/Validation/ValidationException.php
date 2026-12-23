<?php

namespace WPSPCORELITE\App\Validation;

/**
 * Ném ra khi dữ liệu không hợp lệ. RouteTrait tự chuyển thành response 422 (xem respondValidationFailure()).
 */
class ValidationException extends \RuntimeException {

	public int $status = 422;

	public function __construct(protected array $errors, protected array $data = []) {
		$all = array_merge(...array_values($errors ?: [['The given data was invalid.']]));
		parent::__construct((string)($all[0] ?? 'The given data was invalid.'), 422);
	}

	/**
	 * Tự báo lỗi từ code: throw ValidationException::withMessages(['email' => 'Email đã tồn tại.']);
	 */
	public static function withMessages(array $messages): static {
		return new static(array_map(fn($message) => array_values((array)$message), $messages));
	}

	/** @return array<string, string[]> */
	public function errors(): array {
		return $this->errors;
	}

	public function data(): array {
		return $this->data;
	}

}
