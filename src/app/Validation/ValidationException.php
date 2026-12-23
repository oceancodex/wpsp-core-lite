<?php

namespace WPSPCORELITE\App\Validation;

/**
 * Ném ra khi dữ liệu không hợp lệ. RouteTrait tự chuyển thành response 422 (xem respondValidationFailure()).
 */
class ValidationException extends \RuntimeException {

	public int $status = 422;

	public function __construct(protected array $errors) {
		parent::__construct(static::summarize($errors), 422);
	}

	/** Lỗi đầu tiên, kèm số lỗi còn lại: "The login field is required. (and 1 more error)". */
	protected static function summarize(array $errors): string {
		$all     = array_merge(...array_values($errors ?: [[]]));
		$message = (string)(array_shift($all) ?? 'The given data was invalid.');
		$count   = count($all);

		return $count ? $message . " (and $count more " . ($count === 1 ? 'error' : 'errors') . ')' : $message;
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

}
