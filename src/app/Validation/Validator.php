<?php

namespace WPSPCORELITE\App\Validation;

use WPSPCORELITE\App\Support\MessageBag;

/**
 * Validator PHP thuần, cú pháp rule giống Laravel: 'required|email|max:100' hoặc ['required', 'regex:/a|b/', fn(...) => ...].
 *
 * Rule có sẵn:
 *   required, required_if:field,value,..., required_with:a,b, nullable, sometimes, bail, present, filled
 *   string, integer, numeric, boolean, array, accepted, date, json, email, url, ip, uuid
 *   min, max, size, between, digits, digits_between, in, not_in, same, different, confirmed
 *   regex, not_regex, alpha, alpha_num, alpha_dash, starts_with, ends_with
 *   unique:wp.table,column[,ignoreId[,idColumn]], exists:wp.table,column   (tên bảng viết không có prefix của WordPress)
 *   "wp." là tên connection của WordPress trong config/database.php của wpsp. Ở Lite có thể bỏ, nhưng giữ lại thì
 *   rule chạy nguyên vẹn trên wpsp-core.
 *
 * Closure rule: function($attribute, $value, $fail) { if (...) $fail('Thông báo lỗi'); }
 *
 * Hỗ trợ trường lồng nhau và wildcard: 'settings.logo', 'items.*.name'.
 * Rule không tồn tại → ném BadMethodCallException (giống Laravel), không âm thầm bỏ qua.
 */
class Validator {

	protected const IMPLICIT = ['required', 'required_if', 'required_with', 'accepted', 'present', 'filled'];
	protected const FLAGS    = ['nullable', 'sometimes', 'bail'];

	protected const MESSAGES = [
		'required'       => 'The :attribute field is required.',
		'required_if'    => 'The :attribute field is required.',
		'required_with'  => 'The :attribute field is required.',
		'present'        => 'The :attribute field must be present.',
		'filled'         => 'The :attribute field must have a value.',
		'string'         => 'The :attribute field must be a string.',
		'integer'        => 'The :attribute field must be an integer.',
		'numeric'        => 'The :attribute field must be a number.',
		'boolean'        => 'The :attribute field must be true or false.',
		'array'          => 'The :attribute field must be an array.',
		'accepted'       => 'The :attribute field must be accepted.',
		'date'           => 'The :attribute field must be a valid date.',
		'json'           => 'The :attribute field must be a valid JSON string.',
		'email'          => 'The :attribute field must be a valid email address.',
		'url'            => 'The :attribute field must be a valid URL.',
		'ip'             => 'The :attribute field must be a valid IP address.',
		'uuid'           => 'The :attribute field must be a valid UUID.',
		'min'            => 'The :attribute field must be at least :0.',
		'max'            => 'The :attribute field must not be greater than :0.',
		'size'           => 'The :attribute field must be :0.',
		'between'        => 'The :attribute field must be between :0 and :1.',
		'digits'         => 'The :attribute field must be :0 digits.',
		'digits_between' => 'The :attribute field must be between :0 and :1 digits.',
		'in'             => 'The selected :attribute is invalid.',
		'not_in'         => 'The selected :attribute is invalid.',
		'same'           => 'The :attribute field must match :0.',
		'different'      => 'The :attribute field and :0 must be different.',
		'confirmed'      => 'The :attribute field confirmation does not match.',
		'regex'          => 'The :attribute field format is invalid.',
		'not_regex'      => 'The :attribute field format is invalid.',
		'alpha'          => 'The :attribute field must only contain letters.',
		'alpha_num'      => 'The :attribute field must only contain letters and numbers.',
		'alpha_dash'     => 'The :attribute field must only contain letters, numbers, dashes, and underscores.',
		'starts_with'    => 'The :attribute field must start with one of the following: :values.',
		'ends_with'      => 'The :attribute field must end with one of the following: :values.',
		'unique'         => 'The :attribute has already been taken.',
		'exists'         => 'The selected :attribute is invalid.',
	];

	/** @var array<string, string[]>|null null = chưa chạy */
	protected ?array $errors = null;

	/** Trường được khai báo rule và có trong dữ liệu. */
	protected array $validated = [];

	public function __construct(
		protected array $data,
		protected array $rules,
		protected array $messages = [],
		protected array $attributes = [],
		protected array $extensions = []
	) {}

	/*
	 *
	 */

	public function passes(): bool {
		if ($this->errors === null) {
			$this->run();
		}
		return $this->errors === [];
	}

