<?php

namespace WPSPCORELITE\App\Http;

use WPSPCORELITE\App\Auth\Access\AuthorizationException;

/**
 * FormRequest không cần Illuminate. Type-hint class con trong action của route là dữ liệu được kiểm tra trước khi action chạy:
 *
 *     class UsersUpdateRequest extends FormRequest {
 *         public function authorize(): bool { return current_user_can('edit_users'); }
 *         public function rules(): array { return ['name' => 'required|string|max:50']; }
 *     }
 *
 *     public function update(UsersUpdateRequest $request) { $data = $request->validated(); }
 *
 * Sai dữ liệu → 422, authorize() trả false → 403.
 */
abstract class FormRequest extends Request {

	private ?array $validatedData = null;

	public function authorize(): bool {
		return true;
	}

	abstract public function rules(): array;

	public function messages(): array {
		return [];
	}

	public function attributes(): array {
		return [];
	}

	/** Chuẩn hóa dữ liệu trước khi kiểm tra: $this->merge([...]). */
	protected function prepareForValidation(): void {}

	/**
	 * @throws AuthorizationException
	 * @throws \WPSPCORELITE\App\Validation\ValidationException
	 */
	public function validateResolved(): void {
		if ($this->validatedData !== null) {
			return;
		}

		if (!$this->authorize()) {
			throw new AuthorizationException('This action is unauthorized.');
		}

		$this->prepareForValidation();
		$this->validatedData = $this->validate($this->rules(), $this->messages(), $this->attributes());
	}

	public function validated(?string $key = null, $default = null) {
		$this->validateResolved();
		return $key === null ? $this->validatedData : Arr::get($this->validatedData, $key, $default);
	}

}
