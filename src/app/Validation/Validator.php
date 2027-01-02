<?php

namespace WPSPCORELITE\App\Validation;

use WPSPCORELITE\App\Http\UploadedFile;
use WPSPCORELITE\App\Support\MessageBag;

/**
 * Validator PHP thuần, cú pháp rule giống Laravel: 'required|email|max:100' hoặc ['required', 'regex:/a|b/', fn(...) => ...].
 *
 * Rule có sẵn:
 *   nullable, sometimes, bail, filled
 *   required, required_if:field,value,..., required_unless, required_with:a,b, required_with_all, required_without,
 *   required_without_all, required_if_accepted:field, required_if_declined:field
 *   present, missing, prohibited, exclude và các dạng _if, _unless, _with... của chúng như Laravel; prohibits:a,b
 *   accepted, accepted_if:field,value, declined, declined_if:field,value
 *   string, integer, numeric, decimal:min,max, boolean, array[:key,...], list, json, email, url[:https], active_url
 *   ip, ipv4, ipv6, mac_address, uuid, ulid, timezone, hex_color, base64, encoding:utf-8, ascii, lowercase, uppercase
 *   min, max, size, between, gt:field, gte, lt, lte, multiple_of, digits, digits_between, min_digits, max_digits
 *   date, date_format:Y-m-d, date_equals, after:tomorrow|field, after_or_equal, before, before_or_equal
 *   in, not_in, in_array:other.*, distinct[:strict,ignore_case], contains, doesnt_contain, required_array_keys, in_array_keys
 *   same, different, confirmed, current_password
 *   regex, not_regex, alpha, alpha_num, alpha_dash, starts_with, ends_with, doesnt_start_with, doesnt_end_with
 *   file, image, mimes:pdf,docx, mimetypes:video/*, extensions:jpg,png, dimensions:min_width=100,ratio=3/2
 *   (min, max, size, between, gt... của tệp tính bằng kilobyte, vd: 'avatar' => 'required|image|max:2048')
 *   unique:wp.table,column[,ignoreId[,idColumn]], exists:wp.table,column   (tên bảng viết không có prefix của WordPress)
 *   "wp." là tên connection của WordPress trong config/database.php của wpsp. Ở Lite có thể bỏ, nhưng giữ lại thì
 *   rule chạy nguyên vẹn trên wpsp-core.
 *
 * Closure rule: function($attribute, $value, $fail) { if (...) $fail('Thông báo lỗi'); }
 *
 * Trường có giá trị null phải khai báo "nullable", nếu không các rule khác (string, integer...) vẫn kiểm tra null.
 *
 * Hỗ trợ trường lồng nhau và wildcard: 'settings.logo', 'items.*.name'.
 * Đã khai báo trường con thì validated() chỉ có các trường con đó: ['user' => 'array', 'user.name' => 'required']
 * không trả về 'user.is_admin' do khách tự gửi thêm.
 * Rule không tồn tại → ném BadMethodCallException (giống Laravel), không âm thầm bỏ qua.
 */
class Validator {

	/** Rule vẫn chạy khi trường trống hoặc không có. */
	protected const IMPLICIT = [
		'required', 'required_if', 'required_unless', 'required_with', 'required_with_all', 'required_without', 'required_without_all',
		'required_if_accepted', 'required_if_declined', 'accepted', 'accepted_if', 'declined', 'declined_if', 'filled',
		'present', 'present_if', 'present_unless', 'present_with', 'present_with_all',
		'missing', 'missing_if', 'missing_unless', 'missing_with', 'missing_with_all',
	];
	protected const FLAGS    = ['nullable', 'sometimes', 'bail'];

	/** Trường bị loại thì bỏ qua các rule còn lại và không có trong validated(). */
	protected const EXCLUDE = ['exclude', 'exclude_if', 'exclude_unless', 'exclude_with', 'exclude_without'];

	/** Có rule này thì min, max, gt... so sánh giá trị số, không đếm ký tự. */
	protected const NUMERIC = ['numeric', 'integer', 'int', 'decimal'];

	/** Có rule này thì tệp tải lên bị lỗi (vd: lớn hơn upload_max_filesize) là không hợp lệ. */
	protected const FILE = ['file', 'image', 'mimes', 'mimetypes', 'extensions', 'dimensions', 'encoding', 'min', 'max', 'size', 'between'];

	/** Tham số là tên trường khác: 'required_if:items.*.type,a' → "*" là cùng phần tử với trường đang kiểm tra. */
	protected const DEPENDENT = '/^(required|present|missing|prohibited|exclude|accepted|declined)_(if|unless|with)|^(prohibits|same|different|gte?|lte?|after|before)$|^(after|before)_or_equal$|^date_equals$/';