	public function fails(): bool {
		return !$this->passes();
	}

	public function errors(): MessageBag {
		$this->passes();
		return new MessageBag($this->errors);
	}

	/** @throws ValidationException */
	public function validate(): array {
		if ($this->fails()) {
			throw ValidationException::withMessages($this->errors);
		}
		return $this->validated;
	}

	/** @throws ValidationException */
	public function validated(): array {
		return $this->validate();
	}

	/*
	 *
	 */

	protected function run(): void {
		$this->errors    = [];
		$this->validated = [];

		foreach ($this->rules as $pattern => $rules) {
			$rules = $this->parseRules($rules);

			foreach ($this->expand((string)$pattern) as $attribute) {
				$this->validateAttribute($attribute, (string)$pattern, $rules);
			}
		}
	}

	protected function validateAttribute(string $attribute, string $pattern, array $rules): void {
		[$exists, $value] = $this->find($attribute);
		$names = array_column($rules, 0);

		if (in_array('sometimes', $names, true) && !$exists) {
			return;
		}

		$empty  = $this->isEmpty($value);
		$failed = false;

		foreach ($rules as [$name, $parameters]) {
			if (in_array($name, self::FLAGS, true)) {
				continue;
			}

			// Giá trị trống: chỉ rule "bắt buộc" được chạy, giống Laravel.
			$implicit = is_string($name) && in_array($name, self::IMPLICIT, true);
			if ($empty && !$implicit) {
				// "0", 0, false, [] không phải giá trị trống ở isEmpty() trừ mảng rỗng.
				if ($value !== [] || !in_array($name, ['array', 'min', 'size', 'between'], true)) {
					continue;
				}
			}

			$message = $this->check($name, $parameters, $attribute, $value, $exists, $names);

			if ($message !== null) {
				$failed = true;
				$this->errors[$attribute][] = $message;

				if ($implicit || in_array('bail', $names, true)) {
					break;
				}
			}
		}

		if (!$failed && $exists) {
			$this->put($attribute, $value);
		}
	}

	/** @return string|null Thông báo lỗi, null = hợp lệ. */
	protected function check($name, array $parameters, string $attribute, $value, bool $exists, array $names): ?string {
		if ($name instanceof \Closure) {
			$message = null;
			$name($attribute, $value, function(string $text) use (&$message) {
				$message ??= $text;
			});
			return $message === null ? null : $this->replace($message, $attribute, []);
		}

		if (isset($this->extensions[$name])) {
			[$callback, $default] = $this->extensions[$name];
			return $callback($attribute, $value, $parameters, $this) ? null : $this->message($name, $attribute, $parameters, $default);
		}

		$valid = match ($name) {
			'required'       => !$this->isEmpty($value),
			'required_if'    => !in_array($this->scalar($this->find($parameters[0] ?? '')[1]), array_slice($parameters, 1), true) || !$this->isEmpty($value),
			'required_with'  => !array_filter($parameters, fn($other) => !$this->isEmpty($this->find($other)[1])) || !$this->isEmpty($value),
			'present'        => $exists,
			'filled'         => !$exists || !$this->isEmpty($value),
			'accepted'       => in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true),
			'string'         => is_string($value),
			'integer', 'int' => filter_var($value, FILTER_VALIDATE_INT) !== false && !is_bool($value),
			'numeric'        => is_numeric($value),
			'boolean', 'bool' => in_array($value, [true, false, 0, 1, '0', '1'], true),
			'array'          => is_array($value),
			'date'           => is_string($value) && strtotime($value) !== false,
			'json'           => is_string($value) && json_validate($value),
			'email'          => is_string($value) && (function_exists('is_email') ? (bool)is_email($value) : filter_var($value, FILTER_VALIDATE_EMAIL) !== false),
			'url'            => is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false && (bool)preg_match('#^https?://#i', $value),
			'ip'             => is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false,
			'uuid'           => is_string($value) && (bool)preg_match('/^[\da-f]{8}(-[\da-f]{4}){3}-[\da-f]{12}$/iD', $value),
			'min'            => $this->sizeOf($value, $names) >= (float)$parameters[0],
			'max'            => $this->sizeOf($value, $names) <= (float)$parameters[0],
			'size'           => $this->sizeOf($value, $names) == (float)$parameters[0],
			'between'        => $this->sizeOf($value, $names) >= (float)$parameters[0] && $this->sizeOf($value, $names) <= (float)$parameters[1],
			'digits'         => is_scalar($value) && ctype_digit((string)$value) && strlen((string)$value) === (int)$parameters[0],
			'digits_between' => is_scalar($value) && ctype_digit((string)$value) && strlen((string)$value) >= (int)$parameters[0] && strlen((string)$value) <= (int)$parameters[1],
			'in'             => is_array($value)
				? !array_diff(array_map($this->scalar(...), $value), $parameters)
				: in_array($this->scalar($value), $parameters, true),
			'not_in'         => is_scalar($value) && !in_array($this->scalar($value), $parameters, true),
			'same'           => $value === $this->find($parameters[0])[1],
			'different'      => $value !== $this->find($parameters[0])[1],
			'confirmed'      => $value === $this->find($attribute . '_confirmation')[1],
			'regex'          => is_scalar($value) && preg_match($parameters[0], (string)$value) === 1,
			'not_regex'      => is_scalar($value) && preg_match($parameters[0], (string)$value) === 0,
			'alpha'          => is_string($value) && (bool)preg_match('/^[\pL\pM]+$/uD', $value),
			'alpha_num'      => is_scalar($value) && (bool)preg_match('/^[\pL\pM\pN]+$/uD', (string)$value),
			'alpha_dash'     => is_scalar($value) && (bool)preg_match('/^[\pL\pM\pN_-]+$/uD', (string)$value),
			'starts_with'    => is_string($value) && (bool)array_filter($parameters, fn($prefix) => str_starts_with($value, $prefix)),
			'ends_with'      => is_string($value) && (bool)array_filter($parameters, fn($suffix) => str_ends_with($value, $suffix)),
			'unique'         => is_scalar($value) && $this->countRows($value, $attribute, $parameters) === 0,
			'exists'         => is_scalar($value) && $this->countRows($value, $attribute, array_slice($parameters, 0, 2)) > 0,
			default          => throw new \BadMethodCallException('Validation rule [' . $name . '] does not exist.'),
		};

