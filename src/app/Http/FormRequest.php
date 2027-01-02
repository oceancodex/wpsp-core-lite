<?php

namespace WPSPCORELITE\App\Http;

use WPSPCORELITE\App\Auth\Access\AuthorizationException;
use WPSPCORELITE\App\Container;
use WPSPCORELITE\App\Validation\ValidatedInput;
use WPSPCORELITE\App\Validation\ValidationException;
use WPSPCORELITE\App\Validation\Validator;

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

	/** @var Validator|null */
	protected $validator = null;

	private bool $isResolved = false;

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

	/** Dữ liệu được kiểm tra. */
	public function validationData() {
		return $this->all();
	}

	/*
	 * Các hàm có thể khai báo lại trong class con, thứ tự chạy giống Laravel:
	 * prepareForValidation() → authorize() → rules() → withValidator($validator) → after() → passedValidation().
	 *
	 * - withValidator($validator), after(): chỉ chạy khi class con có khai báo.
	 *   after() trả về mảng callable, mỗi callable nhận $validator: fn($validator) => $validator->errors()->add('email', '...').
	 * - validator($factory): tự tạo validator thay cho rules(), messages() và attributes().
	 */

	/** Chuẩn hóa dữ liệu trước khi kiểm tra: $this->merge([...]). */
	protected function prepareForValidation() {}

	/** Chạy sau khi dữ liệu đã hợp lệ. */
	protected function passedValidation() {}

	/** @throws ValidationException */
	protected function failedValidation(Validator $validator) {
		throw ValidationException::withMessages($validator->errors()->toArray());
	}

	/** @throws AuthorizationException */
	protected function failedAuthorization() {
		throw new AuthorizationException('This action is unauthorized.');
	}

	/**
	 * @throws AuthorizationException
	 * @throws ValidationException
	 */
	public function validateResolved(): void {
		if ($this->isResolved) {
			return;
		}

		$this->validator = null;
		$this->prepareForValidation();

		if (!$this->authorize()) {
			$this->failedAuthorization();
		}

		if ($this->getValidatorInstance()->fails()) {
			$this->failedValidation($this->validator);
		}

		$this->isResolved = true;
		$this->passedValidation();
	}

	protected function getValidatorInstance() {
		if ($this->validator) {
			return $this->validator;
		}

		$container = Container::getInstance();
		$factory   = $container->make('validation');

		$this->validator = method_exists($this, 'validator')
			? $container->call($this->validator(...), ['factory' => $factory])
			: $factory->make($this->validationData(), $this->rules(), $this->messages(), $this->attributes());

		if (method_exists($this, 'withValidator')) {
			$this->withValidator($this->validator);
		}

		if (method_exists($this, 'after')) {
			$this->validator->after($container->call($this->after(...), ['validator' => $this->validator]));
		}

		return $this->validator;
	}

	public function validated(?string $key = null, $default = null) {
		$this->validator || $this->validateResolved();
		$data = $this->validator->validated();

		return $key === null ? $data : Arr::get($data, $key, $default);
	}

	/** Dữ liệu hợp lệ: safe()->only(['name']), safe()->except('role'), safe(['name']). */
	public function safe(?array $keys = null): ValidatedInput|array {
		$this->validator || $this->validateResolved();

		return $this->validator->safe($keys);
	}

}