	/** Số tham số bắt buộc. */
	protected const PARAMETERS = [
		'required_if' => 2, 'required_unless' => 2, 'required_if_accepted' => 1, 'required_if_declined' => 1,
		'accepted_if' => 2, 'declined_if' => 2, 'present_if' => 2, 'present_unless' => 2, 'present_with' => 1, 'present_with_all' => 1,
		'missing_if' => 2, 'missing_unless' => 2, 'missing_with' => 1, 'missing_with_all' => 1,
		'prohibited_if' => 2, 'prohibited_unless' => 2, 'prohibited_if_accepted' => 1, 'prohibited_if_declined' => 1,
		'exclude_if' => 2, 'exclude_unless' => 2, 'exclude_with' => 1, 'exclude_without' => 1,
		'min' => 1, 'max' => 1, 'size' => 1, 'between' => 2, 'gt' => 1, 'gte' => 1, 'lt' => 1, 'lte' => 1, 'multiple_of' => 1, 'decimal' => 1,
		'digits' => 1, 'digits_between' => 2, 'min_digits' => 1, 'max_digits' => 1, 'date_format' => 1, 'date_equals' => 1,
		'after' => 1, 'after_or_equal' => 1, 'before' => 1, 'before_or_equal' => 1, 'in_array' => 1, 'same' => 1, 'different' => 1,
		'regex' => 1, 'not_regex' => 1, 'encoding' => 1, 'dimensions' => 1, 'unique' => 1, 'exists' => 1,
	];

	protected const MESSAGES = [
		'required'       => 'The :attribute field is required.',
		'required_if'    => 'The :attribute field is required when :other is :value.',
		'required_with'  => 'The :attribute field is required when :values is present.',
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

		'required_unless'        => 'The :attribute field is required unless :other is in :values.',
		'required_with_all'      => 'The :attribute field is required when :values are present.',
		'required_without'       => 'The :attribute field is required when :values is not present.',
		'required_without_all'   => 'The :attribute field is required when none of :values are present.',
		'required_if_accepted'   => 'The :attribute field is required when :other is accepted.',
		'required_if_declined'   => 'The :attribute field is required when :other is declined.',
		'accepted_if'            => 'The :attribute field must be accepted when :other is :value.',
		'declined'               => 'The :attribute field must be declined.',
		'declined_if'            => 'The :attribute field must be declined when :other is :value.',
		'present_if'             => 'The :attribute field must be present when :other is :value.',
		'present_unless'         => 'The :attribute field must be present unless :other is :value.',
		'present_with'           => 'The :attribute field must be present when :values is present.',
		'present_with_all'       => 'The :attribute field must be present when :values are present.',
		'missing'                => 'The :attribute field must be missing.',
		'missing_if'             => 'The :attribute field must be missing when :other is :value.',
		'missing_unless'         => 'The :attribute field must be missing unless :other is :value.',
		'missing_with'           => 'The :attribute field must be missing when :values is present.',
		'missing_with_all'       => 'The :attribute field must be missing when :values are present.',
		'prohibited'             => 'The :attribute field is prohibited.',
		'prohibited_if'          => 'The :attribute field is prohibited when :other is :value.',
		'prohibited_unless'      => 'The :attribute field is prohibited unless :other is in :values.',
		'prohibited_if_accepted' => 'The :attribute field is prohibited when :other is accepted.',
		'prohibited_if_declined' => 'The :attribute field is prohibited when :other is declined.',
		'prohibits'              => 'The :attribute field prohibits :other from being present.',
		'decimal'                => 'The :attribute field must have :decimal decimal places.',
		'multiple_of'            => 'The :attribute field must be a multiple of :value.',
		'gt'                     => 'The :attribute field must be greater than :value.',
		'gte'                    => 'The :attribute field must be greater than or equal to :value.',
		'lt'                     => 'The :attribute field must be less than :value.',
		'lte'                    => 'The :attribute field must be less than or equal to :value.',
		'min_digits'             => 'The :attribute field must have at least :min digits.',
		'max_digits'             => 'The :attribute field must not have more than :max digits.',
		'array_keys'             => 'The :attribute field must only contain the following keys: :values.',
		'list'                   => 'The :attribute field must be a list.',
		'contains'               => 'The :attribute field is missing a required value.',
		'doesnt_contain'         => 'The :attribute field must not contain any of the following: :values.',
		'required_array_keys'    => 'The :attribute field must contain entries for: :values.',
		'in_array_keys'          => 'The :attribute field must contain at least one of the following keys: :values.',
		'in_array'               => 'The :attribute field must exist in :other.',
		'distinct'               => 'The :attribute field has a duplicate value.',
		'date_format'            => 'The :attribute field must match the format :format.',
		'date_equals'            => 'The :attribute field must be a date equal to :date.',
		'after'                  => 'The :attribute field must be a date after :date.',
		'after_or_equal'         => 'The :attribute field must be a date after or equal to :date.',
		'before'                 => 'The :attribute field must be a date before :date.',
		'before_or_equal'        => 'The :attribute field must be a date before or equal to :date.',
		'active_url'             => 'The :attribute field must be a valid URL.',
		'ipv4'                   => 'The :attribute field must be a valid IPv4 address.',
		'ipv6'                   => 'The :attribute field must be a valid IPv6 address.',
		'mac_address'            => 'The :attribute field must be a valid MAC address.',
		'ulid'                   => 'The :attribute field must be a valid ULID.',
		'timezone'               => 'The :attribute field must be a valid timezone.',
		'hex_color'              => 'The :attribute field must be a valid hexadecimal color.',
		'base64'                 => 'The :attribute field must be a valid Base64 string.',
		'encoding'               => 'The :attribute field must be encoded in :values.',
		'ascii'                  => 'The :attribute field must only contain single-byte alphanumeric characters and symbols.',
		'lowercase'              => 'The :attribute field must be lowercase.',
		'uppercase'              => 'The :attribute field must be uppercase.',
		'doesnt_start_with'      => 'The :attribute field must not start with one of the following: :values.',
		'doesnt_end_with'        => 'The :attribute field must not end with one of the following: :values.',
		'current_password'       => 'The password is incorrect.',
		'uploaded'               => 'The :attribute failed to upload.',
		'file'                   => 'The :attribute field must be a file.',
		'image'                  => 'The :attribute field must be an image.',
		'mimes'                  => 'The :attribute field must be a file of type: :values.',
		'mimetypes'              => 'The :attribute field must be a file of type: :values.',
		'extensions'             => 'The :attribute field must have one of the following extensions: :values.',
		'dimensions'             => 'The :attribute field has invalid image dimensions.',
	];