		// Chuỗi đếm theo ký tự, mảng đếm theo phần tử → thêm đơn vị vào thông báo mặc định.
		$unit = '';
		if (in_array($name, ['min', 'max', 'size', 'between'], true)) {
			$unit = is_array($value) ? ' items' : (is_string($value) && !array_intersect(['numeric', 'integer', 'int'], array_filter($names, 'is_string')) ? ' characters' : '');
		}

		return $valid ? null : $this->message($name, $attribute, $parameters, isset(self::MESSAGES[$name]) ? rtrim(self::MESSAGES[$name], '.') . $unit . '.' : null);
	}

	/**
	 * Độ lớn: số → giá trị (khi có rule numeric / integer hoặc kiểu int, float), chuỗi → số ký tự, mảng → số phần tử.
	 */
	protected function sizeOf($value, array $names): float {
		if (is_array($value)) {
			return count($value);
		}
		if (is_int($value) || is_float($value) || (is_numeric($value) && array_intersect(['numeric', 'integer', 'int'], array_filter($names, 'is_string')))) {
			return (float)$value;
		}
		return mb_strlen($this->scalar($value));
	}

	/**
	 * Đếm dòng trùng giá trị. Tên bảng / cột do dev khai báo trong rule, chỉ nhận [A-Za-z0-9_].
	 */
	protected function countRows($value, string $attribute, array $parameters): int {
		global $wpdb;

		$table    = preg_replace('/^wp\./', '', $parameters[0] ?? '');
		$column   = $parameters[1] ?? $attribute;
		$ignore   = $parameters[2] ?? null;
		$idColumn = $parameters[3] ?? 'id';

		foreach ([$table, $column, $idColumn] as $identifier) {
			if (!preg_match('/^\w+$/D', $identifier)) {
				throw new \InvalidArgumentException('Invalid table or column name in unique / exists rule: [' . $identifier . '].');
			}
		}

		// Bảng lõi dùng $wpdb->users... (đúng cả multisite), bảng khác tự thêm prefix.
		$table = in_array($table, $wpdb->tables('all', false), true)
			? $wpdb->{$table}
			: (str_starts_with($table, $wpdb->prefix) ? $table : $wpdb->prefix . $table);

		$sql  = 'SELECT COUNT(*) FROM %i WHERE %i = %s';
		$args = [$table, $column, (string)$value];

		if ($ignore !== null && $ignore !== '' && strtoupper((string)$ignore) !== 'NULL') {
			$sql   .= ' AND %i <> %s';
			$args[] = $idColumn;
			$args[] = (string)$ignore;
		}

		$count = $wpdb->get_var($wpdb->prepare($sql, $args));

		// Truy vấn lỗi (sai tên bảng / cột) phải báo ra, không được coi là "chưa tồn tại".
		if ($count === null) {
			throw new \RuntimeException('Validation query failed: ' . $wpdb->last_error);
		}

		return (int)$count;
	}

	/*
	 * Thông báo lỗi.
	 */

	protected function message(string $name, string $attribute, array $parameters, ?string $default = null): string {
		$message = $this->messages[$attribute . '.' . $name]
			?? $this->messages[$this->wildcard($attribute) . '.' . $name]
			?? $this->messages[$name]
			?? $default
			?? 'The :attribute field is invalid.';

		return $this->replace($message, $attribute, $parameters);
	}

	protected function replace(string $message, string $attribute, array $parameters): string {
		$label   = $this->attributes[$attribute] ?? $this->attributes[$this->wildcard($attribute)] ?? str_replace('_', ' ', $attribute);
		$replace = [':attribute' => $label, ':values' => implode(', ', $parameters)];

		foreach (array_values($parameters) as $i => $parameter) {
			$replace[':' . $i] = (string)$parameter;
		}

		// Tên giống Laravel cho message tự viết.
		$replace += [':min' => $parameters[0] ?? '', ':max' => $parameters[1] ?? $parameters[0] ?? '', ':size' => $parameters[0] ?? '', ':other' => $parameters[0] ?? ''];

		return strtr($message, $replace);
	}

	protected function wildcard(string $attribute): string {
		return preg_replace('/(?<=\.|^)\d+(?=\.|$)/', '*', $attribute);
	}

	/*
	 * Dữ liệu.
	 */

	/** @return array<array{0: string|\Closure, 1: array}> */
	protected function parseRules($rules): array {
		$rules  = is_string($rules) ? explode('|', $rules) : (is_array($rules) ? $rules : [$rules]);
		$parsed = [];

		foreach ($rules as $rule) {
			if ($rule instanceof \Closure) {
				$parsed[] = [$rule, []];
				continue;
			}

			[$name, $parameters] = array_pad(explode(':', trim((string)$rule), 2), 2, null);
			$name = strtolower($name);

			if ($name === '') {
				continue;
			}

			// Pattern có thể chứa dấu phẩy.
			$parsed[] = [$name, $parameters === null ? [] : (in_array($name, ['regex', 'not_regex'], true) ? [$parameters] : str_getcsv($parameters, ',', '"', ''))];
		}

		return $parsed;
	}

	/** 'items.*.name' → ['items.0.name', 'items.1.name'] */
	protected function expand(string $pattern): array {
		if (!str_contains($pattern, '*')) {
			return [$pattern];
		}

		$paths = [''];

		foreach (explode('.', $pattern) as $segment) {
			$next = [];
			foreach ($paths as $path) {
				if ($segment !== '*') {
					$next[] = ltrim($path . '.' . $segment, '.');
					continue;
				}
				$items = $path === '' ? $this->data : $this->find($path)[1];
				foreach (is_array($items) ? array_keys($items) : [] as $key) {
					$next[] = ltrim($path . '.' . $key, '.');
				}
			}
			$paths = $next;
		}

		return $paths;
	}

	/** @return array{0: bool, 1: mixed} [có tồn tại?, giá trị] */
	protected function find(string $attribute): array {
		if (array_key_exists($attribute, $this->data)) {
			return [true, $this->data[$attribute]];
		}

		$value = $this->data;
		foreach (explode('.', $attribute) as $segment) {
			if (!is_array($value) || !array_key_exists($segment, $value)) {
				return [false, null];
			}
			$value = $value[$segment];
		}
		return [true, $value];
	}

	protected function put(string $attribute, $value): void {
		$target = &$this->validated;
		foreach (explode('.', $attribute) as $segment) {
			if (!isset($target[$segment]) || !is_array($target[$segment])) {
				$target[$segment] = [];
			}
			$target = &$target[$segment];
		}
		$target = $value;
	}

	protected function isEmpty($value): bool {
		return $value === null || $value === [] || (is_string($value) && trim($value) === '');
	}

	protected function scalar($value): string {
		return is_scalar($value) ? (string)$value : '';
	}

}