	/** @var array<string, string[]>|null null = chưa chạy */
	protected ?array $errors = null;

	/** Lỗi sau khi kiểm tra xong. after() và nơi gọi thêm lỗi được: $validator->errors()->add('email', '...'). */
	protected ?MessageBag $messageBag = null;

	/** @var callable[] */
	protected array $after = [];

	/** Trường được khai báo rule và có trong dữ liệu. */
	protected array $validated = [];

	/** Trường bị loại bởi rule exclude, exclude_if... */
	protected array $excluded = [];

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
		return $this->messageBag ? $this->messageBag->isEmpty() : $this->errors === [];
	}

	public function fails(): bool {
		return !$this->passes();
	}

	public function errors(): MessageBag {
		$this->passes();
		return $this->messageBag ?? new MessageBag($this->errors);
	}

	/**
	 * Kiểm tra thêm sau khi mọi rule đã chạy, kể cả khi đã có lỗi:
	 *
	 *     $validator->after(fn($validator) => $validator->errors()->add('email', 'Email đã bị khoá.'));
	 *
	 * $callback: một callable, hoặc mảng gồm callable và object có after() hay __invoke().
	 */
	public function after($callback): static {
		if (is_array($callback) && !is_callable($callback)) {
			foreach ($callback as $item) {
				$this->after(is_object($item) && method_exists($item, 'after') ? $item->after(...) : $item);
			}
			return $this;
		}

		$this->after[] = $callback;

		// Đã kiểm tra xong từ trước: lần sau kiểm tra lại từ đầu.
		if ($this->messageBag) {
			$this->errors = $this->messageBag = null;
		}

		return $this;
	}

	/** @throws ValidationException */
	public function validate(): array {
		if ($this->fails()) {
			throw ValidationException::withMessages($this->errors()->toArray());
		}
		return $this->validated;
	}

	/** @throws ValidationException */
	public function validated(): array {
		return $this->validate();
	}

	/**
	 * Dữ liệu hợp lệ: safe()->only(['name']), safe()->except('role'), safe(['name']).
	 *
	 * @throws ValidationException
	 */
	public function safe(?array $keys = null): ValidatedInput|array {
		$input = new ValidatedInput($this->validated());

		return $keys === null ? $input : $input->only($keys);
	}

	/*
	 *
	 */

	protected function run(): void {
		$this->errors    = [];
		$this->validated = [];
		$this->excluded  = [];
		$checked         = [];

		foreach ($this->rules as $pattern => $rules) {
			$rules = $this->parseRules($rules);

			foreach ($this->expand((string)$pattern) as $attribute) {
				$this->validateAttribute($attribute, (string)$pattern, $rules);
				$checked[$attribute] = [...$checked[$attribute] ?? [], ...$rules];
			}
		}

		if (!$this->errors) {
			$this->collectValidated($checked);
		}

		$this->messageBag = new MessageBag($this->errors);

		foreach ($this->after as $callback) {
			$callback($this);
		}
	}

	/**
	 * Dữ liệu hợp lệ: chỉ gồm các trường có khai báo rule.
	 *
	 * @param array<string, array> $checked [trường => rule]
	 */
	protected function collectValidated(array $checked): void {
		$checked = array_filter($checked, fn($attribute) => !$this->isUnderExcluded((string)$attribute), ARRAY_FILTER_USE_KEY);
		$parents = [];

		foreach ($checked as $attribute => $rules) {
			$parent = (string)$attribute;
			while (($dot = strrpos($parent, '.')) !== false) {
				$parent           = substr($parent, 0, $dot);
				$parents[$parent] = true;
			}
		}

		foreach ($checked as $attribute => $rules) {
			[$exists, $value] = $this->find((string)$attribute);

			// Trường cha "array" chỉ kiểm tra kiểu dữ liệu, nội dung lấy theo từng trường con đã khai báo (giống Laravel).
			// Nếu lấy cả mảng, khách gửi thêm khoá nào thì khoá đó cũng lọt vào dữ liệu "hợp lệ".
			$isContainer = $value !== null && isset($parents[$attribute])
				&& (in_array(['array', []], $rules, true) || in_array(['list', []], $rules, true));

			if ($exists && !$isContainer) {
				$this->put((string)$attribute, $value);
			}
		}

		foreach ($this->excluded as $attribute) {
			$this->forget($attribute);
		}
	}

	/** Trường này, hoặc trường cha của nó, đã bị loại bởi rule exclude, exclude_if... */
	protected function isUnderExcluded(string $attribute): bool {
		foreach ($this->excluded as $excluded) {
			if (str_starts_with($attribute . '.', $excluded . '.')) {
				return true;
			}
		}
		return false;
	}

	protected function validateAttribute(string $attribute, string $pattern, array $rules): void {
		[$exists, $value] = $this->find($attribute);
		$names = array_column($rules, 0);

		if (in_array('sometimes', $names, true) && !$exists) {
			return;
		}

		if ($this->isUnderExcluded($attribute)) {
			return;
		}

		// Trường không có, hoặc là chuỗi trống: chỉ rule "bắt buộc" được chạy, giống Laravel.
		// null và mảng rỗng vẫn phải qua mọi rule, nếu không {"name": null} hay {"name": []} sẽ lọt qua rule "string".
		$skip = !$exists
			|| (is_string($value) && trim($value) === '')
			|| ($value === null && in_array('nullable', $names, true));
		$failed = false;

		foreach ($rules as [$name, $parameters]) {
			if (in_array($name, self::FLAGS, true)) {
				continue;
			}

			if (is_string($name)) {
				$parameters = $this->resolveParameters($name, $parameters, $attribute, $pattern);

				if (in_array($name, self::EXCLUDE, true)) {
					if ($this->isExcluded($name, $parameters)) {
						$this->excluded[] = $attribute;
						return;
					}
					continue;
				}
			}

			// Tệp tải lên không trọn vẹn: các rule khác không còn ý nghĩa.
			if ($value instanceof UploadedFile && !$value->isValid() && array_intersect([...self::FILE, ...self::IMPLICIT], array_filter($names, 'is_string'))) {
				$this->errors[$attribute][] = $this->message('uploaded', $attribute, [], self::MESSAGES['uploaded']);
				return;
			}

			$implicit = is_string($name) && in_array($name, self::IMPLICIT, true);
			if ($skip && !$implicit) {
				continue;
			}

			// Giá trị đã sai thì không cần truy vấn CSDL.
			if ($failed && in_array($name, ['unique', 'exists'], true)) {
				continue;
			}

			$message = $this->check($name, $parameters, $attribute, $value, $exists, $names, $pattern);

			if ($message !== null) {
				$failed = true;
				$this->errors[$attribute][] = $message;

				if ($implicit || in_array('bail', $names, true)) {
					break;
				}
			}
		}
	}

	/** @return string|null Thông báo lỗi, null = hợp lệ. */
	protected function check($name, array $parameters, string $attribute, $value, bool $exists, array $names, string $pattern): ?string {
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

		$filled = !$this->isEmpty($value);
		$given  = fn() => count(array_filter($parameters, fn($other) => !$this->isEmpty($this->find($other)[1]))); // Số trường khác có giá trị.
		$exist  = fn() => count(array_filter($parameters, fn($other) => $this->find($other)[0]));                  // Số trường khác có trong dữ liệu.
		$total  = count($parameters);
		$other  = $parameters[0] ?? '';
		$isText = is_string($value) || is_int($value) || is_float($value);

		$valid = match ($name) {
			'required'               => $filled,
			'required_if'            => $filled || !$this->find($other)[0] || !$this->otherIs($parameters),
			'required_unless'        => $filled || $this->otherIs($parameters),
			'required_with'          => $filled || $given() === 0,
			'required_with_all'      => $filled || $given() < $total,
			'required_without'       => $filled || $given() === $total,
			'required_without_all'   => $filled || $given() > 0,
			'required_if_accepted'   => $filled || !$this->isAccepted($this->find($other)[1]),
			'required_if_declined'   => $filled || !$this->isDeclined($this->find($other)[1]),
			'present'                => $exists,
			'present_if'             => $exists || !$this->otherIs($parameters),
			'present_unless'         => $exists || $this->otherIs($parameters),
			'present_with'           => $exists || $exist() === 0,
			'present_with_all'       => $exists || $exist() < $total,
			'missing'                => !$exists,
			'missing_if'             => !$exists || !$this->otherIs($parameters),
			'missing_unless'         => !$exists || $this->otherIs($parameters),
			'missing_with'           => !$exists || $exist() === 0,
			'missing_with_all'       => !$exists || $exist() < $total,
			'prohibited'             => !$filled,
			'prohibited_if'          => !$filled || !$this->otherIs($parameters),
			'prohibited_unless'      => !$filled || $this->otherIs($parameters),
			'prohibited_if_accepted' => !$filled || !$this->isAccepted($this->find($other)[1]),
			'prohibited_if_declined' => !$filled || !$this->isDeclined($this->find($other)[1]),
			'prohibits'              => !$filled || $given() === 0,
			'filled'                 => !$exists || $filled,
			'accepted'               => $this->isAccepted($value),
			'accepted_if'            => $this->isAccepted($value) || !$this->otherIs($parameters),
			'declined'               => $this->isDeclined($value),
			'declined_if'            => $this->isDeclined($value) || !$this->otherIs($parameters),

			'string'         => is_string($value) && mb_check_encoding($value, 'UTF-8'), // Database không lưu được chuỗi sai UTF-8.
			// "strict": giá trị phải đúng kiểu, vd: "integer:strict" không nhận chuỗi "5".
			'integer', 'int' => $other === 'strict' ? is_int($value) : filter_var($value, FILTER_VALIDATE_INT) !== false && !is_bool($value),
			'numeric'        => is_numeric($value) && !($other === 'strict' && is_string($value)),
			'boolean', 'bool' => in_array($value, $other === 'strict' ? [true, false] : [true, false, 0, 1, '0', '1'], true),
			'array'          => is_array($value) && (!$parameters || !array_diff_key($value, array_flip($parameters))),
			'date'           => $this->isDate($value),
			'json'           => is_string($value) && json_validate($value),
			'email'          => is_string($value) && (function_exists('is_email') ? (bool)is_email($value) : filter_var($value, FILTER_VALIDATE_EMAIL) !== false),
			'url'            => is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false && (bool)preg_match('#^(' . ($parameters ? implode('|', array_map('preg_quote', $parameters)) : 'https?') . ')://#i', $value),
			'ip'             => is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false,
			'uuid'           => is_string($value) && (bool)preg_match('/^[\da-f]{8}(-[\da-f]{4}){3}-[\da-f]{12}$/iD', $value),
			'min'            => $this->sizeOf($value, $names) >= (float)$parameters[0],
			'max'            => $this->sizeOf($value, $names) <= (float)$parameters[0],
			'size'           => $this->sizeOf($value, $names) == (float)$parameters[0],
			'between'        => $this->sizeOf($value, $names) >= (float)$parameters[0] && $this->sizeOf($value, $names) <= (float)$parameters[1],
			'digits'         => is_scalar($value) && ctype_digit((string)$value) && strlen((string)$value) === (int)$parameters[0],
			'digits_between' => is_scalar($value) && ctype_digit((string)$value) && strlen((string)$value) >= (int)$parameters[0] && strlen((string)$value) <= (int)$parameters[1],
			'in'             => is_array($value) // Chỉ nhận mảng khi trường có rule "array", giống Laravel.
				? in_array('array', $names, true) && !array_diff(array_map($this->scalar(...), $value), $parameters)
				: in_array($this->scalar($value), $parameters, true),
			'not_in'         => is_array($value)
				? !array_intersect(array_map($this->scalar(...), $value), $parameters)
				: ($value === null || is_scalar($value)) && !in_array($this->scalar($value), $parameters, true),
			'same'           => $value === $this->find($parameters[0])[1],
			'different'      => $value !== $this->find($parameters[0])[1],
			'confirmed'      => $value === $this->find($parameters[0] ?? $attribute . '_confirmation')[1],
			'regex'          => is_scalar($value) && preg_match($parameters[0], (string)$value) === 1,
			'not_regex'      => is_scalar($value) && preg_match($parameters[0], (string)$value) === 0,
			'alpha'          => is_string($value) && (bool)preg_match($other === 'ascii' ? '/^[a-z]+$/iD' : '/^[\pL\pM]+$/uD', $value),
			'alpha_num'      => is_scalar($value) && (bool)preg_match($other === 'ascii' ? '/^[a-z0-9]+$/iD' : '/^[\pL\pM\pN]+$/uD', (string)$value),
			'alpha_dash'     => is_scalar($value) && (bool)preg_match($other === 'ascii' ? '/^[a-z0-9_-]+$/iD' : '/^[\pL\pM\pN_-]+$/uD', (string)$value),
			'starts_with'    => is_string($value) && (bool)array_filter($parameters, fn($prefix) => str_starts_with($value, $prefix)),
			'ends_with'      => is_string($value) && (bool)array_filter($parameters, fn($suffix) => str_ends_with($value, $suffix)),
			'unique'         => ($value === null || is_scalar($value)) && $this->countRows($value, $attribute, $parameters) === 0,
			'exists'         => $value === [] || ($value === null || is_scalar($value)) && $this->countRows($value, $attribute, array_slice($parameters, 0, 2)) > 0,

			'doesnt_start_with'   => $isText && !array_filter($parameters, fn($prefix) => str_starts_with((string)$value, $prefix)),
			'doesnt_end_with'     => $isText && !array_filter($parameters, fn($suffix) => str_ends_with((string)$value, $suffix)),
			'lowercase'           => is_string($value) && mb_strtolower($value, 'UTF-8') === $value,
			'uppercase'           => is_string($value) && mb_strtoupper($value, 'UTF-8') === $value,
			'ascii'               => is_string($value) && !preg_match('/[^\x00-\x7F]/', $value),
			'encoding'            => $value === null || mb_check_encoding($value instanceof UploadedFile ? $value->getContent() : $value, $other),
			'base64'              => is_string($value) && base64_encode((string)base64_decode($value, true)) === $value,
			'hex_color'           => is_string($value) && (bool)preg_match('/^#(?:(?:[\da-f]{3}){1,2}|(?:[\da-f]{4}){1,2})$/iD', $value),
			'ulid'                => is_string($value) && (bool)preg_match('/^[0-7][\dA-HJKMNP-TV-Z]{25}$/iD', $value),
			'ipv4'                => is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
			'ipv6'                => is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
			'mac_address'         => is_string($value) && filter_var($value, FILTER_VALIDATE_MAC) !== false,
			'timezone'            => in_array($value, timezone_identifiers_list(constant('DateTimeZone::' . strtoupper($other ?: 'ALL')), $parameters[1] ?? null), true),
			'active_url'          => is_string($value) && ($host = parse_url($value, PHP_URL_HOST)) && (checkdnsrr($host . '.', 'A') || checkdnsrr($host . '.', 'AAAA')),
			'current_password'    => is_string($value) && is_user_logged_in() && wp_check_password($value, wp_get_current_user()->user_pass, get_current_user_id()),
			'decimal'             => is_numeric($value) && preg_match('/^[+-]?\d*\.?(\d*)$/D', (string)$value, $match)
				&& strlen($match[1]) >= (int)$other && strlen($match[1]) <= (int)($parameters[1] ?? $other),
			'multiple_of'         => is_numeric($value) && is_numeric($other) && (float)$other != 0 && abs($value / $other - round($value / $other)) < 1e-9,
			'min_digits'          => $isText && ctype_digit((string)$value) && strlen((string)$value) >= (int)$other,
			'max_digits'          => $isText && ctype_digit((string)$value) && strlen((string)$value) <= (int)$other,
			'gt'                  => ($compared = $this->compareSize($value, $other, $names)) !== null && $compared > 0,
			'gte'                 => ($compared = $this->compareSize($value, $other, $names)) !== null && $compared >= 0,
			'lt'                  => ($compared = $this->compareSize($value, $other, $names)) !== null && $compared < 0,
			'lte'                 => ($compared = $this->compareSize($value, $other, $names)) !== null && $compared <= 0,

			'date_format'         => $isText && (bool)array_filter($parameters, fn($format) => $this->matchesDateFormat((string)$value, $format)),
			'after'               => $this->compareDates($attribute, $value, $other, '>'),
			'after_or_equal'      => $this->compareDates($attribute, $value, $other, '>='),
			'before'              => $this->compareDates($attribute, $value, $other, '<'),
			'before_or_equal'     => $this->compareDates($attribute, $value, $other, '<='),
			'date_equals'         => $this->compareDates($attribute, $value, $other, '='),

			'list'                => is_array($value) && array_is_list($value),
			'contains'            => is_array($value) && !array_diff($parameters, array_map($this->scalar(...), $value)),
			'doesnt_contain'      => is_array($value) && !array_intersect($parameters, array_map($this->scalar(...), $value)),
			'required_array_keys' => is_array($value) && !array_diff_key(array_flip($parameters), $value),
			'in_array_keys'       => is_array($value) && (bool)array_intersect_key(array_flip($parameters), $value),
			'in_array'            => (bool)array_filter($this->expand($other), fn($path) => $this->find($path)[1] === $value),
			'distinct'            => !array_filter(
				$this->expand($pattern),
				fn($path) => $path !== $attribute && $this->isSameValue($this->find($path)[1], $value, $parameters)
			),

			'file'                => $value instanceof UploadedFile,
			'image'               => $this->hasFileType($value, ['jpg', 'png', 'gif', 'bmp', 'webp', 'avif', 'heic', 'heif', ...($other === 'allow_svg' ? ['svg'] : [])]),
			'mimes'               => $this->hasFileType($value, $parameters),
			'mimetypes'           => $value instanceof UploadedFile && !$this->isHiddenPhp($value, $parameters)
				&& array_intersect([$value->getMimeType(), strtok((string)$value->getMimeType(), '/') . '/*'], $parameters),
			'extensions'          => $value instanceof UploadedFile && !$this->isHiddenPhp($value, $parameters)
				&& in_array(strtolower($value->getClientOriginalExtension()), $parameters, true),
			'dimensions'          => $value instanceof UploadedFile && $this->hasDimensions($value, $parameters),

			default          => throw new \BadMethodCallException('Validation rule [' . $name . '] does not exist.'),
		};

		if ($valid) {
			return null;
		}

		$default      = self::MESSAGES[$name === 'array' && is_array($value) ? 'array_keys' : $name] ?? null;
		$placeholders = [];

		if (in_array($name, ['gt', 'gte', 'lt', 'lte'], true)) {
			if (is_numeric($value)) {
				$names[] = 'numeric';
			}
			$limit        = $this->find($other)[1];
			$placeholders = [':value' => $limit === null ? $this->label($other) : (string)$this->sizeOf($limit, $names)];
		}

		// Chuỗi đếm theo ký tự, mảng đếm theo phần tử, tệp tính bằng kilobyte → thêm đơn vị vào thông báo mặc định.
		if ($default !== null && in_array($name, ['min', 'max', 'size', 'between', 'gt', 'gte', 'lt', 'lte'], true)) {
			$unit    = match (true) {
				is_array($value)                                                                                             => ' items',
				$value instanceof UploadedFile                                                                               => ' kilobytes',
				(is_string($value) || $value === null) && !array_intersect(self::NUMERIC, array_filter($names, 'is_string')) => ' characters',
				default                                                                                                      => '',
			};
			$default = rtrim($default, '.') . $unit . '.';
		}

		return $this->message($name, $attribute, $parameters, $default, $placeholders);
	}

	/**
	 * Độ lớn: số → giá trị, chuỗi → số ký tự, mảng → số phần tử, tệp → số kilobyte.
	 */
	protected function sizeOf($value, array $names): float {
		return match (true) {
			is_array($value)                 => count($value),
			$value instanceof UploadedFile   => $value->getSize() / 1024,
			$this->isNumber($value, $names)  => (float)$value,
			default                          => mb_strlen($this->scalar($value)),
		};
	}

	/** Chuỗi số ("15") chỉ được coi là số khi trường có rule numeric, integer hoặc decimal. */
	protected function isNumber($value, array $names): bool {
		return is_int($value) || is_float($value) || (is_numeric($value) && array_intersect(self::NUMERIC, array_filter($names, 'is_string')));
	}

	/** So sánh với một số (gt:10) hoặc một trường khác (gt:min_price). null = không so sánh được. */
	protected function compareSize($value, string $other, array $names): ?int {
		[$exists, $limit] = $this->find($other);

		if (!$exists && is_numeric($other)) {
			$limit = $other;
		}

		if (is_numeric($value) && is_numeric($limit)) {
			return (float)$value <=> (float)$limit;
		}

		return $exists && gettype($value) === gettype($limit) ? $this->sizeOf($value, $names) <=> $this->sizeOf($limit, $names) : null;
	}

	/*
	 * Rule phụ thuộc trường khác.
	 */

	/** Trường $parameters[0] có giá trị nằm trong các tham số còn lại không, vd: required_if:type,company,shop. */
	protected function otherIs(array $parameters): bool {
		$other = $this->find($parameters[0])[1];
		$texts = match (true) {
			is_bool($other)  => $other ? ['true', '1'] : ['false', '0'],
			$other === null  => ['null', ''],
			default          => [$this->scalar($other)],
		};

		return (bool)array_intersect($texts, array_slice($parameters, 1));
	}

	protected function isAccepted($value): bool {
		return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
	}

	protected function isDeclined($value): bool {
		return in_array($value, [false, 0, '0', 'false', 'off', 'no'], true);
	}

	protected function isExcluded(string $name, array $parameters): bool {
		return match ($name) {
			'exclude'          => true,
			'exclude_if'       => $this->find($parameters[0])[0] && $this->otherIs($parameters),
			'exclude_unless'   => !$this->otherIs($parameters),
			'exclude_with'     => $this->find($parameters[0])[0],
			'exclude_without'  => $this->isEmpty($this->find($parameters[0])[1]),
		};
	}

	/** Kiểm tra số tham số và thay "*" trong tên trường khác, vd: ở "items.2.name", "items.*.type" là "items.2.type". */
	protected function resolveParameters(string $name, array $parameters, string $attribute, string $pattern): array {
		if (!isset($this->extensions[$name]) && count($parameters) < (self::PARAMETERS[$name] ?? 0)) {
			throw new \InvalidArgumentException('Validation rule ' . $name . ' requires at least ' . self::PARAMETERS[$name] . ' parameters.');
		}

		if (!str_contains($pattern, '*') || !preg_match(self::DEPENDENT, $name)) {
			return $parameters;
		}

		$keys = [];
		foreach (explode('.', $pattern) as $i => $segment) {
			if ($segment === '*') {
				$keys[] = explode('.', $attribute)[$i];
			}
		}

		return array_map(function($parameter) use ($keys) {
			return preg_replace_callback('/(?<=\.|^)\*(?=\.|$)/', function() use (&$keys) {
				return array_shift($keys) ?? '*';
			}, (string)$parameter);
		}, $parameters);
	}

	protected function isSameValue($a, $b, array $options): bool {
		return match (true) {
			in_array('ignore_case', $options, true) && is_string($a) && is_string($b) => mb_strtolower($a) === mb_strtolower($b),
			in_array('strict', $options, true)                                        => $a === $b,
			default                                                                   => $a == $b,
		};
	}

	/*
	 * Ngày giờ.
	 */

	protected function isDate($value): bool {
		if ($value instanceof \DateTimeInterface) {
			return true;
		}
		if ((!is_string($value) && !is_numeric($value)) || strtotime((string)$value) === false) {
			return false;
		}

		// strtotime() tự đổi "2026-02-30" thành ngày 02/03.
		$date = date_parse((string)$value);
		return checkdate((int)$date['month'], (int)$date['day'], (int)$date['year']);
	}

	protected function matchesDateFormat(string $value, string $format): bool {
		try {
			$date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
		}
		catch (\ValueError) {
			return false;
		}
		return $date && $date->format($format) === $value;
	}

	/** $other là tên trường khác hoặc ngày: "2026-12-31", "today", "+1 week"... */
	protected function compareDates(string $attribute, $value, string $other, string $operator): bool {
		$format           = $this->dateFormat($attribute);
		$date             = $this->toDate($value, $format);
		[$exists, $limit] = $this->find($other);
		$limit            = $exists ? $this->toDate($limit, $this->dateFormat($other) ?? $format) : $this->toDate($other, $format);

		if (!$date) {
			return false;
		}

		// Trường kia không có ngày: kết quả giống Laravel.
		if (!$limit) {
			return $format === null ? $operator[0] === '>' : !$exists;
		}

		return match ($operator) {
			'>'  => $date > $limit,
			'>=' => $date >= $limit,
			'<'  => $date < $limit,
			'<=' => $date <= $limit,
			'='  => $date == $limit,
		};
	}

	/** Định dạng khai báo ở rule date_format của trường. */
	protected function dateFormat(string $attribute): ?string {
		$rules = $this->rules[$attribute] ?? $this->rules[$this->wildcard($attribute)] ?? [];

		foreach ($this->parseRules($rules) as [$name, $parameters]) {
			if ($name === 'date_format') {
				return $parameters[0] ?? null;
			}
		}
		return null;
	}

	/** "today", "tomorrow"... tính theo múi giờ trong Cài đặt của WordPress. */
	protected function toDate($value, ?string $format): ?\DateTimeInterface {
		if ($value instanceof \DateTimeInterface) {
			return $value;
		}
		if (!is_string($value) && !is_numeric($value)) {
			return null;
		}

		$timezone = function_exists('wp_timezone') ? wp_timezone() : null;

		try {
			return ($format !== null ? \DateTimeImmutable::createFromFormat('!' . $format, (string)$value, $timezone) : null)
				?: new \DateTimeImmutable((string)$value, $timezone);
		}
		catch (\Exception|\ValueError) {
			return null;
		}
	}

	/*
	 * Tệp tải lên.
	 */

	/** Loại tệp xác định theo nội dung, không theo đuôi tệp mà trình duyệt gửi. */
	protected function hasFileType($value, array $extensions): bool {
		if (!$value instanceof UploadedFile || $this->isHiddenPhp($value, $extensions)) {
			return false;
		}

		if (in_array('jpeg', $extensions, true)) {
			$extensions[] = 'jpg';
		}

		return in_array($value->guessExtension(), $extensions, true);
	}

	/** Tệp .php chỉ được nhận khi rule cho phép "php", dù nội dung giống ảnh hay văn bản. */
	protected function isHiddenPhp(UploadedFile $file, array $allowed): bool {
		return !in_array('php', $allowed, true)
			&& preg_match('/^(php\d*|phtml|phar)$/i', trim($file->getClientOriginalExtension()));
	}

	protected function hasDimensions(UploadedFile $file, array $parameters): bool {
		$dimensions = $file->dimensions();

		if (!$dimensions) {
			return false;
		}

		[$width, $height] = $dimensions;

		$ratio = $width / $height;

		foreach ($parameters as $parameter) {
			[$key, $expected] = array_pad(explode('=', $parameter, 2), 2, '');

			// Tỉ lệ viết dạng "3/2" hoặc "1.5".
			[$numerator, $denominator] = array_pad(explode('/', $expected, 2), 2, 1);
			$number = (float)$numerator / ((float)$denominator ?: 1);

			$valid = match ($key) {
				'width'      => $width == $number,
				'height'     => $height == $number,
				'min_width'  => $width >= $number,
				'min_height' => $height >= $number,
				'max_width'  => $width <= $number,
				'max_height' => $height <= $number,
				'ratio'      => abs($number - $ratio) <= 1 / (max(($width + $height) / 2, $height) + 1),
				'min_ratio'  => $ratio >= $number,
				'max_ratio'  => $ratio <= $number,
				default      => true,
			};

			if (!$valid) {
				return false;
			}
		}

		return true;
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
		// Tên đầy đủ có thể bắt đầu bằng base_prefix (bảng dùng chung cho mọi site con, xem Funcs::getDBTableName()).
		$table = in_array($table, $wpdb->tables('all', false), true)
			? $wpdb->{$table}
			: (str_starts_with($table, $wpdb->base_prefix) ? $table : $wpdb->prefix . $table);

		$sql  = 'SELECT COUNT(*) FROM %i WHERE %i ' . ($value === null ? 'IS NULL' : '= %s');
		$args = $value === null ? [$table, $column] : [$table, $column, (string)$value];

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

	protected function message(string $name, string $attribute, array $parameters, ?string $default = null, array $placeholders = []): string {
		$message = $this->messages[$attribute . '.' . $name]
			?? $this->messages[$this->wildcard($attribute) . '.' . $name]
			?? $this->messages[$name]
			?? $default
			?? 'The :attribute field is invalid.';

		return $this->replace($message, $attribute, $parameters, $placeholders + $this->placeholders($name, $parameters));
	}

	protected function label(string $attribute): string {
		return $this->attributes[$attribute] ?? $this->attributes[$this->wildcard($attribute)] ?? str_replace('_', ' ', $attribute);
	}

	/** Phần thay thế riêng của từng nhóm rule: ":other", ":value", ":values", ":date"... giống Laravel. */
	protected function placeholders(string $name, array $parameters): array {
		$other  = $parameters[0] ?? '';
		$value  = $this->find($other)[1];
		$labels = implode(' / ', array_map($this->label(...), $parameters));

		return match (true) {
			str_ends_with($name, '_unless')                             => [':other' => $this->label($other), ':value' => $parameters[1] ?? '', ':values' => implode(', ', array_slice($parameters, 1))],
			(bool)preg_match('/_if(_accepted|_declined)?$/', $name)     => [':other' => $this->label($other), ':value' => is_bool($value) ? ($value ? 'true' : 'false') : ($value === null ? 'empty' : $this->scalar($value))],
			(bool)preg_match('/^(required|present|missing)_with/', $name) => [':values' => $labels],
			$name === 'prohibits'                                       => [':other' => $labels],
			$name === 'in_array'                                        => [':other' => $this->label($other)],
			$name === 'multiple_of'                                     => [':value' => $other],
			$name === 'decimal'                                         => [':decimal' => implode('-', array_slice($parameters, 0, 2))],
			$name === 'date_format'                                     => [':format' => $other],
			(bool)preg_match('/^(after|before|date_equals)/', $name)    => [':date' => strtotime($other) === false ? $this->label($other) : $other],
			$name === 'dimensions'                                      => array_column(array_map(fn($item) => array_pad(explode('=', ':' . $item, 2), 2, ''), $parameters), 1, 0),
			default                                                     => [],
		};
	}

	protected function replace(string $message, string $attribute, array $parameters, array $placeholders = []): string {
		$replace = $placeholders + [':attribute' => $this->label($attribute), ':values' => implode(', ', $parameters)];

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

	protected function forget(string $attribute): void {
		$segments = explode('.', $attribute);
		$last     = array_pop($segments);
		$target   = &$this->validated;

		foreach ($segments as $segment) {
			if (!isset($target[$segment]) || !is_array($target[$segment])) {
				return;
			}
			$target = &$target[$segment];
		}
		unset($target[$last]);
	}

	protected function isEmpty($value): bool {
		return $value === null || $value === [] || (is_string($value) && trim($value) === '');
	}

	protected function scalar($value): string {
		return is_scalar($value) ? (string)$value : '';
	}

}
